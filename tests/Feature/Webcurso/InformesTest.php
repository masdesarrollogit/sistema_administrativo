<?php

use App\Livewire\Webcurso\InformesIndex;
use App\Models\Alumno;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\GrupoFormativo;
use App\Models\GrupoFormativoAlumno;
use App\Models\InformeAlumnoMoodle as Informe;
use App\Models\MoodleMatriculaIndex;
use App\Models\User;
use App\Services\Webcurso\InformeAlumnosSincronizador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/*
| Módulo Informes: progreso y resultado de los alumnos de Moodle por webservice.
| Ningún test llama a un Moodle real: las respuestas se simulan con Http::fake.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    config(['moodle.url' => 'http://moodle.test', 'moodle.token' => 'x', 'informes_moodle.enabled' => true]);
    // 16/12/2026 a las 11:00 en Madrid
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-16 10:00:00', 'UTC'));
});

/**
 * @param  array<int, array{0:?float, 1:?float}>  $notas         userId => [nota total, cuestionario final]
 * @param  array<int, array<int, float>>          $progresos     userId => [courseId => progreso]
 */
function informesFakeMoodle(array $notas, array $progresos = []): void
{
    Http::fake(function ($request) use ($notas, $progresos) {
        $data = $request->data();
        $fn = $data['wsfunction'] ?? '';
        if ($fn === 'gradereport_user_get_grade_items') {
            [$total, $quiz] = $notas[(int) $data['userid']] ?? [null, null];
            $items = [['id' => 1, 'itemtype' => 'mod', 'itemmodule' => 'quiz', 'itemname' => 'Cuestionario final', 'graderaw' => $quiz, 'grademax' => 10]];
            if ($total !== null) {
                $items[] = ['id' => 2, 'itemtype' => 'course', 'itemname' => '', 'graderaw' => $total, 'grademax' => 100];
            }

            return Http::response(['usergrades' => [['gradeitems' => $items]]]);
        }
        if ($fn === 'core_enrol_get_users_courses') {
            $cursos = collect($progresos[(int) $data['userid']] ?? [])
                ->map(fn ($p, $cid) => ['id' => $cid, 'progress' => $p, 'lastaccess' => now()->subDay()->timestamp])
                ->values()->all();

            return Http::response($cursos);
        }

        return Http::response([]);
    });
}

function informesIndice(string $email, int $uid, int $cid, array $grupos = [], array $extra = []): MoodleMatriculaIndex
{
    return MoodleMatriculaIndex::create(array_merge([
        'email' => $email, 'moodle_user_id' => $uid, 'moodle_course_id' => $cid,
        'nombre' => 'Nombre' . $uid, 'apellidos' => 'Apellido' . $uid,
        'curso_fullname' => 'Curso ' . $cid, 'grupos' => MoodleMatriculaIndex::codificarGrupos($grupos),
        'capturado_en' => now(),
    ], $extra));
}

function informesGrupoFundae(string $accion, string $grupo, string $cif, string $inicio, string $fin): Grupo
{
    return Grupo::create([
        'grupo_id' => $accion . $grupo, 'codigo_grupo' => $grupo, 'codigo_grupo_accion_formativa' => $accion,
        'denominacion' => $cif . ' EMPRESA', 'cif' => $cif, 'inicio' => $inicio, 'fin' => $fin, 'estado' => 'Válido',
    ]);
}

function informesSync(?string $cif = null, bool $dryRun = false): array
{
    return app(InformeAlumnosSincronizador::class)->sincronizar(2026, $cif, $dryRun);
}

it('resuelve la empresa por orden: matrícula del Panel, grupo FUNDAE, ficha del alumno y sin empresa', function () {
    // a) Panel
    $grupoPanel = GrupoFormativo::factory()->create(['moodle_course_id' => 10,
        'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-30']);
    $alumnoPanel = Alumno::factory()->create(['email' => 'panel@example.com', 'empresa_id' => $grupoPanel->empresa_id]);
    GrupoFormativoAlumno::create(['grupo_formativo_id' => $grupoPanel->id, 'alumno_id' => $alumnoPanel->id,
        'moodle_user_id' => 1, 'estado_moodle' => 'matriculado']);
    informesIndice('panel@example.com', 1, 10);

    // b) Grupo de Moodle "acción/grupo" en los grupos FUNDAE importados
    $fundae = Empresa::factory()->create(['cif' => 'B11111111', 'razon_social' => 'FUNDAE SL']);
    informesGrupoFundae('241', '3', 'B11111111', '2026-12-01', '2026-12-31');
    informesIndice('fundae@example.com', 2, 20, ['241/3']);

    // c) Ficha del alumno
    $ficha = Empresa::factory()->create(['cif' => 'B22222222', 'razon_social' => 'FICHA SL']);
    Alumno::factory()->create(['email' => 'ficha@example.com', 'empresa_id' => $ficha->id]);
    informesIndice('ficha@example.com', 3, 30, [], ['ultimo_acceso' => '2026-11-01']);

    // d) Nada
    informesIndice('nadie@example.com', 4, 40, [], ['ultimo_acceso' => '2026-11-01']);

    informesFakeMoodle([]);
    informesSync();

    $f = fn (int $uid) => Informe::where('moodle_user_id', $uid)->first();

    expect($f(1)->empresa_origen)->toBe('panel')
        ->and($f(1)->empresa_id)->toBe($grupoPanel->empresa_id)
        ->and($f(1)->fechas_origen)->toBe('panel')
        ->and($f(1)->modalidad)->toBe('bonificado')
        ->and($f(2)->empresa_origen)->toBe('grupo_fundae')
        ->and($f(2)->empresa_nombre)->toBe('FUNDAE SL')
        ->and($f(2)->empresa_id)->toBe($fundae->id)
        ->and($f(2)->codigo_grupo)->toBe('241/3')
        ->and($f(2)->fecha_fin->toDateString())->toBe('2026-12-31')
        ->and($f(3)->empresa_origen)->toBe('ficha_alumno')
        ->and($f(3)->empresa_cif)->toBe('B22222222')
        ->and($f(3)->estado)->toBe(Informe::ESTADO_SIN_FECHAS)
        ->and($f(4)->empresa_origen)->toBeNull()
        ->and($f(4)->empresa_nombre)->toBeNull();
});

it('calcula estado, progreso y resultado: aprobado = nota >= 50 y cuestionario final', function () {
    Empresa::factory()->create(['cif' => 'B33333333', 'razon_social' => 'CLIENTE SL']);
    informesGrupoFundae('100', '1', 'B33333333', '2026-12-01', '2026-12-31'); // en curso
    informesGrupoFundae('100', '2', 'B33333333', '2026-10-01', '2026-11-30'); // finalizado
    informesGrupoFundae('100', '3', 'B33333333', '2026-12-20', '2027-01-20'); // pendiente

    informesIndice('encurso@example.com', 1, 10, ['100/1']);
    informesIndice('aprobado@example.com', 2, 10, ['100/2']);
    informesIndice('suspenso@example.com', 3, 10, ['100/2']);
    informesIndice('sinquiz@example.com', 4, 10, ['100/2']);
    informesIndice('pendiente@example.com', 5, 10, ['100/3']);

    informesFakeMoodle([1 => [35, null], 2 => [80, 9], 3 => [40, 5], 4 => [90, null]], [1 => [10 => 42.5]]);
    informesSync();

    $f = fn (int $uid) => Informe::where('moodle_user_id', $uid)->first();

    expect($f(1)->estado)->toBe(Informe::ESTADO_EN_CURSO)
        ->and($f(1)->progreso_pct)->toBe(42.5)
        ->and($f(1)->nota_total)->toBe(35.0)
        ->and($f(1)->resultado)->toBeNull()
        ->and($f(2)->estado)->toBe(Informe::ESTADO_FINALIZADO)
        ->and($f(2)->resultado)->toBe(Informe::RESULTADO_APROBADO)
        ->and($f(3)->resultado)->toBe(Informe::RESULTADO_NO_APROBADO)
        ->and($f(4)->resultado)->toBe(Informe::RESULTADO_NO_APROBADO) // 90 puntos pero sin cuestionario final
        ->and($f(5)->estado)->toBe(Informe::ESTADO_PENDIENTE)
        ->and($f(5)->nota_total)->toBeNull();
});

it('decide si el curso terminó con la fecha de España', function () {
    informesGrupoFundae('200', '1', 'B44444444', '2026-12-01', '2026-12-15');
    informesIndice('a@example.com', 1, 10, ['200/1']);
    informesFakeMoodle([1 => [60, 8]]);

    // 15/12 a las 23:30 UTC = 16/12 a las 00:30 en Madrid → ya terminó
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-15 23:30:00', 'UTC'));
    informesSync();
    expect(Informe::first()->estado)->toBe(Informe::ESTADO_FINALIZADO);

    // 15/12 a las 22:30 UTC = 23:30 en Madrid → sigue en curso
    $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-15 22:30:00', 'UTC'));
    informesSync();
    expect(Informe::first()->estado)->toBe(Informe::ESTADO_EN_CURSO);
});

it('no vuelve a preguntar a Moodle por un finalizado con resultado definitivo', function () {
    informesGrupoFundae('300', '1', 'B55555555', '2026-10-01', '2026-11-30');
    informesIndice('a@example.com', 1, 10, ['300/1']);
    informesFakeMoodle([1 => [80, 9]]);

    expect(informesSync()['consultas_moodle'])->toBe(1)
        ->and(informesSync()['consultas_moodle'])->toBe(0)
        ->and(Informe::first()->resultado)->toBe(Informe::RESULTADO_APROBADO);
});

it('sin fechas conocidas nunca marca "no aprobado" (el curso podría seguir abierto)', function () {
    informesIndice('a@example.com', 1, 10, [], ['ultimo_acceso' => '2026-12-01']);
    informesFakeMoodle([1 => [20, null]]);

    informesSync();

    expect(Informe::first()->estado)->toBe(Informe::ESTADO_SIN_FECHAS)
        ->and(Informe::first()->resultado)->toBeNull();
});

it('con --dry-run no escribe nada', function () {
    informesGrupoFundae('300', '1', 'B55555555', '2026-10-01', '2026-11-30');
    informesIndice('a@example.com', 1, 10, ['300/1']);
    informesFakeMoodle([1 => [80, 9]]);

    $this->artisan('informes:sincronizar', ['--dry-run' => true])->assertSuccessful();

    expect(Informe::count())->toBe(0);
});

it('solo sincroniza la empresa pedida y borra lo que ya no está en Moodle', function () {
    informesGrupoFundae('400', '1', 'B66666666', '2026-12-01', '2026-12-31');
    informesGrupoFundae('400', '2', 'B77777777', '2026-12-01', '2026-12-31');
    informesIndice('a@example.com', 1, 10, ['400/1']);
    $b = informesIndice('b@example.com', 2, 10, ['400/2']);
    informesFakeMoodle([]);

    informesSync('B66666666');
    expect(Informe::pluck('empresa_cif')->all())->toBe(['B66666666']);

    informesSync();
    expect(Informe::count())->toBe(2);

    // Sale de Moodle: su fila de Moodle se borra y el grupo FUNDAE vuelve como "no localizado"
    $b->delete();
    informesSync();
    expect(Informe::whereNotNull('moodle_user_id')->pluck('moodle_user_id')->all())->toBe([1])
        ->and(Informe::where('origen_clave', 'grupo:400/2')->value('aviso_moodle'))->toBe(Informe::AVISO_NO_LOCALIZADO);
});

it('incluye a todos los alumnos de los grupos del Panel y de FUNDAE aunque no estén en Moodle', function () {
    Empresa::factory()->create(['cif' => 'B88888888', 'razon_social' => 'OCHO SL']);
    \App\Models\AccionFormativa::factory()->create(['numero_accion' => 500, 'denominacion' => 'Excel 40h m']);

    // Grupo FUNDAE en curso que Moodle no tiene (dos participantes en el grupo)
    Grupo::create(['grupo_id' => '1', 'codigo_grupo' => '7', 'codigo_grupo_accion_formativa' => '500', 'cif' => 'B88888888',
        'denominacion' => 'B88888888 OCHO SL Ana Ruiz Excel 40h T1D', 'inicio' => '2026-12-01', 'fin' => '2026-12-31',
        'estado' => 'Válido', 'numero_participantes' => 2]);

    // Grupo del Panel con un alumno aún sin matricular en Moodle
    $g = GrupoFormativo::factory()->create(['fecha_inicio' => '2026-12-20', 'fecha_fin' => '2027-01-20', 'estado' => 'comunicado']);
    $alumno = Alumno::factory()->create(['email' => 'pendiente@example.com']);
    $pivot = GrupoFormativoAlumno::create(['grupo_formativo_id' => $g->id, 'alumno_id' => $alumno->id, 'estado_moodle' => 'pendiente']);

    // Grupo del Panel matriculado (con usuario y curso de Moodle) que aún no está en el índice: se piden sus notas
    $g2 = GrupoFormativo::factory()->create(['candidato_id' => $g->candidato_id, 'moodle_course_id' => 30,
        'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31']);
    $alumno2 = Alumno::factory()->create(['email' => 'nuevo@example.com']);
    $pivot2 = GrupoFormativoAlumno::create(['grupo_formativo_id' => $g2->id, 'alumno_id' => $alumno2->id,
        'moodle_user_id' => 9, 'estado_moodle' => 'matriculado']);

    // Grupo cancelado: no sale
    $g3 = GrupoFormativo::factory()->create(['candidato_id' => $g->candidato_id, 'estado' => 'cancelado']);
    GrupoFormativoAlumno::create(['grupo_formativo_id' => $g3->id, 'alumno_id' => Alumno::factory()->create()->id, 'estado_moodle' => 'pendiente']);

    informesFakeMoodle([9 => [55, 8]], [9 => [30 => 70]]);
    $s = informesSync();

    $fundae = Informe::where('origen_clave', 'grupo:500/7')->first();
    expect($fundae->aviso_moodle)->toBe(Informe::AVISO_NO_LOCALIZADO)
        ->and($fundae->estado)->toBe(Informe::ESTADO_EN_CURSO)
        ->and($fundae->empresa_nombre)->toBe('OCHO SL')
        ->and($fundae->nombre_completo)->toBe('OCHO SL Ana Ruiz (2 participantes)')
        ->and($fundae->nunca_entro)->toBeFalse();

    $pend = Informe::where('origen_clave', 'pivot:'.$pivot->id)->first();
    expect($pend->aviso_moodle)->toBe(Informe::AVISO_PENDIENTE_MATRICULAR)
        ->and($pend->estado)->toBe(Informe::ESTADO_PENDIENTE);

    $nuevo = Informe::where('origen_clave', 'pivot:'.$pivot2->id)->first();
    expect($nuevo->aviso_moodle)->toBeNull()
        ->and($nuevo->progreso_pct)->toBe(70.0)
        ->and($nuevo->nota_total)->toBe(55.0)
        ->and($nuevo->resultado)->toBe(Informe::RESULTADO_APROBADO);

    expect(Informe::count())->toBe(3)
        ->and($s['sin_moodle'])->toBe(3);

    // En la pantalla: KPI "Sin datos de Moodle" con el aviso; no cuentan como "nunca ha entrado"
    Livewire::actingAs(User::factory()->create())->test(InformesIndex::class)
        ->call('abrirVista', 'sin_moodle')
        ->assertSee('No localizado en Moodle')
        ->assertSee('Pendiente de matricular en Moodle')
        ->assertDontSee('nuevo@example.com');
    expect(Informe::nuncaEntro()->count())->toBe(0);
});

it('filtra por empresa y año, y descarga el Excel', function () {
    $user = User::factory()->create();
    $base = ['moodle_course_id' => 10, 'curso_nombre' => 'Excel', 'resultado' => null, 'actualizado_en' => now()];
    Informe::create($base + ['moodle_user_id' => 1, 'email' => 'a@example.com', 'empresa_cif' => 'B1', 'empresa_nombre' => 'UNO SL',
        'estado' => 'finalizado', 'fecha_inicio' => '2026-03-01', 'fecha_fin' => '2026-04-01']);
    Informe::create($base + ['moodle_user_id' => 2, 'email' => 'b@example.com', 'empresa_cif' => 'B2', 'empresa_nombre' => 'DOS SL',
        'estado' => 'finalizado', 'fecha_inicio' => '2026-03-01', 'fecha_fin' => '2026-04-01']);
    Informe::create($base + ['moodle_user_id' => 3, 'email' => 'c@example.com', 'empresa_cif' => 'B1', 'empresa_nombre' => 'UNO SL',
        'estado' => 'finalizado', 'fecha_inicio' => '2025-03-01', 'fecha_fin' => '2025-04-01']);

    Livewire::actingAs($user)->test(InformesIndex::class)
        ->assertSet('anio', '2026')
        ->assertSee('a@example.com')->assertSee('b@example.com')->assertDontSee('c@example.com')
        ->set('empresa', 'B1')
        ->assertSee('a@example.com')->assertDontSee('b@example.com')
        ->set('anio', '2025')
        ->assertSee('c@example.com')->assertDontSee('a@example.com')
        ->call('exportar')
        ->assertFileDownloaded();
});

it('descarga el PDF de una empresa y lo rechaza sin empresa', function () {
    \Spatie\Permission\Models\Role::findOrCreate('admin');
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    Informe::create(['moodle_user_id' => 1, 'moodle_course_id' => 10, 'email' => 'a@example.com', 'nombre' => 'Ana',
        'curso_nombre' => 'Excel', 'empresa_cif' => 'B1', 'empresa_nombre' => 'UNO SL', 'estado' => 'finalizado',
        'resultado' => 'aprobado', 'nota_total' => 80, 'cuestionario_final' => true,
        'fecha_inicio' => '2026-03-01', 'fecha_fin' => '2026-04-01']);

    $this->actingAs($admin)->get(route('webcurso.informes'))->assertOk();

    $this->actingAs($admin)->get(route('webcurso.informes.pdf', ['empresa' => 'B1', 'anio' => 2026]))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    $this->actingAs($admin)->get(route('webcurso.informes.pdf', ['empresa' => '', 'anio' => 2026]))->assertStatus(422);
});

it('cuenta la actividad (progreso o notas) como acceso al curso aunque Moodle no registre el último acceso', function () {
    $base = ['moodle_course_id' => 10, 'estado' => 'en_curso', 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31'];
    $conNota = Informe::create($base + ['moodle_user_id' => 1, 'email' => 'a@example.com', 'nota_total' => 60]);
    $conProgreso = Informe::create($base + ['moodle_user_id' => 2, 'email' => 'b@example.com', 'progreso_pct' => 10]);
    $nada = Informe::create($base + ['moodle_user_id' => 3, 'email' => 'c@example.com', 'progreso_pct' => 0]);

    expect($conNota->nunca_entro)->toBeFalse()
        ->and($conProgreso->nunca_entro)->toBeFalse()
        ->and($nada->nunca_entro)->toBeTrue()
        ->and(Informe::nuncaEntro()->pluck('moodle_user_id')->all())->toBe([3]);
});

it('descarga el PDF de un alumno con todos sus cursos del año y las notas por actividad', function () {
    \Spatie\Permission\Models\Role::findOrCreate('admin');
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    informesFakeMoodle([1 => [80, 9]]);

    $base = ['moodle_user_id' => 1, 'email' => 'ana@example.com', 'nombre' => 'Ana', 'apellidos' => 'García'];
    $uno = Informe::create($base + ['moodle_course_id' => 10, 'curso_nombre' => 'Excel', 'estado' => 'finalizado',
        'resultado' => 'aprobado', 'fecha_inicio' => '2026-03-01', 'fecha_fin' => '2026-04-01']);
    Informe::create($base + ['moodle_course_id' => 20, 'curso_nombre' => 'Word', 'estado' => 'en_curso',
        'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31']);

    $this->actingAs($admin)->get(route('webcurso.informes.pdf.alumno', ['informe' => $uno->id, 'anio' => 2026]))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    // Un PDF por cada curso del alumno: se piden las notas de los dos cursos
    Http::assertSentCount(2);

    Livewire::actingAs($admin)->test(InformesIndex::class)
        ->assertSee(route('webcurso.informes.pdf.alumno', ['informe' => $uno->id, 'anio' => '2026']), false);
});

it('lista los alumnos de Aulasystem como referencia, sin pedir nada a Moodle ni sacarlos en el PDF del cliente', function () {
    $aula = \App\Models\AccionFormativa::factory()->create(['numero_accion' => 54, 'denominacion' => 'Excel 365 intermedio 30h a',
        'nif_proveedor_plataforma' => 'B41273392']);
    \App\Models\AccionFormativa::factory()->create(['numero_accion' => 81, 'denominacion' => 'Inglés pack i 60h a',
        'nif_proveedor_plataforma' => 'B41273392']);
    Empresa::factory()->create(['cif' => 'A08000000', 'razon_social' => 'BARCELONESA SA']);

    // 1) Grupo del Panel en una acción de Aulasystem
    $g = GrupoFormativo::factory()->create(['accion_formativa_id' => $aula->id, 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31']);
    $alumno = Alumno::factory()->create(['email' => 'aula@example.com', 'nif' => '11111111H']);
    GrupoFormativoAlumno::create(['grupo_formativo_id' => $g->id, 'alumno_id' => $alumno->id, 'estado_moodle' => 'aulasystem']);

    // 2) Participante bonificado FUNDAE
    \App\Models\ParticipanteBonificado::create(['nif_participante' => '22222222J', 'nombre' => 'CARLA MARTI', 'cif' => 'A08000000',
        'id_codigo_grupo' => '(107459) 54/3', 'estado' => 'Finalizado', 'fecha_inicio' => '2026-05-01', 'fecha_fin' => '2026-05-31']);
    informesGrupoFundae('54', '3', 'A08000000', '2026-05-01', '2026-05-31'); // ya cubierto por el participante

    // 3) Grupo FUNDAE sin participante: el alumno sale de la denominación
    Grupo::create(['grupo_id' => '9', 'codigo_grupo' => '3', 'codigo_grupo_accion_formativa' => '81', 'cif' => 'A07234636',
        'denominacion' => 'A07234636 Viajes Es freus SA Bessy Gonzalez Inglés pack i 60h T2A',
        'inicio' => '2026-10-26', 'fin' => '2026-12-25', 'estado' => 'Válido']);

    informesFakeMoodle([]);
    $s = informesSync();

    $aulas = Informe::where('plataforma', Informe::PLATAFORMA_AULASYSTEM)->get()->keyBy('origen_clave');
    expect($s['aulasystem'])->toBe(3)
        ->and($aulas->keys()->sort()->values()->all())->toBe(['fundae:22222222J:54/3', 'grupo:81/3', 'pivot:'.GrupoFormativoAlumno::first()->id])
        ->and($aulas['fundae:22222222J:54/3']->empresa_nombre)->toBe('BARCELONESA SA')
        ->and($aulas['fundae:22222222J:54/3']->estado)->toBe(Informe::ESTADO_FINALIZADO)
        ->and($aulas['grupo:81/3']->nombre)->toBe('Viajes Es freus SA Bessy Gonzalez')
        ->and($aulas['grupo:81/3']->estado)->toBe(Informe::ESTADO_EN_CURSO)
        ->and($aulas['grupo:81/3']->nunca_entro)->toBeFalse()
        ->and($aulas['grupo:81/3']->progreso_pct)->toBeNull();
    Http::assertNothingSent();

    $user = User::factory()->create();
    Livewire::actingAs($user)->test(InformesIndex::class)
        ->call('abrirVista', 'aulasystem')
        ->assertSee('Consultar progreso y resultado en Aulasystem')
        ->assertSee('Carla Marti');

    // No cuentan como "sin dato" ni salen en el PDF del cliente
    expect(InformesIndex::aplicarVista(Informe::query(), 'sin_dato')->count())->toBe(0);
    \Spatie\Permission\Models\Role::findOrCreate('admin');
    $user->assignRole('admin');
    $this->actingAs($user)->get(route('webcurso.informes.pdf', ['empresa' => 'A08000000', 'anio' => 2026]))->assertNotFound();
    $this->actingAs($user)->get(route('webcurso.informes.pdf.alumno', ['informe' => $aulas['grupo:81/3']->id]))->assertStatus(422);
});

it('no duplica al alumno que tiene dos matrículas del Panel en el mismo aula de Moodle (caso producción)', function () {
    // El mismo alumno, mismo usuario (4502) y misma aula (252), en dos grupos del Panel: p. ej. un reinicio
    $g1 = GrupoFormativo::factory()->create(['moodle_course_id' => 252, 'fecha_inicio' => '2026-11-01', 'fecha_fin' => '2026-11-30']);
    $g2 = GrupoFormativo::factory()->create(['moodle_course_id' => 252, 'fecha_inicio' => '2026-12-11', 'fecha_fin' => '2026-12-31',
        'empresa_id' => $g1->empresa_id, 'candidato_id' => $g1->candidato_id]);
    $alumno = Alumno::factory()->create(['email' => 'sergio@example.com', 'empresa_id' => $g1->empresa_id]);
    foreach ([$g1, $g2] as $g) {
        GrupoFormativoAlumno::create(['grupo_formativo_id' => $g->id, 'alumno_id' => $alumno->id,
            'moodle_user_id' => 4502, 'estado_moodle' => 'matriculado']);
    }
    // Pivot sin email coincidente en Moodle: las dos matrículas entran por la vía "fuera del índice"
    informesFakeMoodle([4502 => [60.0, 8.0]], [4502 => [252 => 40.0]]);

    informesSync();
    informesSync();   // y repetir no rompe

    expect(Informe::where('moodle_user_id', 4502)->where('moodle_course_id', 252)->count())->toBe(1);

    // Y si además está en el índice de Moodle, tampoco
    informesIndice('sergio@example.com', 4502, 252);
    informesSync();
    expect(Informe::where('moodle_user_id', 4502)->where('moodle_course_id', 252)->count())->toBe(1);
});
