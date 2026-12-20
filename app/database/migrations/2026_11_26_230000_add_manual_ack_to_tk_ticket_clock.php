<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corrección manual del acuse (change `soporte-edicion-tiempos`).
 *
 * POR QUÉ EXISTE:
 *
 * El segmentador del origen agrupa un ticket con los mensajes de la mención
 * que lo originó. Cuando la mención es anterior a la solicitud real, el
 * "inicio" del ticket queda DESPUÉS del primer mensaje del hilo, y el acuse
 * calculado (`marks[1] - fecha`) sale inflado o negativo. Caso real:
 *
 *   TKT-0748 · fecha 21:52 · primer mensaje 17:14 (¡anterior al inicio!)
 *
 * El operador revisa el chat y sabe que fueron 2 minutos, no 48 horas. Esta
 * tabla guarda su corrección y hace que `ResponseClockService` la RESPETE en
 * lugar de recalcular desde el chat.
 *
 * POR QUÉ NO SE REUSA `ack_at`:
 *   `ack_at` es el valor CALCULADO. Sobrescribirlo perdería la distinción
 *   entre "lo dedujo el sistema" y "lo corrigió una persona", y el siguiente
 *   `soporte:recompute-clocks` lo borraría. Una columna aparte conserva
 *   ambos: el cálculo original queda como referencia y la corrección manda.
 *
 * `ack_manual_at` NULL = sin corrección (comportamiento actual).
 *
 * Reversible: el `down()` quita las cuatro columnas. Los datos del origen no
 * se tocan desde la migración (eso lo hace el servicio, con PATCH validado).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tk_ticket_clock', function (Blueprint $table) {
            // El instante que el operador corrigió. Manda sobre ack_at.
            $table->timestampTz('ack_manual_at')->nullable()->after('ack_source')
                ->comment('acuse corregido por un humano; manda sobre ack_at');

            // Quién y cuándo. Sin esto la corrección no es auditable.
            $table->foreignId('ack_manual_by')->nullable()->after('ack_manual_at')
                ->constrained('users')->nullOnDelete()
                ->comment('usuario de Tcloud que corrigió el acuse');
            $table->timestampTz('ack_manual_at_recorded')->nullable()->after('ack_manual_by')
                ->comment('instante en que se registró la corrección');

            // Por qué. Obligatoria en la UI: una corrección sin motivo no se
            // puede revisar después.
            $table->text('ack_manual_note')->nullable()->after('ack_manual_at_recorded');

            // Estado de la réplica hacia el origen. El operador no debe perder
            // su corrección porque el microservicio esté caído.
            $table->string('ack_sync_status', 16)->nullable()->after('ack_manual_note')
                ->comment('pending | synced | failed | local_only');
            $table->timestampTz('ack_synced_at')->nullable()->after('ack_sync_status');
            $table->text('ack_sync_error')->nullable()->after('ack_synced_at');

            $table->index('ack_sync_status');
        });
    }

    public function down(): void
    {
        Schema::table('tk_ticket_clock', function (Blueprint $table) {
            $table->dropIndex(['ack_sync_status']);
            $table->dropConstrainedForeignId('ack_manual_by');
            $table->dropColumn([
                'ack_manual_at',
                'ack_manual_at_recorded',
                'ack_manual_note',
                'ack_sync_status',
                'ack_synced_at',
                'ack_sync_error',
            ]);
        });
    }
};
