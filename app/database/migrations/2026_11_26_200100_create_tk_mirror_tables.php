<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change `soporte-tiempos-respuesta` (T2.1–T2.7 — el espejo del microservicio).
 *
 * Replica en PostgreSQL las seis entidades del microservicio de tickets para
 * que el módulo de soporte NUNCA consulte el origen durante un request.
 *
 * Claves naturales, no ids autoincrementales del SQLite remoto:
 *  - `tk_clients.code`          (el origen puede reconstruirse)
 *  - `tk_chats.chat_id`
 *  - `tk_tickets.id`            (= id remoto, es estable en el origen)
 *  - `tk_messages (chat_id, message_id)`
 *
 * `tk_tickets.client_code` es DERIVADO del chat en el sync. El origen devuelve
 * `tickets.client_id` siempre nulo (verificado: 0 de 1.685), así que confiar
 * en esa columna dejaría todos los tickets sin dueño.
 *
 * `tk_tickets.medium_norm` es el normalizador compartido con
 * `MediumLinkService`: se materializa indexado para no normalizar en cada
 * consulta del tablero.
 *
 * Sin FK entre `tk_tickets` y `tk_chats`: el sync pagina por separado y el
 * orden de llegada no está garantizado. La integridad la sostiene el upsert.
 *
 * Reversible: `down()` dropea en orden inverso.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── tk_clients ────────────────────────────────────────────────
        Schema::create('tk_clients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('remote_id')->nullable()->comment('id en el SQLite del origen; sólo referencia, no clave');
            $table->string('code', 80)->unique();
            $table->string('name', 200);
            $table->text('description')->nullable();
            $table->string('color', 16)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // ── tk_chats ──────────────────────────────────────────────────
        Schema::create('tk_chats', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('remote_id')->nullable();
            $table->string('chat_id', 128)->unique();
            $table->string('name', 200);
            $table->text('description')->nullable();
            $table->string('client_code', 80)->nullable();
            $table->boolean('press_dominant')->default(false);
            $table->boolean('include_in_dashboard')->default(true);
            $table->integer('message_count')->default(0);
            $table->string('last_sync_status', 32)->nullable();
            $table->timestampTz('last_message_at')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index('client_code');
            $table->index('press_dominant');
        });

        // ── tk_tickets ────────────────────────────────────────────────
        Schema::create('tk_tickets', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary()->comment('id remoto; estable en el origen');
            $table->string('code', 32)->nullable()->unique();
            $table->string('chat_id', 128)->nullable();
            $table->string('client_code', 80)->nullable()->comment('derivado de tk_chats; el origen siempre devuelve client_id nulo');
            $table->timestampTz('fecha')->nullable();
            $table->string('requester_name', 200)->nullable();
            $table->string('requester_phone', 32)->nullable();
            $table->string('entity', 200)->nullable();
            $table->string('medium', 200)->nullable();
            $table->string('medium_norm', 200)->nullable()->comment('normalizador de MediumLinkService; materializado para filtrar');
            $table->string('channel', 64)->nullable();
            $table->string('time_slot', 255)->nullable()->comment('el origen llega a 220 chars: rango horario con detalle');
            $table->text('requirement')->nullable();
            $table->string('response_time_text', 64)->nullable();
            $table->integer('first_response_seconds')->nullable()->comment('calculado por el origen por reglas de texto; NO es un reloj del módulo');
            $table->integer('resolution_seconds')->nullable();
            $table->string('state', 32);
            $table->text('state_detail')->nullable();
            $table->string('status', 32);
            $table->string('source', 16);
            $table->string('ai_backend', 32)->nullable();
            $table->float('ai_confidence')->nullable();
            $table->jsonb('flags')->nullable();
            $table->string('validated_by', 120)->nullable();
            $table->timestampTz('validated_at')->nullable();
            $table->string('requirement_type', 32)->nullable();
            $table->boolean('is_press_notice')->default(false);
            $table->boolean('reviewed')->default(false);
            $table->string('ticket_kind', 32)->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->index(['client_code', 'fecha']);
            $table->index('chat_id');
            $table->index('state');
            $table->index('status');
            $table->index('requirement_type');
            $table->index('medium_norm');
            $table->index('is_press_notice');
            $table->index('fecha');
        });

        // ── tk_messages ───────────────────────────────────────────────
        Schema::create('tk_messages', function (Blueprint $table) {
            $table->id();
            $table->string('chat_id', 128);
            $table->string('message_id', 64);
            $table->string('direction', 16)->nullable()->comment('inbound/outbound del origen; en prensa outbound = aviso de PDF, no respuesta');
            $table->timestampTz('datetime')->nullable();
            $table->text('text')->nullable();
            $table->text('caption')->nullable();
            $table->string('type', 32)->nullable();
            $table->jsonb('attachment')->nullable();
            $table->string('sender', 200)->nullable()->comment('el origen lo devuelve nulo en el 100% de las filas');
            $table->jsonb('raw')->nullable();
            $table->timestamps();

            $table->unique(['chat_id', 'message_id']);
            $table->index(['chat_id', 'datetime']);
            $table->index('datetime');
        });

        // ── tk_ticket_messages ────────────────────────────────────────
        Schema::create('tk_ticket_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('ticket_id');
            $table->string('message_id', 64);
            $table->string('role', 16);
            $table->integer('ordinal');

            $table->primary(['ticket_id', 'message_id']);
            $table->index(['ticket_id', 'ordinal']);
        });

        // ── tk_changes (bitácora) ─────────────────────────────────────
        Schema::create('tk_changes', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('ticket_id');
            $table->string('field', 64);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('actor', 120)->nullable();
            $table->text('note')->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->index('ticket_id');
            $table->index(['ticket_id', 'created_at']);
            $table->index('created_at');
            $table->index(['field', 'new_value']);
        });

        // ── tk_vocabulary ─────────────────────────────────────────────
        Schema::create('tk_vocabulary', function (Blueprint $table) {
            $table->string('kind', 32)->comment('state | review_state | requirement_type | source | sla_bucket');
            $table->string('value', 64);
            $table->string('label', 120);
            $table->string('label_management', 120)->nullable()->comment('label_gerencial del origen: el nombre que usa gerencia');
            $table->string('color', 16)->nullable();
            $table->jsonb('meta')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->primary(['kind', 'value']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tk_vocabulary');
        Schema::dropIfExists('tk_changes');
        Schema::dropIfExists('tk_ticket_messages');
        Schema::dropIfExists('tk_messages');
        Schema::dropIfExists('tk_tickets');
        Schema::dropIfExists('tk_chats');
        Schema::dropIfExists('tk_clients');
    }
};
