<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Informe del alumno · {{ $alumno->nombre_completo }}</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2937; }
        .cabecera { width: 100%; border-bottom: 2px solid #4f46e5; padding-bottom: 8px; margin-bottom: 14px; }
        .cabecera td { vertical-align: middle; }
        h1 { font-size: 17px; margin: 0; color: #312e81; }
        .gris { color: #6b7280; }
        .curso { border: 1px solid #e5e7eb; border-left: 4px solid #6366f1; padding: 10px 12px; margin-bottom: 14px; }
        .datos, .curso h2 { page-break-inside: avoid; page-break-after: avoid; }
        .curso h2 { font-size: 12.5px; margin: 0 0 4px; color: #312e81; }
        .datos { width: 100%; border-collapse: separate; border-spacing: 4px 0; margin: 8px 0 4px; }
        .datos td { background: #f3f4f6; padding: 5px 7px; width: 20%; }
        .valor { font-size: 12.5px; font-weight: bold; }
        .barra { width: 100%; height: 7px; background: #e5e7eb; border-radius: 4px; margin-top: 3px; }
        .barra div { height: 7px; border-radius: 4px; }
        table.notas { width: 100%; border-collapse: collapse; margin-top: 6px; }
        table.notas th { background: #eef2ff; color: #3730a3; text-align: left; font-size: 8.5px; text-transform: uppercase; padding: 4px 6px; }
        table.notas td { padding: 3px 6px; border-bottom: 1px solid #f3f4f6; }
        .der { text-align: right; }
        .ok { color: #047857; font-weight: bold; }
        .ko { color: #991b1b; font-weight: bold; }
        .pie { margin-top: 14px; font-size: 8.5px; color: #6b7280; }
    </style>
</head>
<body>
    <table class="cabecera">
        <tr>
            <td>
                <h1>Informe de seguimiento del alumno</h1>
                <div style="font-size: 12px; margin-top: 3px;"><strong>{{ $alumno->nombre_completo }}</strong></div>
                @if($empresaNombre)
                    <div>{{ $empresaNombre }}@if($empresaCif && $empresaCif !== $empresaNombre) · CIF {{ $empresaCif }}@endif</div>
                @endif
                <div class="gris">Ejercicio {{ $anio }} · Datos a {{ $fecha->format('d/m/Y H:i') }}</div>
            </td>
            @if($logo)
                <td style="text-align: right;"><img src="{{ $logo }}" style="height: 46px;"></td>
            @endif
        </tr>
    </table>

    @foreach($cursos as $c)
        <div class="curso">
            <h2>{{ $c->curso_nombre }}</h2>
            <div class="gris">
                @if($c->fecha_inicio)
                    Del {{ $c->fecha_inicio->format('d/m/Y') }} al {{ $c->fecha_fin?->format('d/m/Y') ?? '—' }} ·
                @endif
                {{ $c->estado_label }}
                @if($c->modalidad_label) · {{ $c->modalidad_label }}@endif
                @if($c->codigo_grupo) · Acción/grupo {{ $c->codigo_grupo }}@endif
            </div>

            <table class="datos">
                <tr>
                    <td>
                        <div class="gris">Progreso</div>
                        @if($c->progreso_pct !== null)
                            @php $p = max(0, min(100, $c->progreso_pct)); @endphp
                            <div class="valor">{{ number_format($p, 0) }} %</div>
                            <div class="barra"><div style="width: {{ $p }}%; background: {{ $p >= 75 ? '#10b981' : ($p >= 40 ? '#f59e0b' : '#f43f5e') }};"></div></div>
                        @else
                            <div class="valor">—</div>
                        @endif
                    </td>
                    <td><div class="gris">{{ $c->estado === 'finalizado' ? 'Nota final' : 'Nota actual' }}</div>
                        <div class="valor">{{ $c->nota_total !== null ? number_format($c->nota_total, 1, ',', '.') . ' / 100' : '—' }}</div></td>
                    <td><div class="gris">Cuestionario final</div>
                        <div class="valor">{{ $c->cuestionario_final === null ? '—' : ($c->cuestionario_final ? 'Hecho' : 'Pendiente') }}</div></td>
                    <td><div class="gris">Último acceso</div>
                        <div class="valor">{{ $c->ultimo_acceso?->format('d/m/Y') ?? ($c->nunca_entro ? 'No ha entrado' : '—') }}</div></td>
                    <td><div class="gris">Resultado</div>
                        <div class="valor">
                            @if($c->resultado === 'aprobado')
                                <span class="ok">Aprobado</span>
                            @elseif($c->resultado === 'no_aprobado')
                                <span class="ko">No aprobado</span>
                            @elseif($c->estado === 'finalizado')
                                <span class="gris">Pendiente de confirmar</span>
                            @else
                                <span class="gris">En curso</span>
                            @endif
                        </div></td>
                </tr>
            </table>

            @if(! empty($detalle[$c->id]))
                <table class="notas">
                    <thead><tr><th>Actividad</th><th class="der">Nota</th><th class="der">Máximo</th></tr></thead>
                    <tbody>
                        @foreach($detalle[$c->id] as $n)
                            <tr>
                                <td>{{ $n['itemname'] }}@if($n['is_final_quiz']) <strong>(cuestionario final)</strong>@endif</td>
                                <td class="der">{{ $n['grade'] !== null ? number_format($n['grade'], 2, ',', '.') : 'Sin hacer' }}</td>
                                <td class="der gris">{{ $n['grademax'] !== null ? number_format($n['grademax'], 0, ',', '.') : '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    @endforeach

    <p class="pie">
        Para aprobar, el alumno debe obtener al menos 50 puntos sobre 100 en la nota total del curso y realizar el cuestionario final.
        Datos obtenidos de la plataforma de formación de WebCurso.
    </p>
</body>
</html>
