<?php

namespace App\Console\Commands\Informes;

use App\Services\Webcurso\InformeAlumnosSincronizador;
use Illuminate\Console\Command;

/**
 * Rellena el módulo Informes (progreso y resultado de los alumnos) por webservice
 * de Moodle, a partir del índice moodle_matricula_index. No envía emails.
 */
class SincronizarInformes extends Command
{
    protected $signature = 'informes:sincronizar
        {--year= : Año de las matrículas finalizadas a revisar (por defecto, el actual). Las que están en curso entran siempre}
        {--empresa= : Solo las matrículas de esta empresa (CIF)}
        {--dry-run : Consulta Moodle y cuenta, pero no escribe nada}';

    protected $description = 'Informes: progreso de los alumnos en curso y resultado (aprobado / no aprobado) de los finalizados, por webservice de Moodle';

    public function handle(InformeAlumnosSincronizador $sincronizador): int
    {
        if (! config('informes_moodle.enabled')) {
            $this->warn('⏸ Informes DESACTIVADO (INFORMES_MOODLE_ENABLED=false).');

            return self::SUCCESS;
        }

        if (empty(config('moodle.token'))) {
            $this->error('❌ No hay MOODLE_TOKEN configurado. No se puede consultar Moodle.');

            return self::FAILURE;
        }

        $anio = (int) ($this->option('year') ?: now(config('informes_moodle.zona_horaria'))->year);
        $empresa = $this->option('empresa') ?: null;
        $dryRun = (bool) $this->option('dry-run');

        $this->info("📊 Informes {$anio}".($empresa ? " · empresa {$empresa}" : '').($dryRun ? ' · --dry-run' : ''));

        $s = $sincronizador->sincronizar($anio, $empresa, $dryRun);

        $this->table(['Revisadas en el índice', 'Del informe', 'En curso', 'Finalizadas', 'Consultas a Moodle', 'Sin datos de Moodle', 'Aulasystem (referencia)', 'Borradas'], [[
            $s['revisadas'], $s['guardadas'], $s['en_curso'], $s['finalizadas'], $s['consultas_moodle'], $s['sin_moodle'], $s['aulasystem'], $s['borradas'],
        ]]);

        if ($dryRun) {
            $this->warn('🧪 --dry-run: no se ha escrito nada.');
        }

        return self::SUCCESS;
    }
}
