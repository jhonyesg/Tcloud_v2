<?php

namespace App\Services\GrabacionDemanda\Ia;

use Illuminate\Support\Facades\DB;

/**
 * Telemetría del extractor con IA (T3.4).
 *
 * Una fila por intento de capa en `grabacion_ia_uso`:
 *  - resuelto por SKILL  → tokens 0 (la métrica de ahorro).
 *  - resuelto por DETERMINISTA → tokens 0.
 *  - resuelto por IA     → tokens reales del gateway.
 *
 * `resumen()` alimenta el panel de configuración: tokens por día, llamadas,
 * y el % resuelto por skill (la prueba de que el costo marginal baja).
 */
final class IaUso
{
    /**
     * @param  array{modelo?:?string,tecnica:string,resuelto_por:string,tokens_in?:int,tokens_out?:int,duracion_ms?:int,host_norm?:?string,url_hash:?string,reserva_id?:?int,motivo?:?string}  $datos
     */
    public static function registrar(array $datos): void
    {
        try {
            DB::table('grabacion_ia_uso')->insert([
                'modelo' => $datos['modelo'] ?? null,
                'tecnica' => mb_substr((string) $datos['tecnica'], 0, 30),
                'resuelto_por' => mb_substr((string) $datos['resuelto_por'], 0, 30),
                'tokens_in' => (int) ($datos['tokens_in'] ?? 0),
                'tokens_out' => (int) ($datos['tokens_out'] ?? 0),
                'duracion_ms' => (int) ($datos['duracion_ms'] ?? 0),
                'host_norm' => $datos['host_norm'] ?? null,
                'url_hash' => (string) ($datos['url_hash'] ?? hash('sha256', '')),
                'reserva_id' => $datos['reserva_id'] ?? null,
                'motivo' => isset($datos['motivo']) ? mb_substr((string) $datos['motivo'], 0, 120) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // La telemetría jamás rompe la extracción — pero se deja rastro.
            \Illuminate\Support\Facades\Log::warning('grabacion.ia.uso_fallido', ['error' => $e->getMessage()]);
        }
    }

    public static function hashUrl(string $url): string
    {
        return hash('sha256', trim($url));
    }

    /**
     * Agregados para la pestaña de configuración.
     *
     * @return array<string,mixed>
     */
    public static function resumen(int $dias = 30): array
    {
        $desde = now()->subDays($dias);

        $porDia = DB::table('grabacion_ia_uso')
            ->selectRaw("date(created_at) as dia,
                count(*) as llamadas,
                sum(tokens_in) as tokens_in,
                sum(tokens_out) as tokens_out,
                sum(case when resuelto_por = 'skill' then 1 else 0 end) as con_skill,
                sum(case when resuelto_por = 'ia' then 1 else 0 end) as con_ia,
                sum(case when resuelto_por = 'determinista' then 1 else 0 end) as con_determinista")
            ->where('created_at', '>=', $desde)
            ->groupByRaw('date(created_at)')
            ->orderByRaw('date(created_at) desc')
            ->limit(30)
            ->get()
            ->map(fn ($f) => [
                'dia' => (string) $f->dia,
                'llamadas' => (int) $f->llamadas,
                'tokens_in' => (int) $f->tokens_in,
                'tokens_out' => (int) $f->tokens_out,
                'con_skill' => (int) $f->con_skill,
                'con_ia' => (int) $f->con_ia,
                'con_determinista' => (int) $f->con_determinista,
            ])
            ->values()
            ->all();

        $totales = DB::table('grabacion_ia_uso')
            ->selectRaw("count(*) as llamadas,
                coalesce(sum(tokens_in),0) as tokens_in,
                coalesce(sum(tokens_out),0) as tokens_out,
                sum(case when resuelto_por = 'skill' then 1 else 0 end) as con_skill,
                sum(case when resuelto_por = 'ia' then 1 else 0 end) as con_ia")
            ->where('created_at', '>=', $desde)
            ->first();

        $llamadas = (int) ($totales->llamadas ?? 0);
        $conSkill = (int) ($totales->con_skill ?? 0);
        $conIa = (int) ($totales->con_ia ?? 0);

        return [
            'dias' => $dias,
            'llamadas' => $llamadas,
            'tokens_in' => (int) ($totales->tokens_in ?? 0),
            'tokens_out' => (int) ($totales->tokens_out ?? 0),
            'con_skill' => $conSkill,
            'con_ia' => $conIa,
            'pct_skill' => $llamadas > 0 ? (int) round(($conSkill / $llamadas) * 100) : 0,
            'pct_ia' => $llamadas > 0 ? (int) round(($conIa / $llamadas) * 100) : 0,
            'por_dia' => $porDia,
        ];
    }
}
