<?php

namespace App\Services\Webcurso;

use App\Models\AccionFormativaMoodleCurso;
use App\Models\AlumnoNoApto;
use App\Models\AlumnoNotificacionLog;
use App\Models\AlumnoProgresoMoodle;
use App\Models\FinalizacionGrupoParticipante;
use App\Models\Grupo;
use App\Models\GrupoFormativo;
use App\Models\MoodleMatriculaIndex;
use Illuminate\Support\Str;

/**
 * Bonificaciones — Moodle por WEBSERVICE (mismo token que Reportes Moodle), sin acceso
 * directo a la BD de Moodle.
 *
 * - Quién estaba en el grupo: índice `moodle_matricula_index` (email → curso + grupos de
 *   Moodle, incluidas matrículas caducadas), que rellena cada noche
 *   `encuestas-calidad:snapshot-moodle` con core_enrol_get_enrolled_users.
 * - Si aprobó: en vivo con gradereport_user_get_grade_items → nota total >= 50 Y
 *   cuestionario final calificado (misma regla que Reportes Moodle).
 * - Si Moodle no responde: último snapshot de Reportes con aprobado=true o el email de
 *   felicitación R6 ya enviado.
 */
class BonificacionMoodleResolver
{
    /** @var array<string, array> notas por "userId:courseId" (cache de la ejecución) */
    protected array $aprobados = [];

    public function __construct(protected MoodleReportingService $reporting)
    {
    }

    /** Cursos Moodle conocidos del grupo: el del grupo del Panel o los vinculados a la acción. */
    public function cursosDelGrupo(Grupo $grupo, ?GrupoFormativo $grupoFormativo): array
    {
        if ($grupoFormativo?->moodle_course_id) {
            return [(int) $grupoFormativo->moodle_course_id];
        }

        $numero = (int) $grupo->codigo_grupo_accion_formativa;
        if (! $numero) {
            return [];
        }

        return AccionFormativaMoodleCurso::query()
            ->whereHas('accionFormativa', fn ($q) => $q->where('numero_accion', $numero))
            ->pluck('moodle_course_id')
            ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Matrículas del grupo de Moodle llamado "acción/grupo". Si la acción tiene cursos
     * vinculados, solo se miran esos (el mismo nombre de grupo puede repetirse otro año
     * en otro curso).
     *
     * @return array<int, array{moodle_user_id:?int, course_id:int, email:string}>
     */
    public function alumnosDelGrupo(string $codigo, array $cursoIds = []): array
    {
        return MoodleMatriculaIndex::query()
            ->where('grupos', 'like', '%|' . $codigo . '|%')
            ->when($cursoIds, fn ($q) => $q->whereIn('moodle_course_id', $cursoIds))
            ->get()
            ->unique('email')
            ->map(fn ($m) => ['moodle_user_id' => $m->moodle_user_id, 'course_id' => $m->moodle_course_id, 'email' => $m->email])
            ->values()->all();
    }

    /**
     * Curso de Moodle en el que un alumno hizo este grupo. Por orden: el que tiene el grupo
     * "acción/grupo"; uno de los cursos vinculados a la acción; el de nombre más parecido
     * al curso de la denominación FUNDAE.
     *
     * @return array{moodle_user_id:?int, course_id:int}|null
     */
    public function matriculaPorEmail(?string $email, string $codigo, array $cursoIds = [], ?string $denominacion = null): ?array
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '') {
            return null;
        }

        $filas = MoodleMatriculaIndex::where('email', $email)->get();
        if ($filas->isEmpty()) {
            return null;
        }

        $elegida = $filas->first(fn ($f) => $f->estaEnGrupo($codigo))
            ?? ($cursoIds ? $filas->first(fn ($f) => in_array($f->moodle_course_id, $cursoIds, true)) : null)
            ?? $this->porNombreDeCurso($filas, (string) $denominacion);

        return $elegida ? ['moodle_user_id' => $elegida->moodle_user_id, 'course_id' => $elegida->moodle_course_id] : null;
    }

    /**
     * Notas en Moodle (webservice en vivo).
     *
     * @return array{aprobado: ?bool, nota: ?float, cuestionario: ?bool}  aprobado=null si no se pudo saber
     */
    public function notasEnMoodle(int $moodleUserId, int $cursoId): array
    {
        $clave = "{$moodleUserId}:{$cursoId}";
        if (array_key_exists($clave, $this->aprobados)) {
            return $this->aprobados[$clave];
        }

        $notas = $this->reporting->getUserGrades($moodleUserId, $cursoId);
        if ($notas['total'] === null) {
            // Moodle no respondió o el alumno no tiene libro de notas en ese curso
            return $this->aprobados[$clave] = ['aprobado' => null, 'nota' => null, 'cuestionario' => null];
        }

        $umbral = (float) config('reportes_moodle.reporte_inactivos.umbral_aprobado_puntos', 50);
        $nota = $notas['total']['grade'] !== null ? (float) $notas['total']['grade'] : null;
        $cuestionario = $notas['final_quiz'] !== null && $notas['final_quiz']['grade'] !== null;

        return $this->aprobados[$clave] = [
            'aprobado'     => $nota !== null && $nota >= $umbral && $cuestionario,
            'nota'         => $nota,
            'cuestionario' => $cuestionario,
        ];
    }

    /** true/false según las notas en Moodle; null si no se pudo saber. */
    public function aprobadoEnMoodle(int $moodleUserId, int $cursoId): ?bool
    {
        return $this->notasEnMoodle($moodleUserId, $cursoId)['aprobado'];
    }

    /**
     * Resultado académico del participante y lo que se propone en el borrador.
     *  1. Moodle en vivo (nota total >= 50 y cuestionario final).
     *  2. Si no hay dato: historial de Reportes (snapshot aprobado, email R6 → aprobado;
     *     registro de No apto R7 → no aprobado).
     *  3. Si tampoco: sin dato.
     * bonificar = todo salvo "no aprobado" (sin dato se marca para no perder bonificaciones).
     *
     * @return array{moodle_estado: string, moodle_nota: ?float, moodle_cuestionario: ?bool, moodle_fuente: ?string, diploma: string, bonificar: bool}
     */
    public function evaluar(?int $moodleUserId, ?int $cursoId, ?int $alumnoId, ?int $pivotId, ?int $grupoFormativoId): array
    {
        $r = ['moodle_estado' => FinalizacionGrupoParticipante::MOODLE_SIN_DATO, 'moodle_nota' => null,
            'moodle_cuestionario' => null, 'moodle_fuente' => null];

        if ($moodleUserId && $cursoId) {
            $vivo = $this->notasEnMoodle($moodleUserId, $cursoId);
            if ($vivo['aprobado'] !== null) {
                $r = [
                    'moodle_estado' => $vivo['aprobado'] ? FinalizacionGrupoParticipante::MOODLE_APROBADO : FinalizacionGrupoParticipante::MOODLE_NO_APROBADO,
                    'moodle_nota' => $vivo['nota'], 'moodle_cuestionario' => $vivo['cuestionario'], 'moodle_fuente' => 'moodle',
                ];
            }
        }

        if ($r['moodle_estado'] === FinalizacionGrupoParticipante::MOODLE_SIN_DATO) {
            $r = array_merge($r, $this->desdeReportes($alumnoId, $pivotId, $grupoFormativoId) ?? []);
        }

        $aprobado = $r['moodle_estado'] === FinalizacionGrupoParticipante::MOODLE_APROBADO;

        return $r + [
            'diploma'   => $aprobado ? 'S' : 'N',
            'bonificar' => $r['moodle_estado'] !== FinalizacionGrupoParticipante::MOODLE_NO_APROBADO,
        ];
    }

    /** Compatibilidad: solo el diploma propuesto. */
    public function diploma(?int $moodleUserId, ?int $cursoId, ?int $alumnoId, ?int $pivotId, ?int $grupoFormativoId): string
    {
        return $this->evaluar($moodleUserId, $cursoId, $alumnoId, $pivotId, $grupoFormativoId)['diploma'];
    }

    protected function desdeReportes(?int $alumnoId, ?int $pivotId, ?int $grupoFormativoId): ?array
    {
        if ($pivotId) {
            $snap = AlumnoProgresoMoodle::where('grupo_formativo_alumno_id', $pivotId)->where('aprobado', true)
                ->orderByDesc('fecha_snapshot')->first();
            if ($snap) {
                return ['moodle_estado' => FinalizacionGrupoParticipante::MOODLE_APROBADO, 'moodle_nota' => $snap->nota_total,
                    'moodle_cuestionario' => (bool) $snap->cuestionario_final_realizado, 'moodle_fuente' => 'reportes'];
            }
        }

        if ($alumnoId) {
            $felicitado = AlumnoNotificacionLog::query()
                ->where('alumno_id', $alumnoId)
                ->where('tipo', AlumnoNotificacionLog::TIPO_ALUMNO_APTO)
                ->when($grupoFormativoId, fn ($q) => $q->where('grupo_formativo_id', $grupoFormativoId))
                ->exists();
            if ($felicitado) {
                return ['moodle_estado' => FinalizacionGrupoParticipante::MOODLE_APROBADO, 'moodle_fuente' => 'reportes'];
            }

            $noApto = AlumnoNoApto::query()
                ->where('alumno_id', $alumnoId)
                ->when($pivotId, fn ($q) => $q->where('grupo_formativo_alumno_id', $pivotId),
                    fn ($q) => $q->when($grupoFormativoId, fn ($w) => $w->where('grupo_formativo_id', $grupoFormativoId)))
                ->first();
            if ($noApto && ($pivotId || $grupoFormativoId)) {
                return ['moodle_estado' => FinalizacionGrupoParticipante::MOODLE_NO_APROBADO, 'moodle_nota' => $noApto->nota_total,
                    'moodle_cuestionario' => false, 'moodle_fuente' => 'reportes'];
            }
        }

        return null;
    }

    /**
     * Curso cuyo nombre comparte más palabras significativas con la denominación del
     * grupo ("…Isabel Excel 365 Avanzado con TD T1D" ↔ "Excel 365 Avanzado"). Exige al
     * menos 2 palabras en común para no adivinar.
     */
    protected function porNombreDeCurso($filas, string $denominacion): ?MoodleMatriculaIndex
    {
        $texto = $this->palabras($denominacion);
        if (! $texto) {
            return null;
        }

        $mejor = null;
        $mejorPuntos = 1;
        foreach ($filas as $f) {
            $puntos = count(array_intersect($this->palabras((string) $f->curso_fullname), $texto));
            if ($puntos > $mejorPuntos) {
                [$mejor, $mejorPuntos] = [$f, $puntos];
            }
        }

        return $mejor;
    }

    /** @return array<int, string> */
    protected function palabras(string $s): array
    {
        $vacias = ['DE', 'DEL', 'LA', 'EL', 'LOS', 'LAS', 'Y', 'CON', 'EN', 'PARA', 'CURSO', 'SL', 'SA', 'SLU', 'SAU', 'H'];
        $tokens = preg_split('/[^A-Z0-9]+/', Str::ascii(mb_strtoupper($s)), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter($tokens, fn ($t) => mb_strlen($t) >= 2 && ! in_array($t, $vacias, true))));
    }
}
