<?php

namespace App\Services\GrabacionDemanda\Ia;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Memoria de skills por plataforma (patrón Hermes) — T3.1.
 *
 * Un skill es una receta reutilizable para extraer el stream de TODAS las
 * emisoras de una misma plataforma (ej. `onlineradiobox.com`). El ciclo:
 *
 *   buscar()  ──▶ ejecutar (SkillExecutor) ──▶ validar (sonda)
 *      │                                          ├─ OK  ─▶ registrarAcierto()
 *      │                                          └─ MAL ─▶ registrarFallo() → umbral → 'revision'
 *      └─ sin skill / revision ──▶ IA ──▶ upsertPropuesta() → 'activo'
 *
 * `upsertPropuesta` guarda `ultima_plantilla_previa` (rollback de la
 * corrección). Toda mutación queda en `laravel.log` con `grabacion.ia.skill.*`.
 */
class SkillRepository
{
    public static function normalizarHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = preg_replace('/^www\./', '', $host) ?? $host;
        $host = preg_replace('/:\d+$/', '', $host) ?? $host;

        return trim($host, '.');
    }

    public static function hostDeUrl(string $url): string
    {
        return self::normalizarHost((string) parse_url($url, PHP_URL_HOST));
    }

    /**
     * Ruta patrón: el path de la URL normalizado (sin query), recortado.
     * Un skill con `path_patron=''` aplica a todo el host.
     */
    public static function pathDeUrl(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return mb_substr(rtrim($path, '/'), 0, 255);
    }

    /**
     * Busca un skill ACTIVO para la URL: primero el de path exacto, luego el
     * host-wide (`path_patron=''`).
     *
     * @return array<string,mixed>|null
     */
    public function buscar(string $hostNorm, string $pathPatron): ?array
    {
        $hostNorm = self::normalizarHost($hostNorm);

        if ($hostNorm === '') {
            return null;
        }

        $fila = DB::table('grabacion_ia_skills')
            ->where('host_norm', $hostNorm)
            ->where('path_patron', $pathPatron)
            ->where('estado', 'activo')
            ->first();

        if ($fila === null && $pathPatron !== '') {
            $fila = DB::table('grabacion_ia_skills')
                ->where('host_norm', $hostNorm)
                ->where('path_patron', '')
                ->where('estado', 'activo')
                ->first();
        }

        // Tercer nivel: skills con path PLANTILLA (ej. "/{cc}/{slug}/" que
        // propone la IA para plataformas con paths por emisora). Ese string
        // no es una ruta exacta: es un shape. Si no hay match exacto ni
        // host-wide, se usa el template del host.
        if ($fila === null && $pathPatron !== '') {
            $fila = DB::table('grabacion_ia_skills')
                ->where('host_norm', $hostNorm)
                ->where('estado', 'activo')
                ->where('path_patron', 'like', '%{%')
                ->orderBy('updated_at', 'desc')
                ->first();
        }

        return $fila ? $this->hidratar($fila) : null;
    }

    /**
     * Guarda o actualiza la propuesta de la IA. Al actualizar preserva la
     * plantilla anterior (para rollback) y reinicia contadores de fallos.
     *
     * @param  array{host_norm:string,path_patron?:string,strategy:string,plantilla:array<string,mixed>,razon?:string}  $skill
     */
    public function upsertPropuesta(array $skill, ?int $confidence = 70): array
    {
        $host = self::normalizarHost((string) $skill['host_norm']);
        $path = mb_substr(trim((string) ($skill['path_patron'] ?? '')), 0, 255);
        $ahora = now();

        $existente = DB::table('grabacion_ia_skills')
            ->where('host_norm', $host)
            ->where('path_patron', $path)
            ->first();

        if ($existente !== null) {
            DB::table('grabacion_ia_skills')
                ->where('host_norm', $host)
                ->where('path_patron', $path)
                ->update([
                    'strategy' => (string) $skill['strategy'],
                    'plantilla' => json_encode($skill['plantilla']),
                    'confidence' => $confidence,
                    'fallos' => 0,
                    'estado' => 'activo',
                    'origen' => 'ia',
                    'ultima_validacion' => $ahora,
                    'ultima_plantilla_previa' => $existente->plantilla,
                    'metadata' => json_encode(['razon' => (string) ($skill['razon'] ?? ''), 'actualizado_en' => $ahora->toIso8601String()]),
                    'updated_at' => $ahora,
                ]);

                Log::info('grabacion.ia.skill.actualizado', [
                    'host_norm' => $host,
                    'path_patron' => $path,
                    'strategy' => (string) $skill['strategy'],
                ]);
        } else {
            DB::table('grabacion_ia_skills')->insert([
                'host_norm' => $host,
                'path_patron' => $path,
                'strategy' => (string) $skill['strategy'],
                'plantilla' => json_encode($skill['plantilla']),
                'confidence' => $confidence,
                'usos' => 0,
                'aciertos' => 0,
                'fallos' => 0,
                'estado' => 'activo',
                'origen' => 'ia',
                'ultima_validacion' => $ahora,
                'metadata' => json_encode(['razon' => (string) ($skill['razon'] ?? ''), 'creado_en' => $ahora->toIso8601String()]),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);

            Log::info('grabacion.ia.skill.creado', [
                'host_norm' => $host,
                'path_patron' => $path,
                'strategy' => (string) $skill['strategy'],
            ]);
        }

        return [
            'host_norm' => $host,
            'path_patron' => $path,
            'strategy' => (string) $skill['strategy'],
            'plantilla' => $skill['plantilla'],
            'confidence' => $confidence,
        ];
    }

    /**
     * Ejecución validada: suma uso y acierto, resetea fallos consecutivos.
     */
    public function registrarAcierto(string $hostNorm, string $pathPatron): void
    {
        DB::table('grabacion_ia_skills')
            ->where('host_norm', self::normalizarHost($hostNorm))
            ->where('path_patron', $pathPatron)
            ->update([
                'usos' => DB::raw('usos + 1'),
                'aciertos' => DB::raw('aciertos + 1'),
                'fallos' => 0,
                'ultima_validacion' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Ejecución fallida: suma uso y fallo; al alcanzar el umbral, el skill
     * pasa a `revision` (la próxima vez se re-entrena con IA).
     */
    public function registrarFallo(string $hostNorm, string $pathPatron): string
    {
        $hostNorm = self::normalizarHost($hostNorm);

        DB::table('grabacion_ia_skills')
            ->where('host_norm', $hostNorm)
            ->where('path_patron', $pathPatron)
            ->update([
                'usos' => DB::raw('usos + 1'),
                'fallos' => DB::raw('fallos + 1'),
                'updated_at' => now(),
            ]);

        $fallos = (int) DB::table('grabacion_ia_skills')
            ->where('host_norm', $hostNorm)
            ->where('path_patron', $pathPatron)
            ->value('fallos');

        $umbral = GrabacionIaSettings::umbralFallos();

        if ($fallos >= $umbral) {
            DB::table('grabacion_ia_skills')
                ->where('host_norm', $hostNorm)
                ->where('path_patron', $pathPatron)
                ->update(['estado' => 'revision', 'updated_at' => now()]);

            Log::warning('grabacion.ia.skill.revision', [
                'host_norm' => $hostNorm,
                'path_patron' => $pathPatron,
                'fallos' => $fallos,
            ]);

            return 'revision';
        }

        return 'activo';
    }

    public function desactivar(string $hostNorm, string $pathPatron): bool
    {
        $afectadas = DB::table('grabacion_ia_skills')
            ->where('host_norm', self::normalizarHost($hostNorm))
            ->where('path_patron', $pathPatron)
            ->update(['estado' => 'retirado', 'updated_at' => now()]);

        if ($afectadas > 0) {
            Log::info('grabacion.ia.skill.retirado', ['host_norm' => $hostNorm, 'path_patron' => $pathPatron]);
        }

        return $afectadas > 0;
    }

    public function pedirReentrenamiento(string $hostNorm, string $pathPatron): bool
    {
        $afectadas = DB::table('grabacion_ia_skills')
            ->where('host_norm', self::normalizarHost($hostNorm))
            ->where('path_patron', $pathPatron)
            ->update(['estado' => 'revision', 'updated_at' => now()]);

        if ($afectadas > 0) {
            Log::info('grabacion.ia.skill.reentrenar', ['host_norm' => $hostNorm, 'path_patron' => $pathPatron]);
        }

        return $afectadas > 0;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listar(int $limite = 200): array
    {
        return DB::table('grabacion_ia_skills')
            ->orderByDesc('updated_at')
            ->limit($limite)
            ->get()
            ->map(fn ($f) => $this->hidratar($f))
            ->values()
            ->all();
    }

    /**
     * @return array<string,mixed>
     */
    private function hidratar(object $fila): array
    {
        return [
            'host_norm' => (string) $fila->host_norm,
            'path_patron' => (string) $fila->path_patron,
            'strategy' => (string) $fila->strategy,
            'plantilla' => json_decode((string) $fila->plantilla, true) ?: [],
            'confidence' => (int) $fila->confidence,
            'usos' => (int) $fila->usos,
            'aciertos' => (int) $fila->aciertos,
            'fallos' => (int) $fila->fallos,
            'estado' => (string) $fila->estado,
            'origen' => (string) $fila->origen,
            'ultima_validacion' => $fila->ultima_validacion,
            'metadata' => json_decode((string) ($fila->metadata ?? 'null'), true),
        ];
    }
}
