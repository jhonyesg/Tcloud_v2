<?php

namespace App\Services\GrabacionDemanda;

use App\Models\GrabacionReserva;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Reporte de control de grabaciones a demanda, para el ADMINISTRADOR.
 *
 * Es el espejo de `PuntualReportService` (control por cliente): ventana
 * (45 días por defecto con presets), agregados EXACTOS del período (los
 * que se cobran), detalle ACOTADO por cliente y exportación TXT sin
 * límite. Solo lectura: no toca ninguna fila.
 *
 * El registro contable sobrevive al prune (los items guardan snapshot),
 * así que el operador cobra lo pedido aunque el material ya no esté.
 */
class ReporteDemandaService
{
    /**
     * @param  array{desde?:?string,hasta?:?string,estado?:?string,user_id?:?int,preset?:?string,detalle_limite?:?int}  $filtros
     * @return array<string,mixed>
     */
    public function porCliente(array $filtros = []): array
    {
        $ventana = $this->resolverVentana($filtros);
        $estado = (string) ($filtros['estado'] ?? 'todas');
        $limiteDetalle = (int) ($filtros['detalle_limite'] ?? config('grabacion.control.max_detalle_por_cliente', 50));

        $query = GrabacionReserva::query()
            ->with(['user', 'items.share'])
            ->when($ventana['desde'] !== null, fn ($q) => $q->where('fecha', '>=', $ventana['desde']))
            ->when($ventana['hasta'] !== null, fn ($q) => $q->where('fecha', '<=', $ventana['hasta']))
            ->when(! empty($filtros['user_id']), fn ($q) => $q->where('user_id', (int) $filtros['user_id']));

        if ($estado !== '' && $estado !== 'todas') {
            $query->where('status', $estado);
        }

        $reservas = $query
            ->orderBy('user_id')
            ->orderBy('fecha')
            ->orderBy('inicio')
            ->orderBy('id')
            ->get();

        $porCliente = [];
        $seleccion = [];

        foreach ($reservas as $reserva) {
            $userId = (int) $reserva->user_id;

            if (! isset($porCliente[$userId])) {
                $porCliente[$userId] = [
                    'user_id' => $userId,
                    'username' => (string) ($reserva->user?->username ?? '—'),
                    'nombre' => (string) ($reserva->user?->username ?? '—'),
                    'email' => (string) ($reserva->user?->email ?? ''),
                    'reservas' => 0,
                    'entregadas' => 0,
                    'vigentes' => 0,
                    'expiradas' => 0,
                    'revocadas' => 0,
                    'fallidas' => 0,
                    'programadas' => 0,
                    'minutos' => 0,
                    'archivos' => 0,
                    'bytes' => 0,
                    'enlaces' => 0,
                    'primera' => null,
                    'ultima' => null,
                    'detalle' => [],
                    'detalle_total' => 0,
                    'detalle_mostrado' => 0,
                    'detalle_completo' => true,
                ];
            }

            $fila = &$porCliente[$userId];
            $fila['reservas']++;
            $fila['minutos'] += (int) $reserva->duracion_minutos;
            $fila['archivos'] += (int) $reserva->archivos_total;
            $fila['bytes'] += (int) $reserva->bytes_total;
            $fila['enlaces'] += (int) $reserva->links_total;

            match (true) {
                in_array($reserva->status, GrabacionReserva::STATUSES_ENTREGADAS, true) => $fila['entregadas']++,
                $reserva->status === GrabacionReserva::STATUS_REVOCADA => $fila['revocadas']++,
                $reserva->status === GrabacionReserva::STATUS_FALLIDA => $fila['fallidas']++,
                in_array($reserva->status, GrabacionReserva::STATUSES_VIVOS, true) => $fila['programadas']++,
                default => null,
            };

            if ($reserva->linksVigentes()) {
                $fila['vigentes']++;
            } elseif (in_array($reserva->status, GrabacionReserva::STATUSES_ENTREGADAS, true)) {
                $fila['expiradas']++;
            }

            $primera = (string) $reserva->fecha;
            $fila['primera'] ??= $primera;
            $fila['ultima'] = $primera;

            $seleccion[] = $reserva;
        }

        // Fase 2: el detalle se ACOTA por cliente.
        foreach ($seleccion as $reserva) {
            $fila = &$porCliente[(int) $reserva->user_id];

            if ($limiteDetalle > 0 && $fila['detalle_total'] >= $limiteDetalle) {
                $fila['detalle_completo'] = false;
                continue;
            }

            $fila['detalle'][] = $this->lineaDetalle($reserva);
            $fila['detalle_total']++;
        }

        foreach ($porCliente as &$fila) {
            $fila['detalle_mostrado'] = count($fila['detalle']);
            unset($fila);
        }

        usort($porCliente, fn (array $a, array $b) => $b['reservas'] <=> $a['reservas']);

        $totales = [
            'reservas' => count($reservas),
            'clientes' => count($porCliente),
            'minutos' => (int) array_sum(array_column($porCliente, 'minutos')),
            'archivos' => (int) array_sum(array_column($porCliente, 'archivos')),
            'bytes' => (int) array_sum(array_column($porCliente, 'bytes')),
            'enlaces' => (int) array_sum(array_column($porCliente, 'enlaces')),
        ];

        $coberturaRegistro = GrabacionReserva::query()
            ->selectRaw('MIN(fecha) AS desde, MAX(fecha) AS hasta, COUNT(*) AS total')
            ->first();

        $etiquetasPreset = [
            '45d' => 'Últimos 45 días',
            '3m' => 'Últimos 3 meses',
            '6m' => 'Últimos 6 meses',
            '1a' => 'Último año',
            'todo' => 'Todo el registro',
        ];
        $origen = $ventana['origen'];
        $etiquetaVentana = match (true) {
            $origen === 'filtro' => 'Rango personalizado',
            $origen === 'por_defecto' => 'Últimos ' . (int) config('grabacion.control.default_days', 45) . ' días (por defecto)',
            str_starts_with($origen, 'preset:') => $etiquetasPreset[substr($origen, 7)] ?? 'Período seleccionado',
            default => 'Período seleccionado',
        };

        $legible = function (?string $fecha): ?string {
            if ($fecha === null || $fecha === '') {
                return null;
            }

            try {
                return Carbon::parse($fecha)->format('d/m/Y');
            } catch (\Throwable) {
                return $fecha;
            }
        };

        return [
            'desde' => $ventana['desde'],
            'hasta' => $ventana['hasta'],
            'estado' => $estado,
            'ventana' => [
                'desde' => $ventana['desde'],
                'hasta' => $ventana['hasta'],
                'origen' => $origen,
                'etiqueta' => $etiquetaVentana,
            ],
            'cobertura' => [
                'registro_desde' => $coberturaRegistro?->desde,
                'registro_hasta' => $coberturaRegistro?->hasta,
                'registro_desde_legible' => $legible($coberturaRegistro?->desde),
                'registro_hasta_legible' => $legible($coberturaRegistro?->hasta),
                'reservas_totales' => (int) ($coberturaRegistro?->total ?? 0),
                'solicitudes_totales' => (int) ($coberturaRegistro?->total ?? 0),
                'reservas_periodo' => count($reservas),
            ],
            'totales' => $totales,
            'clientes' => array_values($porCliente),
            'pool' => app(PoolSlotsService::class)->salud(),
        ];
    }

    /**
     * @param  GrabacionReserva  $reserva
     * @return array<string,mixed>
     */
    private function lineaDetalle(GrabacionReserva $reserva): array
    {
        $links = $reserva->items->map(function ($item) {
            $share = $item->share;
            $vigente = $share !== null && ($share->expires_at === null || $share->expires_at->isFuture());

            return [
                'nombre' => (string) $item->name,
                'url' => $vigente && $share !== null ? url('/s/' . $share->token) : null,
                'inicio' => $item->slot_inicio?->format('H:i'),
                'vence' => $share?->expires_at?->toIso8601String(),
                'disponible' => (bool) $item->disponible(),
            ];
        })->values()->all();

        $inicioCorto = substr((string) $reserva->inicio->toTimeString(), 0, 5);
        $finCorto = substr((string) $reserva->fin->toTimeString(), 0, 5);
        $lineaGestion = sprintf(
            'Grabación a demanda #%d · %s · %s · %s %s-%s · %d archivos · %s · %s%s',
            (int) $reserva->id,
            $reserva->media_kind === 'tv' ? 'TV' : 'Radio',
            $reserva->nombre_medio,
            $reserva->fecha->format('d/m/Y'),
            $inicioCorto,
            $finCorto,
            (int) $reserva->archivos_total,
            $this->bytes((int) $reserva->bytes_total),
            $reserva->estado(),
            trim((string) $reserva->motivo) !== '' ? ' · motivo: ' . trim((string) $reserva->motivo) : ''
        );

        return [
            'id' => (int) $reserva->id,
            'cliente' => (string) ($reserva->user?->username ?? '—'),
            'medio' => (string) $reserva->nombre_medio,
            'tipo' => (string) $reserva->media_kind,
            'fecha' => (string) $reserva->fecha,
            'inicio' => substr((string) $reserva->inicio->toTimeString(), 0, 8),
            'fin' => substr((string) $reserva->fin->toTimeString(), 0, 8),
            'minutos' => (int) $reserva->duracion_minutos,
            'slot_nombre' => (string) $reserva->slot_nombre,
            'archivos' => (int) $reserva->archivos_total,
            'bytes' => (int) $reserva->bytes_total,
            'enlaces' => (int) $reserva->links_total,
            'status' => (string) $reserva->status,
            'estado' => $reserva->estado(),
            'cobertura_pct' => (int) ($reserva->cobertura['pct'] ?? 0),
            'motivo' => (string) $reserva->motivo,
            'links' => $links,
            'links_vigentes' => $reserva->linksVigentes(),
            'link_expires_at' => $reserva->link_expires_at?->toIso8601String(),
            'linea_gestion' => $lineaGestion,
            'creada' => $reserva->created_at?->toIso8601String(),
        ];
    }

    /**
     * Exportación del reporte en texto plano (sin límite de detalle).
     */
    public function toTxt(array $reporte): string
    {
        $lineas = [];

        $lineas[] = '════════════════════════════════════════════════════════════════════';
        $lineas[] = '  GRABACIÓN A DEMANDA · Control por cliente';
        $lineas[] = '  Generado: ' . now()->format('d/m/Y H:i') . '  ·  Rango: '
            . ($reporte['desde'] ?? 'inicio') . ' → ' . ($reporte['hasta'] ?? 'hoy');
        $lineas[] = '════════════════════════════════════════════════════════════════════';

        $t = $reporte['totales'];
        $lineas[] = '';
        $lineas[] = "  Reservas: {$t['reservas']}  ·  Clientes: {$t['clientes']}  ·  Minutos: {$t['minutos']}";
        $lineas[] = "  Material: {$t['archivos']} archivos ({$this->bytes($t['bytes'])})  ·  Enlaces: {$t['enlaces']}";
        $lineas[] = '';

        foreach ($reporte['clientes'] as $cliente) {
            $lineas[] = '────────────────────────────────────────────────────────────────────';
            $lineas[] = "  CLIENTE: {$cliente['username']} (id {$cliente['user_id']})  ·  {$cliente['email']}";
            $lineas[] = '  Reservas: ' . $cliente['reservas']
                . '  ·  Entregadas: ' . $cliente['entregadas']
                . '  ·  Vigentes: ' . $cliente['vigentes']
                . '  ·  Expiradas: ' . $cliente['expiradas']
                . '  ·  Revocadas: ' . $cliente['revocadas']
                . '  ·  Fallidas: ' . $cliente['fallidas'];
            $lineas[] = '  Minutos: ' . $cliente['minutos']
                . '  ·  Archivos: ' . $cliente['archivos']
                . '  ·  Bytes: ' . $this->bytes($cliente['bytes'])
                . '  ·  Enlaces: ' . $cliente['enlaces'];
            $lineas[] = '';

            foreach ($cliente['detalle'] as $d) {
                $lineas[] = '    · ' . $d['fecha'] . '  ' . $d['inicio'] . '-' . $d['fin']
                    . '  ·  ' . $this->recortar($d['medio'], 40)
                    . '  ·  ' . $d['estado']
                    . '  ·  ' . $d['minutos'] . ' min'
                    . '  ·  ' . $d['archivos'] . ' arch (' . $this->bytes($d['bytes']) . ')'
                    . '  ·  cobertura ' . $d['cobertura_pct'] . '%'
                    . ($d['motivo'] !== '' ? '  ·  motivo: ' . $this->recortar($d['motivo'], 40) : '');
            }

            if (! $cliente['detalle_completo']) {
                $lineas[] = '    … (+' . ($cliente['detalle_total'] - $cliente['detalle_mostrado'])
                    . ' reservas de más en este período — el TXT las trae todas, la pantalla acota)';
            }

            $lineas[] = '';
        }

        return implode(PHP_EOL, $lineas);
    }

    public function nombreArchivo(array $reporte): string
    {
        return 'grabacion_demanda_' . ($reporte['desde'] ?? 'inicio') . '_' . ($reporte['hasta'] ?? now()->toDateString()) . '.txt';
    }

    // ------------------------------------------------------------------
    // Ventana (patrón `PuntualReportService`)
    // ------------------------------------------------------------------

    /**
     * @param  array{desde?:?string,hasta?:?string,preset?:?string}  $filtros
     * @return array{desde:?string,hasta:?string,origen:string}
     */
    private function resolverVentana(array $filtros): array
    {
        $desde = $this->parseDate($filtros['desde'] ?? null);
        $hasta = $this->parseDate($filtros['hasta'] ?? null);

        if ($desde !== null || $hasta !== null) {
            return [
                'desde' => $desde?->toDateString(),
                'hasta' => $hasta?->toDateString(),
                'origen' => 'filtro',
            ];
        }

        $preset = (string) ($filtros['preset'] ?? '');

        if ($preset !== '') {
            $definicion = config('grabacion.control.period_presets')[$preset] ?? null;

            if (! is_array($definicion)) {
                return $this->ventanaPorDefecto();
            }

            $dias = $definicion['days'] ?? null;
            $meses = $definicion['months'] ?? null;

            if ($dias === null && $meses === null) {
                return ['desde' => null, 'hasta' => null, 'origen' => 'preset:todo'];
            }

            $fin = Carbon::today();
            $inicio = $dias !== null
                ? $fin->copy()->subDays((int) $dias)
                : $fin->copy()->subMonths((int) $meses);

            return [
                'desde' => $inicio->toDateString(),
                'hasta' => $fin->toDateString(),
                'origen' => 'preset:' . $preset,
            ];
        }

        return $this->ventanaPorDefecto();
    }

    /**
     * @return array{desde:?string,hasta:?string,origen:string}
     */
    private function ventanaPorDefecto(): array
    {
        $dias = (int) config('grabacion.control.default_days', 45);

        if ($dias <= 0) {
            return ['desde' => null, 'hasta' => null, 'origen' => 'sin_ventana'];
        }

        $fin = Carbon::today();

        return [
            'desde' => $fin->copy()->subDays($dias)->toDateString(),
            'hasta' => $fin->toDateString(),
            'origen' => 'por_defecto',
        ];
    }

    private function parseDate(?string $valor): ?Carbon
    {
        if ($valor === null || trim($valor) === '') {
            return null;
        }

        $fecha = Carbon::createFromFormat('Y-m-d', trim($valor));

        return $fecha ?: null;
    }

    private function bytes(int $bytes): string
    {
        if ($bytes >= 1024 ** 3) {
            return round($bytes / 1024 ** 3, 1) . ' GB';
        }

        if ($bytes >= 1024 ** 2) {
            return round($bytes / 1024 ** 2, 1) . ' MB';
        }

        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return $bytes . ' B';
    }

    private function recortar(string $texto, int $largo): string
    {
        $texto = trim($texto);

        return mb_strlen($texto) <= $largo ? $texto : mb_substr($texto, 0, $largo - 1) . '…';
    }
}
