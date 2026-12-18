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

    // Sale de Moodle: su fila se borra y el grupo pasa a "Posibles sin matricular"
    $b->delete();
    informesSync();
    expect(Informe::whereNotNull('moodle_user_id')->pluck('moodle_user_id')->all())->toBe([1])
        ->and(Informe::where('origen_clave', 'falta:400/2')->value('aviso_moodle'))->toBe(Informe::AVISO_SIN_MATRICULAR);
});

it('un grupo abierto en el Panel que no existe en Grupos no sale; el recién matriculado sí', function () {
    // 248/100: se creó el grupo pero nunca se ejecutó
    $g = GrupoFormativo::factory()->create(['fecha_inicio' => '2026-12-20', 'fecha_fin' => '2027-01-20', 'estado' => 'abierto', 'id_grupo_fundae' => 100]);
    GrupoFormativoAlumno::create(['grupo_formativo_id' => $g->id, 'alumno_id' => Alumno::factory()->create()->id, 'estado_moodle' => 'pendiente']);

    // Matriculado desde el Panel después de la última captura del índice: se piden sus notas
    informesIndice('otro@example.com', 1, 99, [], ['capturado_en' => now()->subHours(8), 'ultimo_acceso' => '2026-12-01']);
    $g2 = GrupoFormativo::factory()->create(['candidato_id' => $g->candidato_id, 'moodle_course_id' => 30,
        'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31']);
    $pivot2 = GrupoFormativoAlumno::create(['grupo_formativo_id' => $g2->id,
        'alumno_id' => Alumno::factory()->create(['email' => 'nuevo@example.com'])->id, 'moodle_user_id' => 9, 'estado_moodle' => 'matriculado']);

    informesFakeMoodle([9 => [55, 8]], [9 => [30 => 70]]);
    informesSync();

    $nuevo = Informe::where('origen_clave', 'pivot:'.$pivot2->id)->first();
    expect(Informe::count())->toBe(2)
        ->and($nuevo->aviso_moodle)->toBeNull()
        ->and($nuevo->progreso_pct)->toBe(70.0)
        ->and($nuevo->resultado)->toBe(Informe::RESULTADO_APROBADO);
});

it('sin fechas: activa en Moodle es en curso y caducada es finalizado con su resultado', function () {
    informesIndice('activa@example.com', 1, 10, [], ['activa' => true, 'ultimo_acceso' => '2026-12-01']);
    informesIndice('aprobada@example.com', 2, 10, [], ['activa' => false, 'ultimo_acceso' => '2026-05-01']);
    informesIndice('suspensa@example.com', 3, 10, [], ['activa' => false, 'ultimo_acceso' => '2026-05-01']);
    informesIndice('estrena@example.com', 4, 10, [], ['activa' => true]);       // nunca ha entrado
    informesIndice('vieja@example.com', 5, 10, [], ['activa' => false]);        // caducada sin entrar: no se sabe el año
    informesIndice('pasada@example.com', 6, 10, [], ['activa' => false, 'ultimo_acceso' => '2024-05-01']);

    informesFakeMoodle([2 => [80, 9], 3 => [20, null]]);
    $s = informesSync();

    $f = fn (int $uid) => Informe::where('moodle_user_id', $uid)->first();
    expect($f(1)->estado)->toBe(Informe::ESTADO_EN_CURSO)
        ->and($f(2)->estado)->toBe(Informe::ESTADO_FINALIZADO)
        ->and($f(2)->resultado)->toBe(Informe::RESULTADO_APROBADO)
        ->and($f(3)->resultado)->toBe(Informe::RESULTADO_NO_APROBADO)
        ->and($f(4)->nunca_entro)->toBeTrue()
        ->and($f(5))->toBeNull()
        ->and($f(6))->toBeNull()
        ->and($s['sin_empresa'])->toBe(4)
        ->and(Informe::query()->delAnio(2026)->count())->toBe(4)
        ->and(Informe::query()->delAnio(2025)->count())->toBe(0);
});

it('grupo de varios alumnos: una fila por alumno, y aparte "2 de 3" si falta alguien', function () {
    \App\Models\AccionFormativa::factory()->create(['numero_accion' => 500, 'denominacion' => 'Excel avanzado 40h m']);
    informesGrupoFundae('500', '7', 'B88888888', '2026-12-01', '2026-12-31')->update(['numero_participantes' => 3]);
    foreach ([1, 2, 3] as $uid) {
        informesIndice("a{$uid}@example.com", $uid, 10, ['0500 / 07'], ['activa' => true]);   // código con ceros
    }
    informesFakeMoodle([]);

    $s = informesSync();
    expect(Informe::count())->toBe(3)
        ->and(Informe::pluck('codigo_grupo')->unique()->all())->toBe(['500/7'])
        ->and(Informe::pluck('empresa_cif')->unique()->all())->toBe(['B88888888'])
        ->and($s['grupos_con_faltas'])->toBe(0);

    MoodleMatriculaIndex::where('moodle_user_id', 3)->delete();
    \App\Models\ParticipanteBonificado::create(['nif_participante' => '33333333P', 'nombre' => 'ROSA GIL MAS', 'cif' => 'B88888888', 'id_codigo_grupo' => '(1) 500/7']);
    $s = informesSync();

    $falta = Informe::where('origen_clave', 'falta:500/7')->first();
    expect($s['grupos_con_faltas'])->toBe(1)
        ->and($s['alumnos_que_faltan'])->toBe(1)
        ->and($s['guardadas'])->toBe(2)
        ->and($falta->num_participantes)->toBe(3)
        ->and($falta->num_en_moodle)->toBe(2)
        ->and($falta->aviso_detalle)->toBe(['encontrados' => ['Nombre1 Apellido1', 'Nombre2 Apellido2'], 'faltan' => ['Rosa Gil Mas']]);

    // Aparte: no está en la lista ni en los totales
    Livewire::actingAs(User::factory()->create())->test(InformesIndex::class)
        ->assertViewHas('kpis', fn ($k) => $k['total'] === 2 && $k['en_curso'] === 2 && $k['sin_matricular'] === 1 && $k['alumnos_que_faltan'] === 1)
        ->assertDontSee('Rosa Gil Mas')
        ->call('abrirVista', 'sin_matricular')
        ->assertSee('2 de 3 en Moodle')
        ->assertSee('Rosa Gil Mas')
        ->call('exportar')
        ->assertFileDownloaded();
});

it('sincronizar una sola empresa no crea faltas falsas ni borra las de otras', function () {
    informesGrupoFundae('600', '1', 'B10000001', '2026-12-01', '2026-12-31');
    informesGrupoFundae('600', '2', 'B20000002', '2026-12-01', '2026-12-31');
    informesGrupoFundae('600', '3', 'B30000003', '2026-12-01', '2026-12-31');
    informesIndice('a@example.com', 1, 10, ['600/1']);
    informesIndice('b@example.com', 2, 10, ['600/2']);
    informesFakeMoodle([]);

    informesSync();
    informesSync('B10000001');

    expect(Informe::whereNotNull('aviso_moodle')->pluck('origen_clave')->all())->toBe(['falta:600/3'])
        ->and(Informe::query()->alumnos()->count())->toBe(2);
});

it('localiza al alumno del grupo por DNI o por nombre, y ante la duda no lo asigna', function () {
    \App\Models\AccionFormativa::factory()->create(['numero_accion' => 700, 'denominacion' => 'Excel avanzado 40h m']);
    $curso = ['curso_fullname' => 'Excel avanzado (Prof. David)', 'activa' => true, 'ultimo_acceso' => '2026-12-10'];
    $grupo = fn (string $n, string $alumno) => informesGrupoFundae('700', $n, "B7000000{$n}", '2026-12-01', '2026-12-31')
        ->update(['denominacion' => "B7000000{$n} EMPRESA SL {$alumno} Excel avanzado 40h T1D"]);

    // 1) DNI del participante → email de su ficha
    $grupo('1', 'Otra Cosa');
    \App\Models\ParticipanteBonificado::create(['nif_participante' => '44444444A', 'nombre' => 'EVA SOL', 'id_codigo_grupo' => '(1) 700/1']);
    Alumno::factory()->create(['nif' => '44444444A', 'email' => 'eva@example.com']);
    informesIndice('eva@example.com', 1, 10, [], ['nombre' => 'Eva', 'apellidos' => 'Sol'] + $curso);

    // 2) Nombre en la denominación
    $grupo('2', 'Luis Peña Ros');
    informesIndice('luis@example.com', 2, 10, [], ['nombre' => 'Luis', 'apellidos' => 'Peña Ros'] + $curso);

    // 3) Dos alumnos con el mismo nombre: dudoso
    $grupo('3', 'Ana Ruiz Gil');
    informesIndice('ana1@example.com', 3, 10, [], ['nombre' => 'Ana', 'apellidos' => 'Ruiz Gil'] + $curso);
    informesIndice('ana2@example.com', 4, 10, [], ['nombre' => 'Ana', 'apellidos' => 'Ruiz Gil'] + $curso);

    // 4) El nombre coincide pero en otro curso: no es ese grupo
    $grupo('4', 'Joan Mir Pou');
    informesIndice('joan@example.com', 5, 20, [], ['nombre' => 'Joan', 'apellidos' => 'Mir Pou', 'curso_fullname' => 'Word básico'] + $curso);

    informesFakeMoodle([]);
    informesSync();

    $codigo = fn (int $uid) => Informe::where('moodle_user_id', $uid)->value('codigo_grupo');
    expect($codigo(1))->toBe('700/1')
        ->and($codigo(2))->toBe('700/2')
        ->and($codigo(3))->toBeNull()
        ->and($codigo(4))->toBeNull()
        ->and($codigo(5))->toBeNull()
        ->and(Informe::whereNotNull('aviso_moodle')->orderBy('origen_clave')->pluck('origen_clave')->all())->toBe(['falta:700/3', 'falta:700/4']);
});

it('muestra autónomos y particulares matriculados en Moodle aunque no tengan acción/grupo', function () {
    $alumno = Alumno::factory()->create(['email' => 'auto@example.com']);
    $base = ['candidato_id' => \App\Models\Candidato::factory()->create()->id,
        'accion_formativa_id' => \App\Models\AccionFormativa::factory()->create()->id, 'moodle_course_id' => 10, 'tutor_id' => \App\Models\Tutor::factory()->create()->id,
        'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31', 'estado' => 'matriculado'];
    \App\Models\MatriculaAutonoma::create($base + ['alumno_id' => $alumno->id, 'moodle_user_id' => 1, 'modalidad' => 'autonomo_2x1']);
    \App\Models\MatriculaAutonoma::create($base + ['alumno_id' => Alumno::factory()->create(['email' => 'part@example.com'])->id,
        'moodle_user_id' => 2, 'modalidad' => 'particular']);
    informesIndice('auto@example.com', 1, 10);
    informesIndice('part@example.com', 2, 10);
    informesFakeMoodle([]);
    informesSync();

    expect(Informe::orderBy('moodle_user_id')->pluck('modalidad')->all())->toBe(['autonomo', 'particular'])
        ->and(Informe::pluck('estado')->unique()->all())->toBe([Informe::ESTADO_EN_CURSO]);
});

it('sin grupo en Moodle ni ficha en Candidatos es autónomo; con un grupo desconocido no se le pone tipo', function () {
    informesIndice('solo@example.com', 1, 10, [], ['activa' => true]);
    informesIndice('grupo@example.com', 2, 10, ['999/9'], ['activa' => true]);
    informesFakeMoodle([]);
    informesSync();

    expect(Informe::where('moodle_user_id', 1)->value('modalidad'))->toBe('autonomo')
        ->and(Informe::where('moodle_user_id', 2)->value('modalidad'))->toBeNull();
});

it('un curso antiguo del alumno no hereda el grupo FUNDAE de su curso actual (caso producción)', function () {
    \App\Models\AccionFormativa::factory()->create(['numero_accion' => 272, 'denominacion' => 'Claude desde cero 40h m']);
    informesGrupoFundae('272', '3', 'B27200003', '2026-10-03', '2026-12-15');
    \App\Models\ParticipanteBonificado::create(['nif_participante' => '55555555B', 'nombre' => 'ALBERT TRES', 'id_codigo_grupo' => '(1) 272/3']);
    Alumno::factory()->create(['nif' => '55555555B', 'email' => 'albert@example.com']);
    // Primero en el índice, el curso de 2024 sin grupo en Moodle
    informesIndice('albert@example.com', 1, 322, [], ['nombre' => 'Albert', 'apellidos' => 'Tres', 'curso_fullname' => '65 aplicaciones de ChatGPT',
        'activa' => false, 'matricula_inicio' => '2024-10-24', 'matricula_fin' => '2024-12-30', 'ultimo_acceso' => '2024-12-16']);
    informesIndice('albert@example.com', 1, 607, ['272/3'], ['nombre' => 'Albert', 'apellidos' => 'Tres', 'curso_fullname' => 'Claude desde cero',
        'activa' => false, 'matricula_inicio' => '2026-10-03', 'matricula_fin' => '2026-12-15', 'ultimo_acceso' => '2026-10-27']);
    informesFakeMoodle([]);
    informesSync();

    expect(Informe::where('moodle_course_id', 607)->value('codigo_grupo'))->toBe('272/3')
        ->and(Informe::where('moodle_course_id', 322)->exists())->toBeFalse()   // es de 2024: no sale en 2026
        ->and(Informe::whereNotNull('aviso_moodle')->count())->toBe(0);
});

it('si el alumno repite aula con dos grupos, usa el más reciente ya empezado', function () {
    informesGrupoFundae('800', '1', 'B80000001', '2026-02-01', '2026-03-01');
    informesGrupoFundae('800', '2', 'B80000001', '2026-12-01', '2026-12-31');
    informesIndice('a@example.com', 1, 10, ['800/1', '800/2'], ['activa' => true, 'ultimo_acceso' => '2026-12-10']);
    informesFakeMoodle([]);
    informesSync();

    expect(Informe::sole()->codigo_grupo)->toBe('800/2')
        ->and(Informe::sole()->estado)->toBe(Informe::ESTADO_EN_CURSO);
});

it('el índice guarda si la matrícula sigue activa y descarta a los profesores y la portada del sitio', function () {
    Http::fake(function ($request) {
        parse_str($request->body(), $d);
        $opciones = collect($d['options'] ?? [])->pluck('value', 'name');
        $activas = $opciones->get('onlyactive') === '1';
        $u = fn (int $id, string $rol) => ['id' => $id, 'email' => "u{$id}@example.com", 'customfields' => [['shortname' => 'CIF', 'value' => ' b-12345678 '], ['shortname' => 'Grupo_formativo', 'value' => '0151/63']], 'firstname' => 'U', 'lastname' => (string) $id, 'roles' => [['shortname' => $rol]]];

        return match ($d['wsfunction'] ?? '') {
            'core_course_get_courses_by_field' => Http::response(['courses' => [
                ['id' => 1, 'fullname' => 'Portada del sitio', 'format' => 'site'], ['id' => 10, 'fullname' => 'Excel']]]),
            'core_enrol_get_enrolled_users' => Http::response($opciones->has('withcapability') ? [['id' => 3, 'username' => 'tutor']] : ($activas ? [$u(1, 'student'), $u(3, 'editingteacher')]
                : [$u(1, 'student'), $u(2, 'student'), $u(3, 'editingteacher')])),
            default => Http::response([]),
        };
    });
    $this->artisan('encuestas-calidad:snapshot-moodle')->assertSuccessful();

    expect(MoodleMatriculaIndex::orderBy('moodle_user_id')->get()->mapWithKeys(fn ($m) => [$m->moodle_user_id => $m->activa])->all())
        ->toBe([1 => true, 2 => false])
        ->and(MoodleMatriculaIndex::first()->ficha_cif)->toBe('B12345678')
        ->and(MoodleMatriculaIndex::first()->ficha_grupo)->toBe('151/63');
});

it('lee de Moodle las fechas de cada matrícula y, sin ellas, sigue funcionando', function () {
    config(['informes_moodle.reporte_fechas_id' => 5]);
    $fila = fn (int $uid, string $ini, string $fin) => ['columns' => [
        '<a href="https://aula.test/course/view.php?id=10">Excel</a>',
        '<a href="https://aula.test/user/profile.php?id='.$uid.'">Alumno '.$uid.'</a>', 'Matriculación manual', $ini, $fin]];
    $cabeceras = ['Nombre completo del curso con enlace', 'Nombre completo con enlace', 'Nombre', 'Fecha de inicio de la matriculación', 'Fecha de fin de la matriculación'];
    $falla = false;
    Http::fake(function ($request) use ($fila, &$cabeceras, &$falla) {
        parse_str($request->body(), $d);
        $opciones = collect($d['options'] ?? [])->pluck('value', 'name');

        return match ($d['wsfunction'] ?? '') {
            'core_reportbuilder_retrieve_report' => Http::response($falla
                ? ['exception' => 'x', 'errorcode' => 'accessexception', 'message' => 'No permitido']
                : ['data' => ['headers' => $cabeceras, 'totalrowcount' => 4, 'rows' => [
                    $fila(1, 'martes, 1 de diciembre de 2026, 00:00', 'viernes, 1 de enero de 2027, 00:59'),
                    $fila(2, 'Wednesday, 4 March 2026, 12:00 AM', 'Friday, 3 April 2026, 11:59 PM'),
                    $fila(3, 'miércoles, 22 de junio de 2022, 06:00', 'sábado, 13 de agosto de 2022, 00:59'),
                    $fila(4, 'miércoles, 22 de junio de 2022, 06:00', '')]]]),
            'core_course_get_courses_by_field' => Http::response(['courses' => [['id' => 10, 'fullname' => 'Excel']]]),
            'core_enrol_get_enrolled_users' => Http::response($opciones->has('withcapability') ? []
                : array_map(fn ($i) => ['id' => $i, 'email' => "u{$i}@example.com"], [1, 2, 3, 4])),
            default => Http::response([]),
        };
    });

    // Con un fallo de permisos el índice se crea igual, sin fechas
    $falla = true;
    $this->artisan('encuestas-calidad:snapshot-moodle')->expectsOutputToContain('No se pudieron leer las fechas')->assertSuccessful();
    expect(MoodleMatriculaIndex::count())->toBe(4)->and(MoodleMatriculaIndex::whereNotNull('matricula_inicio')->count())->toBe(0);
    informesSync();
    expect(Informe::count())->toBe(4);   // activas sin fechas y sin estrenar: todas parecen de ahora

    $falla = false;
    $this->artisan('encuestas-calidad:snapshot-moodle')->assertSuccessful();
    informesSync();

    // El 3 (2022) y el 4 (2022, sin fin) no son de este año y desaparecen
    $f = Informe::orderBy('moodle_user_id')->get()->keyBy('moodle_user_id');
    expect($f->keys()->all())->toBe([1, 2])
        ->and($f[1]->estado)->toBe(Informe::ESTADO_EN_CURSO)
        ->and($f[1]->fecha_inicio->toDateString())->toBe('2026-12-01')
        ->and($f[1]->fecha_fin->toDateString())->toBe('2026-12-31')
        ->and($f[1]->fechas_origen)->toBe('moodle')
        ->and($f[2]->estado)->toBe(Informe::ESTADO_FINALIZADO)
        ->and($f[2]->fecha_fin->toDateString())->toBe('2026-04-03');

    // Columna de inicio de «Finalización del curso» (mismo nombre, vacía): aviso claro
    $m = Mockery::mock(\Modules\Moodle\Services\MoodleService::class);
    $m->shouldReceive('getReporteMoodle')->andReturn(['headers' => $cabeceras, 'total' => 1,
        'rows' => [$fila(1, '', 'viernes, 1 de enero de 2027, 00:59')['columns']]]);
    expect(fn () => (new \App\Services\Webcurso\MoodleFechasMatricula($m))->leer(5))->toThrow(RuntimeException::class, 'Inscripción');

    // Informe mal configurado: aviso claro
    $cabeceras = ['Curso', 'Alumno', 'Nombre', 'Otra', 'Otra más'];
    $this->artisan('encuestas-calidad:snapshot-moodle')->expectsOutputToContain('Fecha de inicio de la matriculación')->assertSuccessful();
});

it('la empresa sale de la ficha del Panel (encomienda) y, si no hay, del CIF de la ficha de Moodle', function () {
    $encomienda = Empresa::factory()->create(['cif' => 'B91000001', 'razon_social' => 'ENCOMIENDA SL']);
    Empresa::factory()->create(['cif' => 'B91000002', 'razon_social' => 'MOODLE SL']);
    Alumno::factory()->create(['email' => 'panel@example.com', 'empresa_id' => $encomienda->id]);
    $extra = ['activa' => true, 'ultimo_acceso' => '2026-12-01', 'ficha_cif' => 'B91000002'];
    informesIndice('panel@example.com', 1, 10, [], $extra);
    informesIndice('moodle@example.com', 2, 10, [], $extra);
    informesIndice('otro@example.com', 3, 10, [], ['ficha_cif' => 'B91000003'] + $extra);
    informesFakeMoodle([]);
    informesSync();

    $f = Informe::all()->keyBy('moodle_user_id');
    expect($f[1]->empresa_nombre)->toBe('ENCOMIENDA SL')
        ->and($f[2]->empresa_nombre)->toBe('MOODLE SL')
        ->and($f[2]->empresa_origen)->toBe('ficha_moodle')
        ->and($f[3]->empresa_nombre)->toBe('B91000003');   // CIF sin razón social conocida
});

it('localiza el grupo por la ficha de Moodle o por las fechas de la matrícula, siempre confirmándolo', function () {
    informesGrupoFundae('900', '1', 'B92000001', '2026-12-01', '2026-12-31');
    informesGrupoFundae('900', '2', 'B92000002', '2026-11-01', '2026-11-30')->update(['denominacion' => 'B92000002 DOS SL Eva Sol Mar Excel 40h T1D']);
    informesGrupoFundae('900', '3', 'B92000003', '2026-11-01', '2026-11-30');
    $dic = ['matricula_inicio' => '2026-12-01', 'matricula_fin' => '2026-12-31', 'activa' => true];
    $nov = ['matricula_inicio' => '2026-11-01', 'matricula_fin' => '2026-11-30', 'activa' => false, 'ultimo_acceso' => '2026-11-20'];

    informesIndice('ficha@example.com', 1, 10, [], ['ficha_grupo' => '900/1'] + $dic);
    informesIndice('ficha@example.com', 1, 20, [], ['ficha_grupo' => '900/1'] + $nov);      // otro curso suyo: la ficha no vale
    informesIndice('eva@example.com', 2, 10, [], ['nombre' => 'Eva', 'apellidos' => 'Sol Mar'] + $nov);   // fechas + nombre
    informesIndice('cif@example.com', 3, 10, [], ['ficha_cif' => 'B92000003'] + $nov);      // fechas + CIF
    informesIndice('duda@example.com', 4, 10, [], $nov);                                     // solo fechas: no basta
    informesFakeMoodle([]);
    $s = informesSync();

    $codigo = fn (int $uid, int $cid = 10) => Informe::where('moodle_user_id', $uid)->where('moodle_course_id', $cid)->value('codigo_grupo');
    expect($codigo(1))->toBe('900/1')
        ->and($codigo(1, 20))->toBeNull()
        ->and($codigo(2))->toBe('900/2')
        ->and($codigo(3))->toBe('900/3')
        ->and($codigo(4))->toBeNull()
        ->and($s['grupos_con_faltas'])->toBe(0);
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
