<?php

use Illuminate\Support\Facades\Route;
use App\Livewire\Webcurso\Dashboard;
use App\Livewire\Webcurso\EmpresasIndex;
use App\Livewire\Webcurso\GruposIndex;
use App\Livewire\Webcurso\EmpresasSinGrupos;
use App\Livewire\Webcurso\ImportarCsv;
use App\Livewire\Webcurso\ParticipantesBonificadosIndex;
use App\Livewire\Webcurso\CandidatosIndex;
use App\Livewire\Webcurso\CandidatoForm;
use App\Livewire\Webcurso\CandidatoEstatus;
use App\Livewire\Webcurso\TutoresIndex;
use App\Livewire\Webcurso\AccionesFormativasIndex;
use App\Livewire\Webcurso\AlumnosIndex;
use App\Livewire\Webcurso\EncuestasCalidadIndex;
use App\Livewire\Webcurso\CursosSiguientesIndex;
use App\Livewire\Webcurso\ReportesMoodleIndex;
use App\Livewire\Webcurso\EncomiendaContratosIndex;
use App\Livewire\Webcurso\BonificacionesIndex;
use App\Livewire\Webcurso\InformesIndex;
use App\Http\Controllers\Webcurso\InformesPdfController;
use App\Livewire\Zoho\BooksIndex;
use App\Http\Controllers\ZohoController;


/*
|--------------------------------------------------------------------------
| WebCurso Panel Routes
|--------------------------------------------------------------------------
|
| Rutas para el panel de gestión de empresas y grupos de formación FUNDAE.
| Todas las rutas están protegidas por autenticación y requieren rol admin.
|
*/

Route::middleware(['auth', 'role:admin|SuperAdmin'])
    ->prefix('webcurso')
    ->name('webcurso.')
    ->group(function () {
        
        // Dashboard principal
        Route::get('/', Dashboard::class)->name('dashboard');
        
        // Gestión de empresas
        Route::get('/empresas', EmpresasIndex::class)->name('empresas');
        
        // Gestión de grupos
        Route::get('/grupos', GruposIndex::class)->name('grupos');
        
        // Empresas sin grupos
        Route::get('/empresas-sin-grupos', EmpresasSinGrupos::class)->name('empresas-sin-grupos');
        
        // Importar archivos
        Route::get('/importar', ImportarCsv::class)->name('importar');

        // Participantes Bonificados FUNDAE
        Route::get('/participantes-bonificados', ParticipantesBonificadosIndex::class)->name('participantes-bonificados');
        
        // Tutores
        Route::get('/tutores', TutoresIndex::class)->name('tutores');

        // Alumnos
        Route::get('/alumnos', AlumnosIndex::class)->name('alumnos');

        // Reportes Moodle (Fase 1: alumnos no conectados)
        Route::get('/reportes-moodle', ReportesMoodleIndex::class)->name('reportes-moodle');

        // Informes: progreso y resultado de los alumnos de Moodle (webservice), por empresa
        Route::get('/informes', InformesIndex::class)->name('informes');
        Route::get('/informes/pdf', [InformesPdfController::class, 'empresa'])->name('informes.pdf');
        Route::get('/informes/pdf/alumno/{informe}', [InformesPdfController::class, 'alumno'])->name('informes.pdf.alumno');

        // Bonificaciones: XML de Finalización de Grupo FUNDAE (participantes + costes)
        Route::get('/bonificaciones', BonificacionesIndex::class)->name('bonificaciones');

        // Encuestas de Calidad FUNDAE (satisfacción del alumno)
        Route::get('/encuestas-calidad', EncuestasCalidadIndex::class)->name('encuestas-calidad');
        // "Si hizo X, ofrecer Y" — alimenta la pestaña Oportunidades
        Route::get('/cursos-siguientes', CursosSiguientesIndex::class)->name('cursos-siguientes');

        // Acciones Formativas FUNDAE
        Route::get('/acciones-formativas', AccionesFormativasIndex::class)->name('acciones-formativas');

        // Contratos de Encomienda (sistema externo)
        Route::get('/encomienda', EncomiendaContratosIndex::class)->name('encomienda');

        // Gestión de candidatos
        Route::prefix('candidatos')->name('candidatos.')->group(function () {
            Route::get('/', CandidatosIndex::class)->name('index');
            Route::get('/crear', CandidatoForm::class)->name('crear');
            Route::get('/{candidato}/editar', CandidatoForm::class)->name('editar');
            Route::get('/{candidato}/estatus', CandidatoEstatus::class)->name('estatus');
        });

        // Zoho Books
        Route::get('/zoho/books', BooksIndex::class)->name('zoho.books');
        Route::get('/zoho/connect', [ZohoController::class, 'connect'])->name('zoho.connect');
        Route::get('/zoho/disconnect', [ZohoController::class, 'disconnect'])->name('zoho.disconnect');
    });

/*
| Callback OAuth de Zoho — debe estar accesible sin role:admin porque Zoho
| no envía cookies de sesión cuando redirige de vuelta (la sesión sobrevive
| porque está en BD, pero el middleware sigue requiriendo autenticación).
*/
Route::middleware(['auth'])
    ->get('/zoho/callback', [\App\Http\Controllers\ZohoController::class, 'callback'])
    ->name('zoho.callback');
