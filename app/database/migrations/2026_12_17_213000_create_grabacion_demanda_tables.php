<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Change `grabacion-a-demanda` (T1.1).
 *
 * Tablas nuevas para el módulo de grabación bajo demanda. Todo aditivo:
 *
 *  - `grabacion_reservas`: la solicitud es la FUENTE DE VERDAD (no el share).
 *  - `grabacion_reserva_items`: snapshot de cada bloque entregado, con
 *    `file_id`/`share_id` ON DELETE SET NULL para sobrevivir al prune.
 *  - `canales.pool` / `canales.temporal`: marcan qué canales del grabador
 *    pertenecen al pool compartido de este módulo y cuáles fueron creados
 *    automáticamente para una reserva.
 *
 * Exclusividad: un constraint EXCLUDE USING gist impide que dos reservas
 * vivas (`programada`/`grabando`) se solapen sobre el MISMO canal. Es la
 * garantía operativa del "slot ocupado" — la comprobación previa en la
 * aplicación es solo cortesía; la carrera se resuelve en PostgreSQL.
 *
 * Down: se revierten las dos columnas aditivas de `canales` y se sueltan
 * las tablas (el constraint EXCLUDE va con la tabla).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        Schema::create('grabacion_reservas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('canal_id')->nullable()->constrained('canales')->nullOnDelete();
            $table->foreignId('grabador_id')->nullable()->constrained('grabadores')->nullOnDelete();
            $table->string('slot_nombre', 60);
            $table->boolean('slot_temporal')->default(false);
            $table->string('url_pagina', 1000);
            $table->text('url_stream');
            $table->string('nombre_medio', 150);
            $table->string('media_kind', 10);
            $table->string('veredicto', 20)->default('grabable');
            $table->jsonb('veredicto_detalle')->nullable();
            $table->date('fecha');
            $table->dateTimeTz('inicio');
            $table->dateTimeTz('fin');
            $table->integer('duracion_minutos')->default(0);
            $table->string('status', 20)->default('programada');
            $table->text('motivo')->default('');
            $table->string('ruta_destino', 500)->nullable();
            $table->dateTimeTz('programado_at')->nullable();
            $table->dateTimeTz('desactivado_at')->nullable();
            $table->integer('intentos_programacion')->default(0);
            $table->text('falla_motivo')->nullable();
            $table->dateTimeTz('link_expires_at')->nullable();
            $table->integer('archivos_total')->default(0);
            $table->bigInteger('bytes_total')->default(0);
            $table->integer('links_total')->default(0);
            $table->jsonb('cobertura')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'inicio']);
            $table->index(['canal_id', 'inicio']);
        });

        DB::statement("
            ALTER TABLE grabacion_reservas
            ADD CONSTRAINT grabacion_reservas_sin_solape
            EXCLUDE USING gist (
                canal_id WITH =,
                tstzrange(inicio, fin, '[)') WITH &&
            )
            WHERE (status IN ('programada', 'grabando'))
        ");

        DB::statement("
            ALTER TABLE grabacion_reservas
            ADD CONSTRAINT grabacion_reservas_status_check
            CHECK (status IN ('programada','grabando','lista','parcial','revocada','fallida','liberada'))
        ");

        DB::statement("
            ALTER TABLE grabacion_reservas
            ADD CONSTRAINT grabacion_reservas_media_kind_check
            CHECK (media_kind IN ('radio','tv'))
        ");

        // Idempotencia: dos POST simultáneos del MISMO cliente con la MISMA
        // ventana no pueden mintear dos reservas (patrón
        // `idx_backup_requests_unique_live`). El EXCLUDE de arriba cubre la
        // carrera entre clientes distintos; este cubre la del doble clic.
        DB::statement("
            CREATE UNIQUE INDEX idx_grabacion_reservas_unique_live
            ON grabacion_reservas (user_id, canal_id, fecha, inicio, fin)
            WHERE status IN ('programada','grabando')
        ");

        Schema::create('grabacion_reserva_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reserva_id')->constrained('grabacion_reservas')->cascadeOnDelete();
            $table->foreignId('file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->foreignId('share_id')->nullable()->constrained('shares')->nullOnDelete();
            $table->dateTimeTz('slot_inicio');
            $table->dateTimeTz('slot_fin');
            $table->dateTimeTz('capture_inicio')->nullable();
            $table->dateTimeTz('capture_fin')->nullable();
            $table->string('name', 255);
            $table->string('path', 500);
            $table->bigInteger('size')->default(0);
            $table->string('origen', 10)->default('franja');
            $table->timestamps();

            $table->unique(['reserva_id', 'slot_inicio']);
            $table->index('share_id');
        });

        DB::statement("
            ALTER TABLE grabacion_reserva_items
            ADD CONSTRAINT grabacion_reserva_items_origen_check
            CHECK (origen IN ('franja','retro','adelante'))
        ");

        Schema::table('canales', function (Blueprint $table) {
            $table->string('pool', 20)->nullable()->after('activo');
            $table->boolean('temporal')->default(false)->after('pool');
        });

        // NO se marcan los slots existentes ("Solicitudes_*", "tv_Siglo_*"):
        // esos canales graban hoy emisoras permanentes y reconfigurar su
        // `link_origen` cortaría esa emisión. El pool del módulo se crea
        // DEDICADO con `php artisan grabacion:bootstrap-pool`, que registra
        // slots nuevos (Demand_*) inactivos y reciclables.
        //
        //.down() deja el pool como estaba (revierte lo que el bootstrap
        // marcara), para que el rollback del módulo no arrastre el pool.
    }

    public function down(): void
    {
        // Los slots creados por el bootstrap salen del pool antes de perder
        // la columna (el `down` de la migración debe dejar `canales` como
        // estaba, no con slots huérfanos del módulo).
        DB::table('canales')->where('pool', 'demanda')->update(['pool' => null, 'temporal' => false]);

        Schema::table('canales', function (Blueprint $table) {
            $table->dropColumn(['pool', 'temporal']);
        });

        Schema::dropIfExists('grabacion_reserva_items');
        Schema::dropIfExists('grabacion_reservas');
    }
};
