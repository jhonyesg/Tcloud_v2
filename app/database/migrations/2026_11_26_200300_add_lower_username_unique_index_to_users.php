<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Change `soporte-tiempos-respuesta` (T2.13).
 *
 * `users.username` pasa a ser la ETIQUETA CANÓNICA del cliente en el módulo de
 * soporte (design D2). El nombre visible no puede tener dos usuarios que
 * difieran sólo en mayúsculas, o la etiqueta deja de ser un identificador de
 * presentación.
 *
 * Estado previo (verificado 2026-11-26):
 *  - Índice `users_username_unique` sobre `username` → case-SENSITIVE:
 *    `'Punto'` y `'punto'` podían coexistir.
 *  - `AuthController::login` busca con `LOWER(username) = ?` sin `ORDER BY`:
 *    si coexistieran, elegiría uno al azar.
 *  - Los 12 usernames actuales son únicos también en minúsculas, así que no
 *    hace falta backfill.
 *
 * La migración valida antes de crear el índice: si aparece una colisión
 * case-insensitive, ABORTA listando los conflictos en vez de crear un índice
 * que no cubre lo que promete.
 *
 * Reversible: el `down()` dropea el índice y deja la tabla como estaba.
 */
return new class extends Migration
{
    public function up(): void
    {
        $conflicts = DB::select("
            SELECT LOWER(username) AS lower_username, COUNT(*) AS total,
                   STRING_AGG(username, ', ' ORDER BY username) AS variantes
            FROM users
            WHERE username IS NOT NULL AND username <> ''
            GROUP BY LOWER(username)
            HAVING COUNT(*) > 1
            ORDER BY LOWER(username)
        ");

        if (!empty($conflicts)) {
            $detail = collect($conflicts)
                ->map(fn ($row) => sprintf(
                    '  - "%s" (%d filas): %s',
                    $row->lower_username,
                    $row->total,
                    $row->variantes
                ))
                ->implode(PHP_EOL);

            throw new RuntimeException(
                "No se puede crear el índice único LOWER(username): hay colisiones "
                . "case-insensitive que romperían la etiqueta canónica del módulo de "
                . "soporte y el login determinista." . PHP_EOL
                . $detail . PHP_EOL
                . "Resolver renombrando uno de cada grupo antes de volver a correr la migración."
            );
        }

        DB::statement('
            CREATE UNIQUE INDEX users_username_lower_unique
            ON users (LOWER(username))
            WHERE username IS NOT NULL AND username <> \'\'
        ');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_username_lower_unique');
    }
};
