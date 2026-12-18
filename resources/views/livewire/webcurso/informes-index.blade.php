@php
    $estiloEstado = [
        'en_curso'         => 'bg-blue-100 text-blue-700',
        'finalizado'       => 'bg-gray-100 text-gray-700',
        'pendiente_inicio' => 'bg-gray-100 text-gray-500',
        'sin_fechas'       => 'bg-orange-50 text-orange-700 border border-orange-200',
    ];
    $estiloResultado = [
        'aprobado'    => 'bg-green-100 text-green-700',
        'no_aprobado' => 'bg-red-900/10 text-red-900 border border-red-300',
        'sin_dato'    => 'bg-gray-100 text-gray-500',
    ];
    $estiloModalidad = [
        'bonificado' => 'bg-blue-100 text-blue-700',
        'externo'    => 'bg-violet-100 text-violet-700 border border-violet-200',
        'fundae'     => 'bg-emerald-100 text-emerald-700',
        'autonomo'   => 'bg-amber-100 text-amber-700',
        'regalo'     => 'bg-pink-100 text-pink-700',
        'particular' => 'bg-sky-100 text-sky-700',
    ];
    $kpiCards = [
        ['clave' => '',            'label' => 'Total',                 'valor' => $kpis['total'],       'borde' => 'border-indigo-500', 'texto' => 'text-indigo-700'],
        ['clave' => 'en_curso',    'label' => 'En curso',              'valor' => $kpis['en_curso'],    'borde' => 'border-blue-500',   'texto' => 'text-blue-700'],
        ['clave' => 'nunca_entro', 'label' => 'En curso · nunca entró', 'valor' => $kpis['nunca_entro'], 'borde' => 'border-rose-600',   'texto' => 'text-rose-700'],
        ['clave' => 'finalizado',  'label' => 'Finalizados',           'valor' => $kpis['finalizado'],  'borde' => 'border-gray-500',   'texto' => 'text-gray-700'],
        ['clave' => 'aprobado',    'label' => 'Aprobados',             'valor' => $kpis['aprobado'],    'borde' => 'border-green-500',  'texto' => 'text-green-700'],
        ['clave' => 'no_aprobado', 'label' => 'No aprobados',          'valor' => $kpis['no_aprobado'], 'borde' => 'border-red-800',    'texto' => 'text-red-900'],
        ['clave' => 'aulasystem',  'label' => 'Aulasystem · consultar', 'valor' => $kpis['aulasystem'],  'borde' => 'border-orange-500', 'texto' => 'text-orange-700'],
        ['clave' => 'sin_dato',    'label' => 'Finalizados sin dato',  'valor' => $kpis['sin_dato'],    'borde' => 'border-gray-300',   'texto' => 'text-gray-500'],
        ['clave' => 'sin_empresa', 'label' => 'Sin empresa',           'valor' => $kpis['sin_empresa'], 'borde' => 'border-gray-300',   'texto' => 'text-gray-500'],
    ];
@endphp

<div class="min-h-screen bg-gray-50 py-8">
    <div class="max-w-full mx-auto px-4 sm:px-6 lg:px-8">

        {{-- Encabezado --}}
        <div class="mb-6 flex items-start justify-between gap-4 flex-wrap">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">Informes de alumnos</h1>
                <p class="text-sm text-gray-500 mt-1">
                    Todos los alumnos de Moodle: progreso de los que están <strong>en curso</strong> y resultado de los que ya <strong>finalizaron</strong>,
                    leídos de Moodle por webservice. Aprobado = nota ≥ 50 y cuestionario final hecho.
                </p>
            </div>
            <div class="flex items-center gap-3 flex-wrap">
                <div class="text-right">
                    <p class="text-xs text-gray-500">
                        @if($ultimaSync)
                            Datos de Moodle del {{ $ultimaSync->timezone('Europe/Madrid')->format('d/m H:i') }}
                            <span class="text-gray-400">({{ $ultimaSync->diffForHumans() }})</span>
                        @else
                            Aún no se ha sincronizado
                        @endif
                    </p>
                    @unless($syncActiva)
                        <p class="text-[11px] text-amber-700">Sincronización desactivada</p>
                    @endunless
                </div>
                <button wire:click="exportar"
                        class="px-4 py-2 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 text-sm font-medium rounded-lg shadow-sm">
                    ⬇ Excel
                </button>
                <button wire:click="actualizarAhora" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg shadow-sm disabled:opacity-50"
                        title="{{ $empresa !== '' && $empresa !== '__sin__' && ! str_starts_with($empresa, 'n:') ? 'Actualiza solo la empresa filtrada' : 'Actualiza todas las matrículas del año (puede tardar varios minutos)' }}">
                    <span wire:loading.remove wire:target="actualizarAhora">↻ Actualizar ahora</span>
                    <span wire:loading wire:target="actualizarAhora">Leyendo Moodle...</span>
                </button>
            </div>
        </div>

        @if($mensajeFlash)
            <div class="mb-4 p-3 rounded-lg text-sm border {{ $mensajeError ? 'bg-red-50 border-red-200 text-red-800' : 'bg-green-50 border-green-200 text-green-800' }}">
                {{ $mensajeFlash }}
            </div>
        @endif

        {{-- KPIs clicables --}}
        <div class="grid grid-cols-2 md:grid-cols-5 lg:grid-cols-10 gap-3 mb-6">
            @foreach($kpiCards as $k)
                <button type="button" wire:click="abrirVista('{{ $k['clave'] }}')"
                        class="text-left rounded-xl shadow-sm p-4 border-l-4 {{ $k['borde'] }} bg-white hover:shadow-md transition-shadow
                               {{ $vista === $k['clave'] ? 'ring-2 ring-indigo-300' : '' }}">
                    <p class="text-xs font-medium text-gray-500 uppercase tracking-wide">{{ $k['label'] }}</p>
                    <p class="text-2xl font-bold {{ $k['texto'] }} mt-1">{{ number_format($k['valor'], 0, ',', '.') }}</p>
                </button>
            @endforeach
            <div class="rounded-xl shadow-sm p-4 border-l-4 border-emerald-500 bg-emerald-50">
                <p class="text-xs font-medium text-gray-500 uppercase tracking-wide">% aprobados</p>
                <p class="text-2xl font-bold text-emerald-700 mt-1">{{ $kpis['pct_aprobados'] !== null ? $kpis['pct_aprobados'] . ' %' : '—' }}</p>
                <p class="text-[11px] text-gray-500">de los finalizados con resultado</p>
            </div>
        </div>

        {{-- Aparte: grupos de FUNDAE con menos alumnos en Moodle que participantes --}}
        @if($kpis['sin_matricular'] || $vista === 'sin_matricular')
            <button type="button" wire:click="abrirVista('sin_matricular')"
                    class="w-full text-left mb-6 rounded-xl border border-amber-300 bg-amber-50 hover:bg-amber-100 p-4 flex items-center justify-between gap-4 {{ $vista === 'sin_matricular' ? 'ring-2 ring-amber-400' : '' }}">
                <span>
                    <span class="block text-sm font-semibold text-amber-900">⚠ Posibles sin matricular: {{ $kpis['alumnos_que_faltan'] }} {{ $kpis['alumnos_que_faltan'] === 1 ? 'alumno' : 'alumnos' }} en {{ $kpis['sin_matricular'] }} {{ $kpis['sin_matricular'] === 1 ? 'grupo' : 'grupos' }}</span>
                    <span class="block text-xs text-amber-800 mt-0.5">Grupos de FUNDAE con menos alumnos en Moodle que participantes. Van aparte: no cuentan en los totales ni salen en los PDF.</span>
                </span>
                <span class="shrink-0 text-sm font-medium text-amber-900">{{ $vista === 'sin_matricular' ? '← Volver a los alumnos' : 'Revisar →' }}</span>
            </button>
        @endif

        {{-- Filtros --}}
        <div class="bg-white rounded-xl shadow-sm p-4 mb-4 border border-gray-200">
            <div class="grid grid-cols-1 md:grid-cols-4 lg:grid-cols-8 gap-3 items-end">
                <x-curso-combobox class="lg:col-span-2" :opciones="$opcionesEmpresas" model="empresa"
                                  label="Empresa" placeholder="Razón social o CIF…"
                                  wire:key="empresas-{{ $anio }}" />
                <div class="lg:col-span-2">
                    <label class="block text-xs font-medium text-gray-600 mb-1">Buscar</label>
                    <input type="text" wire:model.live.debounce.400ms="search" placeholder="Alumno, email, curso o grupo"
                           class="w-full rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Estado</label>
                    <select wire:model.live="vista" class="w-full rounded-lg border-gray-300 text-sm">
                        <option value="">Todos</option>
                        @foreach($vistas as $clave => $label)
                            <option value="{{ $clave }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Año</label>
                    <select wire:model.live="anio" class="w-full rounded-lg border-gray-300 text-sm">
                        @foreach($anios as $a)
                            <option value="{{ $a }}">{{ $a }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Tutor</label>
                    <select wire:model.live="tutor" class="w-full rounded-lg border-gray-300 text-sm">
                        <option value="">Todos</option>
                        @foreach($tutores as $t)
                            <option value="{{ $t }}">{{ $t }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <button wire:click="limpiarFiltros" class="w-full px-3 py-2 text-sm text-gray-600 hover:text-gray-900 border border-gray-300 rounded-lg">
                        Limpiar filtros
                    </button>
                </div>
                <x-curso-combobox class="lg:col-span-3" :opciones="$opcionesCursos" model="curso"
                                  wire:key="cursos-{{ $anio }}-{{ $empresa }}" />
            </div>
        </div>

        {{-- Informe PDF para el cliente --}}
        @if($pdfEmpresa)
            <div class="mb-4 rounded-xl border border-rose-200 bg-gradient-to-r from-rose-50 to-white p-5 shadow-sm">
                <div class="flex flex-col md:flex-row md:items-center gap-4">
                    <div class="flex items-start gap-4 flex-1 min-w-0">
                        <div class="shrink-0 w-12 h-12 rounded-lg bg-rose-600 text-white flex items-center justify-center text-xs font-bold tracking-wide shadow">PDF</div>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold uppercase tracking-wide text-rose-700">Informe para el cliente · {{ $anio }}</p>
                            <p class="text-lg font-semibold text-gray-900 truncate">{{ $pdfEmpresa['nombre'] }}
                                @if($pdfEmpresa['cif'])<span class="text-sm font-normal text-gray-500 font-mono">· {{ $pdfEmpresa['cif'] }}</span>@endif
                            </p>
                            @if($pdfEmpresa['cursos'])
                                <p class="text-sm text-gray-700 mt-1">
                                    Un único PDF con <strong>{{ $pdfEmpresa['alumnos'] }} {{ $pdfEmpresa['alumnos'] === 1 ? 'alumno' : 'alumnos' }}</strong>
                                    @if($pdfEmpresa['cursos'] !== $pdfEmpresa['alumnos'])<span class="text-gray-500">({{ $pdfEmpresa['cursos'] }} cursos)</span>@endif
                                </p>
                                <div class="flex flex-wrap gap-2 mt-2 text-xs">
                                    <span class="px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-700">{{ $pdfEmpresa['en_curso'] }} en curso</span>
                                    <span class="px-2 py-0.5 rounded-full bg-gray-100 text-gray-700">{{ $pdfEmpresa['finalizados'] }} finalizados</span>
                                    <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700">✓ {{ $pdfEmpresa['aprobados'] }} aprobados</span>
                                    <span class="px-2 py-0.5 rounded-full bg-red-100 text-red-700">✗ {{ $pdfEmpresa['no_aprobados'] }} no aprobados</span>
                                </div>
                                @if($pdfEmpresa['fuera'])
                                    <p class="text-[11px] text-gray-500 mt-2">{{ $pdfEmpresa['fuera'] }} de Aulasystem no entran en el PDF (no hay progreso que enseñar).</p>
                                @endif
                            @else
                                <p class="text-sm text-gray-600 mt-1">Esta empresa no tiene alumnos con datos de Moodle en {{ $anio }}: no hay PDF que generar.</p>
                            @endif
                        </div>
                    </div>
                    @if($pdfEmpresa['cursos'])
                        <a href="{{ $urlPdf }}" target="_blank"
                           class="shrink-0 inline-flex items-center justify-center gap-2 px-5 py-3 bg-rose-600 hover:bg-rose-700 text-white text-sm font-semibold rounded-lg shadow">
                            ⬇ Descargar PDF de {{ $pdfEmpresa['alumnos'] === 1 ? 'su alumno' : 'los '.$pdfEmpresa['alumnos'].' alumnos' }}
                        </a>
                    @endif
                </div>
                <p class="text-[11px] text-gray-500 mt-3">¿Solo un alumno? Usa el botón <strong>⬇ PDF</strong> de su fila en la tabla.</p>
            </div>
        @else
            <div class="mb-4 rounded-xl border border-dashed border-gray-300 bg-white p-4 flex items-center gap-3 text-sm text-gray-600">
                <span class="shrink-0 w-9 h-9 rounded-lg bg-rose-100 text-rose-700 flex items-center justify-center text-[10px] font-bold">PDF</span>
                <p><strong class="text-gray-800">Informe en PDF para el cliente:</strong> elige una empresa en el filtro <em>Empresa</em> y aparecerá aquí el botón para descargar el informe de todos sus alumnos. Para un solo alumno, usa el botón <strong>⬇ PDF</strong> de su fila.</p>
            </div>
        @endif

        @if($vista === 'sin_matricular')
        {{-- Tabla aparte: una fila por grupo --}}
        <div class="bg-white rounded-xl shadow-sm border border-amber-200 overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-amber-50">
                    <tr class="text-xs font-medium text-gray-500 uppercase text-left">
                        <th class="px-4 py-3">Empresa</th>
                        <th class="px-4 py-3">Grupo y curso</th>
                        <th class="px-4 py-3">Fechas</th>
                        <th class="px-4 py-3">En Moodle</th>
                        <th class="px-4 py-3">Faltan</th>
                        <th class="px-4 py-3">Encontrados</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($filas as $f)
                        @php
                            $faltan = $f->aviso_detalle['faltan'] ?? [];
                            $encontrados = $f->aviso_detalle['encontrados'] ?? [];
                            $sinNombre = $f->num_participantes - $f->num_en_moodle - count($faltan);
                        @endphp
                        <tr class="align-top hover:bg-gray-50" wire:key="falta-{{ $f->id }}">
                            <td class="px-4 py-3">
                                <p class="text-sm text-gray-900">{{ $f->empresa_nombre ?? '—' }}</p>
                                @if($f->empresa_cif && $f->empresa_cif !== $f->empresa_nombre)
                                    <p class="text-xs text-gray-500 font-mono">{{ $f->empresa_cif }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <span class="px-2 py-0.5 rounded text-[11px] bg-indigo-100 text-indigo-700 border border-indigo-200 font-mono font-semibold">{{ $f->codigo_grupo }}</span>
                                <p class="text-sm text-gray-900 mt-1">{{ $f->curso_nombre }}</p>
                            </td>
                            <td class="px-4 py-3 text-xs text-gray-600 whitespace-nowrap">
                                {{ $f->fecha_inicio?->format('d/m/Y') ?? '—' }} → {{ $f->fecha_fin?->format('d/m/Y') ?? '—' }}
                                <p class="mt-1"><span class="px-2 py-0.5 rounded-full font-medium {{ $estiloEstado[$f->estado] ?? 'bg-gray-100 text-gray-600' }}">{{ $f->estado_label }}</span></p>
                            </td>
                            <td class="px-4 py-3 text-sm font-semibold text-amber-800 whitespace-nowrap">{{ $f->num_en_moodle }} de {{ $f->num_participantes }} en Moodle</td>
                            <td class="px-4 py-3 text-sm text-gray-900">
                                @foreach($faltan as $nombre)
                                    <p>{{ $nombre }}</p>
                                @endforeach
                                @if($sinNombre > 0)
                                    <p class="text-xs text-gray-500">{{ $faltan ? 'y '.$sinNombre.' más sin identificar' : $sinNombre.' sin identificar' }}</p>
                                    @if(! $faltan && $f->nombre)
                                        <p class="text-xs text-gray-500" title="Texto de la denominación del grupo en FUNDAE">Grupo: {{ $f->nombre }}</p>
                                    @endif
                                @endif
                            </td>
                            <td class="px-4 py-3 text-xs text-gray-600">
                                @forelse($encontrados as $nombre)
                                    <p>✓ {{ $nombre }}</p>
                                @empty
                                    <span class="text-gray-400">Ninguno</span>
                                @endforelse
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-12 text-center text-gray-500">No hay grupos con alumnos por revisar con estos filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="text-xs text-gray-500 mt-2">Son «posibles»: puede que el alumno esté en Moodle con otro email y otro nombre, o que el grupo no se llegara a impartir.</p>
        @else
        {{-- Tabla --}}
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr class="text-xs font-medium text-gray-500 uppercase text-left">
                        <th class="px-4 py-3">Alumno</th>
                        <th class="px-4 py-3">Empresa</th>
                        <th class="px-4 py-3">Curso</th>
                        <th class="px-4 py-3">Tipo · Acción/grupo</th>
                        <th class="px-4 py-3">Fechas</th>
                        <th class="px-4 py-3">Estado</th>
                        <th class="px-4 py-3">Progreso</th>
                        <th class="px-4 py-3">Nota</th>
                        <th class="px-4 py-3">Cuestionario final</th>
                        <th class="px-4 py-3">Resultado</th>
                        <th class="px-4 py-3 text-right">Informe</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($filas as $f)
                        <tr class="align-top {{ $f->esAulasystem() ? 'bg-orange-50/40 hover:bg-orange-50' : 'hover:bg-gray-50' }}" wire:key="inf-{{ $f->id }}">
                            <td class="px-4 py-3">
                                <p class="text-sm font-medium text-gray-900">{{ $f->nombre_completo }}</p>
                                <p class="text-xs text-gray-500">{{ $f->email ?? ($f->nif ? 'NIF '.$f->nif : '') }}</p>
                            </td>
                            <td class="px-4 py-3">
                                @if($f->empresa_nombre)
                                    <p class="text-sm text-gray-900">{{ $f->empresa_nombre }}</p>
                                    @if($f->empresa_cif && $f->empresa_cif !== $f->empresa_nombre)
                                        <p class="text-xs text-gray-500 font-mono">{{ $f->empresa_cif }}</p>
                                    @endif
                                @else
                                    <span class="text-xs text-gray-400 italic">Sin empresa identificada</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <p class="text-sm text-gray-900">{{ $f->curso_nombre }}</p>
                                <div class="flex flex-wrap items-center gap-1 mt-1">
                                    @if($f->esAulasystem())
                                        <span class="px-2 py-0.5 rounded text-[11px] font-semibold bg-orange-100 text-orange-800 border border-orange-300"
                                              title="Plataforma secundaria www.plataformateleformacion.com: sin API, el progreso hay que consultarlo allí">Aulasystem</span>
                                    @endif
                                    @if($f->tutor_nombre)
                                        <span class="text-[11px] text-gray-500">{{ $f->tutor_nombre }}</span>
                                    @endif
                                </div>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                @if($f->modalidad)
                                    <span class="px-2 py-0.5 rounded text-[11px] font-medium {{ $estiloModalidad[$f->modalidad] ?? 'bg-gray-100 text-gray-600' }}">{{ $f->modalidad_label }}</span>
                                @endif
                                @if($f->codigo_grupo)
                                    <p class="mt-1"><span class="px-2 py-0.5 rounded text-[11px] bg-indigo-100 text-indigo-700 border border-indigo-200 font-mono font-semibold" title="Acción formativa / grupo">{{ $f->codigo_grupo }}</span></p>
                                @elseif(! $f->modalidad)
                                    <span class="text-xs text-gray-400">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-xs text-gray-600 whitespace-nowrap">
                                @if($f->fecha_inicio)
                                    {{ $f->fecha_inicio->format('d/m/Y') }} → {{ $f->fecha_fin?->format('d/m/Y') ?? '—' }}
                                @else
                                    <span class="text-gray-400">Sin fechas</span>
                                @endif
                                @unless($f->sinDatosDeProgreso())
                                    <p class="text-gray-400 mt-0.5">Último acceso: {{ $f->ultimo_acceso?->format('d/m/Y') ?? ($f->tieneActividad() ? 'sin registro' : 'nunca') }}</p>
                                @endunless
                            </td>
                            <td class="px-4 py-3">
                                <span class="px-2 py-0.5 rounded-full text-xs font-medium {{ $estiloEstado[$f->estado] ?? 'bg-gray-100 text-gray-600' }}">{{ $f->estado_label }}</span>
                                @if($f->nunca_entro)
                                    <p class="mt-1"><span class="px-2 py-0.5 rounded-full text-[11px] font-medium bg-rose-100 text-rose-800 border border-rose-300">Nunca ha entrado</span></p>
                                @endif
                            </td>
                            @if($f->esAulasystem())
                            <td colspan="4" class="px-4 py-3">
                                <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-medium bg-orange-100 text-orange-800 border border-orange-300">
                                    🔎 Consultar progreso y resultado en Aulasystem
                                </span>
                                <p class="text-[11px] text-gray-500 mt-1">www.plataformateleformacion.com · sin conexión automática con el Panel</p>
                            </td>
                            @else
                            <td class="px-4 py-3 w-36">
                                @if($f->progreso_pct !== null)
                                    @php $p = max(0, min(100, $f->progreso_pct)); @endphp
                                    <div class="w-full bg-gray-200 rounded-full h-2">
                                        <div class="h-2 rounded-full {{ $p >= 75 ? 'bg-green-500' : ($p >= 40 ? 'bg-amber-400' : 'bg-rose-500') }}" style="width: {{ $p }}%"></div>
                                    </div>
                                    <p class="text-xs text-gray-600 mt-1">{{ number_format($p, 0) }} %</p>
                                @else
                                    <span class="text-xs text-gray-400">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                @if($f->nota_total !== null)
                                    <button wire:click="verNotas({{ $f->id }})" class="text-sm font-semibold {{ $f->nota_total >= 50 ? 'text-green-700' : 'text-gray-800' }} hover:underline" title="Ver notas por actividad">
                                        {{ number_format($f->nota_total, 1, ',', '.') }}
                                    </button>
                                @else
                                    <button wire:click="verNotas({{ $f->id }})" class="text-xs text-indigo-600 hover:underline">Ver notas</button>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-sm">
                                @if($f->cuestionario_final === null)
                                    <span class="text-gray-400">—</span>
                                @elseif($f->cuestionario_final)
                                    <span class="text-green-700">✓ Hecho</span>
                                @else
                                    <span class="text-amber-700">Pendiente</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                @if($f->resultado)
                                    <span class="px-2 py-0.5 rounded-full text-xs font-semibold {{ $estiloResultado[$f->resultado] ?? '' }}">{{ $f->resultado_label }}</span>
                                    @if($f->resultado_fuente === 'reportes')
                                        <p class="text-[11px] text-gray-400 mt-0.5" title="Moodle no respondió; dato tomado del historial de Reportes Moodle">según Reportes</p>
                                    @endif
                                @elseif($f->estado === 'en_curso')
                                    <span class="text-xs text-gray-400">En curso</span>
                                @else
                                    <span class="text-xs text-gray-400">—</span>
                                @endif
                            </td>
                            @endif
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                @if($f->sinDatosDeProgreso())
                                    <span class="text-xs text-gray-300" title="Sin datos de progreso para generar el informe">—</span>
                                @else
                                <a href="{{ route('webcurso.informes.pdf.alumno', ['informe' => $f->id, 'anio' => $anio]) }}" target="_blank"
                                   class="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium rounded-lg border border-rose-300 text-rose-700 hover:bg-rose-50"
                                   title="Descargar el informe en PDF de este alumno (todos sus cursos del año, con las notas por actividad)">
                                    ⬇ PDF
                                </a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="px-6 py-12 text-center text-gray-500">
                                No hay alumnos con estos filtros.
                                @unless($ultimaSync)
                                    <br><span class="text-xs">Pulsa «Actualizar ahora» o ejecuta <code>informes:sincronizar</code>.</span>
                                @endunless
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @endif

        <div class="mt-4">{{ $filas->links() }}</div>
    </div>

    {{-- Modal: notas por actividad (en vivo) --}}
    @if($mostrarNotas)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="cerrarNotas">
            <div class="bg-white rounded-xl shadow-xl w-full max-w-3xl max-h-[85vh] flex flex-col">
                <div class="px-6 py-4 border-b border-gray-200 flex items-start justify-between gap-4">
                    <div>
                        <h3 class="text-lg font-semibold text-gray-900">Notas en Moodle</h3>
                        @if($filaNotas)
                            <p class="text-sm text-gray-500">{{ $filaNotas->nombre_completo }} · {{ $filaNotas->curso_nombre }}</p>
                        @endif
                    </div>
                    <button wire:click="cerrarNotas" class="text-gray-400 hover:text-gray-600 text-xl leading-none">&times;</button>
                </div>
                <div class="overflow-y-auto p-6">
                    @if($notasError)
                        <p class="text-sm text-amber-700">{{ $notasError }}</p>
                    @elseif($notas)
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr class="text-xs font-medium text-gray-500 uppercase text-left">
                                    <th class="px-4 py-2">Actividad</th>
                                    <th class="px-4 py-2 text-right">Nota</th>
                                    <th class="px-4 py-2 text-right">Máx.</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach($notas as $n)
                                    <tr class="{{ $n['is_course_total'] ? 'bg-indigo-50 font-semibold' : '' }}">
                                        <td class="px-4 py-2 text-sm text-gray-800">
                                            {{ $n['itemname'] }}
                                            @if($n['is_final_quiz'])
                                                <span class="ml-1 px-1.5 py-0.5 rounded text-[10px] bg-amber-100 text-amber-700">Cuestionario final</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-2 text-sm text-right">{{ $n['grade'] !== null ? number_format($n['grade'], 2, ',', '.') : '—' }}</td>
                                        <td class="px-4 py-2 text-sm text-right text-gray-500">{{ $n['grademax'] !== null ? number_format($n['grademax'], 0, ',', '.') : '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <p class="text-sm text-gray-500">Leyendo Moodle…</p>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
