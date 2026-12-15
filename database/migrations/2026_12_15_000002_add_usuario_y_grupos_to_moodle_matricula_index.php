<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bonificaciones: el índice email → curso de Moodle (webservice, sin BD de Moodle)
 * guarda también el id de usuario de Moodle y sus grupos del curso ("|241/3|18/21|"),
 * para saber quién estaba en cada grupo FUNDAE y consultar su nota.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moodle_matricula_index', function (Blueprint $table) {
            $table->unsignedBigInteger('moodle_user_id')->nullable()->after('email');
            $table->string('grupos', 500)->nullable()->after('curso_fullname');
        });
    }

    public function down(): void
    {
        Schema::table('moodle_matricula_index', function (Blueprint $table) {
            $table->dropColumn(['moodle_user_id', 'grupos']);
        });
    }
};
