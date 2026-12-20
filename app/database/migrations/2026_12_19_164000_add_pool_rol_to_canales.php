<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('canales', function (Blueprint $table) {
            // Rol dentro del pool de Grabación a demanda:
            //  - 'base'  : slot permanente del pool (siempre disponible).
            //  - 'extra' : slot adicional reutilizable (se usa cuando los base
            //              están ocupados y se actualiza/activa por reserva).
            // NULL en temporales creados por el módulo (temporal = true).
            $table->string('pool_rol', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('canales', function (Blueprint $table) {
            $table->dropColumn('pool_rol');
        });
    }
};
