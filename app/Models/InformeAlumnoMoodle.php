<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una matrícula de Moodle (usuario + curso) en el módulo Informes: empresa, fechas,
 * progreso y resultado. La rellena InformeAlumnosSincronizador por webservice.
 */
class InformeAlumnoMoodle extends Model
{
    protected $table = 'informe_alumnos_moodle';

    public const PLATAFORMA_MOODLE = 'moodle';

    public const PLATAFORMA_AULASYSTEM = 'aulasystem';

    /** Fila de un GRUPO de FUNDAE con menos alumnos en Moodle que participantes (no es un alumno). */
    public const AVISO_SIN_MATRICULAR = 'sin_matricular';

    public const AVISOS = [
        self::AVISO_SIN_MATRICULAR => 'Posible sin matricular',
    ];

    public const ESTADO_PENDIENTE = 'pendiente_inicio';

    public const ESTADO_EN_CURSO = 'en_curso';

    public const ESTADO_FINALIZADO = 'finalizado';

    public const ESTADO_SIN_FECHAS = 'sin_fechas';

    public const ESTADOS = [
        self::ESTADO_EN_CURSO => 'En curso',
        self::ESTADO_FINALIZADO => 'Finalizado',
        self::ESTADO_PENDIENTE => 'Pendiente de inicio',
        self::ESTADO_SIN_FECHAS => 'Fechas desconocidas',
    ];

    public const RESULTADO_APROBADO = 'aprobado';

    public const RESULTADO_NO_APROBADO = 'no_aprobado';

    public const RESULTADO_SIN_DATO = 'sin_dato';

    public const RESULTADOS = [
        self::RESULTADO_APROBADO => 'Aprobado',
        self::RESULTADO_NO_APROBADO => 'No aprobado',
        self::RESULTADO_SIN_DATO => 'Sin dato',
    ];

    public const MODALIDADES = [
        'bonificado' => 'FUNDAE',
        'externo' => 'FUNDAE ext.',
        'fundae' => 'FUNDAE imp.',
        'autonomo' => 'Autónomo',
        'regalo' => 'Regalo',
        'particular' => 'Particular',
    ];

    protected $fillable = [
        'plataforma', 'origen_clave', 'aviso_moodle', 'aviso_detalle', 'num_participantes', 'num_en_moodle',
        'moodle_user_id', 'moodle_course_id',
        'email', 'nif', 'nombre', 'apellidos', 'alumno_id',
        'curso_nombre', 'codigo_grupo', 'tutor_nombre', 'modalidad',
        'empresa_id', 'empresa_cif', 'empresa_nombre', 'empresa_origen',
        'fecha_inicio', 'fecha_fin', 'fechas_origen',
        'estado', 'ultimo_acceso', 'progreso_pct', 'nota_total', 'cuestionario_final',
        'resultado', 'resultado_fuente', 'actualizado_en',
    ];

    protected $casts = [
        'moodle_user_id' => 'integer',
        'moodle_course_id' => 'integer',
        'aviso_detalle' => 'array',
        'num_participantes' => 'integer',
        'num_en_moodle' => 'integer',
        'fecha_inicio' => 'date',
        'fecha_fin' => 'date',
        'ultimo_acceso' => 'date',
        'progreso_pct' => 'float',
        'nota_total' => 'float',
        'cuestionario_final' => 'boolean',
        'actualizado_en' => 'datetime',
    ];

    public function alumno(): BelongsTo
    {
        return $this->belongsTo(Alumno::class, 'alumno_id');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    /**
     * Matrículas que tocan un año: su periodo [inicio, fin] se cruza con el año, o,
     * si no conocemos las fechas, el último acceso al curso cae en ese año. Las activas sin
     * fechas en las que aún no se ha entrado se cuentan en el año actual.
     */
    public function scopeDelAnio(Builder $q, int $anio): Builder
    {
        $ini = "{$anio}-01-01";
        $fin = "{$anio}-12-31";

        return $q->where(function ($w) use ($anio, $ini, $fin) {
            $w->where(fn ($f) => $f->whereNotNull('fecha_inicio')->where('fecha_inicio', '<=', $fin)
                ->where(fn ($x) => $x->whereNull('fecha_fin')->orWhere('fecha_fin', '>=', $ini)))
                ->orWhere(fn ($f) => $f->whereNull('fecha_inicio')->whereBetween('ultimo_acceso', [$ini, $fin]));
            if ($anio === (int) now('Europe/Madrid')->year) {
                $w->orWhere(fn ($f) => $f->whereNull('fecha_inicio')->whereNull('ultimo_acceso')
                    ->where('estado', self::ESTADO_EN_CURSO));
            }
        });
    }

    /**
     * Filtro de empresa: '' todas, '__sin__' sin empresa identificada, un CIF, o
     * 'n:Razón social' para empresas sin CIF (particulares con empresa declarada).
     */
    public function scopeDeEmpresa(Builder $q, string $empresa): Builder
    {
        if ($empresa === '') {
            return $q;
        }
        if ($empresa === '__sin__') {
            return $q->whereNull('empresa_cif')->whereNull('empresa_nombre');
        }
        if (str_starts_with($empresa, 'n:')) {
            return $q->whereNull('empresa_cif')->where('empresa_nombre', mb_substr($empresa, 2));
        }

        return $q->where('empresa_cif', $empresa);
    }

    public function getNombreCompletoAttribute(): string
    {
        $n = trim(($this->nombre ?? '').' '.($this->apellidos ?? ''));
        if ($n !== '' && $this->num_participantes > 1) {
            $n .= ' ('.$this->num_participantes.' participantes)';
        }

        return $n !== '' ? $n : (string) $this->email;
    }

    public function getEstadoLabelAttribute(): string
    {
        return self::ESTADOS[$this->estado] ?? $this->estado;
    }

    public function getResultadoLabelAttribute(): ?string
    {
        return $this->resultado ? (self::RESULTADOS[$this->resultado] ?? $this->resultado) : null;
    }

    public function getModalidadLabelAttribute(): ?string
    {
        return $this->modalidad ? (self::MODALIDADES[$this->modalidad] ?? $this->modalidad) : null;
    }

    /**
     * true si está en curso y nunca ha entrado al curso. La actividad (progreso o notas)
     * cuenta como acceso, porque Moodle no siempre registra el último acceso al curso.
     */
    public function getNuncaEntroAttribute(): bool
    {
        return $this->estado === self::ESTADO_EN_CURSO && ! $this->esAulasystem() && ! $this->aviso_moodle && ! $this->tieneActividad();
    }

    public function getAvisoMoodleLabelAttribute(): ?string
    {
        return $this->aviso_moodle ? (self::AVISOS[$this->aviso_moodle] ?? $this->aviso_moodle) : null;
    }

    /** Alumnos del informe: todo menos los avisos de grupos con posibles alumnos sin matricular. */
    public function scopeAlumnos(Builder $q): Builder
    {
        return $q->whereNull('aviso_moodle');
    }

    /** Fila sin datos de progreso: Aulasystem o aviso de un grupo. */
    public function sinDatosDeProgreso(): bool
    {
        return $this->esAulasystem() || $this->aviso_moodle !== null;
    }

    /** Alumno de la plataforma secundaria Aulasystem: sin datos de progreso (hay que consultarlo allí). */
    public function esAulasystem(): bool
    {
        return $this->plataforma === self::PLATAFORMA_AULASYSTEM;
    }

    public function tieneActividad(): bool
    {
        return $this->ultimo_acceso !== null || ($this->progreso_pct ?? 0) > 0 || $this->nota_total !== null;
    }

    /** Matrículas en curso sin ningún rastro de haber entrado al curso. */
    public function scopeNuncaEntro(Builder $q): Builder
    {
        return $q->where('estado', self::ESTADO_EN_CURSO)->where('plataforma', self::PLATAFORMA_MOODLE)
            ->whereNull('aviso_moodle')->whereNull('ultimo_acceso')->whereNull('nota_total')
            ->where(fn ($w) => $w->whereNull('progreso_pct')->orWhere('progreso_pct', '<=', 0));
    }

    public static function ultimaActualizacion(): ?Carbon
    {
        $max = static::max('actualizado_en');

        return $max ? Carbon::parse($max) : null;
    }
}
