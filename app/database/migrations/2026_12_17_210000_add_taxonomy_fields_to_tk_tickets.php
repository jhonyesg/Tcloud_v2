<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change `soporte-paridad-metricas-origen`.
 *
 * Replica la taxonomía canónica del microservicio de tickets:
 * `case_class` (filtro de tres cubetas), `novelty`, quién inició/finalizó y
 * el instante del análisis. Son columnas aditivas y nullables: las filas ya
 * sincronizadas quedan en NULL hasta el próximo sync y el filtro de soporte
 * las trata igual que el origen (`case_class IS NULL OR case_class =
 * 'reporte_real'`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tk_tickets', function (Blueprint $table) {
            $table->string('case_class', 32)->nullable()->after('ticket_kind');
            $table->string('novelty', 48)->nullable()->after('case_class');
            $table->string('started_by', 48)->nullable()->after('novelty');
            $table->string('ended_by', 48)->nullable()->after('started_by');
            $table->timestampTz('analyzed_at')->nullable()->after('ended_by');

            $table->index('case_class');
        });
    }

    public function down(): void
    {
        Schema::table('tk_tickets', function (Blueprint $table) {
            $table->dropIndex(['case_class']);
            $table->dropColumn(['case_class', 'novelty', 'started_by', 'ended_by', 'analyzed_at']);
        });
    }
};
