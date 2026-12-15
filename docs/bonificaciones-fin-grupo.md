# Bonificaciones — XML de Finalización de Grupo FUNDAE

Pantalla: `/webcurso/bonificaciones` (`BonificacionesIndex`). Sustituye el tecleo manual de participantes y costes en el portal FUNDAE: el Panel genera el XML de **Finalización de grupo** (`FinalizacionGrupo_Organizadora.xsd`) y se sube en Lanzadera → carga masiva.

El XML **ya incluye los participantes** (desde 2023 no hay fichero de participantes separado).

## Flujo
1. **Importar** el XLS de grupos de FUNDAE (`/webcurso/importar`). El import es **UPSERT por "ID Código Grupo"** (ya no vacía la tabla): se pueden subir el XLS de Válidos y el de Finalizados, y el estado se actualiza.
2. **Bandeja**: grupos `Válido` con fecha fin < hoy **del ejercicio en curso** (en enero también el anterior). Los de años pasados quedan fuera: ya no se pueden bonificar. «Preparar» (o «Preparar pendientes») crea un borrador.
3. **Revisar**: participantes editables (en rojo lo que falta), costes, cofinanciación, mes.
4. **Generar XML** (uno o lote). Se valida contra el XSD; se guarda en `storage/app/private/fundae/finalizacion/{año}/`.
5. **Comunicado**: botón «✓ Comunicado», o automático cuando el grupo aparece como `Finalizado` en un nuevo XLS.

## Participantes
La bandeja excluye los grupos que ya aparecen en **Participantes bonificados** (ese XLS solo trae participantes de grupos finalizados): solo se listan los que faltan por bonificar.

**Moodle solo por webservice** (el token de Reportes Moodle). No se usa la conexión directa a la BD de Moodle.

Fuentes, por orden (se usa la primera que dé resultado):
1. Grupo creado en el Panel (`GrupoFormativo` con misma acción + `id_grupo_fundae`): sus alumnos.
2. `participantes_bonificados` con `id_codigo_grupo` = `(ID FUNDAE) …` (útil al rehacer un grupo ya finalizado).
3. Moodle: índice `moodle_matricula_index` (email → curso + grupos de Moodle, incluidas matrículas caducadas), filtrando por el grupo de Moodle `acción/grupo`. Lo rellena cada noche `encuestas-calidad:snapshot-moodle` (03:30). El alumno se cruza por email; si no tiene ficha queda `SIN-NIF-n` en rojo.
4. Histórico legacy (`alumnos_legacy_cursos`) con la misma acción/grupo y año.
5. Nombre + primer apellido del alumno dentro de la denominación FUNDAE, entre los alumnos de esa empresa.
Siempre se pueden añadir participantes a mano por NIF.

**Diploma** (`BonificacionMoodleResolver`): se localiza el curso del alumno en el índice (el que tiene el grupo `acción/grupo`; si no, un curso vinculado a la acción; si no, el de nombre más parecido a la denominación) y se piden sus notas en vivo (`gradereport_user_get_grade_items`): **S** si nota total ≥ 50 y cuestionario final calificado (misma regla que Reportes). Si Moodle no responde: snapshot de Reportes con aprobado o email de felicitación R6. Si no, **N**. Editable.

- Tipo de documento: NIF 10, NIE 60, otro 20. Teléfono: solo dígitos, sin +34.

## Resultado en Moodle y casilla «Bonificar»
- Cada participante muestra su resultado: **✓ Aprobado** / **✗ No aprobado** (con nota y si hizo el cuestionario final) o **? Sin dato** (no se encontró su curso en Moodle). Si el dato viene del historial de Reportes se indica «según Reportes».
- **Bonificar** (casilla por participante): solo los marcados van al XML y cuentan en los costes. Se propone marcada salvo que Moodle confirme que NO aprobó; «sin dato» se marca para no perder bonificaciones. Siempre editable; al cambiarla se recalculan los costes.
- Si se bonifica a alguien que figura como no aprobado, sale un aviso (no bloquea). A los no marcados no se les exigen datos completos.
- **No bonificable**: si en un grupo no se bonifica a nadie, se marca así y sale de pendientes (vista «No bonificables», con «Reabrir»).
- En la bandeja, cada grupo muestra: participantes encontrados / previstos en FUNDAE, ✓ aprobados, ✗ no aprobados, ? sin dato y 🎯 a bonificar.

## Costes (config `config/fundae.php`)
- Directos = 7,5 € × horas × participantes **marcados para bonificar** (si aún no hay ninguno encontrado, los previstos en FUNDAE); organización = 10 %; total **truncado al euro** (60 h → 495 €; 70 h → 577 €).
- Bonificación declarada = total; un único periodo en el **mes siguiente al fin** (tope diciembre).
- **Cofinanciación privada**: % exigido de `empresas.cofinanciacion_privada_exigido` (el XLS lo guarda como fracción: 0,40 = 40 %). Salariales = bonificación × (p + 0,5) / (1 − (p + 0,5)), redondeado hacia arriba a 10 €. Cortizo: 495 € al 40 % → 340 € → 40,72 %.
- Avisos: supera crédito disponible, supera módulo, nº de participantes distinto al de FUNDAE. Errores (bloquean): datos de participante fuera de XSD, cofinanciación por debajo de la exigida, sin participantes.

## Tablas
`finalizaciones_grupo` (por ID FUNDAE, estado borrador/generado/comunicado), `finalizacion_grupo_participantes`, `finalizacion_grupo_costes`. Son la copia exacta de lo comunicado (conservación 4 años).

## Tests
`tests/Feature/Webcurso/FinalizacionGrupoTest.php`.
