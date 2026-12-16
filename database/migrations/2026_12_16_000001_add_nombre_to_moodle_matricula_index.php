<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nombre y apellidos del alumno en el índice de matrículas de Moodle. Vienen en la
 * misma llamada core_enrol_get_enrolled_users (firstname/lastname): sin coste extra.
 * Los usa el módulo Informes para listar alumnos que no tienen ficha en el Panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moodle_matricula_index', function (Blueprint $table) {
            $table->string('nombre', 100)->nullable()->after('moodle_user_id');
            $table->string('apellidos', 150)->nullable()->after('nombre');
        });
    }

    public function down(): void
    {
        Schema::table('moodle_matricula_index', function (Blueprint $table) {
            $table->dropColumn(['nombre', 'apellidos']);
        });
    }
};
