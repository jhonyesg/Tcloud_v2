<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('canales', function (Blueprint $table) {
            // Radio: marca de última reserva/activación para mantener los 6
            // nodos más recientes grabando (LRU).
            $table->timestamp('pool_ultimo_uso_at', 6)->nullable();
            // TV: instante hasta el cual se mantiene grabando tras la ventana
            // pedida (fin + 3 h), salvo que otra reserva tome el nodo.
            $table->timestamp('pool_mantener_hasta', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('canales', function (Blueprint $table) {
            $table->dropColumn(['pool_ultimo_uso_at', 'pool_mantener_hasta']);
        });
    }
};
