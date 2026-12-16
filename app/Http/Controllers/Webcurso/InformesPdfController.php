<?php

namespace App\Http\Controllers\Webcurso;

use App\Http\Controllers\Controller;
use App\Models\InformeAlumnoMoodle as Informe;
use App\Services\Webcurso\MoodleReportingService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Informe en PDF de una empresa, para enviárselo al cliente: alumnos en curso con su
 * progreso y alumnos que ya terminaron con su resultado. No incluye datos internos
 * (fuente del dato, origen de la empresa, etc.).
 */
class InformesPdfController extends Controller
{
    public function empresa(Request $request)
    {
        $empresa = (string) $request->query('empresa', '');
        $anio = (int) ($request->query('anio') ?: now('Europe/Madrid')->year);

        abort_if($empresa === '' || $empresa === '__sin__', 422, 'Elige una empresa para generar su informe.');

        // Aulasystem no entra: no hay datos de progreso que enseñar al cliente
        $filas = Informe::query()->delAnio($anio)->deEmpresa($empresa)
            ->where('plataforma', Informe::PLATAFORMA_MOODLE)->whereNull('aviso_moodle')
            ->whereIn('estado', [Informe::ESTADO_EN_CURSO, Informe::ESTADO_FINALIZADO, Informe::ESTADO_PENDIENTE])
            ->orderBy('apellidos')->orderBy('nombre')->orderBy('curso_nombre')
            ->get();

        abort_if($filas->isEmpty(), 404, 'Esta empresa no tiene alumnos en el año elegido.');

        $enCurso = $filas->whereIn('estado', [Informe::ESTADO_EN_CURSO, Informe::ESTADO_PENDIENTE])->values();
        $finalizados = $filas->where('estado', Informe::ESTADO_FINALIZADO)->values();
        $aprobados = $finalizados->where('resultado', Informe::RESULTADO_APROBADO)->count();
        $noAprobados = $finalizados->where('resultado', Informe::RESULTADO_NO_APROBADO)->count();

        $primera = $filas->first();
        $logo = public_path('images/logo-email.jpg');

        $pdf = Pdf::loadView('pdf.informe-empresa', [
            'empresaNombre' => $primera->empresa_nombre ?? $empresa,
            'empresaCif' => $primera->empresa_cif,
            'anio' => $anio,
            'fecha' => now('Europe/Madrid'),
            'enCurso' => $enCurso,
            'finalizados' => $finalizados,
            'resumen' => [
                'alumnos' => $filas->pluck('email')->unique()->count(),
                'en_curso' => $enCurso->count(),
                'finalizados' => $finalizados->count(),
                'aprobados' => $aprobados,
                'no_aprobados' => $noAprobados,
                'pct' => ($aprobados + $noAprobados) ? round($aprobados * 100 / ($aprobados + $noAprobados)) : null,
            ],
            'logo' => is_file($logo) ? 'data:image/jpeg;base64,'.base64_encode(file_get_contents($logo)) : null,
        ])->setPaper('a4', 'landscape');

        $nombre = 'informe-'.Str::slug($primera->empresa_nombre ?? $empresa).'-'.$anio.'-'.now()->format('Ymd').'.pdf';

        return $pdf->download($nombre);
    }

    /**
     * Informe en PDF de UN alumno: todos sus cursos del año (por su email), con el
     * progreso o el resultado y las notas por actividad leídas en vivo de Moodle.
     */
    public function alumno(Request $request, Informe $informe, MoodleReportingService $reporting)
    {
        $anio = (int) ($request->query('anio') ?: now('Europe/Madrid')->year);

        abort_if($informe->esAulasystem(), 422, 'Alumno de Aulasystem: el progreso hay que consultarlo en esa plataforma.');
        abort_if($informe->aviso_moodle !== null, 422, 'No hay datos de Moodle de este alumno: '.$informe->aviso_moodle_label.'.');

        $cursos = Informe::query()->delAnio($anio)->where('email', $informe->email)
            ->where('plataforma', Informe::PLATAFORMA_MOODLE)->whereNull('aviso_moodle')
            ->orderByRaw("CASE estado WHEN 'en_curso' THEN 1 WHEN 'pendiente_inicio' THEN 2 WHEN 'finalizado' THEN 3 ELSE 4 END")
            ->orderByDesc('fecha_inicio')
            ->get();
        if ($cursos->isEmpty()) {
            $cursos = collect([$informe]);
        }

        // Notas por actividad (en vivo). Si Moodle no responde, el PDF sale sin el detalle.
        $detalle = [];
        foreach ($cursos as $c) {
            if ($c->estado === Informe::ESTADO_PENDIENTE) {
                continue;
            }
            try {
                $detalle[$c->id] = collect($reporting->getUserGrades($c->moodle_user_id, $c->moodle_course_id)['items'])
                    ->reject(fn ($i) => $i['is_course_total'] || $i['itemtype'] === 'category')
                    ->values()->all();
            } catch (\Throwable $e) {
                $detalle[$c->id] = [];
            }
        }

        $logo = public_path('images/logo-email.jpg');

        $pdf = Pdf::loadView('pdf.informe-alumno', [
            'alumno' => $informe,
            'empresaNombre' => $cursos->pluck('empresa_nombre')->filter()->first(),
            'empresaCif' => $cursos->pluck('empresa_cif')->filter()->first(),
            'anio' => $anio,
            'fecha' => now('Europe/Madrid'),
            'cursos' => $cursos,
            'detalle' => $detalle,
            'logo' => is_file($logo) ? 'data:image/jpeg;base64,'.base64_encode(file_get_contents($logo)) : null,
        ])->setPaper('a4', 'portrait');

        $nombre = 'informe-alumno-'.Str::slug($informe->nombre_completo).'-'.$anio.'-'.now()->format('Ymd').'.pdf';

        return $pdf->download($nombre);
    }
}
