<?php

namespace App\Services\Webcurso;

use App\Models\Alumno;
use App\Models\AlumnoLegacyCurso;
use App\Models\AlumnoLegacyPool;
use App\Models\Empresa;
use App\Models\FinalizacionGrupo;
use App\Models\FinalizacionGrupoCoste;
use App\Models\FinalizacionGrupoParticipante;
use App\Models\Grupo;
use App\Models\GrupoFormativo;
use App\Models\GrupoFormativoAlumno;
use App\Models\ParticipanteBonificado;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Bonificaciones — prepara, valida y genera el XML de Finalizacion de Grupo FUNDAE.
 *
 * Flujo: grupo FUNDAE importado (estado Valido, fin < hoy) → borrador con
 * participantes y costes propuestos → la usuaria revisa → XML validado contra XSD.
 */
class FinalizacionGrupoService
{
    // Patrones del XSD FinalizacionGrupo_Organizadora
    public const RE_NIF      = '/^[A-Za-z0-9]{8,10}$/';
    public const RE_CIF_NIF  = '/^([A-HJ-NP-SUVWa-hj-np-suvw][0-9]{7}[A-Ja-j0-9]|[A-Za-z0-9]{8,10})$/';
    public const RE_TELEFONO = '/^[0-9]{9,12}$/';
    public const RE_EMAIL    = "/^[A-Za-z0-9_-]+([-+.'][A-Za-z0-9_-]+)*@[A-Za-z0-9_]+([-.][A-Za-z0-9_]+)*\\.[A-Za-z0-9_]+([-.][A-Za-z0-9_]+)*$/";

    public function __construct(
        protected FundaeXmlService $xml,
        protected BonificacionMoodleResolver $moodle,
    ) {
    }

    /* ------------------------------------------------------------------
     | Grupos pendientes
     * ------------------------------------------------------------------ */

    /** Grupos FUNDAE en estado Valido que ya han terminado (su último día ya pasó en hora de España). */
    public function queryPendientes()
    {
        // Columnas calificadas: la bandeja hace JOIN con finalizaciones_grupo (que también tiene `estado`)
        return Grupo::query()
            ->select('grupos.*')
            ->where('grupos.estado', 'Válido')
            ->whereNotNull('grupos.fin')
            ->whereDate('grupos.fin', '>=', $this->inicioEjercicio()->toDateString())
            ->whereDate('grupos.fin', '<', $this->hoy()->toDateString())   // terminó su último día (hora de España)
            ->whereNotIn('grupos.grupo_id', $this->gruposYaBonificados());
    }

    /**
     * IDs FUNDAE de los grupos que ya aparecen en el XLS de Participantes bonificados
     * (ese listado solo trae participantes de grupos finalizados): ya no faltan por bonificar.
     *
     * @return array<int, string>
     */
    public function gruposYaBonificados(): array
    {
        return ParticipanteBonificado::query()
            ->whereNotNull('id_codigo_grupo')
            ->pluck('id_codigo_grupo')
            ->map(fn ($c) => preg_match('/^\s*\((\d+)\)/', (string) $c, $m) ? $m[1] : null)
            ->filter()->unique()->values()->all();
    }

    /**
     * Solo se finalizan grupos del ejercicio en curso: la bonificacion se aplica en los
     * boletines del propio ejercicio (tope: boletin de diciembre). En enero se admite
     * tambien el ejercicio anterior, porque el boletin de diciembre se presenta en enero.
     * Asi quedan fuera restos antiguos de la tabla `grupos` (ej. un Valido de 2024).
     */
    /**
     * Fecha de hoy en hora de España. La app trabaja en UTC: entre las 00:00 y la 01:00/02:00
     * de Madrid, now() seguiría devolviendo el día anterior y un grupo terminado "ayer" no saldría.
     */
    public function hoy(): CarbonInterface
    {
        return now()->setTimezone(config('fundae.zona_horaria', 'Europe/Madrid'))->startOfDay();
    }

    public function inicioEjercicio(): CarbonInterface
    {
        $hoy = $this->hoy();

        return $hoy->month === 1 ? $hoy->copy()->subYear()->startOfYear() : $hoy->copy()->startOfYear();
    }

    /* ------------------------------------------------------------------
     | Borrador
     * ------------------------------------------------------------------ */

    /**
     * Crea (o regenera, si sigue en borrador) la finalizacion de un grupo FUNDAE
     * con participantes y costes propuestos.
     */
    public function prepararBorrador(Grupo $grupo, bool $regenerar = false): FinalizacionGrupo
    {
        $existente = FinalizacionGrupo::where('grupo_fundae_id', $grupo->grupo_id)->first();

        if ($existente && (! $regenerar || $existente->estado !== FinalizacionGrupo::ESTADO_BORRADOR)) {
            return $existente;
        }

        return DB::transaction(function () use ($grupo, $existente) {
            $grupoFormativo = $this->grupoFormativoDe($grupo);
            $empresa = $grupo->cif ? Empresa::where('cif', $grupo->cif)->first() : null;
            $horas = (int) ($grupo->duracion ?: $grupoFormativo?->accionFormativa?->horas ?: 0);

            $fin = $existente ?? new FinalizacionGrupo(['grupo_fundae_id' => $grupo->grupo_id]);
            $fin->fill([
                'numero_accion'              => (string) $grupo->codigo_grupo_accion_formativa,
                'codigo_grupo'               => (string) $grupo->codigo_grupo,
                'grupo_formativo_id'         => $grupoFormativo?->id,
                'cif'                        => $grupo->cif ?: $grupoFormativo?->empresa_cif,
                'empresa_id'                 => $empresa?->id,
                'denominacion'               => mb_substr((string) $grupo->denominacion, 0, 255),
                'fecha_inicio'               => $grupo->inicio,
                'fecha_fin'                  => $grupo->fin,
                'horas'                      => $horas,
                'cofinanciacion_exigida_pct' => self::porcentajeCofinanciacion($empresa?->cofinanciacion_privada_exigido),
                'estado'                     => FinalizacionGrupo::ESTADO_BORRADOR,
            ])->save();

            $fin->participantes()->delete();
            $fin->costes()->delete();

            foreach ($this->resolverParticipantes($grupo, $grupoFormativo) as $datos) {
                $fin->participantes()->create($datos);
            }

            $fin->load('participantes');
            $fin->costes()->create($this->costesPropuestos($fin));

            $this->recalcularSemaforo($fin);

            return $fin->fresh(['participantes', 'costes']);
        });
    }

    /** GrupoFormativo del Panel que corresponde al grupo FUNDAE (accion + numero de grupo). */
    public function grupoFormativoDe(Grupo $grupo): ?GrupoFormativo
    {
        if (! $grupo->codigo_grupo_accion_formativa || ! $grupo->codigo_grupo) {
            return null;
        }

        return GrupoFormativo::query()
            ->where('gestion_externa', false)
            ->where('id_grupo_fundae', (int) $grupo->codigo_grupo)
            ->whereHas('accionFormativa', fn ($q) => $q->where('numero_accion', (int) $grupo->codigo_grupo_accion_formativa))
            ->with('accionFormativa')
            ->first();
    }

    /**
     * Participantes del grupo, por orden de fiabilidad (se usa la primera fuente que dé
     * resultado): 1) alumnos del grupo del Panel, 2) XLS de participantes FUNDAE,
     * 3) Moodle por webservice (grupo "acción/grupo"), 4) histórico legacy,
     * 5) nombre del alumno en la denominación del grupo.
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolverParticipantes(Grupo $grupo, ?GrupoFormativo $grupoFormativo): array
    {
        $codigo = "{$grupo->codigo_grupo_accion_formativa}/{$grupo->codigo_grupo}";
        // Contexto para proponer el diploma: cursos Moodle del grupo (webservice)
        $ctx = [
            'codigo' => $codigo,
            'cursos' => $this->moodle->cursosDelGrupo($grupo, $grupoFormativo),
            'grupo_formativo_id' => $grupoFormativo?->id,
            'denominacion' => (string) $grupo->denominacion,
        ];
        $resultado = [];

        // 1. Alumnos del grupo creado en el Panel
        if ($grupoFormativo) {
            $pivots = GrupoFormativoAlumno::where('grupo_formativo_id', $grupoFormativo->id)->with('alumno')->get();
            foreach ($pivots as $pivot) {
                if (! $pivot->alumno) {
                    continue;
                }
                $datos = $this->datosDesdeAlumno($pivot->alumno, 'grupo_panel');
                $datos += $this->evaluarEnMoodle($ctx, $datos['email'], $pivot->alumno->id, $pivot->id,
                    $pivot->moodle_user_id ? (int) $pivot->moodle_user_id : null);
                $resultado[$datos['nif']] = $datos;
            }
        }

        // 2. XLS de participantes FUNDAE (solo trae grupos ya finalizados; útil al rehacer)
        if (empty($resultado) && $grupo->grupo_id) {
            $pbs = ParticipanteBonificado::where('id_codigo_grupo', 'like', '(' . $grupo->grupo_id . ')%')->get();
            foreach ($pbs as $pb) {
                $this->agregarPorNif($resultado, $pb->nif_participante, 'participantes_bonificados', $ctx, $pb->nombre);
            }
        }

        $anio = $grupo->inicio?->year;

        // 3. Moodle (índice email → curso/grupos, por webservice): grupo de Moodle "acción/grupo"
        if (empty($resultado)) {
            foreach ($this->moodle->alumnosDelGrupo($codigo, $ctx['cursos']) as $m) {
                $email = $m['email'] ?: null;
                $alumno = $email ? Alumno::where('email', $email)->first() : null;
                $pool = ! $alumno && $email ? AlumnoLegacyPool::where('email', $email)->first() : null;

                if ($alumno || $pool) {
                    $datos = $alumno ? $this->datosDesdeAlumno($alumno, 'moodle') : $this->datosDesdePool($pool->nif, null);
                    $datos['origen'] = 'moodle';
                    if ($datos['nif'] === '' || isset($resultado[$datos['nif']])) {
                        continue;
                    }
                } else {
                    // Sin NIF conocido: se añade para que la usuaria lo complete (queda en rojo)
                    $clave = 'SIN-NIF-' . (count($resultado) + 1);
                    $datos = [
                        'alumno_id' => null, 'nombre' => $email, 'nif' => $clave, 'tipo_documento' => 10,
                        'email' => $email, 'telefono' => null, 'categoria_profesional' => null,
                        'nivel_estudios' => null, 'origen' => 'moodle',
                    ];
                }
                $datos += $this->moodle->evaluar($m['moodle_user_id'], $m['course_id'], $datos['alumno_id'], null, null);
                $resultado[$datos['nif']] = $datos;
            }
        }

        // 4. Histórico legacy (webcourses2014) con acción/grupo del mismo año
        if (empty($resultado)) {
            $cursos = AlumnoLegacyCurso::query()
                ->where('formation_group_alpha', (string) $grupo->codigo_grupo_accion_formativa)
                ->where('formation_group_number', (string) $grupo->codigo_grupo)
                ->when($anio, fn ($q) => $q->whereYear('fecha_inicio', $anio))
                ->get();
            foreach ($cursos as $c) {
                $this->agregarPorNif($resultado, $c->nif, 'legacy', $ctx);
            }
        }

        // 5. Nombre del alumno en la denominación del grupo, entre los alumnos de esa empresa
        if (empty($resultado) && $grupo->cif && $grupo->denominacion) {
            foreach ($this->alumnosEnDenominacion($grupo) as $alumno) {
                $this->agregarAlumno($resultado, $alumno, 'denominacion', $ctx);
            }
        }

        return array_values($resultado);
    }

    /** Contexto de diploma de un grupo ya preparado (para añadir participantes a mano). */
    public function contextoDiploma(FinalizacionGrupo $fin): array
    {
        $grupo = $fin->grupoFundae;
        $gf = $fin->grupoFormativo;

        return [
            'codigo' => $fin->codigo,
            'cursos' => $grupo ? $this->moodle->cursosDelGrupo($grupo, $gf) : ($gf?->moodle_course_id ? [(int) $gf->moodle_course_id] : []),
            'grupo_formativo_id' => $gf?->id,
            'denominacion' => (string) ($grupo?->denominacion ?? $fin->denominacion),
        ];
    }

    protected function agregarAlumno(array &$resultado, Alumno $alumno, string $origen, array $ctx): void
    {
        $datos = $this->datosDesdeAlumno($alumno, $origen);
        if ($datos['nif'] === '' || isset($resultado[$datos['nif']])) {
            return;
        }
        $datos += $this->evaluarEnMoodle($ctx, $datos['email'], $alumno->id, null);
        $resultado[$datos['nif']] = $datos;
    }

    protected function agregarPorNif(array &$resultado, ?string $nif, string $origen, array $ctx, ?string $nombre = null): void
    {
        $nif = $this->normalizarNif($nif);
        if ($nif === '' || isset($resultado[$nif])) {
            return;
        }
        $alumno = Alumno::where('nif', $nif)->first();
        if ($alumno) {
            $this->agregarAlumno($resultado, $alumno, $origen, $ctx);

            return;
        }
        $datos = $this->datosDesdePool($nif, $nombre);
        $datos['origen'] = $origen;
        $datos += $this->evaluarEnMoodle($ctx, $datos['email'] ?? null, null, null);
        $resultado[$nif] = $datos;
    }

    /**
     * Alumnos de la empresa del grupo cuyo nombre y primer apellido aparecen en la
     * denominación FUNDAE ("B08416208 GARI GIMENO,S.L.Oscar SANCHEZ GIMENO Power BI…").
     *
     * @return \Illuminate\Support\Collection<int, Alumno>
     */
    public function alumnosEnDenominacion(Grupo $grupo)
    {
        $empresa = Empresa::where('cif', $grupo->cif)->first();
        if (! $empresa) {
            return collect();
        }
        $texto = ' ' . $this->plano($grupo->denominacion) . ' ';

        return Alumno::where('empresa_id', $empresa->id)->get()->filter(function (Alumno $a) use ($texto) {
            $nombre = $this->plano(strtok((string) $a->nombre, ' ') ?: '');
            $apellido = $this->plano((string) $a->apellido1);

            return $nombre !== '' && $apellido !== ''
                && str_contains($texto, $nombre) && str_contains($texto, $apellido);
        })->values();
    }

    /** Mayúsculas sin tildes y con separadores normalizados, para comparar nombres. */
    protected function plano(?string $s): string
    {
        $s = \Illuminate\Support\Str::ascii(mb_strtoupper((string) $s));

        return trim(preg_replace('/[^A-Z0-9]+/', ' ', $s));
    }

    /** Datos de un participante a partir de un NIF tecleado a mano en el borrador. */
    public function datosParticipanteManual(string $nif, ?FinalizacionGrupo $fin = null): array
    {
        $nif = $this->normalizarNif($nif);
        $alumno = Alumno::where('nif', $nif)->first();
        $datos = $alumno ? $this->datosDesdeAlumno($alumno, 'manual') : $this->datosDesdePool($nif, null);
        $datos['origen'] = 'manual';
        // Añadido a mano: se evalúa en Moodle, pero siempre se marca para bonificar
        $datos = array_merge($datos, $fin
            ? $this->evaluarEnMoodle($this->contextoDiploma($fin), $datos['email'] ?? null, $alumno?->id, null)
            : ['diploma' => 'N'], ['bonificar' => true]);

        return $datos;
    }

    protected function datosDesdeAlumno(Alumno $alumno, string $origen): array
    {
        $nif = $this->normalizarNif($alumno->nif);
        $pool = AlumnoLegacyPool::where('nif', $nif)->first();

        return [
            'alumno_id'             => $alumno->id,
            'nombre'                => trim("{$alumno->nombre} {$alumno->apellido1} {$alumno->apellido2}"),
            'nif'                   => $nif,
            'tipo_documento'        => $this->tipoDocumento($nif),
            'email'                 => $alumno->email ?: $pool?->email,
            'telefono'              => $this->normalizarTelefono($alumno->telefono ?: $pool?->telefono),
            'categoria_profesional' => $alumno->categoria_profesional ?: $pool?->categoria_profesional,
            'nivel_estudios'        => $alumno->nivel_estudios ?: $pool?->nivel_estudios,
            'origen'                => $origen,
        ];
    }

    protected function datosDesdePool(string $nif, ?string $nombre): array
    {
        $pool = AlumnoLegacyPool::where('nif', $nif)->first();

        return [
            'alumno_id'             => null,
            'nombre'                => $pool ? trim("{$pool->nombre} {$pool->apellido1} {$pool->apellido2}") : $nombre,
            'nif'                   => $nif,
            'tipo_documento'        => $this->tipoDocumento($nif),
            'email'                 => $pool?->email,
            'telefono'              => $this->normalizarTelefono($pool?->telefono),
            'categoria_profesional' => $pool?->categoria_profesional,
            'nivel_estudios'        => $pool?->nivel_estudios,
            'origen'                => 'participantes_bonificados',
        ];
    }

    /**
     * S si el alumno aprobó en Moodle (webservice: nota total >= 50 y cuestionario final,
     * como en Reportes Moodle); si Moodle no responde, historial de Reportes (snapshot
     * aprobado o email de felicitación R6). N en cualquier otro caso. Editable.
     */
    /**
     * Resultado en Moodle + diploma + "bonificar" propuestos (ver BonificacionMoodleResolver::evaluar).
     */
    public function evaluarEnMoodle(array $ctx, ?string $email, ?int $alumnoId, ?int $pivotId, ?int $moodleUserId = null): array
    {
        $cursoId = null;
        if ($moodleUserId && count($ctx['cursos']) === 1) {
            // Grupo del Panel: su curso y el usuario de Moodle ya se conocen
            $cursoId = $ctx['cursos'][0];
        } else {
            $m = $this->moodle->matriculaPorEmail($email, $ctx['codigo'], $ctx['cursos'], $ctx['denominacion'] ?? null);
            if ($m) {
                [$moodleUserId, $cursoId] = [$m['moodle_user_id'], $m['course_id']];
            }
        }

        return $this->moodle->evaluar($moodleUserId, $cursoId, $alumnoId, $pivotId, $ctx['grupo_formativo_id'] ?? null);
    }

    /** Compatibilidad: solo el diploma. */
    public function diplomaPropuesto(array $ctx, ?string $email, ?int $alumnoId, ?int $pivotId, ?int $moodleUserId = null): string
    {
        return $this->evaluarEnMoodle($ctx, $email, $alumnoId, $pivotId, $moodleUserId)['diploma'];
    }

    /* ------------------------------------------------------------------
     | Costes
     * ------------------------------------------------------------------ */

    /**
     * Costes propuestos por el modulo economico:
     *  - directos    = 7,5 EUR × horas × participantes
     *  - organizacion = 10 % de los directos
     *  - total bonificable truncado al euro (60 h → 495; 70 h → 577,50 → 577)
     *  - salariales para cubrir la cofinanciacion privada exigida a la empresa
     *  - un periodo: mes siguiente al fin del grupo, todo el importe
     */
    public function costesPropuestos(FinalizacionGrupo $fin, ?int $participantes = null): array
    {
        $participantes ??= $this->participantesParaCostes($fin);
        $calc = $this->calcularCostes((int) $fin->horas, $participantes, (float) $fin->cofinanciacion_exigida_pct);

        return [
            'cif'             => (string) $fin->cif,
            'directos'        => $calc['directos'],
            'indirectos'      => 0,
            'organizacion'    => $calc['organizacion'],
            'salariales'      => $calc['salariales'],
            'mes_periodo'     => $this->mesPeriodo($fin->fecha_fin),
            'importe_periodo' => $calc['bonificacion'],
        ];
    }

    /**
     * Participantes con los que se calcula el módulo: los del borrador; si todavía no se
     * ha encontrado ninguno, los que FUNDAE tiene comunicados en el grupo (ej. "(3)").
     */
    public function participantesParaCostes(FinalizacionGrupo $fin): int
    {
        // Con participantes en el borrador, solo cuentan los marcados para bonificar
        if ($fin->participantes()->exists()) {
            return $fin->participantesBonificables()->count();
        }

        return (int) ($fin->grupoFundae?->numero_participantes ?? 0);
    }

    /** @return array{directos: float, organizacion: float, bonificacion: float, salariales: float} */
    public function calcularCostes(int $horas, int $participantes, float $cofinanciacionPct = 0): array
    {
        $modulo = (float) config('fundae.modulo_teleformacion_hora', 7.5);
        $pctOrg = (float) config('fundae.porcentaje_organizacion', 10);

        $directos = round($modulo * $horas * $participantes, 2);
        $bonificacion = floor(round($directos * (1 + $pctOrg / 100), 2));
        $organizacion = round(max(0, $bonificacion - $directos), 2);

        return [
            'directos'     => $directos,
            'organizacion' => $organizacion,
            'bonificacion' => (float) $bonificacion,
            'salariales'   => $this->salarialesParaCofinanciacion($bonificacion, $cofinanciacionPct),
        ];
    }

    /**
     * Costes salariales necesarios para que la cofinanciacion privada alcance el % exigido
     * (con un pequeño margen), redondeados hacia arriba a multiplos de 10 EUR.
     * Caso Cortizo: 495 EUR al 40 % → 340 EUR → 40,72 %.
     */
    public function salarialesParaCofinanciacion(float $bonificacion, float $pctExigido): float
    {
        if ($pctExigido <= 0 || $bonificacion <= 0) {
            return 0.0;
        }

        $p = min(($pctExigido + (float) config('fundae.margen_cofinanciacion', 0.5)) / 100, 0.95);
        $paso = max(1, (int) config('fundae.redondeo_salariales', 10));
        $bruto = $bonificacion * $p / (1 - $p);

        return (float) (ceil(round($bruto, 2) / $paso) * $paso);
    }

    /** Mes siguiente al fin del grupo; diciembre como tope (la bonificacion se aplica dentro del ejercicio). */
    public function mesPeriodo(?CarbonInterface $fechaFin): int
    {
        if (! $fechaFin) {
            return (int) now()->month;
        }

        return min(12, (int) $fechaFin->month + 1);
    }

    /* ------------------------------------------------------------------
     | Validacion
     * ------------------------------------------------------------------ */

    /**
     * @return array{errores: array<int, string>, avisos: array<int, string>, participantes: array<int, array<string, string>>}
     */
    public function validar(FinalizacionGrupo $fin): array
    {
        $fin->loadMissing(['participantes', 'costes', 'empresa']);
        $errores = [];
        $avisos = [];
        $porParticipante = [];

        if (! preg_match('/^[0-9]{1,5}$/', (string) $fin->numero_accion) || ! preg_match('/^[0-9]{1,5}$/', (string) $fin->codigo_grupo)) {
            $errores[] = 'Accion o grupo FUNDAE no valido (' . $fin->codigo . ').';
        }

        if ($fin->participantes->isEmpty()) {
            $errores[] = 'El grupo no tiene participantes. Añadelos por NIF.';
        } elseif ($fin->participantes->where('bonificar', true)->isEmpty()) {
            $errores[] = 'Ningún participante marcado para bonificar. Marca alguno o pulsa «No bonificable».';
        }

        $noAprobadosBonificados = $fin->participantes->where('bonificar', true)
            ->where('moodle_estado', FinalizacionGrupoParticipante::MOODLE_NO_APROBADO)->count();
        if ($noAprobadosBonificados > 0) {
            $avisos[] = "{$noAprobadosBonificados} participante(s) marcados para bonificar figuran como NO aprobados en Moodle.";
        }

        // Solo se exigen datos completos a los que se van a comunicar (marcados para bonificar)
        foreach ($fin->participantes->where('bonificar', true) as $p) {
            $e = [];
            if (! preg_match(self::RE_NIF, (string) $p->nif)) {
                $e['nif'] = 'NIF no valido';
            }
            if (! in_array((int) $p->tipo_documento, [10, 20, 60], true)) {
                $e['tipo_documento'] = 'Tipo de documento no valido';
            }
            if (! $p->email) {
                $e['email'] = 'Falta el email';
            } elseif (! preg_match(self::RE_EMAIL, $p->email)) {
                $e['email'] = 'Email no valido para FUNDAE';
            }
            if (! $p->telefono) {
                $e['telefono'] = 'Falta el telefono';
            } elseif (! preg_match(self::RE_TELEFONO, $p->telefono)) {
                $e['telefono'] = 'Telefono: 9 a 12 digitos';
            }
            if ($p->categoria_profesional < 1 || $p->categoria_profesional > 5) {
                $e['categoria_profesional'] = 'Falta la categoria profesional';
            }
            if ($p->nivel_estudios < 1 || $p->nivel_estudios > 10) {
                $e['nivel_estudios'] = 'Falta el nivel de estudios';
            }
            if (! in_array($p->diploma, ['S', 'N'], true)) {
                $e['diploma'] = 'Diploma S o N';
            }
            if ($e) {
                $porParticipante[$p->id] = $e;
                $errores[] = ($p->nombre ?: $p->nif) . ': ' . implode(', ', $e) . '.';
            }
        }

        if ($fin->costes->isEmpty()) {
            $errores[] = 'Faltan los costes del grupo.';
        }

        foreach ($fin->costes as $c) {
            if (! preg_match(self::RE_CIF_NIF, (string) $c->cif)) {
                $errores[] = 'CIF de la empresa no valido: «' . $c->cif . '».';
            }
            foreach (['directos', 'indirectos', 'organizacion', 'salariales', 'importe_periodo'] as $campo) {
                if ((float) $c->{$campo} < 0 || (float) $c->{$campo} >= 10000000) {
                    $errores[] = "Importe de {$campo} fuera de rango.";
                }
            }
            if ($c->mes_periodo !== null && ($c->mes_periodo < 1 || $c->mes_periodo > 12)) {
                $errores[] = 'Mes de bonificacion no valido.';
            }

            // Limite del modulo economico
            $limite = $this->calcularCostes((int) $fin->horas, max(1, $this->participantesParaCostes($fin)));
            if ($c->total_bonificable > $limite['bonificacion'] + 0.001) {
                $avisos[] = sprintf('Los costes (%s €) superan el limite por modulo economico (%s €): FUNDAE solo admitira el limite.',
                    $this->euros($c->total_bonificable), $this->euros($limite['bonificacion']));
            }
            if ((float) $c->importe_periodo > $c->total_bonificable + 0.001) {
                $errores[] = 'El importe del periodo supera el coste maximo bonificable.';
            }
            if ((float) $c->importe_periodo <= 0) {
                $avisos[] = 'Sin importe en el periodo: la empresa no podra aplicarse la bonificacion.';
            }

            // Cofinanciacion privada
            $exigida = (float) $fin->cofinanciacion_exigida_pct;
            if ($exigida > 0 && $c->pct_cofinanciacion < $exigida) {
                $errores[] = sprintf('Cofinanciacion privada %s %% por debajo de la exigida a la empresa (%s %%).',
                    number_format($c->pct_cofinanciacion, 2, ',', '.'), number_format($exigida, 2, ',', '.'));
            }
        }

        // Credito de la empresa
        if (! $fin->empresa) {
            $avisos[] = 'La empresa ' . ($fin->cif ?: '(sin CIF)') . ' no esta en el listado de empresas: no se puede comprobar credito ni cofinanciacion.';
        } elseif ($fin->costes->isNotEmpty() && (float) $fin->costes->sum('importe_periodo') > (float) $fin->empresa->credito_disponible) {
            $avisos[] = sprintf('La bonificacion (%s €) supera el credito disponible de la empresa (%s €).',
                $this->euros((float) $fin->costes->sum('importe_periodo')), $this->euros((float) $fin->empresa->credito_disponible));
        }

        if ($fin->grupoFundae && (int) $fin->grupoFundae->numero_participantes !== $fin->participantes->count()) {
            $avisos[] = sprintf('FUNDAE tiene %d participante(s) previstos y el borrador lleva %d.',
                $fin->grupoFundae->numero_participantes, $fin->participantes->count());
        }

        return ['errores' => $errores, 'avisos' => $avisos, 'participantes' => $porParticipante];
    }

    public function recalcularSemaforo(FinalizacionGrupo $fin): array
    {
        $fin->unsetRelation('participantes')->unsetRelation('costes');
        $v = $this->validar($fin);
        $fin->forceFill([
            'errores_count' => count($v['errores']),
            'avisos_count'  => count($v['avisos']),
        ])->save();

        return $v;
    }

    /* ------------------------------------------------------------------
     | Generacion
     * ------------------------------------------------------------------ */

    /**
     * Genera el XML (uno o varios grupos), lo valida contra el XSD, lo guarda y marca
     * los borradores como generados. Lanza excepcion si algun grupo tiene errores.
     *
     * @param  iterable<FinalizacionGrupo>  $finalizaciones
     * @return array{xml: string, path: string, nombre: string}
     */
    public function generar(iterable $finalizaciones, ?int $userId = null): array
    {
        $finalizaciones = collect($finalizaciones)->each->load(['participantes', 'costes', 'empresa', 'grupoFundae']);

        foreach ($finalizaciones as $fin) {
            $v = $this->validar($fin);
            if ($v['errores']) {
                throw new \RuntimeException("Grupo {$fin->codigo}: " . implode(' ', $v['errores']));
            }
        }

        $xml = $this->xml->generarXmlFinalizacionGrupo($finalizaciones);

        $nombre = $finalizaciones->count() === 1
            ? sprintf('FIN_GRUPO_%s_%s_%s.xml', $finalizaciones->first()->numero_accion, $finalizaciones->first()->codigo_grupo, now()->format('Ymd'))
            : sprintf('FIN_GRUPO_LOTE_%d_grupos_%s.xml', $finalizaciones->count(), now()->format('Ymd_His'));
        $path = 'fundae/finalizacion/' . now()->year . '/' . $nombre;

        Storage::disk('local')->put($path, $xml);

        foreach ($finalizaciones as $fin) {
            $fin->forceFill([
                'estado'       => $fin->estado === FinalizacionGrupo::ESTADO_COMUNICADO ? $fin->estado : FinalizacionGrupo::ESTADO_GENERADO,
                'xml_path'     => $path,
                'generado_en'  => now(),
                'generado_por' => $userId,
            ])->save();
        }

        return ['xml' => $xml, 'path' => $path, 'nombre' => $nombre];
    }

    public function marcarComunicado(FinalizacionGrupo $fin): void
    {
        $fin->forceFill(['estado' => FinalizacionGrupo::ESTADO_COMUNICADO, 'comunicado_en' => now()])->save();
    }

    /**
     * El XLS de empresas de FUNDAE guarda la cofinanciacion como fraccion (0,40 = 40 %).
     * Se devuelve siempre en puntos porcentuales (40.0).
     */
    public static function porcentajeCofinanciacion($valor): float
    {
        $v = (float) ($valor ?? 0);

        return round($v > 0 && $v <= 1 ? $v * 100 : $v, 2);
    }

    /* ------------------------------------------------------------------
     | Normalizaciones
     * ------------------------------------------------------------------ */

    public function normalizarNif(?string $nif): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $nif));
    }

    /** 10 NIF, 60 NIE, 20 pasaporte / otros. NIE = X/Y/Z + 7 números + letra (o el antiguo X + 8 números + letra). */
    public function tipoDocumento(string $nif): int
    {
        $nif = $this->normalizarNif($nif);
        if (preg_match('/^[XYZ][0-9]{7,8}[A-Z]$/', $nif)) {
            return 60;
        }
        if (preg_match('/^[0-9]{8}[A-Z]$/', $nif)) {
            return 10;
        }

        return 20;
    }

    /** Solo digitos y sin prefijo internacional de España: "+34 600 11 22 33" → "600112233". */
    public function normalizarTelefono(?string $telefono): ?string
    {
        $t = preg_replace('/\D/', '', (string) $telefono);
        if ($t === '') {
            return null;
        }
        if (str_starts_with($t, '0034') && strlen($t) === 13) {
            $t = substr($t, 4);
        } elseif (str_starts_with($t, '34') && strlen($t) === 11) {
            $t = substr($t, 2);
        }

        return $t;
    }

    protected function euros(float $v): string
    {
        return number_format($v, 2, ',', '.');
    }
}
