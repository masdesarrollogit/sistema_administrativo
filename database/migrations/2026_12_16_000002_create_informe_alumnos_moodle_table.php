<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo Informes: una fila por matrícula de Moodle (usuario + curso) con la empresa,
 * las fechas, el progreso y el resultado (aprobado / no aprobado). Se rellena por
 * webservice con `informes:sincronizar`; la pantalla lee solo de aquí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('informe_alumnos_moodle', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('moodle_user_id');
            $table->unsignedBigInteger('moodle_course_id');

            // Alumno
            $table->string('email', 191)->index();
            $table->string('nombre', 100)->nullable();
            $table->string('apellidos', 150)->nullable();
            $table->foreignId('alumno_id')->nullable()->constrained('alumnos')->nullOnDelete();

            // Curso
            $table->string('curso_nombre', 255)->nullable();
            $table->string('codigo_grupo', 50)->nullable();     // acción/grupo, ej. 241/3
            $table->string('tutor_nombre', 150)->nullable();
            $table->string('modalidad', 30)->nullable();        // bonificado | externo | autonomo | particular | fundae

            // Empresa
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->nullOnDelete();
            $table->string('empresa_cif', 20)->nullable()->index();
            $table->string('empresa_nombre', 255)->nullable();
            $table->string('empresa_origen', 30)->nullable();   // panel | grupo_fundae | ficha_alumno

            // Fechas de la matrícula
            $table->date('fecha_inicio')->nullable()->index();
            $table->date('fecha_fin')->nullable()->index();
            $table->string('fechas_origen', 30)->nullable();    // panel | grupo_fundae | curso_moodle

            // Seguimiento
            $table->string('estado', 30)->index();
            $table->date('ultimo_acceso')->nullable();
            $table->decimal('progreso_pct', 5, 2)->nullable();
            $table->decimal('nota_total', 8, 2)->nullable();
            $table->boolean('cuestionario_final')->nullable();
            $table->string('resultado', 20)->nullable()->index(); // aprobado | no_aprobado | sin_dato
            $table->string('resultado_fuente', 20)->nullable();   // moodle | reportes

            $table->timestamp('actualizado_en')->nullable();
            $table->timestamps();

            $table->unique(['moodle_user_id', 'moodle_course_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('informe_alumnos_moodle');
    }
};
