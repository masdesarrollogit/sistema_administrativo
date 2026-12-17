<?php

/*
|--------------------------------------------------------------------------
| Informes de alumnos (Moodle por webservice)
|--------------------------------------------------------------------------
|
| Progreso de los alumnos en curso y resultado (aprobado / no aprobado) de los
| que ya terminaron, filtrable por empresa y descargable en Excel o en PDF.
| Solo usa el webservice de Moodle (mismo token que Reportes) y el índice
| moodle_matricula_index. Ver docs/informes-alumnos-moodle.md.
|
*/

return [

    // Interruptor de la sincronización (cron + botón "Actualizar ahora").
    'enabled' => env('INFORMES_MOODLE_ENABLED', true),

    // Hora del cron diario: después del índice de matrículas (03:30).
    'hora_sincronizacion' => env('INFORMES_MOODLE_HORA', '04:15'),

    // ID del informe personalizado de Moodle con las fechas de cada matrícula (0 = sin fechas de
    // Moodle). Cómo crearlo: docs/informes-alumnos-moodle.md, «Fechas de matrícula».
    'reporte_fechas_id' => (int) env('INFORMES_MOODLE_REPORTE_FECHAS_ID', 0),

    // Zona horaria con la que se decide si un curso ya terminó.
    'zona_horaria' => 'Europe/Madrid',

    // Aprobado = nota total >= umbral Y cuestionario final calificado. El umbral real
    // es el de Reportes Moodle (reportes_moodle.reporte_inactivos.umbral_aprobado_puntos),
    // que es el que aplica BonificacionMoodleResolver.
];
