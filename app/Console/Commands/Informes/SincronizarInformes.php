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

        $this->table(['Revisadas en el índice', 'Alumnos del informe', 'En curso', 'Finalizadas', 'Fechas desconocidas', 'Consultas a Moodle', 'Aulasystem (referencia)', 'Borradas'], [[
            $s['revisadas'], $s['guardadas'], $s['en_curso'], $s['finalizadas'], $s['sin_fechas'], $s['consultas_moodle'], $s['aulasystem'], $s['borradas'],
        ]]);

        $this->line("   En curso y nunca han entrado: {$s['nunca_entro']}");
        $this->line("   Sin empresa identificada: {$s['sin_empresa']}");
        $this->line("   Posibles sin matricular: {$s['alumnos_que_faltan']} alumnos en {$s['grupos_con_faltas']} grupos");
        foreach ($s['vias'] as $via => $n) {
            $this->line("   Alumnos de grupos localizados por {$via}: {$n}");
        }

        if ($dryRun) {
            $this->warn('🧪 --dry-run: no se ha escrito nada.');
        }

        return self::SUCCESS;
    }
}
