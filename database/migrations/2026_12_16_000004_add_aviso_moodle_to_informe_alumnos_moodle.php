<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Informes: también salen los alumnos de grupos del Panel o de FUNDAE que no se
 * encuentran en Moodle, para que el informe tenga a TODOS los que están haciendo curso.
 *   aviso_moodle: null (datos de Moodle) | no_localizado | pendiente_matricular
 *   num_participantes: grupo FUNDAE sin participantes identificados con más de un alumno
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('informe_alumnos_moodle', function (Blueprint $table) {
            $table->string('aviso_moodle', 30)->nullable()->index()->after('plataforma');
            $table->unsignedSmallInteger('num_participantes')->nullable()->after('codigo_grupo');
        });
    }

    public function down(): void
    {
        Schema::table('informe_alumnos_moodle', function (Blueprint $table) {
            $table->dropIndex(['aviso_moodle']);
            $table->dropColumn(['aviso_moodle', 'num_participantes']);
        });
    }
};
