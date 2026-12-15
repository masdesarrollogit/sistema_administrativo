<?php

/**
 * Parametros economicos FUNDAE para la Finalizacion de Grupo (bonificaciones).
 */
return [
    // Modulo economico maximo de teleformacion (EUR por hora y participante)
    'modulo_teleformacion_hora' => (float) env('FUNDAE_MODULO_TELEFORMACION_HORA', 7.5),

    // Costes de organizacion sobre los directos (10 % => factor 1,1 sobre el modulo)
    'porcentaje_organizacion' => (float) env('FUNDAE_PORCENTAJE_ORGANIZACION', 10),

    // Puntos porcentuales de margen sobre la cofinanciacion exigida
    // (ej. exige 40 % → se calcula para 40,5 % y se redondea a 10 EUR hacia arriba)
    'margen_cofinanciacion' => (float) env('FUNDAE_MARGEN_COFINANCIACION', 0.5),

    // Los costes salariales se redondean hacia arriba a multiplos de este importe
    'redondeo_salariales' => (int) env('FUNDAE_REDONDEO_SALARIALES', 10),

    // Zona horaria para decidir si un grupo ya terminó (la app trabaja en UTC)
    'zona_horaria' => 'Europe/Madrid',

    'xsd_finalizacion' => storage_path('fundae/xsd/FinalizacionGrupo_Organizadora.xsd'),
];
