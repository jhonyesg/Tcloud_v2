<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change `soporte-tiempos-respuesta` (T2.8–T2.12 — lo declarado y lo derivado).
 *
 * SEPARACIÓN DE RESPONSABILIDADES (es la normalización del change):
 *
 *   REPLICADO  tk_clients · tk_chats · tk_tickets · tk_messages
 *              tk_ticket_messages · tk_changes · tk_vocabulary
 *              → lo llena `soporte:sync`. Solo lectura para el resto.
 *
 *   DECLARADO  tk_client_user · tk_medium_storage
 *              → lo escribe el ADMINISTRADOR en `/admin/soporte`.
 *              Nunca se deduce del nombre (precedente: backup_folder_name:
 *              `09 Redmas` ↔ `05_Redmas` no se corresponden).
 *
 *   DERIVADO   tk_ticket_clock · tk_share_token_scan · tk_sync_state
 *              → lo calcula el sync a partir de evidencia de Tcloud.
 *
 * `tk_client_user` es a la vez HABILITACIÓN y MAPEO: la existencia de la fila
 * con `enabled=true` ES el acceso al módulo. No hay un flag separado que pueda
 * desincronizarse. La identidad es `user_id`; `users.username` es solo la
 * etiqueta visible, y es editable sin romper nada.
 *
 * `remote_code` es string, no FK numérica: una reconstrucción del SQLite del
 * origen cambia sus ids y el mapeo sobreviviría igual.
 *
 * `tk_ticket_clock` guarda los tres relojes con su confianza. `delivery_*`
 * apunta a `shares`/`files`/`storage_providers`/`users` con `SET NULL`: un
 * archivo o enlace borrado no destruye la medición histórica, sólo la deja sin
 * puntero.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── DECLARADO: habilitación = mapeo ───────────────────────────
        Schema::create('tk_client_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('remote_code', 80)->comment('code del cliente en el microservicio; string estable, no id');
            $table->boolean('enabled')->default(true);
            $table->string('note', 255)->nullable()->comment('por qué existe esta fila; obligatoria al crear');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'remote_code']);
            $table->index('remote_code');
            $table->index('enabled');
        });

        // ── DECLARADO: vínculo medio → storage ────────────────────────
        Schema::create('tk_medium_storage', function (Blueprint $table) {
            $table->id();
            $table->string('medium_norm', 200)->unique()->comment('nombre del medio normalizado por MediumLinkService');
            $table->foreignId('storage_provider_id')->constrained('storage_providers')->cascadeOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamps();
        });

        // ── DERIVADO: los tres relojes ────────────────────────────────
        Schema::create('tk_ticket_clock', function (Blueprint $table) {
            $table->unsignedBigInteger('ticket_id')->primary();
            $table->foreign('ticket_id')->references('id')->on('tk_tickets')->cascadeOnDelete();

            // Reloj 1: acuse (chat). Confianza baja por diseño.
            $table->timestampTz('ack_at')->nullable();
            $table->string('ack_confidence', 16)->nullable()->comment('low | none');
            $table->string('ack_source', 32)->nullable()->comment('chat_inference');

            // Reloj 2: entrega (evidencia de Tcloud). El indicador principal.
            $table->timestampTz('delivery_at')->nullable();
            $table->foreignId('delivery_share_id')->nullable()->constrained('shares')->nullOnDelete();
            $table->foreignId('delivery_file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->foreignId('delivery_storage_id')->nullable()->constrained('storage_providers')->nullOnDelete();
            $table->foreignId('delivery_actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('delivery_confidence', 16)->nullable()->comment('verified | none');

            // Reloj 3: cierre (bitácora). Mide curación, no atención.
            $table->timestampTz('closed_at')->nullable();
            $table->string('closed_source', 32)->nullable()->comment('ticket_changes');
            $table->boolean('closed_is_batch')->default(false)->comment('true si cerró en una consolidación masiva');

            $table->timestampTz('computed_at')->nullable();

            $table->index('delivery_at');
            $table->index('closed_at');
            $table->index('ack_at');
        });

        // ── DERIVADO: tokens ya extraídos ─────────────────────────────
        Schema::create('tk_share_token_scan', function (Blueprint $table) {
            $table->id();
            $table->string('chat_id', 128);
            $table->string('message_id', 64);
            $table->string('token', 64);
            $table->timestampTz('found_at')->nullable();
            $table->timestamps();

            $table->unique(['chat_id', 'message_id', 'token']);
            $table->index('token');
        });

        // ── DERIVADO: estado del sync ─────────────────────────────────
        Schema::create('tk_sync_state', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 64)->nullable()->comment('sha256 de la huella del origen');
            $table->timestampTz('last_run_at')->nullable();
            $table->timestampTz('last_ok_at')->nullable()->comment('última corrida EXITOSA; la frescura se mide contra esta');
            $table->string('last_status', 32)->nullable()->comment('ok | unchanged | failed | skipped');
            $table->text('last_error')->nullable();
            $table->integer('last_duration_ms')->nullable();
            $table->integer('skipped_runs')->default(0);
            $table->jsonb('totals')->nullable()->comment('{tickets, messages, changes, chats, clients}');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tk_sync_state');
        Schema::dropIfExists('tk_share_token_scan');
        Schema::dropIfExists('tk_ticket_clock');
        Schema::dropIfExists('tk_medium_storage');
        Schema::dropIfExists('tk_client_user');
    }
};
