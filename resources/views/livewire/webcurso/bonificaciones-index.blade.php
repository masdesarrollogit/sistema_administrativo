<div class="min-h-screen bg-gray-50 py-8">
    <div class="max-w-full mx-auto px-4 sm:px-6 lg:px-8">

        {{-- Cabecera --}}
        <div class="mb-6 flex items-start justify-between gap-4 flex-wrap">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">Bonificaciones</h1>
                <p class="text-sm text-gray-500 mt-1">
                    Finalización de grupos FUNDAE: el Panel prepara participantes, costes y mes de bonificación, y genera el XML
                    para subirlo en Lanzadera → carga masiva de <strong>Finalización de grupo</strong>.
                </p>
            </div>
            <div class="flex gap-2">
                <button wire:click="prepararPendientes" wire:loading.attr="disabled"
                        wire:confirm="¿Preparar el borrador de todos los grupos pendientes que aún no lo tienen?"
                        class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700">
                    Preparar pendientes
                </button>
                <button wire:click="generarLote" @disabled(!count($seleccion))
                        class="px-4 py-2 rounded-lg text-sm font-medium {{ count($seleccion) ? 'bg-emerald-600 text-white hover:bg-emerald-700' : 'bg-gray-200 text-gray-400 cursor-not-allowed' }}">
                    XML del lote ({{ count($seleccion) }})
                </button>
            </div>
        </div>

        @if(session('ok'))
            <div class="mb-4 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 text-sm">{{ session('ok') }}</div>
        @endif
        @if(session('error'))
            <div class="mb-4 rounded-lg bg-red-50 border border-red-200 text-red-800 px-4 py-3 text-sm">{{ session('error') }}</div>
        @endif

        {{-- KPIs --}}
        <div class="grid grid-cols-2 md:grid-cols-4 xl:grid-cols-8 gap-3 mb-6">
            @php
                $tarjetas = [
                    ['Pendientes de finalizar', $kpis['pendientes'], 'text-indigo-700', "\$set('vista','pendientes'); \$set('semaforo','')"],
                    ['Sin preparar', $kpis['sin_preparar'], 'text-gray-700', "\$set('vista','pendientes'); \$set('semaforo','sin_preparar')"],
                    ['Con errores', $kpis['con_errores'], 'text-red-600', "\$set('vista','pendientes'); \$set('semaforo','rojo')"],
                    ['Listos para XML', $kpis['listos'], 'text-emerald-600', "\$set('vista','pendientes'); \$set('semaforo','verde')"],
                    ['Generados sin confirmar', $kpis['generados'], 'text-amber-600', "\$set('vista','generados'); \$set('semaforo','')"],
                    ['Finalizados en FUNDAE', $kpis['finalizados'], 'text-blue-700', "\$set('vista','comunicados'); \$set('semaforo','')"],
                    ['No bonificables', $kpis['no_bonificables'], 'text-gray-500', "\$set('vista','no_bonificables'); \$set('semaforo','')"],
                ];
            @endphp
            @foreach($tarjetas as [$label, $valor, $color, $accion])
                <button type="button" wire:click="{{ $accion }}" class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 text-left hover:border-indigo-300">
                    <div class="text-xs text-gray-500">{{ $label }}</div>
                    <div class="text-2xl font-bold {{ $color }}">{{ number_format($valor, 0, ',', '.') }}</div>
                </button>
            @endforeach
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4">
                <div class="text-xs text-gray-500">Bonificación por comunicar</div>
                <div class="text-2xl font-bold text-gray-900">{{ number_format($kpis['importe'], 2, ',', '.') }} €</div>
            </div>
        </div>

        {{-- Filtros --}}
        <div class="bg-white rounded-xl shadow-sm p-4 mb-4 border border-gray-200">
            <div class="grid grid-cols-1 md:grid-cols-6 gap-3 items-end">
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Vista</label>
                    <select wire:model.live="vista" class="w-full rounded-lg border-gray-300 text-sm">
                        <option value="pendientes">Pendientes de finalizar</option>
                        <option value="generados">XML generado (sin confirmar)</option>
                        <option value="comunicados">Comunicados / Finalizados</option>
                        <option value="no_bonificables">No bonificables</option>
                        <option value="todos">Todos (Válidos + Finalizados)</option>
                    </select>
                </div>
                <div class="md:col-span-2">
                    <label class="block text-xs font-medium text-gray-600 mb-1">Buscar</label>
                    <input type="text" wire:model.live.debounce.400ms="search" placeholder="Empresa, CIF, alumno, «241/3», ID FUNDAE…"
                           class="w-full rounded-lg border-gray-300 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Fecha de fin</label>
                    <div class="flex gap-1">
                        <input type="date" wire:model.live="fechaFin" class="w-full rounded-lg border-gray-300 text-sm">
                        <button type="button" wire:click="finHoy" class="px-2 rounded-lg border border-indigo-200 bg-indigo-50 text-indigo-700 text-xs font-medium hover:bg-indigo-100" title="Grupos que terminan hoy">Hoy</button>
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Mes de fin</label>
                    <input type="month" wire:model.live="mesFin" class="w-full rounded-lg border-gray-300 text-sm">
                </div>
                <div class="flex gap-2">
                    <div class="flex-1">
                        <label class="block text-xs font-medium text-gray-600 mb-1">Semáforo</label>
                        <select wire:model.live="semaforo" class="w-full rounded-lg border-gray-300 text-sm">
                            <option value="">Todos</option>
                            <option value="sin_preparar">Sin preparar</option>
                            <option value="rojo">Con errores</option>
                            <option value="ambar">Con avisos</option>
                            <option value="verde">Listos</option>
                        </select>
                    </div>
                    <button wire:click="limpiarFiltros" class="self-end px-3 py-2 text-xs text-gray-600 hover:text-gray-900">Limpiar</button>
                </div>
            </div>
        </div>

        {{-- Tabla --}}
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr class="text-xs font-medium text-gray-500 uppercase">
                        <th class="px-4 py-3 w-8"></th>
                        <th class="px-4 py-3 text-left">Acción/Grupo</th>
                        <th class="px-4 py-3 text-left">Empresa · denominación</th>
                        <th class="px-4 py-3 text-left">Fechas</th>
                        <th class="px-4 py-3 text-right">Horas</th>
                        <th class="px-4 py-3 text-left">Participantes · Moodle</th>
                        <th class="px-4 py-3 text-right">Bonificación</th>
                        <th class="px-4 py-3 text-left">Estado</th>
                        <th class="px-4 py-3 text-right">Acciones</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($grupos as $g)
                        @php
                            $listo = $g->fin_id && (int) $g->errores_count === 0;
                        @endphp
                        <tr class="hover:bg-gray-50 text-sm" wire:key="g-{{ $g->id }}">
                            <td class="px-4 py-3">
                                @if($listo && $g->fin_estado !== 'comunicado')
                                    <input type="checkbox" wire:model.live="seleccion" value="{{ $g->fin_id }}" class="rounded border-gray-300 text-indigo-600">
                                @endif
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="px-2 py-0.5 rounded bg-indigo-100 text-indigo-700 border border-indigo-200 font-mono font-semibold text-xs">
                                    {{ $g->codigo_grupo_accion_formativa }}/{{ $g->codigo_grupo }}
                                </span>
                                <div class="text-[11px] text-gray-400 mt-1">ID {{ $g->grupo_id }}</div>
                            </td>
                            <td class="px-4 py-3 max-w-md">
                                <div class="font-medium text-gray-900">{{ $g->razon_social ?: $g->cif }}</div>
                                <div class="text-xs text-gray-500 truncate" title="{{ $g->denominacion }}">{{ $g->denominacion }}</div>
                                @php $cofin = \App\Services\Webcurso\FinalizacionGrupoService::porcentajeCofinanciacion($g->cofinanciacion_privada_exigido); @endphp
                                @if($cofin > 0)
                                    <span class="inline-block mt-1 px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 text-[11px]">
                                        Cofinanciación {{ number_format($cofin, 0) }} %
                                    </span>
                                @endif
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-xs text-gray-600">
                                {{ $g->inicio?->format('d/m/Y') }} → <span class="font-medium text-gray-900">{{ $g->fin?->format('d/m/Y') }}</span>
                            </td>
                            <td class="px-4 py-3 text-right">{{ $g->duracion }}</td>
                            <td class="px-4 py-3 whitespace-nowrap text-xs">
                                <div class="text-gray-700">{{ $g->fin_id ? $g->n_participantes : '—' }} <span class="text-gray-400">/ {{ $g->numero_participantes }} en FUNDAE</span></div>
                                @if($g->fin_id && $g->n_participantes)
                                    <div class="mt-1 flex gap-1 flex-wrap">
                                        @if($g->n_aprobados)<span class="px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-700" title="Aprobados en Moodle">✓ {{ $g->n_aprobados }} aprob.</span>@endif
                                        @if($g->n_no_aprobados)<span class="px-1.5 py-0.5 rounded bg-red-100 text-red-700" title="No aprobados en Moodle">✗ {{ $g->n_no_aprobados }} no aprob.</span>@endif
                                        @if($g->n_participantes - $g->n_aprobados - $g->n_no_aprobados > 0)<span class="px-1.5 py-0.5 rounded bg-gray-100 text-gray-600" title="Sin dato de Moodle">? {{ $g->n_participantes - $g->n_aprobados - $g->n_no_aprobados }} sin dato</span>@endif
                                    </div>
                                    <div class="mt-1 text-indigo-700" title="Participantes marcados para bonificar (van al XML)">🎯 {{ $g->n_bonificar }} a bonificar</div>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right font-medium whitespace-nowrap">
                                {{ $g->importe_bonificacion !== null ? number_format($g->importe_bonificacion, 2, ',', '.') . ' €' : '—' }}
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                @if($g->estado === 'Finalizado' || $g->fin_estado === 'comunicado')
                                    <span class="px-2 py-0.5 rounded-full bg-blue-100 text-blue-700 text-xs">Finalizado en FUNDAE</span>
                                @elseif($g->fin_estado === 'no_bonificable')
                                    <span class="px-2 py-0.5 rounded-full bg-gray-200 text-gray-600 text-xs">No bonificable</span>
                                @elseif($g->fin_estado === 'generado')
                                    <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 text-xs" title="Generado {{ \Carbon\Carbon::parse($g->generado_en)->format('d/m/Y H:i') }}">XML generado</span>
                                @elseif(!$g->fin_id)
                                    <span class="px-2 py-0.5 rounded-full bg-gray-100 text-gray-600 text-xs">Sin preparar</span>
                                @elseif($g->errores_count > 0)
                                    <span class="px-2 py-0.5 rounded-full bg-red-100 text-red-700 text-xs">● {{ $g->errores_count }} error(es)</span>
                                @elseif($g->avisos_count > 0)
                                    <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 text-xs">● Listo con {{ $g->avisos_count }} aviso(s)</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-700 text-xs">● Listo</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap space-x-1">
                                @if($g->fin_id)
                                    @if($g->fin_estado === 'no_bonificable')
                                        <button wire:click="reabrir({{ $g->fin_id }})" class="px-2 py-1 rounded bg-indigo-50 text-indigo-700 text-xs hover:bg-indigo-100">Reabrir</button>
                                    @else
                                        <button wire:click="abrir({{ $g->fin_id }})" class="px-2 py-1 rounded bg-indigo-50 text-indigo-700 text-xs hover:bg-indigo-100">Revisar</button>
                                    @endif
                                    @if($g->xml_path)
                                        <button wire:click="descargarXml({{ $g->fin_id }})" class="px-2 py-1 rounded bg-purple-100 text-purple-700 text-xs hover:bg-purple-200">XML</button>
                                    @endif
                                    @if($g->fin_estado === 'generado')
                                        <button wire:click="marcarComunicado({{ $g->fin_id }})" wire:confirm="¿Confirmas que el XML de este grupo se subió a FUNDAE sin errores?"
                                                class="px-2 py-1 rounded bg-blue-100 text-blue-700 text-xs hover:bg-blue-200">✓ Comunicado</button>
                                    @endif
                                @elseif($g->estado === 'Válido')
                                    <button wire:click="preparar({{ $g->id }})" class="px-2 py-1 rounded bg-indigo-600 text-white text-xs hover:bg-indigo-700">Preparar</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-6 py-12 text-center text-gray-500">
                            No hay grupos en esta vista. Importa el XLS de grupos de FUNDAE en <a href="{{ route('webcurso.importar') }}" class="text-indigo-600 underline">Importar</a>.
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $grupos->links() }}</div>
    </div>

    {{-- Modal de revisión --}}
    @if($detalle)
        @php
            $totalBonificable = round((float) ($coste['directos'] ?? 0) + (float) ($coste['indirectos'] ?? 0) + (float) ($coste['organizacion'] ?? 0), 2);
            $salariales = (float) ($coste['salariales'] ?? 0);
            $pctCofin = ($totalBonificable + $salariales) > 0 ? $salariales / ($totalBonificable + $salariales) * 100 : 0;
            $bloqueado = $detalle->estado === 'comunicado';
            $errP = $validacion['participantes'] ?? [];
            $input = 'w-full rounded border-gray-300 text-xs py-1';
        @endphp
        <div class="fixed inset-0 z-50 bg-black/40 flex items-start justify-center overflow-y-auto py-8" wire:keydown.escape.window="cerrar">
            <div class="bg-white rounded-xl shadow-xl w-full max-w-7xl mx-4">
                <div class="px-6 py-4 border-b border-gray-200 flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-900">
                            Finalización
                            <span class="ml-1 px-2 py-0.5 rounded bg-indigo-100 text-indigo-700 border border-indigo-200 font-mono text-sm">{{ $detalle->codigo }}</span>
                            <span class="ml-2 text-xs font-normal text-gray-500">ID FUNDAE {{ $detalle->grupo_fundae_id }}</span>
                        </h2>
                        <p class="text-xs text-gray-500 mt-1">
                            {{ $detalle->empresa?->razon_social ?? $detalle->cif }} · {{ $detalle->fecha_inicio?->format('d/m/Y') }} → {{ $detalle->fecha_fin?->format('d/m/Y') }} · {{ $detalle->horas }} h
                            @if($detalle->grupoFormativo) · <span class="text-indigo-600">grupo del Panel</span> @else · <span class="text-gray-400">grupo anterior al Panel (participantes de FUNDAE)</span> @endif
                        </p>
                    </div>
                    <button wire:click="cerrar" class="text-gray-400 hover:text-gray-600 text-2xl leading-none">&times;</button>
                </div>

                <div class="p-6 space-y-6">
                    @if(session('ok-modal'))
                        <div class="rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-2 text-sm">{{ session('ok-modal') }}</div>
                    @endif
                    @if(session('error-modal'))
                        <div class="rounded-lg bg-red-50 border border-red-200 text-red-800 px-4 py-2 text-sm">{{ session('error-modal') }}</div>
                    @endif
                    @if($bloqueado)
                        <div class="rounded-lg bg-blue-50 border border-blue-200 text-blue-800 px-4 py-2 text-sm">Grupo ya comunicado a FUNDAE: solo lectura.</div>
                    @endif

                    {{-- Semáforo --}}
                    @if($validacion['errores'])
                        <div class="rounded-lg bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-800">
                            <div class="font-semibold mb-1">Falta corregir antes de generar el XML:</div>
                            <ul class="list-disc ml-5 space-y-0.5">@foreach($validacion['errores'] as $e)<li>{{ $e }}</li>@endforeach</ul>
                        </div>
                    @endif
                    @if($validacion['avisos'])
                        <div class="rounded-lg bg-amber-50 border border-amber-200 px-4 py-3 text-sm text-amber-800">
                            <ul class="list-disc ml-5 space-y-0.5">@foreach($validacion['avisos'] as $a)<li>{{ $a }}</li>@endforeach</ul>
                        </div>
                    @endif
                    @if(!$validacion['errores'] && !$validacion['avisos'])
                        <div class="rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-2 text-sm text-emerald-800">● Todo correcto: listo para generar el XML.</div>
                    @endif

                    {{-- Participantes --}}
                    <section>
                        <div class="flex items-end justify-between mb-2 gap-4 flex-wrap">
                            <div>
                                <h3 class="text-sm font-semibold text-gray-700 uppercase tracking-wide">
                                    Participantes ({{ count($participantes) }}) · <span class="text-indigo-700">{{ collect($participantes)->where('bonificar', true)->count() }} a bonificar</span>
                                </h3>
                                <p class="text-[11px] text-gray-500">Solo los marcados en «Bonificar» van al XML y cuentan en los costes. Se proponen según el resultado en Moodle; puedes cambiarlo.</p>
                            </div>
                            @unless($bloqueado)
                                <div class="flex gap-2 items-center">
                                    <input type="text" wire:model="nuevoNif" placeholder="NIF/NIE" class="rounded border-gray-300 text-xs py-1 w-32">
                                    <button wire:click="agregarParticipante" class="px-2 py-1 rounded bg-indigo-50 text-indigo-700 text-xs hover:bg-indigo-100">+ Añadir participante</button>
                                </div>
                            @endunless
                        </div>
                        <div class="overflow-x-auto border border-gray-200 rounded-lg">
                            <table class="min-w-full divide-y divide-gray-200 text-xs">
                                <thead class="bg-gray-50 text-gray-500 uppercase">
                                    <tr>
                                        <th class="px-2 py-2 text-center" title="Solo los marcados van al XML y cuentan en los costes">Bonificar</th>
                                        <th class="px-2 py-2 text-left">Moodle</th>
                                        <th class="px-2 py-2 text-left">Participante</th>
                                        <th class="px-2 py-2 text-left">Doc.</th>
                                        <th class="px-2 py-2 text-left">Email</th>
                                        <th class="px-2 py-2 text-left">Teléfono</th>
                                        <th class="px-2 py-2 text-left">Categoría</th>
                                        <th class="px-2 py-2 text-left">Estudios</th>
                                        <th class="px-2 py-2 text-left">Diploma</th>
                                        <th class="px-2 py-2 text-left" title="ERTE · Discapacidad · Terrorismo · Violencia de género · Fijo discontinuo">Otros</th>
                                        <th class="px-2 py-2"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100">
                                    @foreach($participantes as $pid => $p)
                                        @php $e = $errP[$pid] ?? []; $rojo = fn($k) => isset($e[$k]) ? 'border-red-400 bg-red-50' : ''; @endphp
                                        <tr wire:key="p-{{ $pid }}" class="{{ ($p['bonificar'] ?? true) ? '' : 'bg-gray-50 opacity-60' }}">
                                            <td class="px-2 py-2 text-center">
                                                <input type="checkbox" wire:model.live="participantes.{{ $pid }}.bonificar" @disabled($bloqueado) class="rounded border-gray-300 text-indigo-600 w-4 h-4">
                                            </td>
                                            <td class="px-2 py-2 whitespace-nowrap">
                                                @php
                                                    $nota = $p['moodle_nota'] !== null ? number_format((float) $p['moodle_nota'], 0) . ' pts' : null;
                                                    $quiz = $p['moodle_cuestionario'] === null ? null : ($p['moodle_cuestionario'] ? 'cuestionario final ✓' : 'sin cuestionario final');
                                                    $infoMoodle = collect([$nota, $quiz, $p['moodle_fuente'] === 'reportes' ? 'según Reportes' : null])->filter()->implode(' · ');
                                                @endphp
                                                @if($p['moodle_estado'] === 'aprobado')
                                                    <span class="px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-700 font-medium">✓ Aprobado</span>
                                                @elseif($p['moodle_estado'] === 'no_aprobado')
                                                    <span class="px-1.5 py-0.5 rounded bg-red-100 text-red-700 font-medium">✗ No aprobado</span>
                                                @else
                                                    <span class="px-1.5 py-0.5 rounded bg-gray-100 text-gray-600" title="No se encontró su curso en Moodle">? Sin dato</span>
                                                @endif
                                                @if($infoMoodle)<div class="text-[10px] text-gray-500 mt-0.5">{{ $infoMoodle }}</div>@endif
                                            </td>
                                            <td class="px-2 py-2 min-w-[11rem]">
                                                <div class="font-medium text-gray-900">{{ $p['nombre'] ?: '—' }}</div>
                                                <input type="text" wire:model.blur="participantes.{{ $pid }}.nif" @disabled($bloqueado) class="{{ $input }} font-mono mt-1 {{ $rojo('nif') }}">
                                            </td>
                                            <td class="px-2 py-2 min-w-[6.5rem]">
                                                <select wire:model="participantes.{{ $pid }}.tipo_documento" @disabled($bloqueado) class="{{ $input }} min-w-[7.5rem]">
                                                    <option value="10">NIF</option><option value="60">NIE</option><option value="20">Pasaporte</option>
                                                </select>
                                            </td>
                                            <td class="px-2 py-2 min-w-[13rem]"><input type="email" wire:model.blur="participantes.{{ $pid }}.email" @disabled($bloqueado) class="{{ $input }} {{ $rojo('email') }}" title="{{ $e['email'] ?? '' }}"></td>
                                            <td class="px-2 py-2 min-w-[7rem]"><input type="text" wire:model.blur="participantes.{{ $pid }}.telefono" @disabled($bloqueado) class="{{ $input }} {{ $rojo('telefono') }}" title="{{ $e['telefono'] ?? '' }}"></td>
                                            <td class="px-2 py-2 min-w-[13rem]">
                                                <select wire:model="participantes.{{ $pid }}.categoria_profesional" @disabled($bloqueado) class="{{ $input }} min-w-[14rem] {{ $rojo('categoria_profesional') }}">
                                                    <option value="">—</option>
                                                    @foreach($categorias as $k => $v)<option value="{{ $k }}">{{ $k }} · {{ $v }}</option>@endforeach
                                                </select>
                                            </td>
                                            <td class="px-2 py-2 min-w-[13rem]">
                                                <select wire:model="participantes.{{ $pid }}.nivel_estudios" @disabled($bloqueado) class="{{ $input }} min-w-[14rem] {{ $rojo('nivel_estudios') }}">
                                                    <option value="">—</option>
                                                    @foreach($niveles as $k => $v)<option value="{{ $k }}">{{ $k }} · {{ $v }}</option>@endforeach
                                                </select>
                                            </td>
                                            <td class="px-2 py-2 min-w-[5rem]">
                                                <select wire:model="participantes.{{ $pid }}.diploma" @disabled($bloqueado) class="{{ $input }} min-w-[5.5rem]">
                                                    <option value="S">Sí</option><option value="N">No</option>
                                                </select>
                                            </td>
                                            <td class="px-2 py-2 whitespace-nowrap">
                                                @foreach(['erte' => 'ERTE', 'discapacidad' => 'Disc.', 'afectado_terrorismo' => 'Terr.', 'afectado_violencia_genero' => 'VG', 'fijo_discontinuo' => 'F.disc.'] as $campo => $et)
                                                    <label class="inline-flex items-center gap-0.5 mr-1"><input type="checkbox" wire:model="participantes.{{ $pid }}.{{ $campo }}" @disabled($bloqueado) class="rounded border-gray-300 text-indigo-600 w-3 h-3">{{ $et }}</label>
                                                @endforeach
                                            </td>
                                            <td class="px-2 py-2 text-right">
                                                @unless($bloqueado)
                                                    <button wire:click="quitarParticipante({{ $pid }})" wire:confirm="¿Quitar este participante del XML?" class="text-red-500 hover:text-red-700">✕</button>
                                                @endunless
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="text-[11px] text-gray-400 mt-1">Diploma «Sí» solo si el alumno aprobó en Moodle (nota ≥ 50 y cuestionario final); el resto sale «No». El tipo de documento se detecta solo: NIF (8 números + letra) o NIE (X/Y/Z + 7 números + letra). Los datos que faltan se completan aquí o en la ficha del alumno (y «Rehacer borrador»).</p>
                    </section>

                    {{-- Costes (mismo orden que la pantalla de FUNDAE) --}}
                    <section class="grid md:grid-cols-2 gap-6">
                        <div class="border border-gray-200 rounded-lg p-4 space-y-2 text-sm">
                            <h3 class="text-sm font-semibold text-gray-700 uppercase tracking-wide mb-2">Costes de formación</h3>
                            <div class="flex items-center justify-between gap-2">
                                <label class="text-gray-600">CIF empresa</label>
                                <input type="text" wire:model.blur="coste.cif" @disabled($bloqueado) class="w-40 rounded border-gray-300 text-sm py-1 font-mono text-right">
                            </div>
                            @foreach(['directos' => 'Costes directos', 'indirectos' => 'Costes indirectos', 'organizacion' => 'Costes organización'] as $campo => $label)
                                <div class="flex items-center justify-between gap-2">
                                    <label class="text-gray-600">{{ $label }}</label>
                                    <input type="number" step="0.01" min="0" wire:model.live.debounce.500ms="coste.{{ $campo }}" @disabled($bloqueado) class="w-40 rounded border-gray-300 text-sm py-1 text-right">
                                </div>
                            @endforeach
                            <div class="flex items-center justify-between border-t pt-2 font-semibold">
                                <span>Coste máximo bonificable</span><span>{{ number_format($totalBonificable, 2, ',', '.') }} €</span>
                            </div>
                            <p class="text-[11px] text-gray-400">Módulo: {{ config('fundae.modulo_teleformacion_hora') }} € × {{ $detalle->horas }} h × {{ count($participantes) ? collect($participantes)->where('bonificar', true)->count() : ($detalle->grupoFundae?->numero_participantes ?? 0) }} part. a bonificar + {{ config('fundae.porcentaje_organizacion') }} % organización, truncado al euro.</p>
                            @if($detalle->empresa)
                                <p class="text-xs text-gray-500">Crédito disponible de la empresa: <strong>{{ number_format($detalle->empresa->credito_disponible, 2, ',', '.') }} €</strong></p>
                            @endif
                        </div>

                        <div class="border border-gray-200 rounded-lg p-4 space-y-2 text-sm">
                            <h3 class="text-sm font-semibold text-gray-700 uppercase tracking-wide mb-2">Cofinanciación privada y bonificación mensual</h3>
                            <div class="flex items-center justify-between gap-2">
                                <label class="text-gray-600">% exigido a la empresa</label>
                                <input type="number" step="0.01" min="0" max="95" wire:model.blur="cofinanciacionPct" @disabled($bloqueado) class="w-28 rounded border-gray-300 text-sm py-1 text-right">
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <label class="text-gray-600">Costes salariales</label>
                                <input type="number" step="0.01" min="0" wire:model.live.debounce.500ms="coste.salariales" @disabled($bloqueado) class="w-40 rounded border-gray-300 text-sm py-1 text-right">
                            </div>
                            <div class="flex items-center justify-between font-semibold {{ $cofinanciacionPct > 0 && $pctCofin < $cofinanciacionPct ? 'text-red-600' : 'text-gray-900' }}">
                                <span>% cofinanciación sobre el coste total</span><span>{{ number_format($pctCofin, 2, ',', '.') }} %</span>
                            </div>
                            <div class="border-t pt-2 flex items-center justify-between gap-2">
                                <label class="text-gray-600">Mes de bonificación</label>
                                <select wire:model="coste.mes_periodo" @disabled($bloqueado) class="w-40 rounded border-gray-300 text-sm py-1">
                                    <option value="">—</option>
                                    @foreach($meses as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
                                </select>
                            </div>
                            <div class="flex items-center justify-between gap-2">
                                <label class="text-gray-600">Importe a bonificar</label>
                                <input type="number" step="0.01" min="0" wire:model.live.debounce.500ms="coste.importe_periodo" @disabled($bloqueado) class="w-40 rounded border-gray-300 text-sm py-1 text-right">
                            </div>
                        </div>
                    </section>
                </div>

                <div class="px-6 py-4 border-t border-gray-200 flex flex-wrap items-center justify-between gap-2 bg-gray-50 rounded-b-xl">
                    <div class="flex gap-2">
                        @unless($bloqueado)
                            <button wire:click="regenerar" wire:confirm="Se descartan los cambios del borrador y se vuelve a montar con los datos actuales del Panel. ¿Seguir?"
                                    class="px-3 py-2 rounded-lg text-sm text-gray-700 bg-white border border-gray-300 hover:bg-gray-100">Rehacer borrador</button>
                            <button wire:click="recalcularCostes" class="px-3 py-2 rounded-lg text-sm text-gray-700 bg-white border border-gray-300 hover:bg-gray-100">Recalcular costes</button>
                            <button wire:click="marcarNoBonificable" wire:confirm="El grupo saldrá de pendientes y no se generará su XML. Podrás reabrirlo desde la vista «No bonificables». ¿Seguir?"
                                    class="px-3 py-2 rounded-lg text-sm text-gray-600 bg-white border border-gray-300 hover:bg-gray-100">No bonificable</button>
                        @endunless
                    </div>
                    <div class="flex gap-2">
                        <button wire:click="cerrar" class="px-3 py-2 rounded-lg text-sm text-gray-600 hover:text-gray-900">Cerrar</button>
                        @unless($bloqueado)
                            <button wire:click="guardar" class="px-4 py-2 rounded-lg text-sm bg-white border border-indigo-300 text-indigo-700 hover:bg-indigo-50">Guardar borrador</button>
                            <button wire:click="generarXml" class="px-4 py-2 rounded-lg text-sm font-medium bg-emerald-600 text-white hover:bg-emerald-700">Guardar y generar XML</button>
                        @endunless
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
