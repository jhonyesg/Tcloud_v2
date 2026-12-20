<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grabacion_busquedas', function (Blueprint $table) {
            // Cache server-side de la última extracción válida para reutilizar
            // la misma URL sin volver a inspeccionar/IA (se revalida con
            // sonda). NUNCA se devuelve al cliente.
            $table->text('url_stream')->nullable();
            $table->string('veredicto', 20)->nullable();
            $table->string('media_kind', 10)->nullable();
            $table->string('tecnica', 30)->nullable();
        });

        Schema::create('grabacion_dominios', function (Blueprint $table) {
            $table->id();
            $table->string('host_norm', 150)->unique();
            $table->string('nombre', 150)->default('');
            $table->string('url_ejemplo', 1000)->default('');
            $table->string('media_kind', 10)->nullable();
            $table->string('veredicto', 20)->nullable();
            $table->string('tecnica', 30)->nullable();
            $table->unsignedInteger('veces')->default(1);
            $table->unsignedInteger('aciertos')->default(0);
            $table->timestamp('ultima_busqueda_at', 6)->useCurrent();
            $table->timestamps();

            $table->index('ultima_busqueda_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grabacion_dominios');

        Schema::table('grabacion_busquedas', function (Blueprint $table) {
            $table->dropColumn(['url_stream', 'veredicto', 'media_kind', 'tecnica']);
        });
    }
};
