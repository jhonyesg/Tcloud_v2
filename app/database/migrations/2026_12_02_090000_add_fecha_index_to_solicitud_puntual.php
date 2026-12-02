<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Change `solicitud-puntual-control-ventana` (T1 — Índice del período).
 *
 * Índice dedicado en `solicitud_puntual (fecha)`.
 *
 * Por qué: la pestaña "Control por cliente" filtra por período (`fecha` entre
 * dos fechas). Los índices que existían NO servían para eso:
 *
 *   - `(medio_id, fecha)`      → `medio_id` es la columna líder: PostgreSQL
 *                                igual lo usa, pero recorriendo el índice
 *                                ENTERO y descartando entradas (medido con
 *                                60.000 filas: costo 1024 vs 691 del índice
 *                                dedicado). El costo escala con el tamaño de
 *                                la tabla, no con el del período.
 *   - `(user_id, created_at)`  → no cubre `fecha`.
 *   - `(user_id, status)`       → no cubre `fecha`.
 *
 * Con el índice dedicado, la ventana por defecto (45 días) es un
 * `Bitmap Index Scan` sobre el rango: el costo depende del PERÍODO, no del
 * histórico.
 *
 * Es aditivo y reversible: el `down()` elimina el índice. No reescribe filas
 * ni cambia ningún dato del registro contable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_solicitud_puntual_fecha
            ON solicitud_puntual (fecha)
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_solicitud_puntual_fecha');
    }
};
