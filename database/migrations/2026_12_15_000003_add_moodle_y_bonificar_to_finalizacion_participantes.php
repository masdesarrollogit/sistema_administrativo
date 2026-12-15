<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bonificaciones: por participante, resultado en Moodle (aprobado / no aprobado / sin dato,
 * nota y cuestionario final) y casilla "bonificar" (solo los marcados van al XML y a costes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finalizacion_grupo_participantes', function (Blueprint $table) {
            $table->boolean('bonificar')->default(true)->after('diploma');
            $table->string('moodle_estado', 20)->nullable()->after('bonificar');     // aprobado | no_aprobado | sin_dato
            $table->decimal('moodle_nota', 8, 2)->nullable()->after('moodle_estado');
            $table->boolean('moodle_cuestionario')->nullable()->after('moodle_nota');
            $table->string('moodle_fuente', 20)->nullable()->after('moodle_cuestionario');  // moodle | reportes
        });
    }

    public function down(): void
    {
        Schema::table('finalizacion_grupo_participantes', function (Blueprint $table) {
            $table->dropColumn(['bonificar', 'moodle_estado', 'moodle_nota', 'moodle_cuestionario', 'moodle_fuente']);
        });
    }
};
