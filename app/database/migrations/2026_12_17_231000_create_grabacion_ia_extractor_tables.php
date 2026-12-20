<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Change `grabacion-ia-extractor` (T1.1 + T1.2).
 *
 * Tablas del extractor asistido por IA:
 *
 *  - `grabacion_ia_skills`: la MEMORIA por plataforma (Hermes). Una fila por
 *    `(host_norm, path_patron)`: cómo extraer el stream de esa plataforma
 *    cuando se repite. Contadores de uso/aciertos/fallos y estado
 *    (`activo` → `revision` → re-entrenado → `activo`).
 *  - `grabacion_ia_uso`: telemetría de cada intento de extracción (capa que
 *    resolvió, modelo, tokens, duración). Es la base del "costo marginal
 *    decreciente" que muestra la pestaña de configuración.
 *
 * Además siembra la configuración por defecto del gateway LiteLLM entregado
 * por el operador (2026-12-17). La virtual key se guarda CIFRADA con la app
 * key actual: si la app key rotara, se re-ingresa desde la pestaña de
 * configuración (el módulo sigue funcionando sin key = IA apagada).
 *
 * Todo aditivo; `down()` revierte sin tocar reservas ni shares.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grabacion_ia_skills', function (Blueprint $table) {
            $table->string('host_norm', 150);
            $table->string('path_patron', 255)->default('')->comment("ruta patrón del medio; '' = raíz del host");
            $table->string('strategy', 30)->comment('regex|css|json_path|url_pattern|browser');
            $table->jsonb('plantilla')->comment('receta ejecutable por SkillExecutor');
            $table->unsignedInteger('confidence')->default(0);
            $table->unsignedInteger('usos')->default(0);
            $table->unsignedInteger('aciertos')->default(0);
            $table->unsignedInteger('fallos')->default(0)->comment('fallos consecutivos; umbral → revision');
            $table->string('estado', 20)->default('activo')->comment('activo|revision|retirado');
            $table->string('origen', 20)->default('ia')->comment('ia|manual');
            $table->dateTimeTz('ultima_validacion')->nullable();
            $table->jsonb('ultima_plantilla_previa')->nullable()->comment('rollback de la corrección');
            $table->jsonb('metadata')->nullable();
            $table->timestamps();

            $table->primary(['host_norm', 'path_patron']);
            $table->index(['estado', 'host_norm']);
        });

        DB::statement("
            ALTER TABLE grabacion_ia_skills
            ADD CONSTRAINT grabacion_ia_skills_strategy_check
            CHECK (strategy IN ('regex','css','json_path','url_pattern','browser'))
        ");
        DB::statement("
            ALTER TABLE grabacion_ia_skills
            ADD CONSTRAINT grabacion_ia_skills_estado_check
            CHECK (estado IN ('activo','revision','retirado'))
        ");

        Schema::create('grabacion_ia_uso', function (Blueprint $table) {
            $table->id();
            $table->string('modelo', 120)->nullable();
            $table->string('tecnica', 30)->comment('skill|determinista|ia');
            $table->string('resuelto_por', 30)->comment('skill|determinista|ia|ninguno');
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            $table->unsignedInteger('duracion_ms')->default(0);
            $table->string('host_norm', 150)->nullable();
            $table->string('url_hash', 64)->comment('sha256 de la URL, sin la URL en claro');
            $table->foreignId('reserva_id')->nullable()->constrained('grabacion_reservas')->nullOnDelete();
            $table->string('motivo', 120)->nullable();
            $table->timestamps();

            $table->index(['created_at']);
            $table->index(['host_norm', 'created_at']);
            $table->index(['tecnica', 'created_at']);
        });

        // ── Seed de configuración (T1.2) ─────────────────────────────
        $ahora = now();
        $seed = [
            ['grabacion.ia.gateway_url', 'https://base.mediaserver.com.co'],
            ['grabacion.ia.virtual_key', Crypt::encryptString('sk-Ffct8CFv6W4_8m4CAhpxng')],
            ['grabacion.ia.model_primary', 'opencode_go/deepseek-v4.1-flash'],
            ['grabacion.ia.model_fallback', 'opencode_go/glm-5.3-flash'],
            ['grabacion.ia.tiempo_max_seg', '45'],
            ['grabacion.ia.ia_activa', '1'],
            ['grabacion.ia.tecnologias', json_encode(['orden' => ['html', 'playwright', 'selenium']])],
            ['grabacion.ia.browser_cmd_playwright', ''],
            ['grabacion.ia.browser_cmd_selenium', ''],
            ['grabacion.ia.max_tokens_input', '120000'],
            ['grabacion.ia.skill_umbral_fallos', '3'],
        ];

        foreach ($seed as [$clave, $valor]) {
            DB::table('system_settings')
                ->insertOrIgnore(['key' => $clave, 'value' => $valor, 'updated_at' => $ahora]);
        }
    }

    public function down(): void
    {
        DB::table('system_settings')->whereIn('key', [
            'grabacion.ia.gateway_url',
            'grabacion.ia.virtual_key',
            'grabacion.ia.model_primary',
            'grabacion.ia.model_fallback',
            'grabacion.ia.tiempo_max_seg',
            'grabacion.ia.ia_activa',
            'grabacion.ia.tecnologias',
            'grabacion.ia.browser_cmd_playwright',
            'grabacion.ia.browser_cmd_selenium',
            'grabacion.ia.max_tokens_input',
            'grabacion.ia.skill_umbral_fallos',
        ])->delete();

        Schema::dropIfExists('grabacion_ia_uso');
        Schema::dropIfExists('grabacion_ia_skills');
    }
};
