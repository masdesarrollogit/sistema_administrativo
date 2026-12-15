<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bonificaciones: borradores y copia exacta de lo comunicado a FUNDAE en el
 * XML de Finalizacion de Grupo (participantes + costes + periodo).
 *
 * El grupo FUNDAE se referencia por su "ID Codigo Grupo" (grupos.grupo_id) y no
 * por FK, porque la tabla `grupos` se repuebla con cada import del XLS.
 */
return new class extends Migration
{
    public function up(): void
    {
        // El import de grupos pasa de TRUNCATE a UPSERT por el ID de FUNDAE.
        Schema::table('grupos', function (Blueprint $table) {
            $table->index('grupo_id');
        });

        Schema::create('finalizaciones_grupo', function (Blueprint $table) {
            $table->id();
            $table->string('grupo_fundae_id', 50)->unique();          // "ID Codigo Grupo" de FUNDAE (ej. 107871)
            $table->string('numero_accion', 10);
            $table->string('codigo_grupo', 10);
            $table->foreignId('grupo_formativo_id')->nullable()->constrained('grupos_formativos')->nullOnDelete();
            $table->string('cif', 20)->nullable();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->nullOnDelete();
            $table->string('denominacion')->nullable();
            $table->date('fecha_inicio')->nullable();
            $table->date('fecha_fin')->nullable();
            $table->unsignedInteger('horas')->default(0);
            $table->decimal('cofinanciacion_exigida_pct', 5, 2)->default(0);
            $table->string('estado', 20)->default('borrador')->index();   // borrador | generado | comunicado
            $table->unsignedSmallInteger('errores_count')->default(0);
            $table->unsignedSmallInteger('avisos_count')->default(0);
            $table->string('xml_path')->nullable();
            $table->timestamp('generado_en')->nullable();
            $table->foreignId('generado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('comunicado_en')->nullable();
            $table->timestamps();
        });

        Schema::create('finalizacion_grupo_participantes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('finalizacion_grupo_id')->constrained('finalizaciones_grupo')->cascadeOnDelete();
            $table->foreignId('alumno_id')->nullable()->constrained('alumnos')->nullOnDelete();
            $table->string('nombre')->nullable();
            $table->string('nif', 15);
            $table->unsignedTinyInteger('tipo_documento')->default(10);   // 10 NIF, 20 pasaporte, 60 NIE
            $table->string('email')->nullable();
            $table->string('telefono', 20)->nullable();
            $table->unsignedTinyInteger('categoria_profesional')->nullable();
            $table->unsignedTinyInteger('nivel_estudios')->nullable();
            $table->char('diploma', 1)->default('N');
            $table->boolean('erte')->default(false);
            $table->boolean('discapacidad')->default(false);
            $table->boolean('afectado_terrorismo')->default(false);
            $table->boolean('afectado_violencia_genero')->default(false);
            $table->boolean('fijo_discontinuo')->default(false);
            $table->string('origen', 30)->nullable();   // grupo_panel | participantes_bonificados | manual
            $table->timestamps();

            $table->unique(['finalizacion_grupo_id', 'nif'], 'fin_part_unique');
        });

        Schema::create('finalizacion_grupo_costes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('finalizacion_grupo_id')->constrained('finalizaciones_grupo')->cascadeOnDelete();
            $table->string('cif', 20);
            $table->decimal('directos', 10, 2)->default(0);
            $table->decimal('indirectos', 10, 2)->default(0);
            $table->decimal('organizacion', 10, 2)->default(0);
            $table->decimal('salariales', 10, 2)->default(0);
            $table->unsignedTinyInteger('mes_periodo')->nullable();
            $table->decimal('importe_periodo', 10, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finalizacion_grupo_costes');
        Schema::dropIfExists('finalizacion_grupo_participantes');
        Schema::dropIfExists('finalizaciones_grupo');

        Schema::table('grupos', function (Blueprint $table) {
            $table->dropIndex(['grupo_id']);
        });
    }
};
