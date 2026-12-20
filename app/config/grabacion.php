<?php

return [
    /*
     * Vigencia de los enlaces de entrega (3 días, igual que Solicitud Puntual).
     * El depurador del grabador conserva el material de Puntual_conf 6 días.
     */
    'link_validity_days' => (int) env('GRABACION_DEMANDA_LINK_DAYS', 3),

    /*
     * Margen de programación en los bordes de la ventana. `pre_roll` da tiempo
     * a que el cron del grabador tome el canal recién configurado; `post_roll`
     * cubre la duración del último bloque (21 min) para que el archivo quede
     * cerrado antes de entregarlo.
     */
    'pre_roll_minutes' => (int) env('GRABACION_DEMANDA_PRE_ROLL', 5),
    'post_roll_minutes' => (int) env('GRABACION_DEMANDA_POST_ROLL', 25),
    // TV: tras la ventana pedida sigue grabando 3 h más (para cubrir
    // solicitudes que luego se cancelan/reclaman), salvo que otra reserva
    // tome el nodo. Radio mantiene siempre los 6 últimos nodos activos.
    'post_roll_tv_minutes' => (int) env('GRABACION_DEMANDA_POST_ROLL_TV', 180),
    'radio_activos_permanentes' => (int) env('GRABACION_DEMANDA_RADIO_ACTIVOS', 6),
    'duracion_bloque' => '00:21:00',
    'tolerancia_borde_segundos' => 60,
    'max_franja_minutos' => (int) env('GRABACION_DEMANDA_MAX_FRANJA', 720),

    'sonda' => [
        'timeout_segundos' => (int) env('GRABACION_DEMANDA_SONDA_TIMEOUT', 12),
        'reintentos' => 1,
        // Cache corta del resultado de la sonda por URL: evita repetir el
        // ffprobe (~2-3 s) cuando varios usuarios/reintentos sondean el mismo
        // stream. 0 = desactivar.
        'cache_ttl' => (int) env('GRABACION_DEMANDA_SONDA_CACHE_TTL', 120),
    ],

    'pool' => [
        'ruta_base' => env('GRABACION_DEMANDA_RUTA_BASE', '/www/wwwroot/data.mediaserver.com.co/Tcloud/Disco_C/television/Puntual_conf/demanda'),
        'auto_provision' => filter_var(env('GRABACION_DEMANDA_AUTO_SLOT', true), FILTER_VALIDATE_BOOLEAN),
        'max_temporales_activos' => (int) env('GRABACION_DEMANDA_MAX_SLOTS', 4),
        // Cuántos canales Solicitudes_* adoptados quedan como base permanente
        // (el resto se adopta como extra reutilizable). 6 base + 4 extras
        // (max_temporales_activos) = 10 slots radio simultáneos por defecto.
        'base_radio_slots' => (int) env('GRABACION_DEMANDA_BASE_RADIO_SLOTS', 6),
        'reintentos_programacion' => 3,
    ],

    'control' => [
        'default_days' => (int) env('GRABACION_DEMANDA_CONTROL_DAYS', 45),
        'max_detalle_por_cliente' => 50,
        'period_presets' => [
            '45d' => ['days' => 45],
            '3m' => ['months' => 3],
            '6m' => ['months' => 6],
            '1a' => ['months' => 12],
            'todo' => [],
        ],
    ],

    'por_pagina' => 20,

    /*
     * Vista previa del stream a través de Tcloud (nunca se expone el link
     * real al cliente). Token opaco ligado al usuario + tope de bytes para
     * que la vista previa no sirva como grabador continuo.
     */
    /*
     * Ventana de reutilización del registro de medios conocidos: si la
     * última extracción válida de la MISMA URL es más reciente que estas
     * horas, se revalida con la sonda y se reutiliza sin IA ni fetch. Pasada
     * la ventana se vuelve a extraer (skill/HTML/IA) para actualizar el link.
     */
    'registro' => [
        'reuso_horas' => (int) env('GRABACION_DEMANDA_REUSO_HORAS', 36),
    ],

    'preview' => [
        'token_ttl_seconds' => (int) env('GRABACION_DEMANDA_PREVIEW_TTL', 900),
        'max_bytes' => (int) env('GRABACION_DEMANDA_PREVIEW_MAX_BYTES', 64 * 1024 * 1024),
        'max_bytes_user' => (int) env('GRABACION_DEMANDA_PREVIEW_MAX_BYTES_USER', 256 * 1024 * 1024),
        'max_seconds' => (int) env('GRABACION_DEMANDA_PREVIEW_MAX_SECONDS', 300),
        'max_redirects' => 5,
    ],
];
