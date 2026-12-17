<?php

namespace App\Livewire\Webcurso;

use App\Models\FinalizacionGrupo;
use App\Models\FinalizacionGrupoParticipante;
use App\Models\Grupo;
use App\Services\Webcurso\FinalizacionGrupoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Bonificaciones — comunicacion de Finalizacion de Grupo a FUNDAE.
 *
 * Bandeja de grupos FUNDAE (XLS importado) en estado Valido que ya terminaron.
 * Por cada uno se prepara un borrador con participantes y costes, se revisa y se
 * genera el XML de Finalizacion (validado contra el XSD) para la carga masiva.
 */
class BonificacionesIndex extends Component
{
    use WithPagination;

    #[Url(except: 'pendientes')]
    public string $vista = 'pendientes';   // pendientes | generados | comunicados | todos

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $mesFin = '';            // YYYY-MM

    #[Url(except: '')]
    public string $fechaFin = '';          // YYYY-MM-DD: un día concreto de fin

    #[Url(except: '')]
    public string $semaforo = '';          // sin_preparar | rojo | ambar | verde

    /** @var array<int, string> ids de FinalizacionGrupo seleccionados para el lote */
    public array $seleccion = [];

    // --- Modal de detalle ---
    public ?int $finalizacionId = null;
    public array $participantes = [];
    public array $coste = [];
    public float $cofinanciacionPct = 0;
    public string $nuevoNif = '';
    public array $validacion = ['errores' => [], 'avisos' => [], 'participantes' => []];

    public function mount(): void
    {
        $this->sincronizarComunicados();
    }

    public function updating($propiedad): void
    {
        if (in_array($propiedad, ['vista', 'search', 'mesFin', 'fechaFin', 'semaforo'], true)) {
            $this->resetPage();
            $this->seleccion = [];
        }
    }

    /** Atajo: grupos que terminan hoy (fecha de España). */
    public function finHoy(): void
    {
        $this->fechaFin = app(FinalizacionGrupoService::class)->hoy()->toDateString();
        $this->mesFin = '';
        $this->resetPage();
        $this->seleccion = [];
    }

    public function limpiarFiltros(): void
    {
        $this->reset(['search', 'mesFin', 'fechaFin', 'semaforo', 'seleccion']);
        $this->resetPage();
    }

    /**
     * Los grupos que ya figuran como Finalizado en el XLS de FUNDAE se dan por comunicados.
     */
    protected function sincronizarComunicados(): void
    {
        FinalizacionGrupo::query()
            ->whereIn('estado', [FinalizacionGrupo::ESTADO_BORRADOR, FinalizacionGrupo::ESTADO_GENERADO])
            ->where(fn ($w) => $w->whereIn('grupo_fundae_id', Grupo::where('estado', 'Finalizado')->select('grupo_id'))
                ->orWhereIn('grupo_fundae_id', app(FinalizacionGrupoService::class)->gruposYaBonificados()))
            ->update(['estado' => FinalizacionGrupo::ESTADO_COMUNICADO, 'comunicado_en' => now()]);
    }

    /* ------------------------------------------------------------------
     | Acciones de la bandeja
     * ------------------------------------------------------------------ */

    public function preparar(int $grupoId, bool $abrir = true): void
    {
        $grupo = Grupo::findOrFail($grupoId);
        $fin = app(FinalizacionGrupoService::class)->prepararBorrador($grupo);

        if ($abrir) {
            $this->abrir($fin->id);
        }
    }

    public function prepararPendientes(): void
    {
        $servicio = app(FinalizacionGrupoService::class);
        $grupos = $servicio->queryPendientes()
            ->whereNotIn('grupo_id', FinalizacionGrupo::select('grupo_fundae_id'))
            ->limit(200)
            ->get();

        foreach ($grupos as $grupo) {
            $servicio->prepararBorrador($grupo);
        }

        session()->flash('ok', "Borradores preparados: {$grupos->count()}.");
    }

    public function marcarComunicado(int $finalizacionId): void
    {
        app(FinalizacionGrupoService::class)->marcarComunicado(FinalizacionGrupo::findOrFail($finalizacionId));
        session()->flash('ok', 'Grupo marcado como comunicado a FUNDAE.');
    }

    public function generarLote()
    {
        $ids = array_filter(array_map('intval', $this->seleccion));
        if (! $ids) {
            session()->flash('error', 'Selecciona al menos un grupo.');

            return null;
        }

        return $this->descargarGenerado(FinalizacionGrupo::whereIn('id', $ids)->get());
    }

    public function descargarXml(int $finalizacionId)
    {
        $fin = FinalizacionGrupo::findOrFail($finalizacionId);
        if (! $fin->xml_path || ! Storage::disk('local')->exists($fin->xml_path)) {
            session()->flash('error', 'El XML ya no está en el servidor; vuelve a generarlo.');

            return null;
        }

        return Storage::disk('local')->download($fin->xml_path, basename($fin->xml_path), ['Content-Type' => 'application/xml']);
    }

    protected function descargarGenerado($finalizaciones)
    {
        try {
            $r = app(FinalizacionGrupoService::class)->generar($finalizaciones, auth()->id());
        } catch (\Throwable $e) {
            session()->flash('error', $e->getMessage());

            return null;
        }

        $this->seleccion = [];
        session()->flash('ok', "XML generado: {$r['nombre']}. Súbelo en Lanzadera → carga masiva de Finalización de grupo.");

        return response()->streamDownload(fn () => print($r['xml']), $r['nombre'], ['Content-Type' => 'application/xml']);
    }

    /* ------------------------------------------------------------------
     | Modal de detalle
     * ------------------------------------------------------------------ */

    public function abrir(int $finalizacionId): void
    {
        $fin = FinalizacionGrupo::with(['participantes', 'costes'])->findOrFail($finalizacionId);
        $this->finalizacionId = $fin->id;
        $this->nuevoNif = '';
        $this->cargarFormulario($fin);
        $this->validacion = app(FinalizacionGrupoService::class)->recalcularSemaforo($fin);
    }

    public function cerrar(): void
    {
        $this->reset(['finalizacionId', 'participantes', 'coste', 'nuevoNif', 'cofinanciacionPct']);
        $this->validacion = ['errores' => [], 'avisos' => [], 'participantes' => []];
    }

    protected function cargarFormulario(FinalizacionGrupo $fin): void
    {
        $this->cofinanciacionPct = (float) $fin->cofinanciacion_exigida_pct;
        $this->participantes = $fin->participantes->mapWithKeys(fn ($p) => [$p->id => [
            'nombre' => $p->nombre,
            'nif' => $p->nif,
            'tipo_documento' => (string) $this->tipoDocumentoDe($p->nif, $p->tipo_documento),
            'email' => $p->email,
            'telefono' => $p->telefono,
            'categoria_profesional' => $p->categoria_profesional,
            'nivel_estudios' => $p->nivel_estudios,
            'diploma' => $p->diploma === 'S' ? 'S' : 'N',
            'erte' => $p->erte,
            'discapacidad' => $p->discapacidad,
            'afectado_terrorismo' => $p->afectado_terrorismo,
            'afectado_violencia_genero' => $p->afectado_violencia_genero,
            'fijo_discontinuo' => $p->fijo_discontinuo,
            'origen' => $p->origen,
            'bonificar' => (bool) $p->bonificar,
            'moodle_estado' => $p->moodle_estado,
            'moodle_nota' => $p->moodle_nota,
            'moodle_cuestionario' => $p->moodle_cuestionario,
            'moodle_fuente' => $p->moodle_fuente,
        ]])->all();

        $c = $fin->costes->first();
        $this->coste = [
            'cif' => $c?->cif ?? $fin->cif,
            'directos' => (float) ($c?->directos ?? 0),
            'indirectos' => (float) ($c?->indirectos ?? 0),
            'organizacion' => (float) ($c?->organizacion ?? 0),
            'salariales' => (float) ($c?->salariales ?? 0),
            'mes_periodo' => $c?->mes_periodo,
            'importe_periodo' => (float) ($c?->importe_periodo ?? 0),
        ];
    }

    protected function finalizacionEditable(): FinalizacionGrupo
    {
        $fin = FinalizacionGrupo::findOrFail($this->finalizacionId);
        if ($fin->estado === FinalizacionGrupo::ESTADO_COMUNICADO) {
            throw new \RuntimeException('Este grupo ya está comunicado a FUNDAE: no se puede modificar.');
        }

        return $fin;
    }

    public function guardar(bool $silencioso = false): void
    {
        $fin = $this->finalizacionEditable();
        $servicio = app(FinalizacionGrupoService::class);

        DB::transaction(function () use ($fin, $servicio) {
            foreach ($this->participantes as $id => $p) {
                $nif = $servicio->normalizarNif($p['nif'] ?? '');
                FinalizacionGrupoParticipante::where('finalizacion_grupo_id', $fin->id)->whereKey($id)->update([
                    'nif' => $nif,
                    'tipo_documento' => $this->tipoDocumentoDe($nif, $p['tipo_documento'] ?? null),
                    'email' => trim((string) ($p['email'] ?? '')) ?: null,
                    'telefono' => $servicio->normalizarTelefono($p['telefono'] ?? null),
                    'categoria_profesional' => ($p['categoria_profesional'] ?? '') !== '' ? (int) $p['categoria_profesional'] : null,
                    'nivel_estudios' => ($p['nivel_estudios'] ?? '') !== '' ? (int) $p['nivel_estudios'] : null,
                    'diploma' => ($p['diploma'] ?? 'N') === 'S' ? 'S' : 'N',
                    'erte' => (bool) ($p['erte'] ?? false),
                    'discapacidad' => (bool) ($p['discapacidad'] ?? false),
                    'afectado_terrorismo' => (bool) ($p['afectado_terrorismo'] ?? false),
                    'afectado_violencia_genero' => (bool) ($p['afectado_violencia_genero'] ?? false),
                    'fijo_discontinuo' => (bool) ($p['fijo_discontinuo'] ?? false),
                    'bonificar' => (bool) ($p['bonificar'] ?? true),
                ]);
            }

            $fin->update(['cofinanciacion_exigida_pct' => (float) $this->cofinanciacionPct, 'estado' => FinalizacionGrupo::ESTADO_BORRADOR]);

            $fin->costes()->delete();
            $fin->costes()->create([
                'cif' => strtoupper(trim((string) ($this->coste['cif'] ?? ''))),
                'directos' => (float) ($this->coste['directos'] ?? 0),
                'indirectos' => (float) ($this->coste['indirectos'] ?? 0),
                'organizacion' => (float) ($this->coste['organizacion'] ?? 0),
                'salariales' => (float) ($this->coste['salariales'] ?? 0),
                'mes_periodo' => ($this->coste['mes_periodo'] ?? '') !== '' ? (int) $this->coste['mes_periodo'] : null,
                'importe_periodo' => (float) ($this->coste['importe_periodo'] ?? 0),
            ]);
        });

        $fin->refresh()->load(['participantes', 'costes']);
        $this->cargarFormulario($fin);
        $this->validacion = $servicio->recalcularSemaforo($fin);

        if (! $silencioso) {
            session()->flash('ok-modal', 'Borrador guardado.');
        }
    }

    /** Vuelve a proponer los costes según horas, participantes y cofinanciación. */
    public function recalcularCostes(bool $silencioso = false): void
    {
        $this->guardar(true);
        $fin = FinalizacionGrupo::findOrFail($this->finalizacionId);
        $propuesta = app(FinalizacionGrupoService::class)->costesPropuestos($fin);
        $propuesta['cif'] = $this->coste['cif'] ?: $propuesta['cif'];
        $this->coste = $propuesta;
        $this->guardar(true);

        if (! $silencioso) {
            session()->flash('ok-modal', 'Costes recalculados con el módulo económico.');
        }
    }

    /** Descarta el borrador y lo vuelve a montar con los datos actuales del Panel. */
    public function regenerar(): void
    {
        $fin = $this->finalizacionEditable();
        $grupo = Grupo::where('grupo_id', $fin->grupo_fundae_id)->first();
        if (! $grupo) {
            session()->flash('error-modal', 'El grupo ya no está en la tabla importada de FUNDAE.');

            return;
        }
        $fin->update(['estado' => FinalizacionGrupo::ESTADO_BORRADOR]);
        $fin = app(FinalizacionGrupoService::class)->prepararBorrador($grupo, true);
        $this->abrir($fin->id);
        session()->flash('ok-modal', 'Borrador rehecho con los datos actuales del Panel.');
    }

    public function agregarParticipante(): void
    {
        $fin = $this->finalizacionEditable();
        $servicio = app(FinalizacionGrupoService::class);
        $nif = $servicio->normalizarNif($this->nuevoNif);

        if (! preg_match(FinalizacionGrupoService::RE_NIF, $nif)) {
            session()->flash('error-modal', 'NIF no válido.');

            return;
        }
        if ($fin->participantes()->where('nif', $nif)->exists()) {
            session()->flash('error-modal', 'Ese participante ya está en el grupo.');

            return;
        }

        $this->guardar(true);
        $fin->participantes()->create($servicio->datosParticipanteManual($nif, $fin));
        $this->nuevoNif = '';
        $this->abrir($fin->id);
        $this->recalcularCostes(true);   // el módulo depende del nº de participantes
        session()->flash('ok-modal', 'Participante añadido y costes recalculados.');
    }

    public function quitarParticipante(int $participanteId): void
    {
        $fin = $this->finalizacionEditable();
        $this->guardar(true);
        $fin->participantes()->whereKey($participanteId)->delete();
        $this->abrir($fin->id);
        $this->recalcularCostes(true);
        session()->flash('ok-modal', 'Participante quitado y costes recalculados.');
    }

    /** Al marcar/desmarcar "Bonificar" cambian los participantes que cuentan: se recalculan los costes. */
    /**
     * Tipo de documento según el formato: NIF (8 números + letra) → 10, NIE (X/Y/Z + 7 números + letra) → 60.
     * Si no tiene ninguno de los dos formatos se respeta lo elegido a mano (pasaporte = 20).
     */
    protected function tipoDocumentoDe(?string $nif, $actual): int
    {
        $tipo = app(FinalizacionGrupoService::class)->tipoDocumento((string) $nif);

        return $tipo !== 20 ? $tipo : ((int) $actual ?: 20);
    }

    public function updatedParticipantes($valor, $clave): void
    {
        // Al teclear el documento se detecta solo si es NIF o NIE
        if (str_ends_with((string) $clave, '.nif')) {
            $id = explode('.', (string) $clave)[0];
            if (isset($this->participantes[$id])) {
                $this->participantes[$id]['tipo_documento'] = (string) $this->tipoDocumentoDe($valor, $this->participantes[$id]['tipo_documento'] ?? null);
            }
        }

        if (str_ends_with((string) $clave, '.bonificar') && $this->finalizacionId) {
            $this->recalcularCostes(true);
            session()->flash('ok-modal', 'Participantes a bonificar actualizados y costes recalculados.');
        }
    }

    /** Ningún participante se bonifica: el grupo sale de pendientes (se puede reabrir). */
    public function marcarNoBonificable(): void
    {
        $fin = $this->finalizacionEditable();
        $this->guardar(true);
        $fin->update(['estado' => FinalizacionGrupo::ESTADO_NO_BONIFICABLE]);
        $this->cerrar();
        session()->flash('ok', "Grupo {$fin->codigo} marcado como no bonificable. Está en la vista «No bonificables».");
    }

    public function reabrir(int $finalizacionId): void
    {
        FinalizacionGrupo::whereKey($finalizacionId)
            ->where('estado', FinalizacionGrupo::ESTADO_NO_BONIFICABLE)
            ->update(['estado' => FinalizacionGrupo::ESTADO_BORRADOR]);
        $this->abrir($finalizacionId);
    }

    public function generarXml()
    {
        $this->guardar(true);
        if ($this->validacion['errores']) {
            session()->flash('error-modal', 'Corrige los errores marcados en rojo antes de generar el XML.');

            return null;
        }

        $respuesta = $this->descargarGenerado(FinalizacionGrupo::whereKey($this->finalizacionId)->get());
        $this->cerrar();

        return $respuesta;
    }

    /* ------------------------------------------------------------------
     | Render
     * ------------------------------------------------------------------ */

    public function render(FinalizacionGrupoService $servicio)
    {
        $hoy = $servicio->hoy()->toDateString();   // hora de España
        $fechaFin = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->fechaFin) ? $this->fechaFin : null;

        $q = Grupo::query()
            ->leftJoin('finalizaciones_grupo as f', 'f.grupo_fundae_id', '=', 'grupos.grupo_id')
            ->leftJoin('empresas as e', 'e.cif', '=', 'grupos.cif')
            ->select('grupos.*', 'f.id as fin_id', 'f.estado as fin_estado', 'f.errores_count', 'f.avisos_count',
                'f.xml_path', 'f.generado_en', 'e.razon_social', 'e.credito_disponible', 'e.cofinanciacion_privada_exigido')
            ->selectSub(
                DB::table('finalizacion_grupo_costes as c')
                    ->whereColumn('c.finalizacion_grupo_id', 'f.id')
                    ->selectRaw('SUM(c.importe_periodo)'),
                'importe_bonificacion'
            )
            ->selectSub(DB::table('finalizacion_grupo_participantes as p')->whereColumn('p.finalizacion_grupo_id', 'f.id')->selectRaw('COUNT(*)'), 'n_participantes')
            ->selectSub(DB::table('finalizacion_grupo_participantes as p')->whereColumn('p.finalizacion_grupo_id', 'f.id')
                ->where('p.moodle_estado', 'aprobado')->selectRaw('COUNT(*)'), 'n_aprobados')
            ->selectSub(DB::table('finalizacion_grupo_participantes as p')->whereColumn('p.finalizacion_grupo_id', 'f.id')
                ->where('p.moodle_estado', 'no_aprobado')->selectRaw('COUNT(*)'), 'n_no_aprobados')
            ->selectSub(DB::table('finalizacion_grupo_participantes as p')->whereColumn('p.finalizacion_grupo_id', 'f.id')
                ->where('p.bonificar', true)->selectRaw('COUNT(*)'), 'n_bonificar');

        match ($this->vista) {
            'generados'   => $q->where('f.estado', FinalizacionGrupo::ESTADO_GENERADO),
            'comunicados' => $q->where(fn ($w) => $w->where('f.estado', FinalizacionGrupo::ESTADO_COMUNICADO)->orWhere('grupos.estado', 'Finalizado')
                                ->orWhereIn('grupos.grupo_id', $servicio->gruposYaBonificados())),
            'no_bonificables' => $q->where('f.estado', FinalizacionGrupo::ESTADO_NO_BONIFICABLE),
            'todos'       => $q->whereIn('grupos.estado', ['Válido', 'Finalizado']),
            // Con una fecha concreta se incluyen también los que terminan hoy (aún no han pasado del todo)
            default       => $q->where('grupos.estado', 'Válido')->whereDate('grupos.fin', $fechaFin ? '<=' : '<', $hoy)
                                ->whereDate('grupos.fin', '>=', $servicio->inicioEjercicio()->toDateString())
                                ->whereNotIn('grupos.grupo_id', $servicio->gruposYaBonificados())
                                ->where(fn ($w) => $w->whereNull('f.estado')->orWhere('f.estado', FinalizacionGrupo::ESTADO_BORRADOR)),
        };

        if (preg_match('#^\s*(\d+)\s*/\s*(\d+)\s*$#', $this->search, $m)) {
            // "241/3" → acción y grupo exactos
            $q->where('grupos.codigo_grupo_accion_formativa', $m[1])->where('grupos.codigo_grupo', $m[2]);
        } elseif ($this->search !== '') {
            $s = '%' . $this->search . '%';
            $q->where(function ($w) use ($s) {
                $w->where('grupos.denominacion', 'like', $s)
                    ->orWhere('grupos.cif', 'like', $s)
                    ->orWhere('grupos.grupo_id', 'like', $s)
                    ->orWhere('e.razon_social', 'like', $s);
            });
        }

        if (preg_match('/^\d{4}-\d{2}$/', $this->mesFin)) {
            [$y, $m] = explode('-', $this->mesFin);
            $q->whereYear('grupos.fin', (int) $y)->whereMonth('grupos.fin', (int) $m);
        }

        if ($fechaFin) {
            $q->whereDate('grupos.fin', $fechaFin);
        }

        match ($this->semaforo) {
            'sin_preparar' => $q->whereNull('f.id'),
            'rojo'         => $q->where('f.errores_count', '>', 0),
            'ambar'        => $q->where('f.errores_count', 0)->where('f.avisos_count', '>', 0),
            'verde'        => $q->where('f.errores_count', 0)->where('f.avisos_count', 0)->whereNotNull('f.id'),
            default        => null,
        };

        $grupos = $q->orderBy('grupos.fin')->orderBy('grupos.id')->paginate(25);

        $pendientesBase = $servicio->queryPendientes()
            ->leftJoin('finalizaciones_grupo as f', 'f.grupo_fundae_id', '=', 'grupos.grupo_id')
            ->where(fn ($w) => $w->whereNull('f.estado')->orWhere('f.estado', FinalizacionGrupo::ESTADO_BORRADOR));

        $kpis = [
            'pendientes'   => (clone $pendientesBase)->count(),
            'sin_preparar' => (clone $pendientesBase)->whereNull('f.id')->count(),
            'con_errores'  => (clone $pendientesBase)->where('f.errores_count', '>', 0)->count(),
            'listos'       => (clone $pendientesBase)->whereNotNull('f.id')->where('f.errores_count', 0)->count(),
            'generados'    => FinalizacionGrupo::where('estado', FinalizacionGrupo::ESTADO_GENERADO)->count(),
            'no_bonificables' => FinalizacionGrupo::where('estado', FinalizacionGrupo::ESTADO_NO_BONIFICABLE)->count(),
            'finalizados'  => Grupo::finalizados()->count(),
            'importe'      => (float) DB::table('finalizacion_grupo_costes as c')
                ->join('finalizaciones_grupo as f', 'f.id', '=', 'c.finalizacion_grupo_id')
                ->whereIn('f.estado', [FinalizacionGrupo::ESTADO_BORRADOR, FinalizacionGrupo::ESTADO_GENERADO])
                ->sum('c.importe_periodo'),
        ];

        $detalle = $this->finalizacionId
            ? FinalizacionGrupo::with(['empresa', 'grupoFundae', 'grupoFormativo'])->find($this->finalizacionId)
            : null;

        return view('livewire.webcurso.bonificaciones-index', [
            'grupos' => $grupos,
            'kpis' => $kpis,
            'detalle' => $detalle,
            'categorias' => [1 => 'Directivo', 2 => 'Mando intermedio', 3 => 'Técnico', 4 => 'Trabajador cualificado', 5 => 'Baja cualificación'],
            'niveles' => [
                1 => 'Menos que primaria', 2 => 'Primaria', 3 => 'ESO / EGB', 4 => 'Bachillerato / FP medio',
                5 => 'Cert. prof. nivel 3', 6 => 'FP superior', 7 => 'Diplomatura / Grado',
                8 => 'Licenciatura / Máster', 9 => 'Doctorado', 10 => 'Otras',
            ],
            'meses' => [1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio',
                7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'],
        ])->layout('layouts.app', ['title' => 'Bonificaciones']);
    }
}
