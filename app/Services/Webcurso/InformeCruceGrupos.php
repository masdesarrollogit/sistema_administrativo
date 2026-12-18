<?php

namespace App\Services\Webcurso;

use App\Models\AccionFormativa;
use App\Models\AccionFormativaMoodleCurso;
use App\Models\Alumno;
use App\Models\AlumnoLegacyPool;
use App\Models\Grupo;
use App\Models\GrupoAnterior;
use App\Models\GrupoFormativoAlumno;
use App\Models\MoodleMatriculaIndex;
use App\Models\ParticipanteBonificado;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Módulo Informes — cruza las matrículas de Moodle (índice `moodle_matricula_index`) con los
 * grupos de FUNDAE (`grupos`). No llama a Moodle.
 *
 * Responde a dos preguntas:
 *   - ¿A qué grupo FUNDAE pertenece cada matrícula? → `grupoDe()` (da empresa y fechas).
 *   - ¿En qué grupos hay menos alumnos en Moodle que participantes? → `faltas()`
 *     («Posibles sin matricular»).
 *
 * Los alumnos de un grupo se buscan por este orden:
 *   1. el grupo de Moodle "acción/grupo" (vale "28/01" para el 28/1);
 *   2. el campo «Grupo formativo» de su ficha de Moodle;
 *   3. las fechas de su matrícula, iguales a las del grupo, si además coincide el nombre, el
 *      CIF de su ficha o el curso;
 *   4. la matrícula del Panel, por usuario de Moodle o por email;
 *   5. el DNI del participante bonificado → email de su ficha;
 *   6. el nombre del alumno en la denominación del grupo.
 * En 4-6, sin el dato exacto del aula, solo se miran cursos de esa acción. Ante la duda no se
 * asigna: es preferible revisar un grupo de más que dar por matriculado a quien no lo está.
 *
 * Siempre trabaja con el índice entero, aunque solo se sincronice una empresa.
 */
class InformeCruceGrupos
{
    /** Margen para admitir que el último acceso sea algo anterior al inicio del grupo. */
    protected const DIAS_MARGEN = 30;

    protected Carbon $hoy;

    /** @var array<string, object> "uid:cid" → matrícula del índice */
    protected array $matriculas = [];

    /** @var array<string, array<int, string>> email → claves "uid:cid" */
    protected array $porEmail = [];

    /** @var array<int, array<int, string>> curso → claves "uid:cid" */
    protected array $porCurso = [];

    /** @var array<int, array<int, string>> curso → palabras de su nombre */
    protected array $palabrasCurso = [];

    /** @var array<string, array> "uid:cid" → grupo asignado [codigo, cif, inicio, fin] */
    protected array $asignado = [];

    /** @var array<string, array<int, array<string, mixed>>> código → versiones (año en curso primero) */
    protected array $versiones = [];

    /** @var array<string, array<int|string, string>> código → alumnos localizados [uid => nombre] */
    protected array $localizados = [];

    /** @var array<string, int> vía → alumnos localizados por ella */
    protected array $vias = [];

    /** @var array<int, array<string, mixed>> */
    protected array $faltas = [];

    protected ?Carbon $capturado = null;

    /** @var array<string, AccionFormativa> número de acción → acción */
    protected array $acciones = [];

    /** @var array<int, int[]> acción (id) → cursos de Moodle vinculados a mano */
    protected array $vinculados = [];

    /** @var array<int, int[]> acción (id) → cursos de Moodle de la acción */
    protected array $cursosAccion = [];

    /** "0248 / 100" → "248/100". null si el texto no contiene un código acción/grupo. */
    public static function normalizarCodigo(?string $texto): ?string
    {
        return preg_match('#(?<![\d/])0*(\d{1,5})\s*/\s*0*(\d{1,5})(?!\s*/|\d)#', (string) $texto, $m)
            ? $m[1].'/'.$m[2] : null;
    }

    public function cruzar(Carbon $hoy): void
    {
        $this->hoy = $hoy;
        $this->asignado = $this->localizados = $this->vias = $this->faltas = [];
        $this->cargarIndice();
        $this->cargarGrupos();
        $this->cargarAcciones();
        $this->porGrupoDeMoodle();
        $this->porFichaYFechas();
        $this->completarGrupos();
    }

    /** Grupo FUNDAE de una matrícula: ['codigo', 'cif', 'inicio', 'fin'] o null. */
    public function grupoDe(int $uid, int $cid): ?array
    {
        return $this->asignado[$uid.':'.$cid] ?? null;
    }

    /** ¿Existe este grupo en la tabla `grupos` importada de FUNDAE (año en curso)? */
    public function existeEnGrupos(?string $codigo): bool
    {
        $codigo = self::normalizarCodigo($codigo);

        return $codigo !== null && collect($this->versiones[$codigo] ?? [])->contains(fn ($v) => $v['actual']);
    }

    /**
     * Grupos con menos alumnos en Moodle que participantes.
     *
     * @return array<int, array{grupo: Grupo, codigo: string, accion: ?AccionFormativa, participantes: int, encontrados: array, faltan: array}>
     */
    public function faltas(): array
    {
        return $this->faltas;
    }

    /** @return array<string, int> */
    public function vias(): array
    {
        return $this->vias;
    }

    /**
     * Matrícula del Panel hecha DESPUÉS de la última captura del índice (p. ej. hoy): aún no
     * puede estar en él. Si el índice es posterior y no la trae, es que no está en Moodle.
     */
    public function esPosteriorAlIndice(?int $uid, ?int $cid, $actualizada): bool
    {
        if (! $uid || ! $cid || isset($this->matriculas[$uid.':'.$cid])) {
            return false;
        }

        return ! $this->capturado || ! $actualizada || Carbon::parse($actualizada)->gte($this->capturado);
    }

    // ─── Carga ───

    protected function cargarIndice(): void
    {
        $this->matriculas = $this->porEmail = $this->porCurso = $this->palabrasCurso = [];
        $max = MoodleMatriculaIndex::query()->max('capturado_en');
        $this->capturado = $max ? Carbon::parse($max) : null;

        $filas = MoodleMatriculaIndex::query()->toBase()->whereNotNull('moodle_user_id')->orderBy('id')
            ->select(['email', 'moodle_user_id', 'moodle_course_id', 'nombre', 'apellidos', 'grupos', 'curso_fullname', 'ultimo_acceso', 'activa', 'matricula_inicio', 'matricula_fin', 'ficha_cif', 'ficha_grupo'])
            ->cursor();

        foreach ($filas as $m) {
            $clave = $m->moodle_user_id.':'.$m->moodle_course_id;
            if (isset($this->matriculas[$clave])) {
                continue;
            }
            $m->email = mb_strtolower(trim((string) $m->email));
            $m->ultimo_acceso = $m->ultimo_acceso ? substr((string) $m->ultimo_acceso, 0, 10) : null;
            $m->matricula_inicio = $m->matricula_inicio ? substr((string) $m->matricula_inicio, 0, 10) : null;
            $m->matricula_fin = $m->matricula_fin ? substr((string) $m->matricula_fin, 0, 10) : null;
            $m->activa = $m->activa === null ? null : (bool) $m->activa;
            $this->matriculas[$clave] = $m;
            $this->porEmail[$m->email][] = $clave;
            $this->porCurso[(int) $m->moodle_course_id][] = $clave;
            $this->palabrasCurso[(int) $m->moodle_course_id] ??= $this->palabras((string) $m->curso_fullname);
        }
    }

    protected function cargarGrupos(): void
    {
        $this->versiones = [];
        foreach ([[Grupo::class, true], [GrupoAnterior::class, false]] as [$modelo, $actual]) {
            $modelo::query()->whereNotNull('codigo_grupo')->whereNotNull('codigo_grupo_accion_formativa')
                ->get(['codigo_grupo', 'codigo_grupo_accion_formativa', 'cif', 'inicio', 'fin', 'denominacion'])
                ->each(function ($g) use ($actual) {
                    $codigo = self::normalizarCodigo($g->codigo_grupo_accion_formativa.'/'.$g->codigo_grupo);
                    if ($codigo) {
                        $this->versiones[$codigo][] = ['codigo' => $codigo, 'actual' => $actual,
                            'cif' => $g->cif ? mb_strtoupper(trim($g->cif)) : null,
                            'inicio' => $g->inicio?->toDateString(), 'fin' => $g->fin?->toDateString(),
                            'denominacion' => ' '.$this->normalizar((string) $g->denominacion).' '];
                    }
                });
        }
    }

    protected function cargarAcciones(): void
    {
        $this->cursosAccion = [];
        $this->acciones = AccionFormativa::query()->get()->keyBy(fn ($a) => (string) (int) $a->numero_accion)->all();
        $this->vinculados = AccionFormativaMoodleCurso::query()->whereNotNull('moodle_course_id')
            ->get(['accion_formativa_id', 'moodle_course_id'])->groupBy('accion_formativa_id')
            ->map(fn ($v) => $v->pluck('moodle_course_id')->map(fn ($id) => (int) $id)->all())->all();
    }

    // ─── 1. Grupo de Moodle "acción/grupo" ───

    protected function porGrupoDeMoodle(): void
    {
        foreach ($this->matriculas as $clave => $m) {
            $opciones = [];
            foreach (explode('|', (string) $m->grupos) as $nombre) {
                $codigo = self::normalizarCodigo($nombre);
                $version = $codigo ? $this->versionPara($codigo, $m) : null;
                if ($version) {
                    $opciones[] = $version;
                    // Cuenta en todos sus grupos, aunque la fila del informe muestre solo uno
                    if ($version['actual']) {
                        $this->localizar($codigo, $m, 'grupo de Moodle');
                    }
                }
            }
            if ($opciones) {
                // Varios grupos en la misma aula: el más reciente ya empezado; si ninguno, el próximo
                $hoy = $this->hoy->toDateString();
                $empezados = array_filter($opciones, fn ($o) => $o['inicio'] && $o['inicio'] <= $hoy);
                $this->asignado[$clave] = $empezados
                    ? collect($empezados)->sortByDesc('inicio')->first()
                    : collect($opciones)->sortBy('inicio')->first();
            }
        }
    }

    /**
     * La numeración de acciones y grupos se repite cada año: el mismo "14/6" puede ser de 2025
     * o de 2026. Se descarta la versión que empezó después de que el alumno dejara de entrar.
     */
    protected function versionPara(string $codigo, object $m): ?array
    {
        foreach ($this->versiones[$codigo] ?? [] as $v) {
            if ($this->encajaEnFechas($m, $v['inicio'])) {
                return $v;
            }
        }

        return null;
    }

    protected function encajaEnFechas(object $m, ?string $inicio): bool
    {
        // La matrícula terminó antes de que empezara el grupo: es de otro curso u otro año
        if ($inicio && $m->matricula_fin && $m->matricula_fin < $inicio) {
            return false;
        }
        if (! $inicio || ! $m->ultimo_acceso || $m->activa === true) {
            return true;
        }

        return $m->ultimo_acceso >= Carbon::parse($inicio)->subDays(self::DIAS_MARGEN)->toDateString();
    }

    // ─── 2-3. Ficha de Moodle y fechas de la matrícula ───

    protected function porFichaYFechas(): void
    {
        $porFechas = [];
        foreach ($this->versiones as $versiones) {
            foreach ($versiones as $v) {
                if ($v['inicio'] && $v['fin']) {
                    $porFechas[$v['inicio'].'|'.$v['fin']][] = $v;
                }
            }
        }

        foreach ($this->matriculas as $clave => $m) {
            if (isset($this->asignado[$clave])) {
                continue;
            }
            if ($v = $this->versionDeFicha($m)) {
                $this->asignar($clave, $v, 'ficha de Moodle');
            } elseif ($m->matricula_inicio && $m->matricula_fin
                && ($v = $this->versionPorFechas($m, $porFechas[$m->matricula_inicio.'|'.$m->matricula_fin] ?? []))) {
                $this->asignar($clave, $v, 'fechas de la matrícula');
            }
        }
    }

    /**
     * La ficha guarda un solo grupo por alumno, aunque haya hecho varios cursos: hay que
     * confirmar que es el de ESTA matrícula, por las fechas o, si no se conocen, por el curso.
     */
    protected function versionDeFicha(object $m): ?array
    {
        foreach ($this->versiones[(string) $m->ficha_grupo] ?? [] as $v) {
            if (! $this->encajaEnFechas($m, $v['inicio'])) {
                continue;
            }
            $confirmado = $m->matricula_inicio && $m->matricula_fin
                ? $this->dias($m->matricula_inicio, $v['inicio']) <= 3 && $this->dias($m->matricula_fin, $v['fin']) <= 3
                : $this->esCursoDelGrupo($m, $v);
            if ($confirmado) {
                return $v;
            }
        }

        return null;
    }

    /** Varios grupos comparten fechas: hace falta otro dato que señale a uno solo. */
    protected function versionPorFechas(object $m, array $candidatos): ?array
    {
        // Con el CIF en la ficha, un grupo de otra empresa no es el suyo
        if ($m->ficha_cif) {
            $candidatos = array_filter($candidatos, fn ($v) => $v['cif'] === $m->ficha_cif);
        }
        $nombre = ' '.$this->normalizar($m->nombre.' '.$m->apellidos).' ';
        $pruebas = [
            fn ($v) => $m->nombre && $m->apellidos && str_contains($v['denominacion'], $nombre),
            fn ($v) => $this->esCursoDelGrupo($m, $v),
            fn ($v) => (bool) $m->ficha_cif,
        ];
        foreach ($pruebas as $prueba) {
            $validos = array_values(array_filter($candidatos, $prueba));
            if ($validos) {
                return count($validos) === 1 ? $validos[0] : null;
            }
        }

        return null;
    }

    /** La numeración de las acciones es de este año: en grupos anteriores no se puede comprobar. */
    protected function esCursoDelGrupo(object $m, array $version): bool
    {
        $accion = $version['actual'] ? ($this->acciones[strtok($version['codigo'], '/')] ?? null) : null;

        return $accion && in_array((int) $m->moodle_course_id, $this->cursosDeAccion($accion), true);
    }

    protected function dias(string $a, ?string $b): int
    {
        return $b ? (int) abs(Carbon::parse($a)->diffInDays(Carbon::parse($b))) : PHP_INT_MAX;
    }

    // ─── 4-6. Grupos a los que aún les faltan alumnos ───

    protected function completarGrupos(): void
    {
        $pivots = [];
        GrupoFormativoAlumno::query()->with(['alumno', 'grupoFormativo.accionFormativa'])
            ->whereHas('grupoFormativo', fn ($q) => $q->where('estado', '!=', 'cancelado'))
            ->get()->each(function ($p) use (&$pivots) {
                if (! $p->grupoFormativo->gestion_externa
                    && ($codigo = self::normalizarCodigo($p->grupoFormativo->codigo_grupo_moodle))) {
                    $pivots[$codigo][] = $p;
                }
            });

        $participantes = [];
        foreach (ParticipanteBonificado::query()->get(['nif_participante', 'nombre', 'id_codigo_grupo']) as $p) {
            if (preg_match('/\)\s*(\d+)\s*\/\s*(\d+)/', (string) $p->id_codigo_grupo, $x)) {
                $participantes[(int) $x[1].'/'.(int) $x[2]][$this->nif($p->nif_participante)] = (string) $p->nombre;
            }
        }
        $nifs = collect($participantes)->flatMap(fn ($v) => array_keys($v))->map(fn ($n) => (string) $n)->unique()->values();
        $emails = [];
        foreach ([AlumnoLegacyPool::class, Alumno::class] as $modelo) {   // la ficha del Panel manda
            foreach ($nifs->chunk(1000) as $lote) {
                $modelo::query()->whereIn('nif', $lote->all())->whereNotNull('email')->get(['nif', 'email'])
                    ->each(function ($a) use (&$emails) {
                        $emails[$this->nif($a->nif)] = mb_strtolower(trim($a->email));
                    });
            }
        }

        $grupos = Grupo::query()->whereIn('estado', ['Válido', 'Finalizado'])->whereNotNull('codigo_grupo')
            ->orderBy('inicio')->get();

        foreach ($grupos as $g) {
            $numero = (string) (int) $g->codigo_grupo_accion_formativa;
            $codigo = self::normalizarCodigo($numero.'/'.$g->codigo_grupo);
            $accion = $this->acciones[$numero] ?? null;
            if (! $codigo || $accion?->codigo_plataforma === 'a') {
                continue;   // Aulasystem no se puede comprobar
            }

            $version = ['codigo' => $codigo, 'actual' => true, 'cif' => $g->cif ? mb_strtoupper(trim($g->cif)) : null,
                'inicio' => $g->inicio?->toDateString(), 'fin' => $g->fin?->toDateString()];
            $cursos = $this->cursosDeAccion($accion);
            $faltan = [];

            // 4) Matrículas del Panel
            foreach ($pivots[$codigo] ?? [] as $p) {
                $nombre = $p->alumno ? trim("{$p->alumno->nombre} {$p->alumno->apellido1} {$p->alumno->apellido2}") : 'Alumno sin ficha';
                $cid = (int) $p->grupoFormativo->moodle_course_id;
                $email = mb_strtolower(trim((string) $p->alumno?->email));
                $clave = $p->moodle_user_id && $cid ? $p->moodle_user_id.':'.$cid : null;
                if (! $clave || ! isset($this->matriculas[$clave])) {
                    $clave = $this->elegir($this->porEmail[$email] ?? [], $cid ? [$cid] : $cursos, $version);
                }

                if ($clave) {
                    $this->asignar($clave, $version, 'matrícula del Panel');
                } elseif ($p->estado_moodle === 'matriculado' && $this->esPosteriorAlIndice($p->moodle_user_id, $cid ?: null, $p->updated_at)) {
                    $this->localizados[$codigo][$p->moodle_user_id] = $nombre;
                } else {
                    $faltan[$this->nif($p->alumno?->nif) ?: $nombre] = $nombre.($email ? " ({$email})" : '');
                }
            }

            // 5) DNI de los participantes bonificados
            foreach ($participantes[$codigo] ?? [] as $nif => $nombre) {
                $email = $emails[$nif] ?? null;
                $clave = $email ? $this->elegir($this->porEmail[$email] ?? [], $cursos, $version, $codigo) : null;
                if ($clave) {
                    $this->asignar($clave, $version, 'DNI del participante');
                    unset($faltan[$nif]);
                } elseif (! isset($faltan[$nif]) && ! $this->yaLocalizado($codigo, $nombre)) {
                    $faltan[$nif] = Str::title(mb_strtolower($nombre));
                }
            }

            // 6) Nombre del alumno en la denominación del grupo
            $total = max(1, (int) $g->numero_participantes);
            if (count($this->localizados[$codigo] ?? []) < $total
                && ($clave = $this->porNombre((string) $g->denominacion, $cursos, $version))) {
                $this->asignar($clave, $version, 'nombre en la denominación');
                $encontrado = $this->nombre($this->matriculas[$clave]);
                $faltan = array_filter($faltan, fn ($n) => ! $this->mismoNombre($n, $encontrado));
            }

            $encontrados = $this->localizados[$codigo] ?? [];
            if (count($encontrados) < $total) {
                $this->faltas[] = ['grupo' => $g, 'codigo' => $codigo, 'accion' => $accion, 'participantes' => $total,
                    'encontrados' => array_values($encontrados),
                    'faltan' => array_slice(array_values($faltan), 0, $total - count($encontrados))];
            }
        }
    }

    /**
     * Cursos de Moodle de una acción: los vinculados a mano y los que se llaman igual.
     *
     * @return int[]
     */
    protected function cursosDeAccion(?AccionFormativa $accion): array
    {
        if (! $accion) {
            return [];
        }
        if (isset($this->cursosAccion[$accion->id])) {
            return $this->cursosAccion[$accion->id];
        }
        $palabras = $this->palabras((string) $accion->denominacion_limpia);
        $cursos = $this->vinculados[$accion->id] ?? [];
        foreach ($this->palabrasCurso as $cid => $delCurso) {
            $menor = min(count($palabras), count($delCurso));
            // Todas las palabras del nombre más corto: "Excel avanzado" no vale para "Excel intermedio"
            if ($menor && count(array_intersect($palabras, $delCurso)) === $menor
                && ($menor > 1 || count($palabras) === count($delCurso))) {
                $cursos[] = $cid;
            }
        }

        return $this->cursosAccion[$accion->id] = array_values(array_unique($cursos));
    }

    /** La matrícula del alumno que corresponde al grupo, entre los cursos dados; null si no hay o hay duda. */
    protected function elegir(array $claves, array $cursos, array $version, ?string $codigo = null): ?string
    {
        $validas = [];
        $yaContado = false;
        foreach ($claves as $clave) {
            $m = $this->matriculas[$clave];
            if ($codigo && isset($this->localizados[$codigo][$m->moodle_user_id])) {
                // Ya contado en este grupo: vale la matrícula que lo contó, no otra suya (otro curso, otro año)
                if (($this->asignado[$clave]['codigo'] ?? null) === $codigo) {
                    return $clave;
                }
                $yaContado = true;

                continue;
            }
            if (in_array((int) $m->moodle_course_id, $cursos, true) && $this->libre($clave, $version)) {
                $validas[] = $clave;
            }
        }

        return ! $yaContado && count($validas) === 1 ? $validas[0] : null;
    }

    protected function porNombre(string $denominacion, array $cursos, array $version): ?string
    {
        $texto = ' '.$this->normalizar($denominacion).' ';
        $validas = [];
        foreach ($cursos as $cid) {
            foreach ($this->porCurso[$cid] ?? [] as $clave) {
                $m = $this->matriculas[$clave];
                $nombre = $this->normalizar((string) $m->nombre);
                $apellidos = $this->normalizar((string) $m->apellidos);
                if ($nombre !== '' && $apellidos !== '' && str_contains($texto, ' '.$nombre.' '.$apellidos.' ')
                    && $this->libre($clave, $version)
                    && ! isset($this->localizados[$version['codigo']][$m->moodle_user_id])) {
                    $validas[] = $clave;
                }
            }
        }

        return count($validas) === 1 ? $validas[0] : null;
    }

    /** Sin otro grupo asignado, y con actividad compatible con las fechas del grupo. */
    protected function libre(string $clave, array $version): bool
    {
        $m = $this->matriculas[$clave];
        if (isset($this->asignado[$clave]) && $this->asignado[$clave]['codigo'] !== $version['codigo']) {
            return false;
        }
        // El grupo sigue abierto y su matrícula ya caducó: es de un curso anterior
        if ($m->activa === false && (! $version['fin'] || $version['fin'] >= $this->hoy->toDateString())) {
            return false;
        }

        return $this->encajaEnFechas($m, $version['inicio']);
    }

    protected function asignar(string $clave, array $version, string $via): void
    {
        $this->asignado[$clave] ??= $version;
        if ($version['actual']) {
            $this->localizar($version['codigo'], $this->matriculas[$clave], $via);
        }
    }

    protected function localizar(string $codigo, object $m, string $via): void
    {
        if (! isset($this->localizados[$codigo][$m->moodle_user_id])) {
            $this->localizados[$codigo][$m->moodle_user_id] = $this->nombre($m);
            $this->vias[$via] = ($this->vias[$via] ?? 0) + 1;
        }
    }

    protected function yaLocalizado(string $codigo, string $nombre): bool
    {
        foreach ($this->localizados[$codigo] ?? [] as $encontrado) {
            if ($this->mismoNombre($nombre, $encontrado)) {
                return true;
            }
        }

        return false;
    }

    /** Las mismas palabras en cualquier orden ("GARCIA LOPEZ, ANA" = "Ana García López"), o una contiene a la otra. */
    protected function mismoNombre(string $a, string $b): bool
    {
        $a = array_unique(explode(' ', $this->normalizar(preg_replace('/\(.*\)/', '', $a))));
        $b = array_unique(explode(' ', $this->normalizar($b)));
        $menor = min(count($a), count($b));

        return $menor >= 2 && count(array_intersect($a, $b)) === $menor;
    }

    protected function nombre(object $m): string
    {
        return trim($m->nombre.' '.$m->apellidos) ?: $m->email;
    }

    protected function nif(?string $nif): string
    {
        return mb_strtoupper(trim((string) $nif));
    }

    /** Mayúsculas, sin tildes ni signos. */
    protected function normalizar(string $s): string
    {
        return trim(preg_replace('/[^A-Z0-9]+/', ' ', mb_strtoupper(Str::ascii($s))));
    }

    /** Palabras significativas del nombre de un curso, sin horas, tutor ni coletillas. */
    protected function palabras(string $s): array
    {
        $s = preg_replace('/\([^)]*\)|\bprof\b.*$/iu', ' ', $s);
        $s = preg_replace('/\b\d+\s*(h|horas?)\b(\s+[am]\b)?/iu', ' ', $s);
        $vacias = ['DE', 'DEL', 'LA', 'EL', 'LOS', 'LAS', 'Y', 'E', 'CON', 'EN', 'PARA', 'CURSO', 'A', 'M', 'H'];

        return array_values(array_unique(array_diff(array_filter(explode(' ', $this->normalizar($s))), $vacias)));
    }
}
