<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grabacion_busquedas', function (Blueprint $table) {
            // Momento en que se guardó la extracción válida (`url_stream`).
            // La reutilización solo aplica si esa extracción es reciente
            // (ventana configurable, 36 h por defecto).
            $table->timestamp('url_stream_at', 6)->nullable()->after('url_stream');
        });
    }

    public function down(): void
    {
        Schema::table('grabacion_busquedas', function (Blueprint $table) {
            $table->dropColumn('url_stream_at');
        });
    }
};
