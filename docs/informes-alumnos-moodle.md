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

**Manda Moodle**: una fila por cada matrícula de alumno, también autónomos, regalos y privados sin acción/grupo. El Panel y FUNDAE solo completan la empresa, las fechas y el grupo.

1. **Matrículas**: el índice `moodle_matricula_index`.
   - Lo reconstruye cada noche, a las 03:30, `encuestas-calidad:snapshot-moodle` con `core_enrol_get_enrolled_users(onlyactive=0)`.
   - Incluye las matrículas caducadas.
   - Desde el 2026-12-16 guarda también `nombre` y `apellidos`, que vienen en la misma llamada.
   - Desde el 2026-12-18 guarda `activa` (segunda llamada por curso, con `onlyactive=1`): si la matrícula sigue vigente en Moodle. Si esa llamada falla, queda en `null`.
   - Guarda también dos campos del perfil de Moodle: `ficha_cif` («CIF de la empresa») y `ficha_grupo` («Grupo formativo»). Llegan en la misma llamada (`customfields`).
   - No incluye a profesores ni gestores, ni la portada de Moodle (curso 1), donde figuran todos los usuarios.
2. **Empresa y fechas**, por este orden (se guarda el origen en `empresa_origen` / `fechas_origen`):
   1. `panel`: la matrícula del Panel. Puede ser el pivot `grupo_formativo_alumno` (por `moodle_user_id` + el curso del grupo, o el email) o una `MatriculaAutonoma`.
   2. `grupo_fundae`: su grupo en `grupos` (o `grupos_anterior`), localizado por `InformeCruceGrupos` (ver «Posibles sin matricular»). Da el CIF y las fechas; la razón social sale de `empresas`.
   3. `moodle`: solo las fechas, las de la propia matrícula, si está activada su lectura (ver «Fechas de matrícula leídas de Moodle»).
   4. `ficha_alumno`: `alumnos.empresa_id` / `empresa_texto` por email. Solo da la empresa, no las fechas.
   5. `ficha_moodle`: el CIF del perfil de Moodle. Solo da la empresa, y solo si el alumno no tiene encomienda ni ficha en el Panel.
   6. Si no se encuentra por ninguna vía: «Sin empresa identificada» (tiene su KPI).

   Si el alumno tiene varios grupos en la misma aula, vale el más reciente ya empezado.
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
| En curso, sin fechas | no hay fechas y la matrícula sigue activa en Moodle | Solo «Aprobado» si ya cumple la regla |
| Finalizado, sin fechas | no hay fechas y la matrícula ya no está activa | Aprobado / No aprobado / Sin dato |
| Fechas desconocidas | no hay fechas y no se sabe si sigue activa | Solo «Aprobado» si cumple la regla; **nunca «No aprobado»**, porque el curso podría seguir abierto |

**Año** de un alumno sin fechas: el de su último acceso. Si sigue activo y nunca ha entrado, cuenta en el año actual; si caducó sin entrar, no sale, porque no se sabe de qué año es.

«**Nunca ha entrado**» = en curso, sin último acceso, sin progreso y sin notas. La actividad cuenta como acceso, porque Moodle no siempre registra el último acceso al curso.

## Fechas de matrícula leídas de Moodle (opcional)

Las funciones `core_enrol_*` no devuelven las fechas de cada matrícula. Se leen con `core_reportbuilder_retrieve_report` (Moodle 4.1 o posterior) de un **informe personalizado**. Son unas pocas llamadas para todo el sitio, dentro del índice nocturno (`MoodleFechasMatricula` → `matricula_inicio` / `matricula_fin`).

Se usan cuando ni el Panel ni FUNDAE tienen las fechas (`fechas_origen='moodle'`). Una matrícula sin fecha de fin no las usa: parecería en curso para siempre. Sin configurar, o si falla, todo funciona igual sin ellas.

**Puesta en marcha en Moodle** (administrador):
1. Crear el informe en Administración del sitio → Informes → Constructor de informes → Informes personalizados. Fuente «Participantes del curso», con la configuración por defecto incluida.
2. Añadir las columnas **Fecha de inicio de la matriculación** y **Fecha de fin de la matriculación**, las dos del grupo **«Inscripción»**. En «Finalización del curso» hay otra fecha de inicio con el mismo nombre que no sirve: viene vacía (el Panel avisa si se ha usado esa). No quitar las que trae por defecto: de sus enlaces salen los identificadores del curso y del alumno.
3. En **Condiciones**, borrar **Estado**: por defecto solo deja las matrículas activas y oculta a quienes ya terminaron.
4. En **Audiencia**, añadir a mano el usuario del token del Panel. Sin esto, Moodle responde que no puede ver el informe.
5. Añadir la función `core_reportbuilder_retrieve_report` al servicio externo del Panel.
6. En el `.env` del Panel, `INFORMES_MOODLE_REPORTE_FECHAS_ID=` con el número que sale en la dirección del informe (`…/reportbuilder/edit.php?id=N`).

Comprobación: `encuestas-calidad:snapshot-moodle` muestra «Matrículas con fechas leídas de Moodle». Comprobado el 2026-12-17 con la copia de Moodle de desarrollo: 5.375 de 5.375 matrículas.

## Aparte: posibles sin matricular

Sirve para saber si faltó alguien por matricular. Parte **solo de los grupos de FUNDAE subidos en Grupos** (`grupos`, estado Válido o Finalizado, acciones de Moodle). Un grupo abierto en Candidatos que no llegó a publicarse en FUNDAE no aparece en ningún sitio.

`InformeCruceGrupos` busca a los alumnos de cada grupo en el índice, sin llamar a Moodle, por este orden:
1. El grupo de Moodle `acción/grupo` (admite ceros y espacios: `0248 / 100` = `248/100`).
2. El campo «Grupo formativo» del perfil de Moodle. Guarda un solo grupo por alumno, así que se confirma con las fechas de la matrícula o con el curso.
3. Las fechas de la matrícula, si son las del grupo y además coincide el nombre, el CIF del perfil o el curso. Las fechas solas no bastan, porque varios grupos las comparten. Necesita la lectura de fechas activada.
4. La matrícula del Panel, por usuario de Moodle o por email.
5. El DNI del participante bonificado → email de su ficha.
6. El nombre del alumno en la denominación del grupo.

En 4-6 solo se miran cursos de esa acción (los vinculados o los que se llaman igual). Ante la duda no se asigna.

Si hay menos alumnos que `numero_participantes`, sale **una fila por grupo**: «2 de 5 en Moodle», los encontrados y los que faltan, si se conoce su nombre.
- Se guarda con `aviso_moodle='sin_matricular'`, `origen_clave='falta:acción/grupo'`, `num_participantes`, `num_en_moodle` y `aviso_detalle`.
- Va en su propia tabla y con su propio Excel. No cuenta en los totales ni sale en los PDF.
- Son «posibles»: el alumno puede estar en Moodle con otro email y otro nombre.
- El cruce usa siempre el índice entero, también con `--empresa`, para no crear faltas falsas.
- En el Moodle de pruebas salen casi todos los grupos, porque no tiene a los alumnos reales.

**Matriculados hoy** desde el Panel, después de la última captura del índice: salen en la lista como los demás y sus notas se piden en vivo.

## Alumnos de Aulasystem (solo referencia)

La plataforma secundaria **Aulasystem** (www.plataformateleformacion.com, acciones con código de plataforma `a`) no tiene API. Sus alumnos se listan **solo para saber a quién hay que consultar allí**:
- Llevan la insignia naranja `Aulasystem` y, en lugar de progreso, nota y resultado, el aviso «🔎 Consultar progreso y resultado en Aulasystem».
- Tienen KPI y filtro propios: «Aulasystem · consultar».
- Se guardan con `plataforma='aulasystem'` y la clave única `origen_clave`. Se buscan por este orden, sin repetir el mismo NIF en el mismo grupo:
  1. `pivot:ID` / `autonoma:ID`: matrículas del Panel cuya acción es de Aulasystem. Las de un grupo formativo, solo si el grupo está en Grupos o se marcó «Matriculado en Aulasystem».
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
- `app/Services/Webcurso/InformeAlumnosSincronizador.php` y `InformeCruceGrupos.php`
- `app/Console/Commands/Informes/SincronizarInformes.php`
- `config/informes_moodle.php`
- `app/Livewire/Webcurso/InformesIndex.php` + `resources/views/livewire/webcurso/informes-index.blade.php`
- `app/Http/Controllers/Webcurso/InformesPdfController.php` + `resources/views/pdf/informe-empresa.blade.php`
- Tests: `tests/Feature/Webcurso/InformesTest.php` (24)

## Puesta en producción

1. `composer install` (paquete nuevo `barryvdh/laravel-dompdf`) y `php artisan migrate`.
2. `php artisan encuestas-calidad:snapshot-moodle`, para rellenar el índice (nombre, apellidos y `activa`). Si no se lanza a mano, el cron de las 03:30 lo hace.
3. `php artisan informes:sincronizar --dry-run`, para revisar los totales, y después sin `--dry-run`.

Todas las funciones del webservice que se usan ya están en el token de Reportes, salvo la opcional de las fechas de matrícula (ver arriba).
