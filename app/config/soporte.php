<?php

/**
 * Configuración del módulo de Soporte y Tiempos de Respuesta
 * (change `soporte-tiempos-respuesta`).
 *
 * El módulo NO habla con WhatsApp: replica el microservicio de tickets
 * (`Sistema_ticket_Tcloud`, FastAPI + SQLite) en tablas `tk_*` de PostgreSQL
 * y sirve todas las pantallas desde esa copia local.
 *
 * Reglas que sostienen esta configuración:
 *  - El request nunca consulta el origen. Sólo `soporte:sync` y el endpoint
 *    administrativo de estado lo hacen.
 *  - El espejo es de SOLO LECTURA hacia el origen: no existe ninguna llamada
 *    de escritura (POST/PATCH/PUT/DELETE) contra su API.
 *  - La huella (`/api/v1/admin/sync/status`, ~20 ms) evita descargar los
 *    14 k mensajes cuando no hubo cambios.
 */
return [

    /**
     * URL base del microservicio de tickets. Vive en el mismo host, pero se
     * configura por env para poder apuntar a otro puerto o a un host de
     * pruebas sin tocar código.
     */
    'base_url' => rtrim((string) env('SOPORTE_BASE_URL', 'http://192.168.0.118:8080'), '/'),

    /**
     * API key dedicada (`mct_...`), creada con:
     *   POST /api/v1/admin/api-keys  {"name": "tcloud-v2-produccion"}
     *
     * Se manda como header `X-API-Key`. Sin ella, el sync falla y el módulo
     * sirve el último espejo bueno con aviso de frescura.
     */
    'api_key' => env('SOPORTE_API_KEY'),

    /**
     * Cada cuánto corre `soporte:sync`. La huella cuesta ~20 ms, así que
     * este intervalo no representa carga para el origen.
     */
    'sync_interval_minutes' => (int) env('SOPORTE_SYNC_INTERVAL_MINUTES', 15),

    /**
     * A partir de este tiempo sin sync exitoso, la interfaz avisa que los
     * datos pueden estar desactualizados. NO bloquea el módulo: el espejo
     * existe justamente para seguir funcionando con el origen caído.
     */
    'stale_after_minutes' => (int) env('SOPORTE_STALE_AFTER_MINUTES', 90),

    /**
     * Timeout por request HTTP al origen, en segundos. La descarga completa
     * medida es de 2,8 s en 37 peticiones; 60 s deja margen holgado sin
     * colgar un worker.
     */
    'http_timeout_seconds' => (int) env('SOPORTE_HTTP_TIMEOUT_SECONDS', 60),

    /**
     * Tamaño de página al paginar el origen. Su API acepta `size` hasta 500
     * (validado en `app/api/tickets.py`: `le=500`).
     */
    'page_size' => (int) env('SOPORTE_PAGE_SIZE', 500),

    /**
     * Tamaño de página de la bitácora. Su endpoint acepta `limit` hasta 1000.
     */
    'audit_page_size' => (int) env('SOPORTE_AUDIT_PAGE_SIZE', 1000),

    /**
     * Cobertura mínima (%) del reloj de entrega para presentar una cifra
     * agregada como representativa. Por debajo, la interfaz muestra la cifra
     * acompañada de una advertencia (spec `response-clocks`).
     *
     * Contexto medido al proponer el change: 145 de 384 tokens resolubles
     * (~38 %), porque los enlaces se crean fuera de Tcloud. Sube cuando se
     * instrumente el marcado explícito del ticket al crear el share.
     */
    'coverage_min_pct' => (int) env('SOPORTE_COVERAGE_MIN_PCT', 60),

    /**
     * Patrón de los enlaces de archivo de Tcloud citados en los chats. El
     * token se extrae del texto del mensaje y se cruza contra `shares.token`.
     * Anclado al host real: un enlace de otro dominio no es evidencia.
     */
    'share_token_regex' => env(
        'SOPORTE_SHARE_TOKEN_REGEX',
        '#cloud\.mediaserver\.com\.co/s/([A-Za-z0-9]{8,})#'
    ),

    /**
     * Ventana máxima entre la creación del ticket y la creación del enlace
     * para aceptarlo como evidencia de entrega de ESE ticket. Más allá, el
     * enlace es material histórico citado de pasada, no la respuesta.
     */
    'delivery_max_window_days' => (int) env('SOPORTE_DELIVERY_MAX_WINDOW_DAYS', 30),

    /**
     * Los chats marcados como de prensa no tienen "respuesta del operador":
     * sus mensajes salientes son avisos de publicación (PDF a las 03:00).
     * Se excluyen del reloj de acuse y, por defecto, de las series de tiempo.
     */
    'exclude_press_from_times' => (bool) env('SOPORTE_EXCLUDE_PRESS_FROM_TIMES', true),

    /**
     * Umbral de "cierre en lote": si al menos N tickets cambian a estado
     * terminal en el mismo segundo, el cierre mide la cadencia de curación
     * (consolidación) y no la atención. La interfaz lo advierte.
     */
    'batch_close_threshold' => (int) env('SOPORTE_BATCH_CLOSE_THRESHOLD', 10),

    /**
     * TTL de la cache del vínculo medio → storage. El vínculo es DECLARADO
     * (nunca deducido del nombre) y cambia poco; 300 s evita consultarlo en
     * cada request del tablero.
     */
    'medium_link_cache_ttl' => (int) env('SOPORTE_MEDIUM_LINK_CACHE_TTL', 300),

    /**
     * Filas por página de la bandeja de tickets.
     */
    'por_pagina' => (int) env('SOPORTE_POR_PAGINA', 25),

    /**
     * Tamaño máximo de página que acepta el endpoint de la bandeja.
     */
    'max_por_pagina' => (int) env('SOPORTE_MAX_POR_PAGINA', 100),

    /**
     * Período por defecto del tablero, en días. Se declara en la respuesta
     * (no se asume histórico total) para que la cifra no se lea mal.
     */
    'default_period_days' => (int) env('SOPORTE_DEFAULT_PERIOD_DAYS', 30),

    /*
     * Presets de período del tablero. Cada uno son MESES CALENDARIO, no días
     * fijos: "últimos 3 meses" cuenta desde el primer día del mes de hace 3
     * hasta hoy, que es como lo lee un operador.
     *
     * `default` es el que se aplica sin parámetros.
     *
     * El preset se AJUSTA a la cobertura real del cliente: si un cliente sólo
     * tiene 2 meses de datos, "último año" devuelve esos 2 meses y la interfaz
     * lo dice con "desde el inicio del registro".
     */
    'period_presets' => [
        '1m' => ['months' => 1, 'label' => 'Último mes'],
        '3m' => ['months' => 3, 'label' => 'Últimos 3 meses'],
        '6m' => ['months' => 6, 'label' => 'Últimos 6 meses'],
        '12m' => ['months' => 12, 'label' => 'Último año'],
        'all' => ['months' => null, 'label' => 'Todo el registro'],
    ],
    'default_period_preset' => env('SOPORTE_DEFAULT_PERIOD_PRESET', '3m'),

    /*
     * ── Margen de pérdida de grabación ────────────────────────────────
     *
     * BASE DE CÁLCULO del indicador "margen de pérdida": cuántas capturas se
     * esperan si N canales graban H horas con cortes cada M minutos.
     *
     * Son valores de CONFIGURACIÓN, no datos medidos. Replican lo que el
     * microservicio de tickets lee de `settings.channels_total`. Si cambia el
     * parque de canales, se ajusta acá sin desplegar código.
     *
     * El indicador es una COTA INFERIOR: sólo mide lo que se reporta por
     * WhatsApp. Lo que nunca se reporta no se puede medir.
     */
    'channels_total' => (int) env('SOPORTE_CHANNELS_TOTAL', 250),
    'capture_hours' => (float) env('SOPORTE_CAPTURE_HOURS', 24),
    'capture_interval_minutes' => (int) env('SOPORTE_CAPTURE_INTERVAL_MINUTES', 15),

    /*
     * TTL de la cache de agregados de reporte. Los agregados sólo cambian
     * cuando corre `soporte:sync`; la clave incluye el instante del último
     * sync exitoso, así que un sync nuevo invalida la serie sin esperar.
     */
    'report_cache_ttl' => (int) env('SOPORTE_REPORT_CACHE_TTL', 300),

];
