<?php

return [

    /*
     * Vigencia de los enlaces de entrega (change `solicitud-puntual-tv-radio`).
     *
     * Días calendario contados desde el momento de la solicitud. Es una
     * política PROPIA de este flujo: no hereda la de los enlaces compartidos
     * (30 días por defecto en `shares.php`), porque el enlace de una
     * entrega no es un enlace que el dueño pueda extender.
     *
     * Un enlace de entrega no admite `expires_at = NULL`: no hay forma de
     * volverlo permanente.
     */
    'link_validity_days' => (int) env('PUNTUAL_LINK_VALIDITY_DAYS', 3),

    /*
     * Umbral de recomendación de la entrega por DÍA (en minutos).
     *
     * Por encima de este umbral, la interfaz compara la franja pedida con
     * el día completo y recomienda el día: una franja de 2 h 30 son 8-10
     * enlaces con 8-10 vencimientos que hay que administrar, mientras que
     * el día completo es UN enlace sobre la carpeta del día.
     *
     * Es un valor de configuración, no una constante: se puede mover sin
     * desplegar código.
     */
    'umbral_dia_minutos' => (int) env('PUNTUAL_UMBRAL_DIA_MINUTOS', 120),

    /*
     * Longitud mínima del motivo. YA NO SE USA: el motivo pasó a ser
     * opcional (2026-11-18). Se conserva la clave para no romper
     * despliegues que la lean.
     */
    'min_motivo_length' => (int) env('PUNTUAL_MIN_MOTIVO_LENGTH', 10),

    /*
     * Duración máxima de una franja, en minutos. Por encima, el cliente
     * tiene que pedir el día completo.
     */
    'max_franja_minutos' => (int) env('PUNTUAL_MAX_FRANJA_MINUTOS', 720),

    /*
     * ── Control por cliente (change `solicitud-puntual-control-ventana`) ──
     *
     * El control contable aggregating TODAS las solicitudes desde siempre no
     * escala: el payload crece con el histórico (cada solicitud arrastra sus
     * items y sus enlaces) y la pantalla deja de ser usable en un par de
     * años. Por defecto el panel mira SOLO la ventana reciente.
     */

    /*
     * Ventana por defecto del panel de control, en días.
     *
     * 45 días cubre la retención del catálogo de material (~48 días): el
     * material que todavía existe en disco es el que el operador puede
     * revisar. Para el histórico están los filtros de fecha y el preset
     * "Todo el registro".
     *
     * `0` = sin ventana por defecto (el panel mostraría todo). No es lo
     * recomendado: es exactamente el caso que hace la pantalla lenta.
     */
    'control' => [
        'default_days' => (int) env('PUNTUAL_CONTROL_DEFAULT_DAYS', 45),

        /*
         * Máximo de solicitudes cuyo DETALLE se devuelve por cliente.
         *
         * Los AGREGADOS (totales, minutos, archivos, bytes) siempre cubren
         * el período completo: son los que se cobran. Lo que se acota es el
         * renglón por renglón, para que el payload no crezca con el
         * histórico. El payload declara si lo truncó
         * (`detalle_completo`, `detalle_total`, `detalle_mostrado`).
         *
         * `0` = sin límite (solo para la exportación TXT, que es una
         * descarga y no un payload de navegador).
         */
        'max_detalle_por_cliente' => (int) env('PUNTUAL_CONTROL_MAX_DETALLE', 50),

        /*
         * Períodos que ofrece el selector del panel. El primero es el que
         * se aplica por defecto.
         *
         * `days` y `months` son ventanas MÓVILES hacia atrás desde hoy; un
         * preset con ambos en `null` significa "sin filtro de fecha".
         */
        'period_presets' => [
            '45d' => ['days' => 45, 'months' => null, 'label' => 'Últimos 45 días'],
            '3m' => ['days' => null, 'months' => 3, 'label' => 'Últimos 3 meses'],
            '6m' => ['days' => null, 'months' => 6, 'label' => 'Últimos 6 meses'],
            '1a' => ['days' => null, 'months' => 12, 'label' => 'Último año'],
            'todo' => ['days' => null, 'months' => null, 'label' => 'Todo el registro'],
        ],

        /*
         * Preset con el que se abre el panel. Cambiarlo mueve la ventana
         * por defecto sin tocar código.
         */
        'default_preset' => (string) env('PUNTUAL_CONTROL_DEFAULT_PRESET', '45d'),
    ],

    /*
     * Filas por página del historial de solicitudes.
     */
    'por_pagina' => (int) env('PUNTUAL_POR_PAGINA', 20),

    /*
     * Tamaño máximo de página que acepta el endpoint de historial.
     */
    'max_por_pagina' => (int) env('PUNTUAL_MAX_POR_PAGINA', 100),

];
