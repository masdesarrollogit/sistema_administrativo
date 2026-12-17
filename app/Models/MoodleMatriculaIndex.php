<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Fila del índice inverso email → curso de Moodle (incluye matrículas caducadas).
 * Poblada por `encuestas-calidad:snapshot-moodle`. Ver migración
 * create_moodle_matricula_index_table y EncuestaCalidadService::resolverCursoDesdeIndiceMoodle.
 */
class MoodleMatriculaIndex extends Model
{
    protected $table = 'moodle_matricula_index';

    public $timestamps = false;

    protected $fillable = [
        'email',
        'moodle_user_id',
        'nombre',
        'apellidos',
        'moodle_course_id',
        'grupos',
        'curso_fullname',
        'categoria_id',
        'curso_startdate',
        'curso_enddate',
        'ultimo_acceso',
        'activa',
        'matricula_inicio',
        'matricula_fin',
        'ficha_cif',
        'ficha_grupo',
        'tutor_label',
        'capturado_en',
    ];

    /** Grupos de Moodle del alumno en el curso, guardados como "|241/3|18/21|". */
    public static function codificarGrupos(array $nombres): ?string
    {
        $nombres = array_values(array_filter(array_map(fn ($n) => trim((string) $n), $nombres)));

        return $nombres ? mb_substr('|' . implode('|', $nombres) . '|', 0, 500) : null;
    }

    public function estaEnGrupo(string $codigo): bool
    {
        return str_contains((string) $this->grupos, '|' . $codigo . '|');
    }

    protected $casts = [
        'moodle_user_id'   => 'integer',
        'moodle_course_id' => 'integer',
        'categoria_id'     => 'integer',
        'curso_startdate'  => 'date',
        'curso_enddate'    => 'date',
        'ultimo_acceso'    => 'date',
        'activa'           => 'boolean',
        'matricula_inicio' => 'date',
        'matricula_fin'    => 'date',
        'capturado_en'     => 'datetime',
    ];
}
