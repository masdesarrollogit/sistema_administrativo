<?php

namespace App\Services\Webcurso;

use App\Models\Alumno;
use App\Models\Empresa;
use App\Models\EmpresaAnterior;
use App\Models\FinalizacionGrupoParticipante;
use App\Models\Grupo;
use App\Models\GrupoFormativoAlumno;
use App\Models\InformeAlumnoMoodle as Informe;
use App\Models\MatriculaAutonoma;
use App\Models\MoodleMatriculaIndex;
use Illuminate\Support\Carbon;
use Modules\Moodle\Services\MoodleService;

/**
 * Módulo Informes — rellena `informe_alumnos_moodle` SOLO por webservice de Moodle.
 *
 * Manda Moodle: una fila por cada matrícula de alumno. El Panel y FUNDAE solo la completan.
 *
 * 1. Matrículas: índice `moodle_matricula_index` (email → curso + grupos, incl. caducadas),
 *    que reconstruye cada noche `encuestas-calidad:snapshot-moodle`.
 * 2. Empresa y fechas de cada matrícula, por orden:
 *      a) la matrícula del Panel (grupo formativo o matrícula individual);
 *      b) su grupo de FUNDAE, según InformeCruceGrupos;
 *      c) la ficha del alumno en el Panel (la que rellena la encomienda), por email, y si no
 *         la tiene, el CIF de su ficha de Moodle (solo empresa);
 *      d) fechas de la matrícula en Moodle, si el índice las tiene (MoodleFechasMatricula);
 *      e) sin empresa; sin fechas → en curso o finalizado según siga activa en Moodle.
 * 3. Nota y resultado: BonificacionMoodleResolver (gradereport_user_get_grade_items en vivo;
 *    nota >= 50 Y cuestionario final; si Moodle no responde, historial de Reportes).
 * 4. Progreso % de los que están en curso: core_enrol_get_users_courses (una llamada por
 *    alumno, válida para todos sus cursos activos).
 *
 * Un finalizado con resultado definitivo (aprobado / no aprobado) no vuelve a consultarse.
 *
 * Aparte, con `aviso_moodle`, los grupos de FUNDAE con menos alumnos en Moodle que
 * participantes («Posibles sin matricular»), y como referencia los alumnos de Aulasystem.
 */
class InformeAlumnosSincronizador
{
    /** @var array<string, GrupoFormativoAlumno> "uid:cid" y "email:cid" → pivot */
    protected array $pivots = [];

    /** @var array<string, MatriculaAutonoma> */
    protected array $autonomas = [];

    /** @var array<string, Empresa> CIF → empresa */
    protected array $empresas = [];

    /** @var array<string, string> CIF → razón social del ejercicio anterior */
    protected array $empresasAnteriores = [];

    /** @var array<string, Alumno> email → alumno */
    protected array $alumnos = [];

    /** @var array<int, array<int, array>> uid → cursos activos (cache de la ejecución) */
    protected array $cursosActivos = [];

    public function __construct(
        protected MoodleService $moodle,
        protected BonificacionMoodleResolver $resolver,
        protected InformeCruceGrupos $cruce,
    ) {}

    /**
     * @param  int  $anio  Año cuyas matrículas se sincronizan (las en curso siempre entran).
     * @param  string|null  $cif  Solo las matrículas de esta empresa (botón "Actualizar ahora").
     * @return array{revisadas:int, guardadas:int, consultas_moodle:int, borradas:int, en_curso:int, finalizadas:int, sin_fechas:int, sin_empresa:int, nunca_entro:int, aulasystem:int, grupos_con_faltas:int, alumnos_que_faltan:int, vias:array<string,int>}
     */
    public function sincronizar(int $anio, ?string $cif = null, bool $dryRun = false): array
    {
        $this->cargarReferencias();

        $hoy = Carbon::now(config('informes_moodle.zona_horaria', 'Europe/Madrid'))->startOfDay();
        $cif = $cif ? mb_strtoupper(trim($cif)) : null;
        $this->cruce->cruzar($hoy);

        $existentes = Informe::query()->where('plataforma', Informe::PLATAFORMA_MOODLE)->whereNull('origen_clave')
            ->get(['id', 'moodle_user_id', 'moodle_course_id', 'estado', 'resultado', 'resultado_fuente', 'nota_total', 'cuestionario_final', 'fecha_inicio'])
            ->keyBy(fn ($r) => $r->moodle_user_id.':'.$r->moodle_course_id);

        $stats = ['revisadas' => 0, 'guardadas' => 0, 'consultas_moodle' => 0, 'borradas' => 0, 'en_curso' => 0, 'finalizadas' => 0,
            'sin_fechas' => 0, 'sin_empresa' => 0, 'nunca_entro' => 0, 'aulasystem' => 0, 'grupos_con_faltas' => 0, 'alumnos_que_faltan' => 0,
            'vias' => $this->cruce->vias()];
        $vistas = [];

        $indice = MoodleMatriculaIndex::query()->whereNotNull('moodle_user_id')->orderBy('id')->cursor();

        foreach ($indice as $m) {
            $clave = $m->moodle_user_id.':'.$m->moodle_course_id;
            if (isset($vistas[$clave])) {
                continue; // el índice puede repetir usuario+curso; nos quedamos con la primera
            }
            $vistas[$clave] = true;
            $stats['revisadas']++;

            $fila = $this->resolver($m);
            if ($cif && $fila['empresa_cif'] !== $cif) {
                continue;
            }

            $fila['estado'] = $this->estado($fila['fecha_inicio'], $fila['fecha_fin'], $hoy, $m->activa);
            if (! $this->tocaElAnio($fila, $anio, $hoy)) {
                // Estaba guardada sin fechas como si fuera de este año y ahora se sabe que no lo es
                $vieja = $existentes[$clave] ?? null;
                if (! $dryRun && $anio === $hoy->year && $vieja && ! $vieja->fecha_inicio
                    && ($fila['fecha_inicio'] || ! $fila['ultimo_acceso'])) {
                    $stats['borradas'] += $vieja->delete() ? 1 : 0;
                }

                continue;
            }

            $previo = $existentes[$clave] ?? null;
            $consultas = $this->completarSeguimiento($fila, $m, $previo);
            $stats['consultas_moodle'] += $consultas;

            $this->contar($stats, $fila);

            if (! $dryRun) {
                Informe::updateOrCreate(
                    ['moodle_user_id' => $m->moodle_user_id, 'moodle_course_id' => $m->moodle_course_id],
                    $fila + ['plataforma' => Informe::PLATAFORMA_MOODLE, 'origen_clave' => null, 'aviso_moodle' => null,
                        'nif' => $this->alumnos[$fila['email']]->nif ?? null, 'actualizado_en' => now()],
                );
            }
            $stats['guardadas']++;
        }

        // Lo que ya no está en Moodle se borra (solo en una pasada completa).
        if (! $cif && ! $dryRun && $vistas) {
            $sobran = $existentes->keys()->diff(array_keys($vistas));
            foreach ($sobran->chunk(500) as $lote) {
                $ids = $lote->map(fn ($k) => $existentes[$k]->id)->all();
                $stats['borradas'] += Informe::whereIn('id', $ids)->delete();
            }
        }

        $this->sincronizarFueraDelIndice($anio, $cif, $dryRun, $hoy, $stats);

        return $stats;
    }

    protected function contar(array &$stats, array $fila): void
    {
        $informe = new Informe($fila + ['plataforma' => Informe::PLATAFORMA_MOODLE]);
        match ($fila['estado']) {
            Informe::ESTADO_EN_CURSO => $stats['en_curso']++,
            Informe::ESTADO_FINALIZADO => $stats['finalizadas']++,
            Informe::ESTADO_SIN_FECHAS => $stats['sin_fechas']++,
            default => null,
        };
        $stats['nunca_entro'] += $informe->nunca_entro ? 1 : 0;
        $stats['sin_empresa'] += $fila['empresa_cif'] || $fila['empresa_nombre'] ? 0 : 1;
    }

    // ─── Lo que no está en el índice: matriculados hoy, Aulasystem y posibles sin matricular ───

    /**
     * Completa el informe con lo que el índice de Moodle no puede traer (`origen_clave`):
     *   - `pivot:` / `autonoma:` matriculados desde el Panel después de la última captura del
     *     índice: son alumnos normales y se piden sus notas;
     *   - `pivot:` / `autonoma:` / `fundae:` / `grupo:` de Aulasystem (sin API): referencia para
     *     consultarlos allí;
     *   - `falta:acción/grupo`: grupos de FUNDAE con menos alumnos en Moodle que participantes.
     * Un grupo abierto en el Panel que no llegó a ejecutarse (no está en `grupos`) no sale.
     */
    protected function sincronizarFueraDelIndice(int $anio, ?string $cif, bool $dryRun, Carbon $hoy, array &$stats): void
    {
        $acciones = \App\Models\AccionFormativa::query()->get()->keyBy(fn ($a) => (string) (int) $a->numero_accion);
        $esAula = fn ($accion) => $accion?->codigo_plataforma === 'a';

        $filas = [];      // origen_clave => fila
        $cubiertos = [];  // Aulasystem: "NIF|acción/grupo" y "acción/grupo" ya representados

        $base = fn (array $f) => $f + [
            'plataforma' => Informe::PLATAFORMA_MOODLE, 'aviso_moodle' => null, 'aviso_detalle' => null,
            'num_participantes' => null, 'num_en_moodle' => null,
            'moodle_user_id' => null, 'moodle_course_id' => null,
            'email' => null, 'nif' => null, 'nombre' => null, 'apellidos' => null, 'alumno_id' => null,
            'codigo_grupo' => null, 'tutor_nombre' => null, 'modalidad' => null,
            'empresa_id' => null, 'empresa_cif' => null, 'empresa_nombre' => null, 'empresa_origen' => null,
            'fecha_inicio' => null, 'fecha_fin' => null, 'fechas_origen' => null,
            'ultimo_acceso' => null, 'progreso_pct' => null, 'nota_total' => null, 'cuestionario_final' => null,
            'resultado' => null, 'resultado_fuente' => null,
            '_pivot_id' => null, '_grupo_formativo_id' => null,
        ];
        $empresaPorCif = function (?string $c): array {
            $c = $c ? mb_strtoupper(trim($c)) : null;
            $e = $c ? ($this->empresas[$c] ?? null) : null;

            return ['empresa_id' => $e?->id, 'empresa_cif' => $c, 'empresa_nombre' => $e?->razon_social ?? $c];
        };

        // 1a) Grupos formativos del Panel (no cancelados)
        GrupoFormativoAlumno::query()
            ->with(['alumno', 'grupoFormativo.accionFormativa', 'grupoFormativo.empresa', 'grupoFormativo.candidato.empresaExterna', 'grupoFormativo.tutor'])
            ->whereHas('grupoFormativo', fn ($q) => $q->where('estado', '!=', 'cancelado'))
            ->get()
            ->each(function ($p) use (&$filas, &$cubiertos, $base, $esAula) {
                $g = $p->grupoFormativo;
                $aula = $esAula($g->accionFormativa);
                $codigo = $g->codigo_grupo_moodle;
                $nif = $p->alumno?->nif ? mb_strtoupper(trim($p->alumno->nif)) : null;

                if ($aula) {
                    if ($p->estado_moodle !== 'aulasystem' && ! $this->cruce->existeEnGrupos($codigo)) {
                        return;   // grupo abierto que no se ejecutó
                    }
                    if ($codigo) {
                        $cubiertos[$codigo] = true;
                        $cubiertos[$nif.'|'.$codigo] = true;
                    }
                } elseif ($p->estado_moodle !== 'matriculado'
                    || ! $this->cruce->esPosteriorAlIndice($p->moodle_user_id, $g->moodle_course_id, $p->updated_at)) {
                    return;
                }

                $filas['pivot:'.$p->id] = $base([
                    'plataforma' => $aula ? Informe::PLATAFORMA_AULASYSTEM : Informe::PLATAFORMA_MOODLE,
                    'origen_clave' => 'pivot:'.$p->id,
                    'moodle_user_id' => $aula ? null : $p->moodle_user_id,
                    'moodle_course_id' => $aula ? null : $g->moodle_course_id,
                    'email' => $p->alumno?->email ? mb_strtolower(trim($p->alumno->email)) : null,
                    'nif' => $nif, 'nombre' => $p->alumno?->nombre,
                    'apellidos' => $p->alumno ? trim($p->alumno->apellido1.' '.$p->alumno->apellido2) : null,
                    'alumno_id' => $p->alumno_id,
                    'curso_nombre' => $g->accionFormativa?->denominacion,
                    'codigo_grupo' => $codigo,
                    'tutor_nombre' => $g->tutor ? trim($g->tutor->nombre.' '.$g->tutor->apellido1) : null,
                    'modalidad' => $g->gestion_externa ? 'externo' : 'bonificado',
                    'empresa_id' => $g->empresa_id,
                    'empresa_cif' => $g->empresa_cif ? mb_strtoupper(trim($g->empresa_cif)) : null,
                    'empresa_nombre' => $g->empresa_nombre, 'empresa_origen' => 'panel',
                    'fecha_inicio' => $g->fecha_inicio, 'fecha_fin' => $g->fecha_fin, 'fechas_origen' => $g->fecha_inicio ? 'panel' : null,
                    '_pivot_id' => $p->id, '_grupo_formativo_id' => $g->id,
                ]);
            });

        // 1b) Matrículas individuales del Panel (autónomos 2x1 / particulares)
        MatriculaAutonoma::query()->with(['alumno', 'accionFormativa', 'empresa', 'tutor'])->where('estado', 'matriculado')->get()
            ->each(function ($a) use (&$filas, $base, $esAula) {
                $aula = $esAula($a->accionFormativa);
                if (! $aula && ! $this->cruce->esPosteriorAlIndice($a->moodle_user_id, $a->moodle_course_id, $a->updated_at)) {
                    return;
                }
                $filas['autonoma:'.$a->id] = $base([
                    'plataforma' => $aula ? Informe::PLATAFORMA_AULASYSTEM : Informe::PLATAFORMA_MOODLE,
                    'origen_clave' => 'autonoma:'.$a->id,
                    'moodle_user_id' => $aula ? null : $a->moodle_user_id,
                    'moodle_course_id' => $aula ? null : $a->moodle_course_id,
                    'email' => $a->alumno?->email ? mb_strtolower(trim($a->alumno->email)) : null,
                    'nif' => $a->alumno?->nif, 'nombre' => $a->alumno?->nombre,
                    'apellidos' => $a->alumno ? trim($a->alumno->apellido1.' '.$a->alumno->apellido2) : null,
                    'alumno_id' => $a->alumno_id,
                    'curso_nombre' => $a->accionFormativa?->denominacion,
                    'tutor_nombre' => $a->tutor ? trim($a->tutor->nombre.' '.$a->tutor->apellido1) : null,
                    'modalidad' => $a->tipoMatricula(),
                    'empresa_id' => $a->empresa_id,
                    'empresa_cif' => $a->empresa?->cif ? mb_strtoupper(trim($a->empresa->cif)) : null,
                    'empresa_nombre' => $a->empresa?->razon_social ?? ($a->alumno?->empresa_texto ?: null),
                    'empresa_origen' => ($a->empresa_id || $a->alumno?->empresa_texto) ? 'panel' : null,
                    'fecha_inicio' => $a->fecha_inicio, 'fecha_fin' => $a->fecha_fin,
                    'fechas_origen' => $a->fecha_inicio ? 'panel' : null,
                ]);
            });

        // 2) Aulasystem: participantes bonificados FUNDAE, id_codigo_grupo "(107459) 241/3"
        $nifs = collect($this->alumnos)->filter(fn ($a) => $a->nif)->keyBy(fn ($a) => mb_strtoupper(trim($a->nif)))->all();
        foreach (\App\Models\ParticipanteBonificado::query()->get() as $p) {
            if (! preg_match('/\)\s*(\d+)\s*\/\s*(\d+)/', (string) $p->id_codigo_grupo, $x)) {
                continue;
            }
            $accion = $acciones[(string) (int) $x[1]] ?? null;
            $codigo = (int) $x[1].'/'.(int) $x[2];
            $nif = mb_strtoupper(trim((string) $p->nif_participante));
            if (! $esAula($accion) || isset($cubiertos[$nif.'|'.$codigo])) {
                continue;
            }
            $cubiertos[$codigo] = true;
            $cubiertos[$nif.'|'.$codigo] = true;
            $alumno = $nifs[$nif] ?? null;
            $filas['fundae:'.$nif.':'.$codigo] = $base(array_merge([
                'plataforma' => Informe::PLATAFORMA_AULASYSTEM,
                'origen_clave' => 'fundae:'.$nif.':'.$codigo,
                'email' => $alumno?->email ? mb_strtolower(trim($alumno->email)) : null,
                'nif' => $nif,
                'nombre' => $alumno?->nombre ?? \Illuminate\Support\Str::title(mb_strtolower((string) $p->nombre)),
                'apellidos' => $alumno ? trim($alumno->apellido1.' '.$alumno->apellido2) : null,
                'alumno_id' => $alumno?->id,
                'curso_nombre' => $accion->denominacion,
                'codigo_grupo' => $codigo, 'modalidad' => 'fundae',
                'empresa_origen' => $p->cif ? 'grupo_fundae' : null,
                'fecha_inicio' => $p->fecha_inicio, 'fecha_fin' => $p->fecha_fin,
                'fechas_origen' => $p->fecha_inicio ? 'grupo_fundae' : null,
            ], $empresaPorCif($p->cif)));
        }

        $deGrupo = fn (Grupo $g, string $codigo, $accion) => array_merge([
            'curso_nombre' => $accion?->denominacion ?? 'Acción formativa '.(int) $g->codigo_grupo_accion_formativa,
            'codigo_grupo' => $codigo, 'modalidad' => 'fundae',
            'empresa_origen' => $g->cif ? 'grupo_fundae' : null,
            'fecha_inicio' => $g->inicio, 'fecha_fin' => $g->fin,
            'fechas_origen' => $g->inicio ? 'grupo_fundae' : null,
        ], $empresaPorCif($g->cif));

        // 3) Aulasystem: grupos FUNDAE sin participante identificado
        foreach (Grupo::query()->whereNotNull('codigo_grupo')->get() as $g) {
            $accion = $acciones[(string) (int) $g->codigo_grupo_accion_formativa] ?? null;
            $codigo = (int) $g->codigo_grupo_accion_formativa.'/'.(int) $g->codigo_grupo;
            if (! $esAula($accion) || isset($cubiertos[$codigo])) {
                continue;
            }
            $cubiertos[$codigo] = true;
            $filas['grupo:'.$codigo] = $base($deGrupo($g, $codigo, $accion) + [
                'plataforma' => Informe::PLATAFORMA_AULASYSTEM,
                'origen_clave' => 'grupo:'.$codigo,
                // Sin participante: la denominación ("CIF EMPRESA ALUMNO CURSO 40h T1D") identifica al alumno
                'nombre' => $this->alumnoDeDenominacion((string) $g->denominacion, (string) $accion->denominacion_limpia),
                'num_participantes' => (int) $g->numero_participantes > 1 ? (int) $g->numero_participantes : null,
            ]);
        }

        // 4) Posibles sin matricular: una fila por grupo
        foreach ($this->cruce->faltas() as $f) {
            $g = $f['grupo'];
            $filas['falta:'.$f['codigo']] = $base($deGrupo($g, $f['codigo'], $f['accion']) + [
                'origen_clave' => 'falta:'.$f['codigo'],
                'aviso_moodle' => Informe::AVISO_SIN_MATRICULAR,
                'nombre' => $this->alumnoDeDenominacion((string) $g->denominacion, (string) $f['accion']?->denominacion_limpia),
                'num_participantes' => $f['participantes'],
                'num_en_moodle' => count($f['encontrados']),
                'aviso_detalle' => ['encontrados' => $f['encontrados'], 'faltan' => $f['faltan']],
            ]);
        }

        $previos = Informe::query()->whereIn('origen_clave', array_keys($filas))->get()->keyBy('origen_clave');
        $paresUsados = [];   // "userId|courseId" ya guardados en esta pasada desde otra fuente

        foreach ($filas as $clave => $fila) {
            if ($cif && $fila['empresa_cif'] !== $cif) {
                continue;
            }
            $fila['estado'] = $this->estado($fila['fecha_inicio'], $fila['fecha_fin'], $hoy);
            if (! $this->tocaElAnio($fila, $anio, $hoy)) {
                continue;
            }

            // Matrícula del Panel con usuario y curso de Moodle que no estaba en el índice
            // (p. ej. matriculada hoy): se piden sus notas igualmente.
            if ($fila['plataforma'] === Informe::PLATAFORMA_MOODLE && $fila['moodle_user_id'] && $fila['moodle_course_id']) {
                // El mismo usuario y curso de Moodle ya está en el informe por otra vía (el índice u otra
                // matrícula del Panel, p. ej. un reinicio en el mismo aula): no se duplica.
                $par = $fila['moodle_user_id'].'|'.$fila['moodle_course_id'];
                $yaEsta = isset($paresUsados[$par]) || Informe::query()
                    ->where('moodle_user_id', $fila['moodle_user_id'])->where('moodle_course_id', $fila['moodle_course_id'])
                    ->where(fn ($w) => $w->whereNull('origen_clave')->orWhere('origen_clave', '!=', $clave))
                    ->exists();
                if ($yaEsta) {
                    unset($filas[$clave]);   // así se borra su fila antigua, si la tenía

                    continue;
                }
                $paresUsados[$par] = true;
                $m = new MoodleMatriculaIndex(['moodle_user_id' => $fila['moodle_user_id'], 'moodle_course_id' => $fila['moodle_course_id']]);
                $stats['consultas_moodle'] += $this->completarSeguimiento($fila, $m, $previos[$clave] ?? null);
            } else {
                unset($fila['_pivot_id'], $fila['_grupo_formativo_id']);
            }

            if ($fila['plataforma'] === Informe::PLATAFORMA_AULASYSTEM) {
                $stats['aulasystem']++;
            } elseif ($fila['aviso_moodle']) {
                $stats['grupos_con_faltas']++;
                $stats['alumnos_que_faltan'] += $fila['num_participantes'] - $fila['num_en_moodle'];
            } else {
                $stats['guardadas']++;
                $this->contar($stats, $fila);
            }

            if (! $dryRun) {
                Informe::updateOrCreate(['origen_clave' => $clave], $fila + ['actualizado_en' => now()]);
            }
        }

        // Lo que ya no sale de ninguna fuente se borra. $filas se calcula siempre entero, así que
        // también vale con una empresa filtrada.
        if (! $dryRun) {
            $stats['borradas'] += Informe::whereNotNull('origen_clave')
                ->whereNotIn('origen_clave', array_keys($filas))->delete();
        }
    }

    /**
     * "A07234636 Viajes Es freus SA Bessy Ofelia Gonzalez Garcia Inglés pack i 60h T2A"
     *   → "Viajes Es freus SA Bessy Ofelia Gonzalez Garcia"
     * Quita el CIF del principio y, del final, el curso, las horas y el tramo/tutor. No se
     * puede separar con seguridad empresa y alumno, así que quedan juntos.
     */
    protected function alumnoDeDenominacion(string $denominacion, string $curso): string
    {
        $t = trim(preg_replace('/^[A-Z]\d{7}[A-Z0-9]\s+/i', '', trim($denominacion)));
        $t = preg_replace('/\s+\d+\s*h(oras)?\b.*$/iu', '', $t);

        $curso = trim($curso);
        if ($curso !== '' && ($pos = mb_stripos($t, $curso)) !== false && $pos > 0) {
            $t = mb_substr($t, 0, $pos);
        }

        return mb_substr(trim($t) ?: trim($denominacion), 0, 100);
    }

    // ─── Resolución de empresa, fechas y origen ───

    protected function cargarReferencias(): void
    {
        $hoy = Carbon::now(config('informes_moodle.zona_horaria', 'Europe/Madrid'))->toDateString();
        $this->pivots = [];
        GrupoFormativoAlumno::query()
            ->with(['alumno', 'grupoFormativo.empresa', 'grupoFormativo.candidato.empresaExterna', 'grupoFormativo.tutor'])
            ->whereHas('grupoFormativo', fn ($q) => $q->whereNotNull('moodle_course_id'))
            ->get()
            // Varios grupos en la misma aula: se queda el último, el más reciente ya empezado
            ->sortBy(fn ($p) => [
                $p->grupoFormativo->estado !== 'cancelado',
                $p->grupoFormativo->fecha_inicio?->toDateString() <= $hoy,
                (string) $p->grupoFormativo->fecha_inicio?->toDateString(),
            ])
            ->each(function ($p) {
                $cid = (int) $p->grupoFormativo->moodle_course_id;
                if ($p->moodle_user_id) {
                    $this->pivots[$p->moodle_user_id.':'.$cid] = $p;
                }
                if ($email = mb_strtolower(trim((string) $p->alumno?->email))) {
                    $this->pivots['e:'.$email.':'.$cid] = $p;
                }
            });

        $this->autonomas = [];
        MatriculaAutonoma::query()
            ->with(['alumno', 'empresa', 'tutor'])
            ->whereNotNull('moodle_course_id')
            ->get()
            ->each(function ($a) {
                $cid = (int) $a->moodle_course_id;
                if ($a->moodle_user_id) {
                    $this->autonomas[$a->moodle_user_id.':'.$cid] = $a;
                }
                if ($email = mb_strtolower(trim((string) $a->alumno?->email))) {
                    $this->autonomas['e:'.$email.':'.$cid] ??= $a;
                }
            });

        $this->empresas = Empresa::query()->whereNotNull('cif')->get(['id', 'cif', 'razon_social'])
            ->keyBy(fn ($e) => mb_strtoupper(trim($e->cif)))->all();

        $this->empresasAnteriores = EmpresaAnterior::query()->whereNotNull('cif')->pluck('razon_social', 'cif')
            ->mapWithKeys(fn ($nombre, $cif) => [mb_strtoupper(trim($cif)) => $nombre])->all();

        $this->alumnos = Alumno::query()->with('empresa')->whereNotNull('email')->get()
            ->keyBy(fn ($a) => mb_strtolower(trim($a->email)))->all();

        $this->cursosActivos = [];
    }

    /** Datos de la fila salvo estado y seguimiento. */
    protected function resolver(MoodleMatriculaIndex $m): array
    {
        $email = mb_strtolower(trim((string) $m->email));
        $cid = (int) $m->moodle_course_id;
        $alumno = $this->alumnos[$email] ?? null;
        $grupos = array_values(array_filter(explode('|', (string) $m->grupos)));

        $fila = [
            'email' => $email,
            'nombre' => $m->nombre ?? $alumno?->nombre,
            'apellidos' => $m->apellidos ?? ($alumno ? trim($alumno->apellido1.' '.$alumno->apellido2) : null),
            'alumno_id' => $alumno?->id,
            'curso_nombre' => $m->curso_fullname,
            'codigo_grupo' => $grupos ? (InformeCruceGrupos::normalizarCodigo($grupos[0]) ?? $grupos[0]) : null,
            'tutor_nombre' => $m->tutor_label,
            'modalidad' => null,
            'empresa_id' => null,
            'empresa_cif' => null,
            'empresa_nombre' => null,
            'empresa_origen' => null,
            'fecha_inicio' => null,
            'fecha_fin' => null,
            'fechas_origen' => null,
            'ultimo_acceso' => $m->ultimo_acceso,
            '_pivot_id' => null,
            '_grupo_formativo_id' => null,
            '_autonoma_id' => null,
        ];

        // a) Matrícula del Panel
        $pivot = $this->pivots[$m->moodle_user_id.':'.$cid] ?? $this->pivots['e:'.$email.':'.$cid] ?? null;
        $grupo = $this->cruce->grupoDe((int) $m->moodle_user_id, $cid);

        // El alumno ha vuelto a la misma aula con un grupo posterior al que conoce el Panel
        $hoy = Carbon::now(config('informes_moodle.zona_horaria', 'Europe/Madrid'))->toDateString();
        $finPivot = $pivot?->grupoFormativo->fecha_fin?->toDateString();
        if ($grupo && $finPivot && $grupo['inicio'] > $finPivot && $grupo['inicio'] <= $hoy) {
            $pivot = null;
        }
        $autonoma = $pivot ? null : ($this->autonomas[$m->moodle_user_id.':'.$cid] ?? $this->autonomas['e:'.$email.':'.$cid] ?? null);

        if ($pivot) {
            $g = $pivot->grupoFormativo;
            $cifPanel = $g->empresa_cif ? mb_strtoupper(trim($g->empresa_cif)) : null;
            $fila = array_merge($fila, [
                'alumno_id' => $pivot->alumno_id,
                'codigo_grupo' => $g->codigo_grupo_moodle ?? $fila['codigo_grupo'],
                'tutor_nombre' => $g->tutor ? trim($g->tutor->nombre.' '.$g->tutor->apellido1) : $fila['tutor_nombre'],
                'modalidad' => $g->gestion_externa ? 'externo' : 'bonificado',
                'empresa_id' => $g->empresa_id,
                'empresa_cif' => $cifPanel,
                'empresa_nombre' => $g->empresa_nombre,
                'empresa_origen' => 'panel',
                'fecha_inicio' => $g->fecha_inicio,
                'fecha_fin' => $g->fecha_fin,
                'fechas_origen' => $g->fecha_inicio ? 'panel' : null,
                '_pivot_id' => $pivot->id,
                '_grupo_formativo_id' => $g->id,
            ]);
        } elseif ($autonoma) {
            $fila = array_merge($fila, [
                '_autonoma_id' => $autonoma->id,
                'alumno_id' => $autonoma->alumno_id,
                'tutor_nombre' => $autonoma->tutor ? trim($autonoma->tutor->nombre.' '.$autonoma->tutor->apellido1) : $fila['tutor_nombre'],
                'modalidad' => $autonoma->tipoMatricula(),
                'empresa_id' => $autonoma->empresa_id,
                'empresa_cif' => $autonoma->empresa?->cif ? mb_strtoupper(trim($autonoma->empresa->cif)) : null,
                'empresa_nombre' => $autonoma->empresa?->razon_social ?? ($autonoma->alumno?->empresa_texto ?: null),
                'empresa_origen' => ($autonoma->empresa_id || $autonoma->alumno?->empresa_texto) ? 'panel' : null,
                'fecha_inicio' => $autonoma->fecha_inicio,
                'fecha_fin' => $autonoma->fecha_fin,
                'fechas_origen' => $autonoma->fecha_inicio ? 'panel' : null,
            ]);
        }

        // b) Su grupo de FUNDAE
        if ($grupo && (! $fila['fechas_origen'] || ! $fila['empresa_origen'])) {
            $fila['codigo_grupo'] = $grupo['codigo'];
            $fila['modalidad'] ??= 'fundae';
            if (! $fila['fechas_origen'] && $grupo['inicio']) {
                $fila['fecha_inicio'] = $grupo['inicio'];
                $fila['fecha_fin'] = $grupo['fin'];
                $fila['fechas_origen'] = 'grupo_fundae';
            }
            if (! $fila['empresa_origen'] && $grupo['cif']) {
                $empresa = $this->empresas[$grupo['cif']] ?? null;
                $fila['empresa_id'] = $empresa?->id;
                $fila['empresa_cif'] = $grupo['cif'];
                $fila['empresa_nombre'] = $empresa?->razon_social;
                $fila['empresa_origen'] = 'grupo_fundae';
            }
        }

        // Ni en Candidatos ni en un grupo FUNDAE, y sin grupo en Moodle: en WebCurso eso es un autónomo
        if (! $fila['modalidad'] && ! $grupos) {
            $fila['modalidad'] = 'autonomo';
        }

        // Sin fechas en el Panel ni en FUNDAE: las de la propia matrícula en Moodle. Sin fecha de fin
        // no se usan, porque parecería en curso para siempre.
        if (! $fila['fechas_origen'] && $m->matricula_inicio && $m->matricula_fin) {
            $fila['fecha_inicio'] = $m->matricula_inicio;
            $fila['fecha_fin'] = $m->matricula_fin;
            $fila['fechas_origen'] = 'moodle';
        }
        $fila['_matricula_inicio'] = $m->matricula_inicio;

        // c) Ficha del alumno
        if (! $fila['empresa_origen'] && $alumno && ($alumno->empresa_id || $alumno->empresa_texto)) {
            $fila['empresa_id'] = $alumno->empresa_id;
            $fila['empresa_cif'] = $alumno->empresa?->cif ? mb_strtoupper(trim($alumno->empresa->cif)) : null;
            $fila['empresa_nombre'] = $alumno->empresa?->razon_social ?? ($alumno->empresa_texto ?: null);
            $fila['empresa_origen'] = 'ficha_alumno';
        }

        // d) CIF de la empresa en la ficha de Moodle: alumnos sin encomienda ni ficha en el Panel
        if (! $fila['empresa_origen'] && $m->ficha_cif) {
            $empresa = $this->empresas[$m->ficha_cif] ?? null;
            $fila['empresa_id'] = $empresa?->id;
            $fila['empresa_cif'] = $m->ficha_cif;
            $fila['empresa_nombre'] = $empresa?->razon_social;
            $fila['empresa_origen'] = 'ficha_moodle';
        }
        $fila['empresa_nombre'] = $fila['empresa_nombre'] ?: ($this->empresasAnteriores[$fila['empresa_cif']] ?? null);

        // Un CIF sin razón social conocida: se muestra el CIF
        if ($fila['empresa_cif'] && ! $fila['empresa_nombre']) {
            $fila['empresa_nombre'] = $fila['empresa_cif'];
        }

        return $fila;
    }

    // ─── Estado y seguimiento académico ───

    /** Por las fechas; sin ellas, según la matrícula siga activa en Moodle ($activa null = no se sabe). */
    protected function estado($inicio, $fin, Carbon $hoy, ?bool $activa = null): string
    {
        if (! $inicio) {
            return match ($activa) {
                true => Informe::ESTADO_EN_CURSO,
                false => Informe::ESTADO_FINALIZADO,
                null => Informe::ESTADO_SIN_FECHAS,
            };
        }
        if ($hoy->lt(Carbon::parse($inicio)->startOfDay())) {
            return Informe::ESTADO_PENDIENTE;
        }
        if (! $fin || $hoy->lte(Carbon::parse($fin)->startOfDay())) {
            return Informe::ESTADO_EN_CURSO;
        }

        return Informe::ESTADO_FINALIZADO;
    }

    protected function tocaElAnio(array $fila, int $anio, Carbon $hoy): bool
    {
        if (! $fila['fecha_inicio']) {
            // Activa y sin estrenar: puede ser de ahora. El resto, por el último acceso.
            if ($fila['estado'] === Informe::ESTADO_EN_CURSO && ! $fila['ultimo_acceso']) {
                return $anio === $hoy->year
                    && (! ($fila['_matricula_inicio'] ?? null) || $fila['_matricula_inicio']->year === $anio);
            }

            return $fila['ultimo_acceso'] && Carbon::parse($fila['ultimo_acceso'])->year === $anio;
        }
        if ($fila['estado'] === Informe::ESTADO_EN_CURSO) {
            return true;
        }
        $ini = Carbon::parse($fila['fecha_inicio']);
        $fin = $fila['fecha_fin'] ? Carbon::parse($fila['fecha_fin']) : $ini;

        return $ini->year <= $anio && $fin->year >= $anio;
    }

    /**
     * Rellena progreso, nota y resultado. Devuelve el nº de consultas a Moodle.
     */
    protected function completarSeguimiento(array &$fila, MoodleMatriculaIndex $m, ?Informe $previo): int
    {
        $pivotId = $fila['_pivot_id'];
        $grupoId = $fila['_grupo_formativo_id'];
        unset($fila['_pivot_id'], $fila['_grupo_formativo_id'], $fila['_matricula_inicio']);

        $fila += ['progreso_pct' => null, 'nota_total' => null, 'cuestionario_final' => null,
            'resultado' => null, 'resultado_fuente' => null];

        $uid = (int) $m->moodle_user_id;
        $cid = (int) $m->moodle_course_id;

        if ($fila['estado'] === Informe::ESTADO_PENDIENTE) {
            return 0;
        }

        $definitivo = [Informe::RESULTADO_APROBADO, Informe::RESULTADO_NO_APROBADO];

        // Finalizado (o sin fechas y ya aprobado) con resultado conocido: no se vuelve a preguntar.
        if ($fila['estado'] !== Informe::ESTADO_EN_CURSO && $previo
            && $previo->estado === $fila['estado'] && in_array($previo->resultado, $definitivo, true)
            && ($fila['estado'] === Informe::ESTADO_FINALIZADO || $previo->resultado === Informe::RESULTADO_APROBADO)) {
            $fila['nota_total'] = $previo->nota_total;
            $fila['cuestionario_final'] = $previo->cuestionario_final;
            $fila['resultado'] = $previo->resultado;
            $fila['resultado_fuente'] = $previo->resultado_fuente;

            return 0;
        }

        $consultas = 0;

        // Sin fechas conocidas no sabemos si el curso ya terminó: se trata como "en curso"
        // (solo se marca aprobado cuando cumple la regla; nunca "no aprobado").
        if (in_array($fila['estado'], [Informe::ESTADO_EN_CURSO, Informe::ESTADO_SIN_FECHAS], true)) {
            if ($fila['estado'] === Informe::ESTADO_EN_CURSO) {
                // Progreso y último acceso (cursos activos del alumno: una llamada por alumno)
                if (! array_key_exists($uid, $this->cursosActivos)) {
                    $consultas++;
                    try {
                        $this->cursosActivos[$uid] = collect($this->moodle->getUserCourses($uid))->keyBy(fn ($c) => (int) ($c['id'] ?? 0))->all();
                    } catch (\Throwable $e) {
                        $this->cursosActivos[$uid] = [];
                    }
                }
                $curso = $this->cursosActivos[$uid][$cid] ?? null;
                if ($curso) {
                    $fila['progreso_pct'] = isset($curso['progress']) ? round((float) $curso['progress'], 2) : null;
                    if (! empty($curso['lastaccess'])) {
                        $acceso = Carbon::createFromTimestamp((int) $curso['lastaccess'], 'Europe/Madrid')->toDateString();
                        if (! $fila['ultimo_acceso'] || $acceso > Carbon::parse($fila['ultimo_acceso'])->toDateString()) {
                            $fila['ultimo_acceso'] = $acceso;
                        }
                    }
                }
            }

            $consultas++;
            $notas = $this->resolver->notasEnMoodle($uid, $cid);
            $fila['nota_total'] = $notas['nota'];
            $fila['cuestionario_final'] = $notas['cuestionario'];
            // Durante el curso solo se marca "aprobado" si ya cumple la regla; no hay "no aprobado" todavía.
            if ($notas['aprobado'] === true) {
                $fila['resultado'] = Informe::RESULTADO_APROBADO;
                $fila['resultado_fuente'] = 'moodle';
            }

            return $consultas;
        }

        // Finalizado: resultado con respaldo del historial de Reportes.
        $consultas++;
        $r = $this->resolver->evaluar($uid, $cid, $fila['alumno_id'], $pivotId, $grupoId);
        $fila['nota_total'] = $r['moodle_nota'];
        $fila['cuestionario_final'] = $r['moodle_cuestionario'];
        $fila['resultado'] = match ($r['moodle_estado']) {
            FinalizacionGrupoParticipante::MOODLE_APROBADO => Informe::RESULTADO_APROBADO,
            FinalizacionGrupoParticipante::MOODLE_NO_APROBADO => Informe::RESULTADO_NO_APROBADO,
            default => Informe::RESULTADO_SIN_DATO,
        };
        $fila['resultado_fuente'] = $r['moodle_fuente'];

        return $consultas;
    }
}
