<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Informes: alumnos de la plataforma secundaria Aulasystem (www.plataformateleformacion.com),
 * solo como referencia. No hay API, así que no tienen usuario/curso de Moodle ni progreso:
 * se listan para saber a quién hay que consultar allí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('informe_alumnos_moodle', function (Blueprint $table) {
            $table->unsignedBigInteger('moodle_user_id')->nullable()->change();
            $table->unsignedBigInteger('moodle_course_id')->nullable()->change();
            $table->string('email', 191)->nullable()->change();

            $table->string('plataforma', 20)->default('moodle')->index()->after('id');   // moodle | aulasystem
            $table->string('origen_clave', 100)->nullable()->unique()->after('plataforma'); // aulasystem: pivot:ID, autonoma:ID, fundae:NIF:241/3, grupo:241/3
            $table->string('nif', 20)->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('informe_alumnos_moodle', function (Blueprint $table) {
            $table->dropUnique(['origen_clave']);
            $table->dropIndex(['plataforma']);
            $table->dropColumn(['plataforma', 'origen_clave', 'nif']);
        });
    }
};
