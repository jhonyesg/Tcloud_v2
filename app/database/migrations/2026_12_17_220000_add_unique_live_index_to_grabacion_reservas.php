<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Change `grabacion-a-demanda` (T1.1 complemento).
 *
 * Índice único parcial de reserva viva por (cliente, canal, fecha, ventana):
 * dos POST simultáneos del MISMO cliente con la misma ventana no pueden
 * mintear dos reservas (doble clic). El EXCLUDE ya cubre la carrera entre
 * clientes distintos; este cubre la idempotencia del doble envío.
 *
 * Se agrega en migración separada porque la tabla ya fue creada por
 * `2026_12_17_213000_create_grabacion_demanda_tables`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            CREATE UNIQUE INDEX IF NOT EXISTS idx_grabacion_reservas_unique_live
            ON grabacion_reservas (user_id, canal_id, fecha, inicio, fin)
            WHERE status IN ('programada','grabando')
        ");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_grabacion_reservas_unique_live');
    }
};
