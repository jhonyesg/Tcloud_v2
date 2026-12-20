<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grabacion_busquedas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('url', 1000);
            $table->string('url_hash', 64);
            $table->string('nombre_medio', 150)->nullable();
            $table->unsignedInteger('veces')->default(1);
            $table->timestamp('ultima_busqueda_at', 6)->useCurrent();
            $table->timestamps();

            $table->unique(['user_id', 'url_hash']);
            $table->index(['user_id', 'ultima_busqueda_at']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grabacion_busquedas');
    }
};
