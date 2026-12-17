<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moodle_matricula_index', function (Blueprint $table) {
            // true = matrícula activa en Moodle · false = caducada o suspendida · null = no se sabe
            $table->boolean('activa')->nullable()->after('ultimo_acceso');
            // Fechas reales de la matrícula en Moodle (informe personalizado, si está configurado)
            $table->date('matricula_inicio')->nullable()->after('activa');
            $table->date('matricula_fin')->nullable()->after('matricula_inicio');
            // Campos del perfil del usuario en Moodle: «CIF de la empresa» y «Grupo formativo»
            $table->string('ficha_cif', 20)->nullable()->after('matricula_fin');
            $table->string('ficha_grupo', 50)->nullable()->after('ficha_cif');
        });

        Schema::table('informe_alumnos_moodle', function (Blueprint $table) {
            // "Posibles sin matricular": alumnos del grupo FUNDAE encontrados en Moodle y sus nombres
            $table->unsignedSmallInteger('num_en_moodle')->nullable()->after('num_participantes');
            $table->text('aviso_detalle')->nullable()->after('num_en_moodle');
        });
    }

    public function down(): void
    {
        Schema::table('informe_alumnos_moodle', fn (Blueprint $table) => $table->dropColumn(['num_en_moodle', 'aviso_detalle']));
        Schema::table('moodle_matricula_index', fn (Blueprint $table) => $table->dropColumn(['activa', 'matricula_inicio', 'matricula_fin', 'ficha_cif', 'ficha_grupo']));
    }
};
