# Informes de alumnos (Moodle por webservice)

Pantalla `/webcurso/informes` (`InformesIndex`), entrada **Informes** del menú lateral.

Responde a lo que piden los clientes:
- **¿Cómo van mis empleados?** Alumnos en curso, con progreso %, nota acumulada, cuestionario final y último acceso.
- **¿Aprobaron?** Alumnos que ya terminaron, con el resultado: aprobado / no aprobado.

Todo se filtra por **empresa** y se descarga en **Excel** (uso interno) o en **PDF por empresa** (para mandar al cliente).

## Por qué un módulo aparte

| Módulo | Fuente | Limitación |
|---|---|---|
| Reportes R1-R7 | Grupos del Panel `en_curso` | Solo 2026 y solo grupos creados en el Panel |
| Seguimiento de alumnos | BD de Moodle directa | En producción no hay usuario de solo lectura: está parado |
| **Informes** | **Webservice** (mismo token que Reportes) + índice `moodle_matricula_index` | Fechas por alumno solo si las conoce el Panel o FUNDAE |

## De dónde sale cada dato

1. **Matrículas**: el índice `moodle_matricula_index`.
   - Lo reconstruye cada noche, a las 03:30, `encuestas-calidad:snapshot-moodle` con `core_enrol_get_enrolled_users(onlyactive=0)`.
   - Incluye las matrículas caducadas.
   - Desde el 2026-12-16 guarda también `nombre` y `apellidos`, que vienen en la misma llamada.
2. **Empresa y fechas**, por este orden (se guarda el origen en `empresa_origen` / `fechas_origen`):
   1. `panel`: la matrícula del Panel. Puede ser el pivot `grupo_formativo_alumno` (por `moodle_user_id` + el curso del grupo, o el email) o una `MatriculaAutonoma`.
   2. `grupo_fundae`: el grupo de Moodle `acción/grupo` en `grupos` (o `grupos_anterior`). Da el CIF y las fechas; la razón social sale de `empresas`.
   3. `ficha_alumno`: `alumnos.empresa_id` / `empresa_texto` por email. Solo da la empresa, no las fechas.
   4. Si no se encuentra por ninguna vía: «Sin empresa identificada», con estado **Fechas desconocidas**.
3. **Nota y resultado**: `BonificacionMoodleResolver`, con `gradereport_user_get_grade_items` en vivo.
   - **Aprobado** = nota total ≥ 50 **y** cuestionario final calificado (misma regla que Reportes).
   - En finalizados, si Moodle no responde, se usa el historial de Reportes: snapshot aprobado o email R6 → aprobado; No apto R7 → no aprobado.
4. **Progreso %** de los alumnos en curso: `core_enrol_get_users_courses`, una llamada por alumno.

## Estados

| Estado | Regla (fecha de hoy en Madrid) | Resultado |
|---|---|---|
| En curso | inicio ≤ hoy ≤ fin | Solo «Aprobado» si ya cumple la regla |
| Finalizado | hoy > fin | Aprobado / No aprobado / Sin dato |
| Pendiente de inicio | hoy < inicio | — |
| Fechas desconocidas | sin fechas en el Panel ni en FUNDAE | Solo «Aprobado» si cumple la regla; **nunca «No aprobado»**, porque el curso podría seguir abierto |

«**Nunca ha entrado**» = en curso, sin último acceso, sin progreso y sin notas. La actividad cuenta como acceso, porque Moodle no siempre registra el último acceso al curso.

## Todos los alumnos, aunque no estén en Moodle

El informe tiene a **todos** los alumnos que el Panel o FUNDAE saben que hacen o han hecho un curso, no solo a los que aparecen en Moodle. Lo que no se encuentra en Moodle sale igualmente, con un aviso (columna `aviso_moodle`, KPI y filtro «Sin datos de Moodle»):

| Aviso | Cuándo |
|---|---|
| `pendiente_matricular` | Alumno de un grupo del Panel (o matrícula individual) que aún no se ha matriculado en Moodle |
| `no_localizado` | Está en el Panel o en FUNDAE, pero no se encontró su matrícula en Moodle: hay que revisar el grupo en el aula |

- **Fuentes**, por orden y sin repetir lo que ya salió de Moodle (por matrícula del Panel, por NIF + grupo `acción/grupo`, o porque Moodle ya tiene a todos los alumnos de ese grupo):
  1. Grupos formativos del Panel (excepto los cancelados) y matrículas individuales.
  2. Participantes bonificados FUNDAE.
  3. Grupos FUNDAE del ejercicio importado (`grupos`) sin participante identificado. El nombre sale de la denominación del grupo; si el grupo tiene varios alumnos, se indica «(N participantes)».
- Si una matrícula del Panel tiene usuario y curso de Moodle pero aún no está en el índice (por ejemplo, porque se matriculó hoy), sus notas y su progreso se piden igualmente y no lleva aviso.
- No cuentan como «nunca ha entrado» ni como «finalizados sin dato», y no salen en los PDF.
- En el Moodle de pruebas (desarrollo) casi todo sale como «No localizado», porque ese Moodle no tiene a los alumnos reales. En producción solo deberían quedar los casos que de verdad hay que revisar.

## Alumnos de Aulasystem (solo referencia)

La plataforma secundaria **Aulasystem** (www.plataformateleformacion.com, acciones con código de plataforma `a`) no tiene API. Sus alumnos se listan **solo para saber a quién hay que consultar allí**:
- Llevan la insignia naranja `Aulasystem` y, en lugar de progreso, nota y resultado, el aviso «🔎 Consultar progreso y resultado en Aulasystem».
- Tienen KPI y filtro propios: «Aulasystem · consultar».
- Se guardan con `plataforma='aulasystem'` y la clave única `origen_clave`. Se buscan por este orden, sin repetir el mismo NIF en el mismo grupo:
  1. `pivot:ID` / `autonoma:ID`: matrículas del Panel cuya acción es de Aulasystem.
  2. `fundae:NIF:acción/grupo`: participantes bonificados importados de FUNDAE.
  3. `grupo:acción/grupo`: grupos FUNDAE sin participante identificado. El nombre se saca de la denominación del grupo (se quita el CIF, el curso, las horas y el tramo), así que queda «empresa + alumno».
- No se llama a Moodle por ellos. No cuentan como «Finalizados sin dato», no salen en los PDF (ni en el de empresa ni en el de alumno) y en el Excel aparecen con la columna «Plataforma».

## Sincronización

```bash
php artisan informes:sincronizar                  # año actual (las en curso entran siempre)
php artisan informes:sincronizar --year=2025      # finalizados de otro año
php artisan informes:sincronizar --empresa=B12345678
php artisan informes:sincronizar --dry-run
```

- Cron diario a las **04:15** Madrid (`informes_moodle.hora_sincronizacion`), después del índice de las 03:30.
- Un **finalizado con resultado definitivo no se vuelve a consultar**. Los «sin dato» sí se reintentan.
- En una pasada completa (sin `--empresa`), se borran las filas que ya no están en el índice.
- Botón **«↻ Actualizar ahora»**: con una empresa filtrada sincroniza solo esa (rápido); si no, todo el año.
- Interruptor: `INFORMES_MOODLE_ENABLED` (por defecto `true`). No envía emails.

## Descargas

- **Excel**: las filas filtradas, con columnas internas (origen de la empresa y de las fechas, fuente del resultado).
- **PDF para el cliente** (`GET /webcurso/informes/pdf?empresa=CIF&anio=2026`, `InformesPdfController`, dompdf):
  - Solo con una empresa filtrada.
  - Cabecera con la empresa, el CIF, el ejercicio y el logo; resumen (alumnos, en curso, finalizados, aprobados, % aprobados).
  - Tabla «Alumnos en curso» y tabla «Alumnos que han finalizado».
  - No lleva ningún dato interno.
- **PDF de un alumno** (botón **⬇ PDF** en cada fila; `GET /webcurso/informes/pdf/alumno/{id}?anio=2026`, `InformesPdfController::alumno`):
  - Todos los cursos del alumno en el año (se buscan por su email).
  - Para cada curso: progreso, nota, cuestionario final, último acceso y resultado.
  - Debajo, las notas de cada actividad leídas en vivo de Moodle (`gradereport_user_get_grade_items`), con «Sin hacer» en lo pendiente.
  - Plantilla `resources/views/pdf/informe-alumno.blade.php`.

## Archivos

- Tabla `informe_alumnos_moodle` (UNIQUE `moodle_user_id` + `moodle_course_id`) y modelo `InformeAlumnoMoodle`, con los scopes `delAnio`, `deEmpresa` y `nuncaEntro`.
- `app/Services/Webcurso/InformeAlumnosSincronizador.php`
- `app/Console/Commands/Informes/SincronizarInformes.php`
- `config/informes_moodle.php`
- `app/Livewire/Webcurso/InformesIndex.php` + `resources/views/livewire/webcurso/informes-index.blade.php`
- `app/Http/Controllers/Webcurso/InformesPdfController.php` + `resources/views/pdf/informe-empresa.blade.php`
- Tests: `tests/Feature/Webcurso/InformesTest.php` (13)

## Puesta en producción

1. `composer install` (paquete nuevo `barryvdh/laravel-dompdf`) y `php artisan migrate`.
2. `php artisan encuestas-calidad:snapshot-moodle`, para rellenar nombre y apellidos en el índice. Si no se lanza a mano, el cron de las 03:30 lo hace.
3. `php artisan informes:sincronizar`.

No hace falta habilitar ninguna función nueva del webservice: todas las que se usan ya están en el token de Reportes.
