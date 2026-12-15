<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinalizacionGrupoParticipante extends Model
{
    public const MOODLE_APROBADO    = 'aprobado';
    public const MOODLE_NO_APROBADO = 'no_aprobado';
    public const MOODLE_SIN_DATO    = 'sin_dato';

    protected $table = 'finalizacion_grupo_participantes';

    protected $fillable = [
        'finalizacion_grupo_id', 'alumno_id', 'nombre', 'nif', 'tipo_documento', 'email', 'telefono',
        'categoria_profesional', 'nivel_estudios', 'diploma', 'erte', 'discapacidad',
        'afectado_terrorismo', 'afectado_violencia_genero', 'fijo_discontinuo', 'origen',
        'bonificar', 'moodle_estado', 'moodle_nota', 'moodle_cuestionario', 'moodle_fuente',
    ];

    protected $casts = [
        'tipo_documento' => 'integer',
        'categoria_profesional' => 'integer',
        'nivel_estudios' => 'integer',
        'erte' => 'boolean',
        'discapacidad' => 'boolean',
        'afectado_terrorismo' => 'boolean',
        'afectado_violencia_genero' => 'boolean',
        'fijo_discontinuo' => 'boolean',
        'bonificar' => 'boolean',
        'moodle_nota' => 'decimal:2',
        'moodle_cuestionario' => 'boolean',
    ];

    public function finalizacion(): BelongsTo
    {
        return $this->belongsTo(FinalizacionGrupo::class, 'finalizacion_grupo_id');
    }

    public function alumno(): BelongsTo
    {
        return $this->belongsTo(Alumno::class);
    }
}
