<?php

namespace App\Services\Webcurso;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Moodle\Services\MoodleService;
use RuntimeException;

/**
 * Fechas de inicio y fin de cada matrícula de Moodle, leídas por webservice de un informe
 * personalizado (Constructor de informes, fuente «Participantes del curso»). Las funciones
 * core_enrol_* no las devuelven.
 *
 * El informe necesita: curso con enlace, nombre completo con enlace (de ahí salen los ids),
 * fecha de inicio y fecha de fin de la matriculación. Ver docs/informes-alumnos-moodle.md.
 */
class MoodleFechasMatricula
{
    protected const POR_PAGINA = 1000;

    protected const MESES = ['ene' => 1, 'jan' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'ago' => 8, 'aug' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12, 'dec' => 12];

    public function __construct(protected MoodleService $moodle) {}

    /**
     * @return array<string, array{inicio: ?string, fin: ?string}> "userId:courseId" → fechas Y-m-d
     */
    public function leer(int $reporteId): array
    {
        $fechas = [];
        $leidas = 0;
        for ($pagina = 0; ; $pagina++) {
            $r = $this->moodle->getReporteMoodle($reporteId, $pagina, self::POR_PAGINA);
            if ($pagina === 0) {
                [$colInicio, $colFin] = $this->columnas($r['headers']);
            }
            foreach ($r['rows'] as $celdas) {
                $texto = implode(' ', $celdas);
                if (! preg_match('#/user/(?:profile|view)\.php\?id=(\d+)#', $texto, $u)
                    || ! preg_match('#/course/view\.php\?id=(\d+)#', $texto, $c)) {
                    continue;
                }
                $nueva = ['inicio' => self::fecha($celdas[$colInicio] ?? null), 'fin' => self::fecha($celdas[$colFin] ?? null, true)];
                $previa = $fechas[$u[1].':'.$c[1]] ?? null;
                // Dos matrículas en el mismo curso (p. ej. manual y automatrícula): la más reciente
                if (! $previa || [$nueva['inicio'], $nueva['fin']] > [$previa['inicio'], $previa['fin']]) {
                    $fechas[$u[1].':'.$c[1]] = $nueva;
                }
            }
            $leidas += count($r['rows']);
            if (! $r['rows'] || $leidas >= $r['total']) {
                break;
            }
        }
        if ($leidas && ! $fechas) {
            throw new RuntimeException('al informe de Moodle le faltan las columnas «Nombre completo del curso con enlace» y «Nombre completo con enlace».');
        }

        // «Finalización del curso» tiene una columna con el mismo nombre, pero casi siempre vacía
        $conFin = array_filter($fechas, fn ($f) => $f['fin']);
        $sinInicio = array_filter($conFin, fn ($f) => ! $f['inicio']);
        if ($conFin && count($sinInicio) > count($conFin) / 2) {
            throw new RuntimeException('casi ninguna matrícula trae fecha de inicio: en el informe de Moodle, la columna «Fecha de inicio de la matriculación» tiene que ser la del grupo «Inscripción», no la de «Finalización del curso».');
        }

        return $fechas;
    }

    /** @return array{0:int, 1:int} posición de las fechas de inicio y fin de la matriculación */
    protected function columnas(array $cabeceras): array
    {
        $inicio = $fin = null;
        foreach ($cabeceras as $i => $cabecera) {
            $c = Str::lower(Str::ascii((string) $cabecera));
            if (str_contains($c, 'curso') || str_contains($c, 'course')) {
                continue;
            }
            if (preg_match('/\b(inicio|start|started)\b/', $c)) {
                $inicio ??= $i;
            } elseif (preg_match('/\b(fin|finalizacion|end|ended)\b/', $c)) {
                $fin ??= $i;
            }
        }
        if ($inicio === null || $fin === null) {
            throw new RuntimeException('al informe de Moodle le faltan las columnas «Fecha de inicio de la matriculación» y «Fecha de fin de la matriculación».');
        }

        return [$inicio, $fin];
    }

    /**
     * "miércoles, 22 de junio de 2022, 06:00" o "Wednesday, 22 June 2022, 6:00 AM" → "2022-06-22".
     * Un fin de madrugada (00:00, 00:59) es el cierre del día anterior.
     */
    public static function fecha(?string $texto, bool $esFin = false): ?string
    {
        $t = Str::lower(Str::ascii(strip_tags((string) $texto)));
        if (! preg_match('/(\d{1,2})\s+(?:de\s+)?([a-z]{3})[a-z]*\.?\s+(?:de\s+)?(\d{4})(?:\D+(\d{1,2}):(\d{2})\s*([ap]m)?)?/', $t, $m)
            || ! isset(self::MESES[$m[2]])) {
            return null;
        }
        $hora = (int) ($m[4] ?? 12);
        if (isset($m[6])) {
            $hora = $hora % 12 + ($m[6] === 'pm' ? 12 : 0);
        }
        $fecha = Carbon::create((int) $m[3], self::MESES[$m[2]], (int) $m[1], $hora);

        return ($esFin ? $fecha->subHours(3) : $fecha)->toDateString();
    }
}
