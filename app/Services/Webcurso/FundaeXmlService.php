<?php

namespace App\Services\Webcurso;

use App\Models\AccionFormativa;
use App\Models\FinalizacionGrupo;
use App\Models\GrupoFormativo;
use SimpleXMLElement;

class FundaeXmlService
{
    protected array $centro;

    public function __construct()
    {
        $this->centro = config('webcurso.centro');
    }

    /**
     * Los grupos de gestión externa los comunica la empresa cliente en SU aplicativo
     * FUNDAE: nunca deben acabar en un XML nuestro.
     *
     * @param  \Illuminate\Support\Collection<int, GrupoFormativo>  $grupos
     */
    protected function rechazarGruposExternos($grupos): void
    {
        $externos = $grupos->where('gestion_externa', true);

        if ($externos->isNotEmpty()) {
            throw new \InvalidArgumentException(
                'Los grupos de gestión externa no se comunican a nuestra FUNDAE (ids: '
                . $externos->pluck('id')->implode(', ') . ').'
            );
        }
    }

    /**
     * Generar XML de Acciones Formativas (AF) para carga masiva en FUNDAE.
     */
    public function generarXmlAccionesFormativas(array $accionIds): string
    {
        $acciones = AccionFormativa::whereIn('id', $accionIds)->orderBy('numero_accion')->get();
        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><AccionesFormativas/>');

        foreach ($acciones as $accion) {
            $af = $xml->addChild('AccionFormativa');
            $af->addChild('codAccion', $accion->numero_accion);
            $af->addChild('nombreAccion', $this->xmlSafe($accion->denominacion));
            $af->addChild('codGrupoAccion', $accion->cod_grupo_accion ?? '068-06');
            $af->addChild('codAreaProfesional', $accion->codigo_actividad ?? 'ADGG');

            $modalidad = $af->addChild('modalidadTeleformacion');
            $modalidad->addChild('horasTe', $accion->horas);

            if ($accion->nif_proveedor_plataforma) {
                $af->addChild('cifPlataforma', $accion->nif_proveedor_plataforma);
            }

            $plataforma = $accion->codigo_plataforma;
            if ($plataforma === 'm') {
                $af->addChild('razonSocialPlataforma', 'MARKETING SOFTWARE 2012');
                $af->addChild('uri', 'aula.1curso.com');
                $af->addChild('usuario', 'supervisortripartita@webcurso.es');
                $af->addChild('password', $accion->clave_acceso ?? 'Tr1part1ta4444*');
            } elseif ($plataforma === 'a') {
                $af->addChild('razonSocialPlataforma', 'System Centros de Formacion, S.L.');
                $af->addChild('uri', 'www.plataformateleformacion.com');
                $af->addChild('usuario', $accion->usuario_supervision ?? 'Smarkesoft');
                $af->addChild('password', $accion->clave_acceso ?? 'SuperMarket4444');
            }

            $af->addChild('objetivos', $this->xmlSafe($accion->objetivos ?? 'Objetivos del curso'));
            $af->addChild('contenidos', $this->xmlSafe($accion->contenidos ?? 'Contenidos del curso'));
        }

        return $this->formatXml($xml);
    }

    /**
     * Generar XML de Inicio de Grupo Formativo (IGF).
     * Sigue el patron del XML real de WebCurso (INICIO_GRUPO_BUENO_2026_david.xml).
     */
    public function generarXmlInicioGrupo(array $grupoIds): string
    {
        $grupos = GrupoFormativo::whereIn('id', $grupoIds)
            ->with(['alumnos', 'accionFormativa', 'tutor', 'empresa'])
            ->get();

        $this->rechazarGruposExternos($grupos);

        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><grupos/>');

        foreach ($grupos as $grupoFormativo) {
            $accion = $grupoFormativo->accionFormativa;
            $tutor = $grupoFormativo->tutor;
            $empresa = $grupoFormativo->empresa;

            $grupo = $xml->addChild('grupo');
            $grupo->addChild('idAccion', $accion->numero_accion);
            $grupo->addChild('idGrupo', $grupoFormativo->id_grupo_fundae ?? $grupoFormativo->id);
            $grupo->addChild('descripcion', $this->xmlSafe($grupoFormativo->descripcion ?? $grupoFormativo->descripcion_fundae));
            $grupo->addChild('NumeroParticipante', $grupoFormativo->alumnos->count());
            $grupo->addChild('fechaInicio', $grupoFormativo->fecha_inicio->format('d/m/Y'));
            $grupo->addChild('fechaFin', $grupoFormativo->fecha_fin->format('d/m/Y'));
            $grupo->addChild('responsable', $this->centro['responsable']);
            $grupo->addChild('telefonoContacto', $this->centro['telefono']);

            // Teleformación
            $distancia = $grupo->addChild('distanciaTeleformacion');
            $asistencia = $distancia->addChild('asistenciaTeleformacion');

            $centro = $asistencia->addChild('centro');
            $centro->addChild('cif', $this->centro['cif']);
            $centro->addChild('nombreCentro', $this->centro['nombre']);
            $centro->addChild('direccionDetallada', $this->centro['direccion']);
            $centro->addChild('codPostal', $this->centro['cod_postal']);
            $centro->addChild('localidad', $this->centro['localidad']);
            $asistencia->addChild('telefono', $this->centro['telefono']);

            // Horario según tramo del GRUPO
            $horario = $distancia->addChild('horario');
            $horario->addChild('horaTotales', $accion->horas);

            if ($grupoFormativo->tramo_horario === 'tramo_1') {
                $horario->addChild('horaInicioTramo1', '08:00');
                $horario->addChild('horaFinTramo1', '11:00');
            } else {
                $horario->addChild('horaInicioTramo2', '15:00');
                $horario->addChild('horaFinTramo2', '18:00');
            }
            $horario->addChild('dias', 'LMXJV');

            // Tutor
            $tutorXml = $distancia->addChild('Tutor');
            $tutorXml->addChild('numeroHoras', $accion->horas);
            $tutorXml->addChild('tipoDocumento', 10);
            $tutorXml->addChild('documento', $tutor->nif);
            $tutorXml->addChild('nombre', $tutor->nombre);
            $tutorXml->addChild('apellido1', $tutor->apellido1);
            $tutorXml->addChild('apellido2', $tutor->apellido2 ?? '');
            $tutorXml->addChild('telefono', $tutor->telefono);
            $tutorXml->addChild('correoElectronico', $tutor->email);

            $tutoria = $tutorXml->addChild('tutoria');
            $tipoTutoria = $tutoria->addChild('tipoTutoria');
            $tipoTutoria->addChild('tutorias', 1);
            $tutoria->addChild('descripcion', 'Informacion adicional');

            // Empresa participante
            $empresas = $grupo->addChild('EmpresasParticipantes');
            $emp = $empresas->addChild('empresa');
            $emp->addChild('cifEmpresaParticipante', $empresa->cif);
            $emp->addChild('jornadaLaboral', $grupoFormativo->jornada_laboral);

            $grupo->addChild('observaciones', '');
        }

        return $this->formatXml($xml);
    }

    /**
     * Generar XML de Finalización de Grupo Formativo (FGF) a partir de los borradores
     * revisados en Bonificaciones. Valida contra el XSD oficial antes de devolverlo.
     *
     * @param  iterable<FinalizacionGrupo>  $finalizaciones
     */
    public function generarXmlFinalizacionGrupo(iterable $finalizaciones): string
    {
        $finalizaciones = collect($finalizaciones);
        if ($finalizaciones->isEmpty()) {
            throw new \InvalidArgumentException('No hay grupos para generar el XML de finalización.');
        }

        $externos = $finalizaciones->filter(fn (FinalizacionGrupo $f) => $f->grupoFormativo?->gestion_externa);
        if ($externos->isNotEmpty()) {
            throw new \InvalidArgumentException('Los grupos de gestión externa no se comunican a nuestra FUNDAE ('
                . $externos->map->codigo->implode(', ') . ').');
        }

        $bool = fn ($v) => $v ? 'true' : 'false';
        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8" standalone="yes"?><grupos/>');

        foreach ($finalizaciones as $fin) {
            $fin->loadMissing(['participantes', 'costes']);

            $grupo = $xml->addChild('grupo');
            $grupo->addChild('idAccion', str_pad((string) $fin->numero_accion, 5, '0', STR_PAD_LEFT));
            $grupo->addChild('idGrupo', str_pad((string) $fin->codigo_grupo, 5, '0', STR_PAD_LEFT));

            // El orden de los elementos lo impone el XSD (xs:sequence)
            // Solo los marcados para bonificar se comunican como finalizados
            $participantes = $grupo->addChild('participantes');
            foreach ($fin->participantes->where('bonificar', true) as $p) {
                $px = $participantes->addChild('participante');
                $px->addChild('nif', strtoupper($p->nif));
                $px->addChild('N_TIPO_DOCUMENTO', (string) $p->tipo_documento);
                $px->addChild('ERTE_RD_ley', $bool($p->erte));
                $px->addChild('email', $this->xmlSafe(trim((string) $p->email)));
                $px->addChild('telefono', (string) $p->telefono);
                $px->addChild('discapacidad', $bool($p->discapacidad));
                $px->addChild('afectadosTerrorismo', $bool($p->afectado_terrorismo));
                $px->addChild('afectadosViolenciaGenero', $bool($p->afectado_violencia_genero));
                $px->addChild('categoriaprofesional', (string) $p->categoria_profesional);
                $px->addChild('nivelestudios', (string) $p->nivel_estudios);
                $px->addChild('DiplomaAcreditativo', $p->diploma === 'S' ? 'S' : 'N');
                $px->addChild('fijoDiscontinuo', $bool($p->fijo_discontinuo));
            }

            $costes = $grupo->addChild('costes');
            foreach ($fin->costes as $c) {
                $cx = $costes->addChild('coste');
                $cx->addChild('cifagrupada', strtoupper((string) $c->cif));
                $cx->addChild('directos', $this->decimalFundae($c->directos));
                $cx->addChild('indirectos', $this->decimalFundae($c->indirectos));
                $cx->addChild('organizacion', $this->decimalFundae($c->organizacion));
                $cx->addChild('salariales', $this->decimalFundae($c->salariales));

                if ($c->mes_periodo && (float) $c->importe_periodo > 0) {
                    $periodo = $cx->addChild('periodos')->addChild('periodo');
                    $periodo->addChild('mes', (string) $c->mes_periodo);
                    $periodo->addChild('importe', $this->decimalFundae($c->importe_periodo));
                }
            }
        }

        $resultado = $this->formatXml($xml);
        $this->validarContraXsd($resultado, config('fundae.xsd_finalizacion', storage_path('fundae/xsd/FinalizacionGrupo_Organizadora.xsd')));

        return $resultado;
    }

    /** Decimal t_decimal del XSD: punto decimal, 2 cifras, sin separador de miles. */
    protected function decimalFundae($valor): string
    {
        return number_format((float) $valor, 2, '.', '');
    }

    /**
     * Valida un XML contra un XSD. Lanza RuntimeException con los errores de libxml.
     */
    public function validarContraXsd(string $xml, string $xsdPath): void
    {
        if (! is_file($xsdPath)) {
            throw new \RuntimeException("No se encuentra el XSD: {$xsdPath}");
        }

        $previo = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new \DOMDocument();
            $dom->loadXML($xml);

            if (! $dom->schemaValidate($xsdPath)) {
                $errores = collect(libxml_get_errors())
                    ->map(fn ($e) => 'línea ' . $e->line . ': ' . trim($e->message))
                    ->unique()->take(10)->implode(' | ');

                throw new \RuntimeException('El XML no cumple el esquema FUNDAE: ' . $errores);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previo);
        }
    }

    protected function xmlSafe(?string $text): string
    {
        return $text ? htmlspecialchars(strip_tags($text), ENT_XML1 | ENT_QUOTES, 'UTF-8') : '';
    }

    protected function formatXml(SimpleXMLElement $xml): string
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;
        $dom->loadXML($xml->asXML());

        return $dom->saveXML();
    }
}
