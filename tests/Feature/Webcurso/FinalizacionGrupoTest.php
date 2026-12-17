<?php

use App\Livewire\Webcurso\BonificacionesIndex;
use App\Models\AccionFormativa;
use App\Models\AccionFormativaMoodleCurso;
use App\Models\AlumnoNotificacionLog;
use App\Models\AlumnoProgresoMoodle;
use App\Models\Alumno;
use App\Models\Empresa;
use App\Models\FinalizacionGrupo;
use App\Models\Grupo;
use App\Models\GrupoFormativo;
use App\Models\MoodleMatriculaIndex;
use App\Models\ParticipanteBonificado;
use App\Models\User;
use App\Services\Webcurso\FinalizacionGrupoService;
use App\Services\Webcurso\FundaeXmlService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// Ningún test puede llamar a un Moodle real
beforeEach(fn () => Http::preventStrayRequests());

/**
 * Bonificaciones: XML de Finalizacion de Grupo FUNDAE.
 * Importes reales sacados de las pantallas de FUNDAE de la usuaria.
 */

function grupoFundae(array $attrs = []): Grupo
{
    return Grupo::create(array_merge([
        'grupo_id' => '107871',
        'codigo_grupo' => '2',
        'codigo_grupo_accion_formativa' => '241',
        'denominacion' => 'B11813672 HEREDEROS SL Isabel Excel 365 Avanzado T1D',
        'cif' => 'B11813672',
        'inicio' => now()->subDays(60)->toDateString(),
        'fin' => now()->subDays(3)->toDateString(),
        'modalidad' => 'Teleformación',
        'duracion' => 60,
        'estado' => 'Válido',
        'numero_participantes' => 1,
    ], $attrs));
}

function servicio(): FinalizacionGrupoService
{
    return app(FinalizacionGrupoService::class);
}

it('calcula los costes por módulo: 60 h → 495 € y 70 h → 577 € (truncado al euro)', function () {
    $c60 = servicio()->calcularCostes(60, 1);
    expect($c60['directos'])->toBe(450.0)
        ->and($c60['organizacion'])->toBe(45.0)
        ->and($c60['bonificacion'])->toBe(495.0)
        ->and($c60['salariales'])->toBe(0.0);

    $c70 = servicio()->calcularCostes(70, 1);
    expect($c70['directos'])->toBe(525.0)
        ->and($c70['bonificacion'])->toBe(577.0)
        ->and($c70['organizacion'])->toBe(52.0);
});

it('calcula los costes salariales para la cofinanciación privada (caso Cortizo 40 %)', function () {
    $c = servicio()->calcularCostes(60, 1, 40);

    expect($c['bonificacion'])->toBe(495.0)
        ->and($c['salariales'])->toBe(340.0)
        ->and(round(340 / (495 + 340) * 100, 2))->toBe(40.72);
});

it('propone el periodo en el mes siguiente al fin, con diciembre como tope', function () {
    expect(servicio()->mesPeriodo(\Carbon\Carbon::parse('2026-11-14')))->toBe(12)
        ->and(servicio()->mesPeriodo(\Carbon\Carbon::parse('2026-12-20')))->toBe(12)
        ->and(servicio()->mesPeriodo(\Carbon\Carbon::parse('2026-04-10')))->toBe(5);
});

it('lee la cofinanciación de la empresa tanto en fracción (0,40) como en puntos (40)', function () {
    expect(FinalizacionGrupoService::porcentajeCofinanciacion(0.40))->toBe(40.0)
        ->and(FinalizacionGrupoService::porcentajeCofinanciacion(40))->toBe(40.0)
        ->and(FinalizacionGrupoService::porcentajeCofinanciacion(null))->toBe(0.0);
});

it('detecta NIE por el formato X/Y/Z + 7 números + letra', function () {
    expect(servicio()->tipoDocumento('X1234567L'))->toBe(60)
        ->and(servicio()->tipoDocumento('y-1234567-x'))->toBe(60)
        ->and(servicio()->tipoDocumento('Z 7654321 A'))->toBe(60)
        ->and(servicio()->tipoDocumento('47279745W'))->toBe(10)
        ->and(servicio()->tipoDocumento('AB123456'))->toBe(20);
});

it('normaliza tipo de documento y teléfono', function () {
    $s = servicio();
    expect($s->tipoDocumento('X1234567L'))->toBe(60)
        ->and($s->tipoDocumento('12345678Z'))->toBe(10)
        ->and($s->tipoDocumento('PA1234567'))->toBe(20)
        ->and($s->normalizarTelefono('+34 600 11 22 33'))->toBe('600112233')
        ->and($s->normalizarTelefono('0034916590303'))->toBe('916590303')
        ->and($s->normalizarTelefono('971.43.50.90'))->toBe('971435090');
});

it('prepara el borrador con los alumnos del grupo del Panel y genera un XML válido contra el XSD', function () {
    $empresa = Empresa::factory()->create(['cif' => 'B11813672', 'credito_disponible' => 10000]);
    $accion = AccionFormativa::factory()->create(['numero_accion' => 241, 'horas' => 60]);
    $gf = GrupoFormativo::factory()->create([
        'accion_formativa_id' => $accion->id,
        'empresa_id' => $empresa->id,
        'id_grupo_fundae' => 2,
    ]);
    $alumno = Alumno::factory()->create([
        'empresa_id' => $empresa->id, 'nif' => '12345678Z', 'email' => 'isabel@example.com',
        'telefono' => '+34 600 112 233', 'categoria_profesional' => 3, 'nivel_estudios' => 7,
    ]);
    $gf->alumnos()->attach($alumno->id, ['estado_moodle' => 'matriculado']);

    $fin = servicio()->prepararBorrador(grupoFundae());

    expect($fin->grupo_formativo_id)->toBe($gf->id)
        ->and($fin->participantes)->toHaveCount(1)
        ->and($fin->participantes->first()->telefono)->toBe('600112233')
        ->and((float) $fin->costes->first()->importe_periodo)->toBe(495.0)
        ->and($fin->errores_count)->toBe(0);

    Storage::fake('local');
    $r = servicio()->generar([$fin]);

    expect($r['xml'])->toContain('<idAccion>241</idAccion>')
        ->toContain('<idGrupo>2</idGrupo>')
        ->toContain('<nif>12345678Z</nif>')
        ->toContain('<directos>450.00</directos>')
        ->toContain('<organizacion>45.00</organizacion>')
        ->toContain('<importe>495.00</importe>');
    Storage::disk('local')->assertExists($r['path']);
    expect($fin->fresh()->estado)->toBe(FinalizacionGrupo::ESTADO_GENERADO);
});

it('toma los participantes de FUNDAE cuando el grupo es anterior al Panel', function () {
    $alumno = Alumno::factory()->create(['nif' => '87654321X', 'categoria_profesional' => 4, 'nivel_estudios' => 3]);
    ParticipanteBonificado::create([
        'nif_participante' => '87654321X', 'nombre' => 'Isabel', 'cif' => 'B11813672',
        'id_codigo_grupo' => '(107871) 241/2',
    ]);
    ParticipanteBonificado::create([
        'nif_participante' => '11111111H', 'nombre' => 'Otro', 'cif' => 'B11813672',
        'id_codigo_grupo' => '(999999) 241/9',
    ]);

    $fin = servicio()->prepararBorrador(grupoFundae());

    expect($fin->grupo_formativo_id)->toBeNull()
        ->and($fin->participantes)->toHaveCount(1)
        ->and($fin->participantes->first()->alumno_id)->toBe($alumno->id)
        ->and($fin->participantes->first()->origen)->toBe('participantes_bonificados');
});

it('bloquea la generación si falta el email o la cofinanciación no llega al % exigido', function () {
    Empresa::factory()->create(['cif' => 'B11813672', 'cofinanciacion_privada_exigido' => 0.40, 'credito_disponible' => 10000]);
    Alumno::factory()->create(['nif' => '87654321X', 'email' => null, 'categoria_profesional' => 3, 'nivel_estudios' => 4]);
    ParticipanteBonificado::create(['nif_participante' => '87654321X', 'id_codigo_grupo' => '(107871) 241/2']);

    $fin = servicio()->prepararBorrador(grupoFundae());
    expect((float) $fin->costes->first()->salariales)->toBe(340.0);

    // Bajamos los salariales: la cofinanciación queda por debajo del 40 %
    $fin->costes->first()->update(['salariales' => 100]);
    $v = servicio()->validar($fin->fresh());

    expect(collect($v['errores'])->implode(' '))
        ->toContain('Falta el email')
        ->toContain('Cofinanciacion privada');

    expect(fn () => servicio()->generar([$fin->fresh()]))->toThrow(RuntimeException::class);
});

it('el XML con datos fuera de esquema no pasa la validación XSD', function () {
    $xml = '<?xml version="1.0" encoding="UTF-8"?><grupos><grupo><idAccion>1</idAccion><idGrupo>1</idGrupo>'
        . '<participantes><participante><nif>12345678Z</nif><N_TIPO_DOCUMENTO>10</N_TIPO_DOCUMENTO><email>sin-arroba</email>'
        . '<telefono>12</telefono><categoriaprofesional>3</categoriaprofesional><nivelestudios>4</nivelestudios>'
        . '<DiplomaAcreditativo>N</DiplomaAcreditativo></participante></participantes><costes><coste><cifagrupada>B11813672</cifagrupada>'
        . '<directos>1</directos><indirectos>0</indirectos><organizacion>0</organizacion><salariales>0</salariales></coste></costes></grupo></grupos>';

    expect(fn () => app(FundaeXmlService::class)->validarContraXsd($xml, config('fundae.xsd_finalizacion')))
        ->toThrow(RuntimeException::class, 'esquema FUNDAE');
});

it('rechaza generar la finalización de un grupo de gestión externa', function () {
    $gf = GrupoFormativo::factory()->create(['gestion_externa' => true, 'empresa_id' => null, 'codigo_grupo_externo' => '241/3']);
    $fin = FinalizacionGrupo::create([
        'grupo_fundae_id' => '1', 'numero_accion' => '241', 'codigo_grupo' => '3', 'grupo_formativo_id' => $gf->id,
    ]);

    expect(fn () => app(FundaeXmlService::class)->generarXmlFinalizacionGrupo([$fin]))
        ->toThrow(InvalidArgumentException::class);
});

it('la bandeja lista los Válidos terminados y da por comunicados los que FUNDAE ya tiene Finalizados', function () {
    $pendiente = grupoFundae();
    grupoFundae(['grupo_id' => '200', 'codigo_grupo' => '5', 'fin' => now()->addDays(10)->toDateString()]); // aún en curso
    $fin = servicio()->prepararBorrador($pendiente);
    $fin->update(['estado' => FinalizacionGrupo::ESTADO_GENERADO]);

    // Reimport del XLS de Finalizados: el mismo ID pasa a Finalizado
    $pendiente->update(['estado' => 'Finalizado']);

    $user = User::factory()->create();
    Livewire::actingAs($user)->test(BonificacionesIndex::class);

    expect($fin->fresh()->estado)->toBe(FinalizacionGrupo::ESTADO_COMUNICADO);
});

it('no lleva a la bandeja grupos Válidos de ejercicios anteriores (ej. resto de 2024)', function () {
    \Carbon\Carbon::setTestNow('2026-12-15');
    grupoFundae();
    grupoFundae(['grupo_id' => '934893', 'codigo_grupo' => '4', 'codigo_grupo_accion_formativa' => '116',
        'inicio' => '2024-10-31', 'fin' => '2024-12-30']);

    expect(servicio()->queryPendientes()->pluck('grupo_id')->all())->toBe(['107871']);

    // En enero aún se admite el diciembre del ejercicio anterior
    \Carbon\Carbon::setTestNow('2027-01-10');
    expect(servicio()->inicioEjercicio()->toDateString())->toBe('2026-01-01');
    \Carbon\Carbon::setTestNow();
});

it('la bandeja solo muestra los que faltan por bonificar: fuera los que ya están en Participantes bonificados', function () {
    grupoFundae();                                                     // falta por bonificar
    grupoFundae(['grupo_id' => '500', 'codigo_grupo' => '9']);         // ya bonificado según el XLS de participantes
    ParticipanteBonificado::create(['nif_participante' => '12345678Z', 'id_codigo_grupo' => '(500) 241/9', 'estado_grupo' => 'Finalizado']);

    expect(servicio()->queryPendientes()->pluck('grupo_id')->all())->toBe(['107871']);
});

/** Respuestas simuladas del webservice de Moodle (sin tocar ningún Moodle real). */
function fakeMoodle(array $matriculados, array $notasPorUsuario): void
{
    Http::fake(function ($request) use ($matriculados, $notasPorUsuario) {
        $fn = $request->data()['wsfunction'] ?? '';
        if ($fn === 'core_enrol_get_enrolled_users') {
            return Http::response($matriculados);
        }
        if ($fn === 'gradereport_user_get_grade_items') {
            [$total, $quiz] = $notasPorUsuario[(int) $request->data()['userid']] ?? [null, null];
            $items = [['id' => 1, 'itemtype' => 'mod', 'itemmodule' => 'quiz', 'itemname' => 'Final', 'graderaw' => $quiz, 'grademax' => 10]];
            if ($total !== null) {
                $items[] = ['id' => 2, 'itemtype' => 'course', 'itemname' => '', 'graderaw' => $total, 'grademax' => 100];
            }

            return Http::response(['usergrades' => [['gradeitems' => $items]]]);
        }

        return Http::response([]);
    });
}

function filaIndice(string $email, int $userId, int $curso, string $fullname, array $grupos = []): void
{
    MoodleMatriculaIndex::create([
        'email' => $email, 'moodle_user_id' => $userId, 'moodle_course_id' => $curso, 'curso_fullname' => $fullname,
        'grupos' => MoodleMatriculaIndex::codificarGrupos($grupos), 'capturado_en' => now(),
    ]);
}

it('saca los participantes del índice de Moodle por el grupo acción/grupo y el diploma de sus notas (webservice)', function () {
    $isabel = Alumno::factory()->create(['nif' => '12345678Z', 'email' => 'isabel@example.com', 'categoria_profesional' => 3, 'nivel_estudios' => 4]);
    Alumno::factory()->create(['nif' => '87654321X', 'email' => 'pedro@example.com']);

    filaIndice('isabel@example.com', 5, 77, 'Excel 365 Avanzado', ['241/2']);
    filaIndice('pedro@example.com', 6, 77, 'Excel 365 Avanzado', ['241/9']);
    filaIndice('nuevo@example.com', 7, 77, 'Excel 365 Avanzado', ['241/2', 'Tutoría']);
    fakeMoodle([], [5 => [80, 9], 7 => [40, null]]);

    $fin = servicio()->prepararBorrador(grupoFundae());
    $p = $fin->participantes->keyBy('nif');

    // Solo los del grupo 241/2; Pedro (241/9) no entra
    expect($p)->toHaveCount(2)
        ->and($p['12345678Z']->alumno_id)->toBe($isabel->id)
        ->and($p['12345678Z']->origen)->toBe('moodle')
        ->and($p['12345678Z']->diploma)->toBe('S')          // 80 puntos + cuestionario final
        ->and($p->first(fn ($x) => str_starts_with($x->nif, 'SIN-NIF'))->diploma)->toBe('N');  // 40 puntos, sin cuestionario: no aprobado → sin diploma

    // Resultado de Moodle visible y "Bonificar" propuesto: el no aprobado sale desmarcado
    $luis = $p->first(fn ($x) => str_starts_with($x->nif, 'SIN-NIF'));
    expect($p['12345678Z']->moodle_estado)->toBe('aprobado')
        ->and((float) $p['12345678Z']->moodle_nota)->toBe(80.0)
        ->and($p['12345678Z']->bonificar)->toBeTrue()
        ->and($luis->moodle_estado)->toBe('no_aprobado')
        ->and($luis->moodle_cuestionario)->toBeFalse()
        ->and($luis->bonificar)->toBeFalse();

    // Solo cuenta el que se bonifica: 1 participante → 495 €, y el no bonificado no bloquea
    expect((float) $fin->costes->first()->importe_periodo)->toBe(495.0)
        ->and(collect(servicio()->validar($fin)['errores'])->implode(' '))->not->toContain('NIF no valido');

    // Si se marca a mano para bonificar, sí se le exigen los datos (sin NIF → en rojo)
    $luis->update(['bonificar' => true]);
    $v = servicio()->validar($fin->fresh());
    expect(collect($v['errores'])->implode(' '))->toContain('NIF no valido')
        ->and(collect($v['avisos'])->implode(' '))->toContain('NO aprobados en Moodle');
});

it('solo los marcados para bonificar van al XML; al desmarcar se recalculan los costes y se puede marcar No bonificable', function () {
    $empresa = Empresa::factory()->create(['cif' => 'B11813672', 'credito_disponible' => 10000]);
    $accion = AccionFormativa::factory()->create(['numero_accion' => 241]);
    $gf = GrupoFormativo::factory()->create(['accion_formativa_id' => $accion->id, 'empresa_id' => $empresa->id, 'id_grupo_fundae' => 2]);
    $a1 = Alumno::factory()->create(['empresa_id' => $empresa->id, 'nif' => '12345678Z', 'categoria_profesional' => 3, 'nivel_estudios' => 4]);
    $a2 = Alumno::factory()->create(['empresa_id' => $empresa->id, 'nif' => '87654321X', 'categoria_profesional' => 3, 'nivel_estudios' => 4]);
    $gf->alumnos()->attach([$a1->id, $a2->id]);

    $fin = servicio()->prepararBorrador(grupoFundae());
    expect($fin->participantes->every(fn ($p) => $p->moodle_estado === 'sin_dato' && $p->bonificar))->toBeTrue()
        ->and((float) $fin->costes->first()->importe_periodo)->toBe(990.0);

    $p2 = $fin->participantes->firstWhere('nif', '87654321X');
    Livewire::actingAs(User::factory()->create())
        ->test(BonificacionesIndex::class)
        ->call('abrir', $fin->id)
        ->set("participantes.{$p2->id}.bonificar", false)
        ->assertSet('coste.importe_periodo', 495.0);

    Storage::fake('local');
    $xml = servicio()->generar([$fin->fresh()])['xml'];
    expect($xml)->toContain('12345678Z')->not->toContain('87654321X');

    // Grupo sin nadie a bonificar → No bonificable: sale de pendientes y se puede reabrir
    $fin2 = servicio()->prepararBorrador(grupoFundae(['grupo_id' => '300', 'codigo_grupo' => '7']));
    Livewire::actingAs(User::factory()->create())
        ->test(BonificacionesIndex::class)
        ->call('abrir', $fin2->id)
        ->call('marcarNoBonificable');
    expect($fin2->fresh()->estado)->toBe(FinalizacionGrupo::ESTADO_NO_BONIFICABLE);
});

it('para un participante sin grupo en Moodle elige el curso por el nombre de la denominación', function () {
    Alumno::factory()->create(['nif' => '12345678Z', 'email' => 'isabel@example.com', 'categoria_profesional' => 3, 'nivel_estudios' => 4]);
    \App\Models\AlumnoLegacyCurso::create(['nif' => '12345678Z', 'formation_group_alpha' => '241', 'formation_group_number' => '2',
        'fecha_inicio' => now()->subDays(60)->toDateString(), 'source_mc_id' => 1]);

    filaIndice('isabel@example.com', 5, 30, 'Word 365 Inicial');
    filaIndice('isabel@example.com', 5, 77, 'Excel 365 Avanzado con tablas dinámicas');
    fakeMoodle([], [5 => [90, 10]]);

    $p = servicio()->prepararBorrador(grupoFundae())->participantes->first();

    expect($p->origen)->toBe('legacy')->and($p->diploma)->toBe('S');
    Http::assertSent(fn ($r) => ($r->data()['wsfunction'] ?? '') === 'gradereport_user_get_grade_items' && (int) $r->data()['courseid'] === 77);
});

it('si Moodle no responde, el diploma sale del historial de Reportes (snapshot aprobado o email R6)', function () {
    Http::fake(fn () => Http::response('error', 500));

    $empresa = Empresa::factory()->create(['cif' => 'B11813672']);
    $accion = AccionFormativa::factory()->create(['numero_accion' => 241]);
    $gf = GrupoFormativo::factory()->create(['accion_formativa_id' => $accion->id, 'empresa_id' => $empresa->id, 'id_grupo_fundae' => 2, 'moodle_course_id' => 77]);
    $a1 = Alumno::factory()->create(['empresa_id' => $empresa->id, 'nif' => '12345678Z']);
    $a2 = Alumno::factory()->create(['empresa_id' => $empresa->id, 'nif' => '87654321X']);
    $a3 = Alumno::factory()->create(['empresa_id' => $empresa->id, 'nif' => '11111111H']);
    $gf->alumnos()->attach([$a1->id => ['moodle_user_id' => 5], $a2->id => ['moodle_user_id' => 6], $a3->id => ['moodle_user_id' => 7]]);

    $pivot1 = \App\Models\GrupoFormativoAlumno::where('alumno_id', $a1->id)->first();
    AlumnoProgresoMoodle::create(['grupo_formativo_alumno_id' => $pivot1->id, 'alumno_id' => $a1->id, 'fecha_snapshot' => now()->subDays(5)->toDateString(), 'aprobado' => true]);
    AlumnoNotificacionLog::create(['alumno_id' => $a2->id, 'grupo_formativo_id' => $gf->id, 'tipo' => AlumnoNotificacionLog::TIPO_ALUMNO_APTO, 'exitoso' => true, 'destinatario_email' => 'a2@example.com', 'canal' => 'email', 'enviado_at' => now()]);

    $p = servicio()->prepararBorrador(grupoFundae())->participantes->keyBy('nif');

    expect($p['12345678Z']->moodle_estado)->toBe('aprobado')   // snapshot de Reportes
        ->and($p['87654321X']->moodle_estado)->toBe('aprobado')  // email de felicitación R6
        ->and($p['11111111H']->moodle_estado)->not->toBe('aprobado')
        ->and($p['12345678Z']->diploma)->toBe('S')
        ->and($p['87654321X']->diploma)->toBe('S')
        ->and($p['11111111H']->diploma)->toBe('N');  // solo los aprobados llevan diploma
});

it('reconoce al alumno por su nombre en la denominación del grupo', function () {
    $empresa = Empresa::factory()->create(['cif' => 'B08416208']);
    $oscar = Alumno::factory()->create(['empresa_id' => $empresa->id, 'nombre' => 'Óscar', 'apellido1' => 'Sánchez', 'apellido2' => 'Gimeno', 'nif' => '12345678Z']);
    Alumno::factory()->create(['empresa_id' => $empresa->id, 'nombre' => 'Laura', 'apellido1' => 'Pérez']);

    $fin = servicio()->prepararBorrador(grupoFundae([
        'cif' => 'B08416208',
        'denominacion' => 'B08416208 GARI GIMENO,S.L.Oscar SANCHEZ GIMENO Power BI Desktop T2D',
    ]));

    expect($fin->participantes->pluck('alumno_id')->all())->toBe([$oscar->id])
        ->and($fin->participantes->first()->origen)->toBe('denominacion');
});

it('sin participantes encontrados calcula los costes con los participantes de FUNDAE y recalcula al añadirlos (caso Cortizo (3))', function () {
    Empresa::factory()->create(['cif' => 'A15077761', 'cofinanciacion_privada_exigido' => 0.40, 'credito_disponible' => 100000]);
    $g = grupoFundae([
        'grupo_id' => '837396', 'codigo_grupo_accion_formativa' => '14', 'codigo_grupo' => '6', 'cif' => 'A15077761',
        'denominacion' => 'A15077761 ALUMINIOS CORTIZO, S.A. (3) Autocad 2020 2d y 3d ab 60h T1A', 'numero_participantes' => 3,
    ]);

    $fin = servicio()->prepararBorrador($g);
    $c = $fin->costes->first();

    // 7,5 × 60 × 3 = 1.350 + 10 % = 1.485; cofinanciación 40 % → salariales ≥ 40 %
    expect($fin->participantes)->toHaveCount(0)
        ->and((float) $c->directos)->toBe(1350.0)
        ->and((float) $c->importe_periodo)->toBe(1485.0)
        ->and($c->pct_cofinanciacion)->toBeGreaterThanOrEqual(40.0);

    // Al añadir el primer participante a mano, el módulo pasa a contar 1
    Alumno::factory()->create(['nif' => '12345678Z', 'categoria_profesional' => 3, 'nivel_estudios' => 4]);
    Livewire::actingAs(User::factory()->create())
        ->test(BonificacionesIndex::class)
        ->call('abrir', $fin->id)
        ->set('nuevoNif', '12345678Z')
        ->call('agregarParticipante')
        ->assertSet('coste.directos', 450.0)
        ->assertSet('coste.importe_periodo', 495.0)
        ->assertSet('coste.salariales', 340.0);
});

it('un grupo aparece cuando su último día ya pasó en hora de España, aunque en UTC siga siendo ese día (caso 272/1)', function () {
    // 16/12 a las 00:30 en Madrid = 15/12 23:30 UTC
    \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-15 23:30:00', 'UTC'));
    grupoFundae(['grupo_id' => '872330', 'codigo_grupo_accion_formativa' => '272', 'codigo_grupo' => '1',
        'inicio' => '2026-10-02', 'fin' => '2026-12-15']);
    grupoFundae(['grupo_id' => '872331', 'codigo_grupo_accion_formativa' => '272', 'codigo_grupo' => '2',
        'inicio' => '2026-10-02', 'fin' => '2026-12-16']);   // termina hoy en España: aún no

    expect(servicio()->hoy()->toDateString())->toBe('2026-12-16')
        ->and(servicio()->queryPendientes()->pluck('grupo_id')->all())->toBe(['872330']);
    \Carbon\Carbon::setTestNow();
});

it('filtra por un día concreto de fin, incluidos los que terminan hoy', function () {
    $this->travelTo(\Carbon\Carbon::parse('2026-12-17 10:00', 'Europe/Madrid'));
    grupoFundae(['grupo_id' => '1', 'codigo_grupo' => '1', 'fin' => '2026-12-17', 'denominacion' => 'B11813672 HOY']);
    grupoFundae(['grupo_id' => '2', 'codigo_grupo' => '2', 'fin' => '2026-12-16', 'denominacion' => 'B11813672 AYER']);

    $c = Livewire::actingAs(User::factory()->create())->test(BonificacionesIndex::class);
    $c->assertSee('B11813672 AYER')->assertDontSee('B11813672 HOY');   // sin fecha: solo los ya terminados

    $c->call('finHoy')
        ->assertSet('fechaFin', '2026-12-17')
        ->assertSee('B11813672 HOY')->assertDontSee('B11813672 AYER');

    $c->set('fechaFin', '2026-12-16')->assertSee('B11813672 AYER')->assertDontSee('B11813672 HOY');
});
