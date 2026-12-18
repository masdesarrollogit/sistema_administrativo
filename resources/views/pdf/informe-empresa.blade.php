<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Informe de alumnos · {{ $empresaNombre }}</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2937; }
        .cabecera { width: 100%; border-bottom: 2px solid #4f46e5; padding-bottom: 8px; margin-bottom: 14px; }
        .cabecera td { vertical-align: middle; }
        h1 { font-size: 17px; margin: 0; color: #312e81; }
        h2 { font-size: 13px; margin: 18px 0 6px; color: #312e81; }
        .gris { color: #6b7280; }
        .resumen { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin-bottom: 6px; }
        .resumen td { background: #f3f4f6; border-left: 3px solid #6366f1; padding: 6px 8px; width: 16%; }
        .resumen .valor { font-size: 15px; font-weight: bold; }
        table.datos { width: 100%; border-collapse: collapse; }
        table.datos th { background: #eef2ff; color: #3730a3; text-align: left; font-size: 9px; text-transform: uppercase; padding: 5px 6px; border-bottom: 1px solid #c7d2fe; }
        table.datos td { padding: 5px 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .barra { width: 90px; height: 7px; background: #e5e7eb; border-radius: 4px; }
        .barra div { height: 7px; border-radius: 4px; }
        .ok { color: #047857; font-weight: bold; }
        .ko { color: #991b1b; font-weight: bold; }
        .pie { margin-top: 18px; font-size: 8.5px; color: #6b7280; }
    </style>
</head>
<body>
    <table class="cabecera">
        <tr>
            <td>
                <h1>Informe de seguimiento de alumnos</h1>
                <div style="font-size: 12px; margin-top: 3px;"><strong>{{ $empresaNombre }}</strong>@if($empresaCif && $empresaCif !== $empresaNombre) · CIF {{ $empresaCif }}@endif</div>
                <div class="gris">Ejercicio {{ $anio }} · Datos a {{ $fecha->format('d/m/Y H:i') }}</div>
            </td>
            @if($logo)
                <td style="text-align: right;"><img src="{{ $logo }}" style="height: 46px;"></td>
            @endif
        </tr>
    </table>

    <table class="resumen">
        <tr>
            <td><div class="gris">Alumnos</div><div class="valor">{{ $resumen['alumnos'] }}</div></td>
            <td><div class="gris">En curso</div><div class="valor">{{ $resumen['en_curso'] }}</div></td>
            <td><div class="gris">Finalizados</div><div class="valor">{{ $resumen['finalizados'] }}</div></td>
            <td style="border-left-color:#10b981"><div class="gris">Aprobados</div><div class="valor ok">{{ $resumen['aprobados'] }}</div></td>
            <td style="border-left-color:#991b1b"><div class="gris">No aprobados</div><div class="valor ko">{{ $resumen['no_aprobados'] }}</div></td>
            <td style="border-left-color:#10b981"><div class="gris">% aprobados</div><div class="valor">{{ $resumen['pct'] !== null ? $resumen['pct'] . ' %' : '—' }}</div></td>
        </tr>
    </table>

    @if($enCurso->isNotEmpty())
        <h2>Alumnos en curso</h2>
        <table class="datos">
            <thead>
                <tr>
                    <th>Alumno</th><th>Curso</th><th>Tipo</th><th>Acción/grupo</th><th>Fechas</th><th>Progreso</th><th>Nota actual</th><th>Cuestionario final</th><th>Último acceso</th>
                </tr>
            </thead>
            <tbody>
                @foreach($enCurso as $f)
                    <tr>
                        <td>{{ $f->nombre_completo }}</td>
                        <td>{{ $f->curso_nombre }}</td>
                        <td>{{ $f->modalidad_label ?? '—' }}</td>
                        <td>{{ $f->codigo_grupo ?? '—' }}</td>
                        <td>{{ $f->fecha_inicio?->format('d/m/Y') }} – {{ $f->fecha_fin?->format('d/m/Y') }}</td>
                        <td>
                            @if($f->estado === 'pendiente_inicio')
                                <span class="gris">Aún no ha empezado</span>
                            @elseif($f->progreso_pct !== null)
                                @php $p = max(0, min(100, $f->progreso_pct)); @endphp
                                <div class="barra"><div style="width: {{ $p }}%; background: {{ $p >= 75 ? '#10b981' : ($p >= 40 ? '#f59e0b' : '#f43f5e') }};"></div></div>
                                {{ number_format($p, 0) }} %
                            @else
                                <span class="gris">—</span>
                            @endif
                        </td>
                        <td>{{ $f->nota_total !== null ? number_format($f->nota_total, 1, ',', '.') . ' / 100' : '—' }}</td>
                        <td>{{ $f->cuestionario_final === null ? '—' : ($f->cuestionario_final ? 'Hecho' : 'Pendiente') }}</td>
                        <td>{{ $f->ultimo_acceso?->format('d/m/Y') ?? ($f->nunca_entro ? 'No ha entrado todavía' : '—') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if($finalizados->isNotEmpty())
        <h2>Alumnos que han finalizado</h2>
        <table class="datos">
            <thead>
                <tr>
                    <th>Alumno</th><th>Curso</th><th>Tipo</th><th>Acción/grupo</th><th>Fechas</th><th>Nota final</th><th>Cuestionario final</th><th>Resultado</th>
                </tr>
            </thead>
            <tbody>
                @foreach($finalizados as $f)
                    <tr>
                        <td>{{ $f->nombre_completo }}</td>
                        <td>{{ $f->curso_nombre }}</td>
                        <td>{{ $f->modalidad_label ?? '—' }}</td>
                        <td>{{ $f->codigo_grupo ?? '—' }}</td>
                        <td>{{ $f->fecha_inicio?->format('d/m/Y') }} – {{ $f->fecha_fin?->format('d/m/Y') }}</td>
                        <td>{{ $f->nota_total !== null ? number_format($f->nota_total, 1, ',', '.') . ' / 100' : '—' }}</td>
                        <td>{{ $f->cuestionario_final === null ? '—' : ($f->cuestionario_final ? 'Hecho' : 'No realizado') }}</td>
                        <td>
                            @if($f->resultado === 'aprobado')
                                <span class="ok">Aprobado</span>
                            @elseif($f->resultado === 'no_aprobado')
                                <span class="ko">No aprobado</span>
                            @else
                                <span class="gris">Pendiente de confirmar</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <p class="pie">
        Para aprobar, el alumno debe obtener al menos 50 puntos sobre 100 en la nota total del curso y realizar el cuestionario final.
        Datos obtenidos de la plataforma de formación de WebCurso.
    </p>
</body>
</html>
