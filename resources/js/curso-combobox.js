/**
 * Buscador de cursos con sugerencias (combobox). Vista: resources/views/components/curso-combobox.blade.php
 *
 * - Filtra sin tildes ni mayúsculas y con las palabras en cualquier orden.
 * - `model`: propiedad Livewire con el id del curso elegido.
 * - `textoModel` (opcional): propiedad Livewire que recibe el texto escrito.
 */
const normalizar = (s) =>
    Array.from(String(s ?? ''))
        .map((c) => (c.normalize('NFD').replace(/[̀-ͯ]/g, '') || c).charAt(0).toLowerCase())
        .join('');

const escapar = (s) =>
    String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

document.addEventListener('alpine:init', () => {
    window.Alpine.data('cursoCombobox', ({ opciones = [], model = 'curso', textoModel = null } = {}) => ({
        opciones: opciones.map((o) => ({ ...o, n: normalizar(o.nombre) })),
        seleccionado: '',
        query: '',
        abierto: false,
        activo: 0,

        init() {
            this.seleccionado = String(this.$wire.get(model) ?? '');
            if (textoModel) this.query = this.$wire.get(textoModel) ?? '';
            // Si Livewire cambia el valor (p. ej. "Limpiar filtros"), reflejarlo aquí
            this.$wire.$watch(model, (v) => { this.seleccionado = String(v ?? ''); });
            if (textoModel) this.$wire.$watch(textoModel, (v) => { if ((v ?? '') !== this.query) this.query = v ?? ''; });
        },

        palabras() {
            return normalizar(this.query).split(/\s+/).filter(Boolean);
        },
        coincidencias() {
            const p = this.palabras();
            if (!p.length) return [...this.opciones].sort((a, b) => b.total - a.total);
            return this.opciones.filter((o) => p.every((w) => o.n.includes(w)));
        },
        resultados() {
            return this.coincidencias().slice(0, 50);
        },
        get cursoElegido() {
            return this.opciones.find((o) => String(o.id) === this.seleccionado) ?? null;
        },
        get resumen() {
            if (!this.palabras().length) return 'Cursos con más alumnos';
            const n = this.coincidencias().length;
            return n === 1 ? '1 curso coincide' : `${n} cursos coinciden`;
        },

        /** Nombre con las palabras buscadas resaltadas (HTML escapado). */
        resaltar(o) {
            const chars = Array.from(o.nombre);
            const marca = new Array(chars.length).fill(false);
            for (const w of this.palabras()) {
                let i = o.n.indexOf(w);
                while (i !== -1) {
                    for (let k = i; k < i + w.length; k++) marca[k] = true;
                    i = o.n.indexOf(w, i + 1);
                }
            }
            let html = '';
            let dentro = false;
            chars.forEach((c, i) => {
                if (marca[i] && !dentro) { html += '<mark class="bg-yellow-200 text-gray-900 rounded px-0.5">'; dentro = true; }
                if (!marca[i] && dentro) { html += '</mark>'; dentro = false; }
                html += escapar(c);
            });
            return html + (dentro ? '</mark>' : '');
        },

        abrir() {
            this.abierto = true;
            this.activo = 0;
        },
        mover(d) {
            if (!this.abierto) return this.abrir();
            const n = this.resultados().length;
            if (!n) return;
            this.activo = (this.activo + d + n) % n;
            this.$nextTick(() => this.$refs.lista?.querySelector('[data-activo="true"]')?.scrollIntoView({ block: 'nearest' }));
        },
        elegir(o) {
            if (!o) return;
            this.query = '';
            this.abierto = false;
            this.seleccionado = String(o.id);
            if (textoModel) this.$wire.set(textoModel, '', false);
            this.$wire.set(model, String(o.id));
        },
        quitar() {
            this.seleccionado = '';
            this.$wire.set(model, '');
            this.$nextTick(() => this.$refs.input?.focus());
        },
        escribir() {
            this.abrir();
            if (textoModel) this.$wire.set(textoModel, this.query);
        },
        borrarTexto() {
            this.query = '';
            this.escribir();
            this.$refs.input?.focus();
        },
    }));
});
