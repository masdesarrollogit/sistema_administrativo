<?php

namespace App\Livewire\Webcurso;

use App\Models\InformeAlumnoMoodle as Informe;
use App\Services\Webcurso\InformeAlumnosSincronizador;
use App\Services\Webcurso\MoodleReportingService;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * Informes: alumnos de Moodle en curso (progreso) y finalizados (aprobado / no aprobado),
 * filtrables por empresa y descargables en Excel o en PDF por empresa.
 * Datos de la tabla informe_alumnos_moodle (webservice, ver InformeAlumnosSincronizador).
 */
class InformesIndex extends Component
{
    use WithPagination;

    /** Filtros de los KPIs además de los estados. */
    public const VISTAS = [
        'en_curso' => 'En curso',
        'nunca_entro' => 'En curso · nunca ha entrado',
        'finalizado' => 'Finalizados',
        'aprobado' => 'Finalizados · aprobados',
        'no_aprobado' => 'Finalizados · no aprobados',
        'sin_dato' => 'Finalizados · sin dato',
        'pendiente_inicio' => 'Pendiente de inicio',
        'sin_fechas' => 'Fechas desconocidas',
        'aulasystem' => 'Aulasystem (consultar allí)',
        'sin_empresa' => 'Sin empresa identificada',
        'sin_matricular' => 'Aparte: posibles sin matricular',
    ];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $vista = '';

    #[Url(except: '')]
    public string $empresa = '';

    #[Url(except: '')]
    public string $curso = '';

    #[Url(except: '')]
    public string $tutor = '';

    #[Url]
    public string $anio = '';

    public ?string $mensajeFlash = null;

    public bool $mensajeError = false;

    // Modal "Ver notas"
    public bool $mostrarNotas = false;

    public ?int $notasId = null;

    public array $notas = [];

    public ?string $notasError = null;

    public function mount(): void
    {
        if ($this->anio === '') {
            $this->anio = (string) now('Europe/Madrid')->year;
        }
    }

    public function updating($propiedad): void
    {
        if (in_array($propiedad, ['search', 'vista', 'empresa', 'curso', 'tutor', 'anio'], true)) {
            $this->resetPage();
        }
    }

    public function abrirVista(string $vista): void
    {
        $this->vista = $this->vista === $vista ? '' : $vista;
        $this->resetPage();
    }

    public function limpiarFiltros(): void
    {
        $this->reset(['search', 'vista', 'empresa', 'curso', 'tutor']);
        $this->anio = (string) now('Europe/Madrid')->year;
        $this->resetPage();
    }

    /** Sincroniza ahora: solo la empresa filtrada si tiene CIF (rápido), o todo. */
    public function actualizarAhora(): void
    {
        if (! config('informes_moodle.enabled')) {
            $this->flash('La sincronización de Informes está desactivada (INFORMES_MOODLE_ENABLED).', true);

            return;
        }

        @set_time_limit(0);
        $cif = $this->cifFiltrado();

        try {
            $s = app(InformeAlumnosSincronizador::class)->sincronizar((int) $this->anio, $cif);
            $this->flash(($cif ? "Empresa {$cif}: " : '')."{$s['guardadas']} matrículas actualizadas desde Moodle "
                ."({$s['en_curso']} en curso, {$s['finalizadas']} finalizadas)"
                .($s['aulasystem'] ? " y {$s['aulasystem']} de Aulasystem como referencia." : '.')
                .($s['grupos_con_faltas'] ? " Posibles sin matricular: {$s['alumnos_que_faltan']} en {$s['grupos_con_faltas']} grupos." : ''));
        } catch (Throwable $e) {
            report($e);
            $this->flash('No se pudo leer Moodle: '.$e->getMessage(), true);
        }
    }

    public function verNotas(int $id): void
    {
        $this->notasId = $id;
        $this->notas = [];
        $this->notasError = null;
        $this->mostrarNotas = true;

        $fila = Informe::find($id);
        if (! $fila || ! $fila->moodle_user_id || ! $fila->moodle_course_id) {
            return;
        }

        try {
            $r = app(MoodleReportingService::class)->getUserGrades($fila->moodle_user_id, $fila->moodle_course_id);
            $this->notas = $r['items'];
            if (! $r['items']) {
                $this->notasError = 'Moodle no devolvió notas para este alumno en este curso.';
            }
        } catch (Throwable $e) {
            $this->notasError = 'No se pudo leer Moodle: '.$e->getMessage();
        }
    }

    public function cerrarNotas(): void
    {
        $this->reset(['mostrarNotas', 'notasId', 'notas', 'notasError']);
    }

    // ─── Consultas ───

    /** Año + empresa + curso + tutor + búsqueda (los KPIs se calculan sobre esto). */
    protected function baseQuery(): Builder
    {
        $t = '%'.trim($this->search).'%';

        return Informe::query()
            ->delAnio((int) $this->anio)
            ->deEmpresa($this->empresa)
            ->when($this->curso !== '', fn ($q) => $q->where('moodle_course_id', (int) $this->curso))
            ->when($this->tutor !== '', fn ($q) => $q->where('tutor_nombre', $this->tutor))
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('nombre', 'like', $t)->orWhere('apellidos', 'like', $t)->orWhere('email', 'like', $t)
                ->orWhere('curso_nombre', 'like', $t)->orWhere('codigo_grupo', 'like', $t)
                ->orWhere('empresa_nombre', 'like', $t)->orWhere('empresa_cif', 'like', $t)));
    }

    /** Todas las vistas son de alumnos; solo «sin_matricular» es de grupos y va aparte. */
    public static function aplicarVista(Builder $q, string $vista): Builder
    {
        if ($vista === 'sin_matricular') {
            return $q->where('aviso_moodle', Informe::AVISO_SIN_MATRICULAR);
        }
        $q->alumnos();

        return match ($vista) {
            'en_curso' => $q->where('estado', Informe::ESTADO_EN_CURSO),
            'nunca_entro' => $q->nuncaEntro(),
            'finalizado' => $q->where('estado', Informe::ESTADO_FINALIZADO),
            'aprobado' => $q->where('estado', Informe::ESTADO_FINALIZADO)->where('resultado', Informe::RESULTADO_APROBADO),
            'no_aprobado' => $q->where('estado', Informe::ESTADO_FINALIZADO)->where('resultado', Informe::RESULTADO_NO_APROBADO),
            'sin_dato' => $q->where('estado', Informe::ESTADO_FINALIZADO)->where('plataforma', Informe::PLATAFORMA_MOODLE)->where(fn ($w) => $w->whereNull('resultado')->orWhere('resultado', Informe::RESULTADO_SIN_DATO)),
            'pendiente_inicio' => $q->where('estado', Informe::ESTADO_PENDIENTE),
            'sin_fechas' => $q->where('estado', Informe::ESTADO_SIN_FECHAS),
            'aulasystem' => $q->where('plataforma', Informe::PLATAFORMA_AULASYSTEM),
            'sin_empresa' => $q->deEmpresa('__sin__'),
            default => $q,
        };
    }

    protected function filteredQuery(): Builder
    {
        return static::aplicarVista($this->baseQuery(), $this->vista)
            ->orderByRaw("CASE estado WHEN 'en_curso' THEN 1 WHEN 'pendiente_inicio' THEN 2 WHEN 'finalizado' THEN 3 ELSE 4 END")
            ->orderBy('empresa_nombre')
            ->orderBy('apellidos')
            ->orderBy('nombre');
    }

    protected function cifFiltrado(): ?string
    {
        return ($this->empresa !== '' && $this->empresa !== '__sin__' && ! str_starts_with($this->empresa, 'n:'))
            ? $this->empresa : null;
    }

    /** El PDF es por empresa: solo con una empresa concreta filtrada. */
    protected function empresaPdf(): ?string
    {
        return ($this->empresa !== '' && $this->empresa !== '__sin__') ? $this->empresa : null;
    }

    /**
     * Qué lleva el PDF de la empresa filtrada (mismas reglas que InformesPdfController::empresa),
     * para enseñarlo en la tarjeta de descarga antes de pulsar.
     */
    protected function resumenPdfEmpresa(string $empresa): array
    {
        $todas = Informe::query()->delAnio((int) $this->anio)->deEmpresa($empresa);
        $filas = (clone $todas)->where('plataforma', Informe::PLATAFORMA_MOODLE)->whereNull('aviso_moodle')
            ->whereIn('estado', [Informe::ESTADO_EN_CURSO, Informe::ESTADO_FINALIZADO, Informe::ESTADO_PENDIENTE])
            ->get(['email', 'nombre', 'apellidos', 'nif', 'estado', 'resultado', 'empresa_nombre', 'empresa_cif']);
        $primera = $filas->first() ?? (clone $todas)->first(['empresa_nombre', 'empresa_cif']);
        $finalizados = $filas->where('estado', Informe::ESTADO_FINALIZADO);

        return [
            'nombre' => $primera?->empresa_nombre ?: (str_starts_with($empresa, 'n:') ? substr($empresa, 2) : $empresa),
            'cif' => $primera?->empresa_cif,
            'alumnos' => $filas->map(fn ($f) => mb_strtolower($f->email ?: $f->nif ?: trim("{$f->nombre} {$f->apellidos}")))->unique()->count(),
            'cursos' => $filas->count(),
            'en_curso' => $filas->whereIn('estado', [Informe::ESTADO_EN_CURSO, Informe::ESTADO_PENDIENTE])->count(),
            'finalizados' => $finalizados->count(),
            'aprobados' => $finalizados->where('resultado', Informe::RESULTADO_APROBADO)->count(),
            'no_aprobados' => $finalizados->where('resultado', Informe::RESULTADO_NO_APROBADO)->count(),
            // Aulasystem no sale en el PDF (no hay progreso que enseñar)
            'fuera' => (clone $todas)->alumnos()->where('plataforma', '!=', Informe::PLATAFORMA_MOODLE)->count(),
        ];
    }

    // ─── Descargas ───

    public function exportar()
    {
        $filas = $this->filteredQuery()->get();

        if ($this->vista === 'sin_matricular') {
            return $this->descargarExcel(
                ['Estado', 'Empresa', 'CIF', 'Acción/Grupo', 'Curso', 'Inicio', 'Fin', 'Participantes FUNDAE', 'En Moodle', 'Faltan', 'Encontrados', 'Nombres que faltan'],
                $filas->map(fn ($f) => [
                    $f->estado_label, $f->empresa_nombre, $f->empresa_cif, $f->codigo_grupo, $f->curso_nombre,
                    $f->fecha_inicio?->format('d/m/Y'), $f->fecha_fin?->format('d/m/Y'),
                    $f->num_participantes, (string) $f->num_en_moodle, $f->num_participantes - $f->num_en_moodle,
                    implode(', ', $f->aviso_detalle['encontrados'] ?? []),
                    implode(', ', $f->aviso_detalle['faltan'] ?? []) ?: $f->nombre,
                ]));
        }

        $cab = ['Plataforma', 'Estado', 'Resultado', 'Nombre', 'Apellidos', 'Email', 'Empresa', 'CIF', 'Tipo', 'Curso', 'Acción/Grupo',
            'Tutor', 'Inicio', 'Fin', 'Último acceso al curso', 'Progreso %', 'Nota', 'Cuestionario final',
            'Origen empresa', 'Origen fechas', 'Fuente del resultado', 'Actualizado'];

        return $this->descargarExcel($cab, $filas->map(fn ($f) => [
            $f->esAulasystem() ? 'Aulasystem (consultar allí)' : 'Moodle',
            $f->estado_label,
            $f->resultado_label,
            $f->nombre,
            $f->apellidos,
            $f->email,
            $f->empresa_nombre,
            $f->empresa_cif,
            $f->modalidad_label,
            $f->curso_nombre,
            $f->codigo_grupo,
            $f->tutor_nombre,
            $f->fecha_inicio?->format('d/m/Y'),
            $f->fecha_fin?->format('d/m/Y'),
            $f->sinDatosDeProgreso() ? '' : ($f->ultimo_acceso?->format('d/m/Y') ?? ($f->tieneActividad() ? 'Sin registro' : 'Nunca')),
            $f->progreso_pct,
            $f->nota_total,
            $f->cuestionario_final === null ? '' : ($f->cuestionario_final ? 'Sí' : 'No'),
            $f->empresa_origen,
            $f->fechas_origen,
            $f->resultado_fuente,
            $f->actualizado_en?->timezone('Europe/Madrid')->format('d/m/Y H:i'),
        ]));
    }

    protected function descargarExcel(array $cab, \Illuminate\Support\Collection $filas)
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Informe '.$this->anio);
        $sheet->fromArray($cab, null, 'A1');
        $ultima = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($cab));
        $sheet->getStyle("A1:{$ultima}1")->getFont()->setBold(true);
        $sheet->fromArray($filas->values()->all(), null, 'A2');
        for ($c = 1; $c <= count($cab); $c++) {
            $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
        }

        $nombre = 'informe-alumnos-'.$this->anio.($this->vista ? '-'.$this->vista : '').'-'.now()->format('Ymd_His').'.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, $nombre, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * Empresas presentes en el año, para el buscador (x-curso-combobox).
     *
     * @return array<int, array{id: string, nombre: string, total: int, tutor: ?string, categoria: ?string}>
     */
    protected function opcionesEmpresas(): array
    {
        $opciones = Informe::query()->alumnos()->delAnio((int) $this->anio)
            ->where(fn ($q) => $q->whereNotNull('empresa_cif')->orWhereNotNull('empresa_nombre'))
            ->selectRaw('empresa_cif, MAX(empresa_nombre) as nombre, COUNT(*) as total')
            ->groupBy('empresa_cif')
            ->get()
            ->flatMap(function ($e) {
                if ($e->empresa_cif) {
                    return [['id' => $e->empresa_cif, 'nombre' => ($e->nombre && $e->nombre !== $e->empresa_cif ? $e->nombre.' · ' : '').$e->empresa_cif,
                        'total' => (int) $e->total, 'tutor' => null, 'categoria' => null]];
                }

                // Sin CIF (particulares con empresa declarada): una opción por nombre
                return Informe::query()->alumnos()->delAnio((int) $this->anio)->whereNull('empresa_cif')->whereNotNull('empresa_nombre')
                    ->selectRaw('empresa_nombre, COUNT(*) as total')->groupBy('empresa_nombre')->get()
                    ->map(fn ($n) => ['id' => 'n:'.$n->empresa_nombre, 'nombre' => $n->empresa_nombre.' (sin CIF)',
                        'total' => (int) $n->total, 'tutor' => null, 'categoria' => null])->all();
            })
            ->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        $sinEmpresa = Informe::query()->alumnos()->delAnio((int) $this->anio)->deEmpresa('__sin__')->count();
        if ($sinEmpresa) {
            array_unshift($opciones, ['id' => '__sin__', 'nombre' => '— Sin empresa identificada', 'total' => $sinEmpresa, 'tutor' => null, 'categoria' => null]);
        }

        return $opciones;
    }

    /** @return array<int, array{id:int, nombre:string, total:int, tutor:?string, categoria:?string}> */
    protected function opcionesCursos(): array
    {
        return Informe::query()->delAnio((int) $this->anio)->deEmpresa($this->empresa)
            ->whereNotNull('moodle_course_id')
            ->selectRaw('moodle_course_id as id, MAX(curso_nombre) as nombre, COUNT(*) as total, MAX(tutor_nombre) as tutor')
            ->groupBy('moodle_course_id')->orderBy('nombre')->get()
            ->map(fn ($c) => ['id' => (int) $c->id, 'nombre' => (string) ($c->nombre ?: 'Curso #'.$c->id),
                'total' => (int) $c->total, 'tutor' => $c->tutor, 'categoria' => null])
            ->all();
    }

    protected function flash(string $mensaje, bool $error = false): void
    {
        $this->mensajeFlash = $mensaje;
        $this->mensajeError = $error;
    }

    public function render()
    {
        $base = $this->baseQuery();
        $kpis = [];
        foreach (array_keys(self::VISTAS) as $v) {
            $kpis[$v] = static::aplicarVista(clone $base, $v)->count();
        }
        $kpis['total'] = static::aplicarVista(clone $base, '')->count();
        $kpis['alumnos_que_faltan'] = (int) static::aplicarVista(clone $base, 'sin_matricular')
            ->sum(\Illuminate\Support\Facades\DB::raw('num_participantes - num_en_moodle'));
        $conResultado = $kpis['aprobado'] + $kpis['no_aprobado'];
        $kpis['pct_aprobados'] = $conResultado ? round($kpis['aprobado'] * 100 / $conResultado) : null;

        $anioActual = (int) now('Europe/Madrid')->year;
        $empresaPdf = $this->empresaPdf();

        return view('livewire.webcurso.informes-index', [
            'filas' => $this->filteredQuery()->paginate(25),
            'kpis' => $kpis,
            'vistas' => self::VISTAS,
            'opcionesEmpresas' => $this->opcionesEmpresas(),
            'opcionesCursos' => $this->opcionesCursos(),
            'tutores' => Informe::query()->delAnio((int) $this->anio)->whereNotNull('tutor_nombre')->distinct()->orderBy('tutor_nombre')->pluck('tutor_nombre'),
            'anios' => range($anioActual, $anioActual - 4),
            'ultimaSync' => Informe::ultimaActualizacion(),
            'syncActiva' => (bool) config('informes_moodle.enabled'),
            'urlPdf' => $empresaPdf ? route('webcurso.informes.pdf', ['empresa' => $empresaPdf, 'anio' => $this->anio]) : null,
            'pdfEmpresa' => $empresaPdf ? $this->resumenPdfEmpresa($empresaPdf) : null,
            'filaNotas' => $this->mostrarNotas && $this->notasId ? Informe::find($this->notasId) : null,
        ])->layout('layouts.app', ['title' => 'Informes']);
    }
}
