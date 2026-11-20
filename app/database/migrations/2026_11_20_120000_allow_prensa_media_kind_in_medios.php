<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Change `catalogo-medios-tv-radio-prensa` (T1 — Grupo 1: Esquema y modelo).
 *
 * Admite `prensa` como tipo de medio en la tabla `medios`.
 *
 * Por qué: el catálogo de medios pasa a tres familias. La prensa (diarios y
 * revistas de `Disco_C/Prensa` más los impresos de `Disco_I/Impresos 02`) es
 * material real de la plataforma, hoy invisible para el catálogo porque el
 * tipo se deducía de la extensión de un archivo de audio o video.
 *
 * Por qué un CHECK y no solo el enum de PHP: la restricción vive en la base
 * para que ninguna otra vía (consola, SQL, un job) pueda escribir un tipo
 * que el catálogo no reconoce. El `CHECK` es la lista de tipos válidos, y
 * `Medio::KINDS` es su reflejo en PHP.
 *
 * El `down()` restaura el `CHECK` original. Es reversible porque no reescribe
 * filas: si alguien dejó medios de prensa declarados, el `down()` falla con
 * el error de la base (el CHECK no acepta el valor) en vez de dejar datos
 * huérfanos que el código ya no reconocería. Esa es la falla segura: se
 * ve antes de que el catálogo quede inconsistente.
 *
 * `media_kind` es `varchar(10)`: `'prensa'` cabe.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE medios DROP CONSTRAINT IF EXISTS medios_media_kind_check');

        DB::statement(<<<'SQL'
            ALTER TABLE medios
            ADD CONSTRAINT medios_media_kind_check
            CHECK (media_kind IN ('tv', 'radio', 'prensa'))
        SQL);
    }

    public function down(): void
    {
        // Falla segura: si hay medios de prensa activos, el CHECK original los
        // rechaza y la migración se detiene. Hay que darlos de baja o migrar
        // sus tipos antes de revertir.
        DB::statement('ALTER TABLE medios DROP CONSTRAINT IF EXISTS medios_media_kind_check');

        DB::statement(<<<'SQL'
            ALTER TABLE medios
            ADD CONSTRAINT medios_media_kind_check
            CHECK (media_kind IN ('tv', 'radio'))
        SQL);
    }
};
