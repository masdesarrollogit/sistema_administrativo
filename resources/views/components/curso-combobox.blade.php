{{--
    Buscador de cursos con sugerencias (combobox). Lógica: resources/js/curso-combobox.js

    - Sin escribir: muestra los cursos con más alumnos.
    - Escribiendo: filtra al instante (sin tildes ni mayúsculas, palabras en cualquier orden) y resalta lo escrito.
    - Teclado: ↑ ↓ para moverse, Enter para elegir, Esc para cerrar.
    - Al elegir, el curso queda como etiqueta con ✕ y se guarda en la propiedad Livewire `model`.
    - `textoModel` (opcional): propiedad Livewire que recibe el texto escrito, para filtrar la tabla mientras se escribe.

    $opciones: [['id' => int, 'nombre' => string, 'total' => int, 'tutor' => ?string, 'categoria' => ?string], ...]
--}}
@props([
    'opciones' => [],
    'model' => 'curso',
    'textoModel' => null,
    'label' => 'Curso',
    'placeholder' => 'Escribe el nombre del curso…',
])

<div {{ $attributes->merge(['class' => 'relative']) }}
     wire:ignore
     x-data="cursoCombobox({ opciones: @js(array_values($opciones)), model: @js($model), textoModel: @js($textoModel) })"
     @click.outside="abierto = false"
     @keydown.escape="abierto = false">

    @if($label)
        <label class="block text-xs font-medium text-gray-600 mb-1">{{ $label }}</label>
    @endif

    {{-- Curso elegido: etiqueta con ✕ --}}
    <div x-show="seleccionado !== ''" x-cloak
         class="flex items-center justify-between gap-2 w-full min-h-[38px] rounded-lg border border-indigo-300 bg-indigo-50 px-3 py-1.5">
        <div class="min-w-0">
            <p class="text-sm font-medium text-indigo-900 truncate"
               x-text="cursoElegido ? cursoElegido.nombre : ('Curso #' + seleccionado)"
               :title="cursoElegido ? cursoElegido.nombre : ''"></p>
            <p class="text-[11px] text-indigo-600 truncate" x-show="cursoElegido"
               x-text="cursoElegido ? (cursoElegido.total + (cursoElegido.total === 1 ? ' alumno' : ' alumnos') + (cursoElegido.tutor ? ' · ' + cursoElegido.tutor : '')) : ''"></p>
        </div>
        <button type="button" @click="quitar()"
                class="flex-shrink-0 rounded-full p-1 text-indigo-500 hover:bg-indigo-100 hover:text-indigo-800"
                title="Quitar curso" aria-label="Quitar curso">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
        </button>
    </div>

    {{-- Buscador --}}
    <div x-show="seleccionado === ''" class="relative">
        <svg class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z"></path></svg>
        <input type="text" x-ref="input" x-model="query" autocomplete="off"
               placeholder="{{ $placeholder }}"
               role="combobox" aria-autocomplete="list" :aria-expanded="abierto"
               @focus="abrir()" @click="abrir()"
               @input.debounce.350ms="escribir()"
               @keydown.arrow-down.prevent="mover(1)"
               @keydown.arrow-up.prevent="mover(-1)"
               @keydown.enter.prevent="elegir(resultados()[activo])"
               class="w-full rounded-lg border-gray-300 pl-9 pr-8 text-sm focus:border-indigo-500 focus:ring-indigo-500">
        <button type="button" x-show="query" x-cloak @click="borrarTexto()"
                class="absolute right-2 top-1/2 -translate-y-1/2 rounded-full p-1 text-gray-400 hover:text-gray-600" aria-label="Borrar texto">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
        </button>

        {{-- Sugerencias --}}
        <div x-show="abierto" x-cloak x-transition.opacity.duration.100ms
             class="absolute z-30 mt-1 w-full min-w-[20rem] rounded-xl border border-gray-200 bg-white shadow-lg overflow-hidden">
            <div class="flex items-center justify-between gap-2 px-3 py-2 border-b border-gray-100 bg-gray-50">
                <span class="text-[11px] font-semibold uppercase tracking-wide text-gray-500" x-text="resumen"></span>
                <span class="hidden sm:inline text-[11px] text-gray-400">↑ ↓ moverte · Enter elegir</span>
            </div>
            <ul x-ref="lista" role="listbox" class="max-h-80 overflow-y-auto py-1">
                <template x-for="(o, i) in resultados()" :key="o.id">
                    <li role="option" :aria-selected="i === activo" :data-activo="i === activo"
                        @mouseenter="activo = i" @mousedown.prevent="elegir(o)"
                        class="cursor-pointer px-3 py-2 flex items-start justify-between gap-3"
                        :class="i === activo ? 'bg-indigo-50' : ''">
                        <div class="min-w-0">
                            <p class="text-sm text-gray-900 leading-snug" x-html="resaltar(o)"></p>
                            <p class="text-[11px] text-gray-500 truncate"
                               x-text="[o.tutor, o.categoria].filter(Boolean).join(' · ')"></p>
                        </div>
                        <span class="flex-shrink-0 mt-0.5 rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-semibold text-gray-600"
                              x-text="o.total + (o.total === 1 ? ' alumno' : ' alumnos')"></span>
                    </li>
                </template>
                <li x-show="!resultados().length" class="px-3 py-6 text-center text-sm text-gray-500">
                    Ningún curso coincide con «<span x-text="query"></span>».
                </li>
            </ul>
        </div>
    </div>
</div>
