<?php

namespace App\Services\MisArchivos;

use App\Models\SolicitudPuntual;
use App\Models\SolicitudPuntualItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reporte de control de las solicitudes puntuales, para el ADMINISTRADOR.
 *
 * El operador lleva el cobro a mano: necesita saber, por cliente, cuántas
 * solicitudes hizo, cuántos minutos y cuánto material se le entregó, y poder
 * sacarlo en un texto plano para imprimir o archivar.
 *
 * QUÉ CUENTA: por defecto TODAS las solicitudes del PERÍODO, con el estado
 * en el detalle. Una solicitud revocada se entregó y luego se cortó, así que
 * el operador decide si la cobra: por eso el estado viaja en el reporte y se
 * puede filtrar (`entregadas` = las que tuvieron material).
 *
 * LA VENTANA (change `solicitud-puntual-control-ventana`): sin `desde`,
 * `hasta` ni `preset`, el reporte mira SOLO los últimos 45 días
 * (`puntual.control.default_days`). Antes miraba todo el registro desde
 * siempre, y el payload crecía con el histórico hasta volver la pantalla
 * inusable. El período efectivo viaja en `ventana` y el alcance real del
 * registro en `cobertura`: un filtro invisible es peor que no tener filtro.
 *
 * EL DETALLE ES ACOTADO, LOS AGREGADOS NO: los totales (solicitudes, minutos,
 * archivos, bytes) siempre cubren el período completo, porque son los que se
 * cobran. Lo que se limita es el renglón por renglón, y el payload lo declara
 * (`detalle_completo`, `detalle_total`, `detalle_mostrado`).
 *
 * El reporte es de SOLO LECTURA: no toca ninguna fila.
 */
class PuntualReportService
{
    /**
     * Agregado por cliente, con el detalle de sus solicitudes.
     *
     * @param array{desde?:?string,hasta?:?string,estado?:?string,user_id?:?int,preset?:?string,detalle_limite?:?int} $filtros
     * @return array{
     *     desde:?string,
     *     hasta:?string,
     *     estado:string,
     *     ventana:array{desde:?string,hasta:?string,origen:string},
     *     cobertura:array{registro_desde:?string,registro_hasta:?string,solicitudes_totales:int,solicitudes_periodo:int},
     *     totales:array{solicitudes:int,clientes:int,minutos:int,archivos:int,bytes:int,enlaces:int},
     *     clientes:list<array<string,mixed>>
     * }
     */
    public function porCliente(array $filtros = []): array
    {
        $ventana = $this->resolverVentana($filtros);
        $estado = (string) ($filtros['estado'] ?? 'todas');
        $limiteDetalle = (int) ($filtros['detalle_limite'] ?? config('puntual.control.max_detalle_por_cliente', 50));

        $query = SolicitudPuntual::query()
            ->with(['medio.storage', 'user', 'share'])
            // Comparación de RANGO sobre la columna `date`, no `whereDate()`:
            // la columna ya es fecha y el rango es lo que el índice Dedicated
            // puede resolver (ver migración `..._add_fecha_index_to_solicitud_puntual`).
            ->when($ventana['desde'] !== null, fn ($q) => $q->where('fecha', '>=', $ventana['desde']))
            ->when($ventana['hasta'] !== null, fn ($q) => $q->where('fecha', '<=', $ventana['hasta']))
            ->when(isset($filtros['user_id']) && $filtros['user_id'] !== null, fn ($q) => $q->where('user_id', (int) $filtros['user_id']));

        $this->aplicarEstado($query, $estado);

        $solicitudes = $query
            ->orderBy('user_id')
            ->orderBy('fecha')
            ->orderBy('hora_inicio')
            ->orderBy('id')
            ->get();

        $porCliente = [];

        // Fase 1: agregados y SELECCIÓN de las solicitudes cuyo detalle se
        // devuelve. El detalle se arma en la fase 2.
        $seleccion = [];

        foreach ($solicitudes as $solicitud) {
            $userId = (int) $solicitud->user_id;

            if (! isset($porCliente[$userId])) {
                $porCliente[$userId] = [
                    'user_id' => $userId,
                    'username' => (string) ($solicitud->user?->username ?? '—'),
                    // `users` no tiene columna `name`: el nombre visible es
                    // `username`.
                    'nombre' => (string) ($solicitud->user?->username ?? '—'),
                    'email' => (string) ($solicitud->user?->email ?? ''),
                    'solicitudes' => 0,
                    'entregadas' => 0,
                    'vigentes' => 0,
                    'revocadas' => 0,
                    'expiradas' => 0,
                    'sin_material' => 0,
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

            $estadoFila = $solicitud->estado();
            $fecha = (string) $solicitud->fecha;

            $fila['solicitudes']++;
            $fila['minutos'] += (int) $solicitud->duracion_minutos;
            $fila['archivos'] += (int) $solicitud->archivos_total;
            $fila['bytes'] += (int) $solicitud->bytes_total;
            $fila['enlaces'] += (int) $solicitud->links_total;
            $fila['detalle_total']++;

            if ((int) $solicitud->archivos_total > 0) {
                $fila['entregadas']++;
            }

            match ($estadoFila) {
                'ready' => $fila['vigentes']++,
                'expired' => $fila['expiradas']++,
                'revoked' => $fila['revocadas']++,
                default => $fila['sin_material']++,
            };

            if ($fila['primera'] === null || $fecha < $fila['primera']) {
                $fila['primera'] = $fecha;
            }

            if ($fila['ultima'] === null || $fecha > $fila['ultima']) {
                $fila['ultima'] = $fecha;
            }

            if ($limiteDetalle <= 0 || count($seleccion[$userId] ?? []) < $limiteDetalle) {
                $seleccion[$userId][] = (int) $solicitud->id;
            }

            unset($fila);
        }

        // Fase 2: los `items` (y sus `shares`) se cargan SOLO para las
        // solicitudes cuyo detalle se devuelve. Eager-loadearlos para TODAS
        // las del período es lo que hace crecer el payload con el histórico.
        $idsDetalle = collect($seleccion)->flatten()->unique()->values()->all();

        $itemsPorSolicitud = collect();

        if ($idsDetalle !== []) {
            $itemsPorSolicitud = SolicitudPuntualItem::query()
                ->with('share')
                ->whereIn('solicitud_id', $idsDetalle)
                ->get()
                ->groupBy('solicitud_id');
        }

        $porId = $solicitudes->keyBy('id');

        foreach ($seleccion as $userId => $ids) {
            $fila = &$porCliente[$userId];

            foreach ($ids as $id) {
                $solicitud = $porId->get($id);

                if ($solicitud === null) {
                    continue;
                }

                $fila['detalle'][] = $this->detalleDe($solicitud, $itemsPorSolicitud->get($id, collect()));
            }

            $fila['detalle_mostrado'] = count($fila['detalle']);
            $fila['detalle_completo'] = $fila['detalle_total'] === $fila['detalle_mostrado'];

            unset($fila);
        }

        $clientes = array_values($porCliente);

        usort($clientes, fn (array $a, array $b) => $b['solicitudes'] <=> $a['solicitudes']);

        $totales = [
            'solicitudes' => array_sum(array_column($clientes, 'solicitudes')),
            'clientes' => count($clientes),
            'minutos' => array_sum(array_column($clientes, 'minutos')),
            'archivos' => array_sum(array_column($clientes, 'archivos')),
            'bytes' => array_sum(array_column($clientes, 'bytes')),
            'enlaces' => array_sum(array_column($clientes, 'enlaces')),
        ];

        return [
            'desde' => $ventana['desde'],
            'hasta' => $ventana['hasta'],
            'estado' => $estado,
            'ventana' => array_merge($ventana, ['etiqueta' => $this->etiquetaVentana($ventana)]),
            'cobertura' => array_merge($this->cobertura(), [
                'solicitudes_periodo' => $totales['solicitudes'],
            ]),
            'totales' => $totales,
            'clientes' => $clientes,
        ];
    }

    /**
     * Texto de la ventana, para el testigo de la interfaz.
     *
     * @param array{desde:?string,hasta:?string,origen:string} $ventana
     */
    private function etiquetaVentana(array $ventana): string
    {
        $origen = (string) ($ventana['origen'] ?? 'filtro');

        if ($origen === 'preset:todo') {
            return 'todo el registro';
        }

        if ($origen === 'por_defecto') {
            return 'los últimos ' . (int) config('puntual.control.default_days', 45) . ' días (por defecto)';
        }

        if ($origen === 'sin_ventana') {
            return 'todo el registro';
        }

        if (str_starts_with($origen, 'preset:')) {
            $preset = substr($origen, strlen('preset:'));
            $definicion = config('puntual.control.period_presets')[$preset] ?? null;

            if (is_array($definicion) && isset($definicion['label'])) {
                return strtolower((string) $definicion['label']);
            }
        }

        $desde = $ventana['desde'] ?? null;
        $hasta = $ventana['hasta'] ?? null;

        if ($desde === null && $hasta === null) {
            return 'todo el registro';
        }

        if ($hasta === null) {
            return 'desde ' . Carbon::parse($desde)->format('d/m/Y');
        }

        if ($desde === null) {
            return 'hasta ' . Carbon::parse($hasta)->format('d/m/Y');
        }

        return Carbon::parse($desde)->format('d/m/Y') . ' a ' . Carbon::parse($hasta)->format('d/m/Y');
    }

    /**
     * Ventana efectiva del reporte.
     *
     * Precedencia: fechas explícitas > preset > ventana por defecto.
     *
     * Un preset desconocido NO se ignora en silencio: cae a la ventana por
     * defecto, que es la ventana segura.
     *
     * @param array<string,mixed> $filtros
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
            $definicion = config('puntual.control.period_presets')[$preset] ?? null;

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
     * Ventana por defecto: los últimos N días (`puntual.control.default_days`).
     *
     * @return array{desde:?string,hasta:?string,origen:string}
     */
    private function ventanaPorDefecto(): array
    {
        $dias = (int) config('puntual.control.default_days', 45);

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

    /**
     * Alcance real del REGISTRO COMPLETO.
     *
     * Es el testigo que le dice al operador que existe historial más
     * antiguo que el período que está viendo, y cuántas solicitudes hay en
     * total (no solo en el período).
     *
     * @return array{registro_desde:?string,registro_hasta:?string,solicitudes_totales:int}
     */
    private function cobertura(): array
    {
        $fila = DB::table('solicitud_puntual')
            ->selectRaw('MIN(fecha) AS registro_desde, MAX(fecha) AS registro_hasta, COUNT(*) AS solicitudes_totales')
            ->first();

        $desde = $fila->registro_desde ?? null;
        $hasta = $fila->registro_hasta ?? null;

        return [
            'registro_desde' => $desde,
            'registro_hasta' => $hasta,
            'registro_desde_legible' => $desde !== null ? Carbon::parse($desde)->format('d/m/Y') : null,
            'registro_hasta_legible' => $hasta !== null ? Carbon::parse($hasta)->format('d/m/Y') : null,
            'solicitudes_totales' => (int) ($fila->solicitudes_totales ?? 0),
        ];
    }

    /**
     * Renglón de detalle de una solicitud.
     *
     * @param \Illuminate\Support\Collection<int,\App\Models\SolicitudPuntualItem> $items
     * @return array<string,mixed>
     */
    private function detalleDe(SolicitudPuntual $solicitud, $items): array
    {
        $estadoFila = $solicitud->estado();
        $fecha = (string) $solicitud->fecha;

        return [
            'id' => (int) $solicitud->id,
            'links' => $this->linksDe($solicitud, $items),
            'fecha' => $fecha,
            'fecha_legible' => Carbon::parse($fecha)->format('d/m/Y'),
            'hora_inicio' => substr((string) $solicitud->hora_inicio, 0, 8),
            'hora_fin' => substr((string) $solicitud->hora_fin, 0, 8),
            'duracion_minutos' => (int) $solicitud->duracion_minutos,
            'modo' => (string) $solicitud->modo,
            'medio' => (string) ($solicitud->medio?->name ?? '—'),
            'media_kind' => (string) ($solicitud->medio?->media_kind ?? ''),
            'archivos' => (int) $solicitud->archivos_total,
            'bytes' => (int) $solicitud->bytes_total,
            'enlaces' => (int) $solicitud->links_total,
            'estado' => $estadoFila,
            'motivo' => (string) $solicitud->motivo,
            'linea_gestion' => $this->lineaGestion($solicitud),
        ];
    }

    /**
     * Reporte en texto plano, para imprimir o archivar.
     *
     * Ancho fijo y sin caracteres de dibujo: se pega en un correo o se
     * imprime sin que se rompa la alineación.
     */
    public function toTxt(array $reporte): string
    {
        $lineas = [];
        $ancho = 96;

        $lineas[] = str_repeat('=', $ancho);
        $lineas[] = 'CONTROL DE SOLICITUDES PUNTUALES DE TV Y RADIO';
        $lineas[] = str_repeat('=', $ancho);
        $lineas[] = 'Generado:  ' . now()->format('d/m/Y H:i');
        $lineas[] = 'Periodo:   ' . $this->periodo($reporte);
        $lineas[] = 'Filtro:    ' . $this->etiquetaEstado((string) $reporte['estado']);

        $cobertura = $reporte['cobertura'] ?? null;

        if (is_array($cobertura) && (int) ($cobertura['solicitudes_totales'] ?? 0) > 0) {
            $lineas[] = sprintf(
                'Registro:  %s a %s · %d solicitudes en total · %d en el periodo',
                $this->fecha($cobertura['registro_desde'] ?? null),
                $this->fecha($cobertura['registro_hasta'] ?? null),
                (int) $cobertura['solicitudes_totales'],
                (int) ($cobertura['solicitudes_periodo'] ?? 0)
            );
        }

        $lineas[] = '';
        $lineas[] = sprintf(
            'TOTALES:   %d %s · %d %s · %d minutos · %d archivos · %s',
            $reporte['totales']['solicitudes'],
            $reporte['totales']['solicitudes'] === 1 ? 'solicitud' : 'solicitudes',
            $reporte['totales']['clientes'],
            $reporte['totales']['clientes'] === 1 ? 'cliente' : 'clientes',
            $reporte['totales']['minutos'],
            $reporte['totales']['archivos'],
            $this->bytes((int) $reporte['totales']['bytes'])
        );
        $lineas[] = '';

        if ($reporte['clientes'] === []) {
            $lineas[] = 'Sin solicitudes en el periodo.';
            $lineas[] = '';

            return implode("\n", $lineas);
        }

        foreach ($reporte['clientes'] as $cliente) {
            $lineas[] = str_repeat('-', $ancho);
            $lineas[] = sprintf(
                'CLIENTE: %s (%s)%s',
                $cliente['nombre'] !== '' ? $cliente['nombre'] : $cliente['username'],
                $cliente['username'],
                $cliente['email'] !== '' ? ' · ' . $cliente['email'] : ''
            );
            $lineas[] = str_repeat('-', $ancho);
            $lineas[] = sprintf(
                'Solicitudes: %d   Entregadas: %d   Vigentes: %d   Expiradas: %d   Revocadas: %d   Sin material: %d',
                $cliente['solicitudes'],
                $cliente['entregadas'],
                $cliente['vigentes'],
                $cliente['expiradas'],
                $cliente['revocadas'],
                $cliente['sin_material']
            );
            $lineas[] = sprintf(
                'Minutos: %d   Archivos: %d   Tamaño: %s   Enlaces: %d',
                $cliente['minutos'],
                $cliente['archivos'],
                $this->bytes((int) $cliente['bytes']),
                $cliente['enlaces']
            );
            $lineas[] = sprintf(
                'Primera solicitud: %s   Ultima: %s',
                $this->fecha($cliente['primera']),
                $this->fecha($cliente['ultima'])
            );
            $lineas[] = '';
            $lineas[] = sprintf(
                '%-10s  %-28s %-17s %4s %7s %10s  %s',
                'FECHA',
                'MEDIO',
                'HORARIO',
                'MIN',
                'ARCHIV',
                'TAMAÑO',
                'ESTADO'
            );
            $lineas[] = str_repeat('-', $ancho);

            foreach ($cliente['detalle'] as $fila) {
                $lineas[] = sprintf(
                    '%-10s  %-28s %-17s %4d %7d %10s  %s',
                    $fila['fecha_legible'],
                    $this->recortar($fila['medio'], 28),
                    $fila['hora_inicio'] . '-' . $fila['hora_fin'],
                    $fila['duracion_minutos'],
                    $fila['archivos'],
                    $this->bytes((int) $fila['bytes']),
                    $this->estadoLegible((string) $fila['estado'])
                );
            }

            $lineas[] = '';
        }

        $lineas[] = str_repeat('=', $ancho);
        $lineas[] = 'Nota: el reporte incluye todas las solicitudes del filtro. Una solicitud';
        $lineas[] = 'revocada se entrego y luego se corto: revisa la columna ESTADO para';
        $lineas[] = 'decidir si se cobra.';
        $lineas[] = '';

        return implode("\n", $lineas);
    }

    /**
     * Nombre del archivo de exportacion.
     */
    public function nombreArchivo(array $reporte): string
    {
        $desde = $reporte['desde'] !== null ? str_replace('-', '', $reporte['desde']) : 'inicio';
        $hasta = $reporte['hasta'] !== null ? str_replace('-', '', $reporte['hasta']) : now()->format('Ymd');

        return "control-solicitudes-{$desde}-{$hasta}.txt";
    }

    /**
     * @param \Illuminate\Database\Eloquent\Builder $query
     */
    private function aplicarEstado($query, string $estado): void
    {
        switch ($estado) {
            case 'entregadas':
                $query->where('archivos_total', '>', 0);
                break;
            case 'vigentes':
                $query->whereIn('status', SolicitudPuntual::STATUSES_VIVAS)
                    ->where(function ($q) {
                        $q->whereNull('link_expires_at')->orWhere('link_expires_at', '>', now());
                    });
                break;
            case 'revocadas':
                $query->where('status', SolicitudPuntual::STATUS_REVOKED);
                break;
            case 'sin_material':
                $query->where('status', SolicitudPuntual::STATUS_UNAVAILABLE);
                break;
            default:
                break;
        }
    }

    /**
     * Etiquetas de tipo de medio para la línea de gestión.
     *
     * @var array<string, string>
     */
    private const KIND_LABEL = [
        'tv' => 'TV',
        'radio' => 'Radio',
    ];

    /**
     * Nombres de mes en español para la línea de gestión.
     *
     * Arreglo fijo y no `translatedFormat()`: la línea no debe depender de
     * que el locale de Carbon esté en español.
     *
     * @var list<string>
     */
    private const MESES = [
        'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
        'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre',
    ];

    /**
     * Línea de gestión de una solicitud: el resumen corto y copiable que
     * resume lo pedido sin exponer datos internos (ver change
     * `puntual-copiar-linea-gestion`).
     *
     * Formato canónico:
     *   franja: `Institucional TV de 18 a 19 del 20 de noviembre`
     *   día:    `Institucional TV del 23 de noviembre`
     *
     * Reglas: el nombre pierde SOLO el prefijo numérico del catálogo
     * (`05 Institucional` -> `Institucional`), el resto se conserva tal
     * como está declarado; la hora omite los minutos cuando es en punto y
     * nunca muestra segundos; el mes va en español y la fecha NO incluye
     * el año.
     */
    public function lineaGestion(SolicitudPuntual $solicitud): string
    {
        $nombre = $this->nombreSinPrefijo((string) ($solicitud->medio?->name ?? ''));
        $kind = self::KIND_LABEL[(string) ($solicitud->medio?->media_kind ?? '')] ?? '';

        $fecha = Carbon::parse((string) $solicitud->fecha);
        $fechaTexto = 'del ' . (int) $fecha->format('j') . ' de ' . self::MESES[(int) $fecha->format('n') - 1];

        $partes = [$nombre];

        if ($kind !== '') {
            $partes[] = $kind;
        }

        if ($solicitud->modo !== SolicitudPuntual::MODO_DIA) {
            $partes[] = 'de ' . $this->horaCorta((string) $solicitud->hora_inicio)
                . ' a ' . $this->horaCorta((string) $solicitud->hora_fin);
        }

        $partes[] = $fechaTexto;

        return implode(' ', $partes);
    }

    /**
     * Nombre del medio para la línea de gestión: sin el prefijo numérico
     * del catálogo, el resto intacto.
     */
    private function nombreSinPrefijo(string $nombre): string
    {
        return (string) preg_replace('/^\d+\s+/', '', $nombre);
    }

    /**
     * Hora para la línea de gestión: `18:00:00` -> `18`, `18:30:00` -> `18:30`.
     * Nunca segundos.
     */
    private function horaCorta(string $hora): string
    {
        $partes = explode(':', $hora);
        $horaParte = str_pad($partes[0] ?? '0', 2, '0', STR_PAD_LEFT);
        $minutos = $partes[1] ?? '00';

        return $minutos === '00' ? (string) (int) $horaParte : $horaParte . ':' . $minutos;
    }

    /**
     * Enlaces públicos de una solicitud, con el nombre de lo que sirve cada
     * uno. El panel de control los muestra para que el operador pueda abrir
     * el material exacto que se entregó.
     *
     * Los `items` llegan YA cargados (consulta acotada a las solicitudes cuyo
     * detalle se devuelve): no se vuelve a consultar por fila.
     *
     * @param \Illuminate\Support\Collection<int,\App\Models\SolicitudPuntualItem> $items
     * @return list<array{nombre:string,url:string,inicio:?string}>
     */
    private function linksDe(SolicitudPuntual $solicitud, $items): array
    {
        $links = [];

        // Modo día: un enlace a la carpeta del día.
        if ($solicitud->share_id !== null) {
            $share = $solicitud->relationLoaded('share') ? $solicitud->share : $solicitud->share()->first();

            if ($share !== null && $share->token !== null) {
                $links[] = [
                    'nombre' => 'Carpeta del día',
                    'url' => url('/s/' . $share->token),
                    'inicio' => null,
                ];
            }
        }

        // Modo franja: un enlace por archivo.
        foreach ($items as $item) {
            $share = $item->share;

            if ($share === null || $share->token === null) {
                continue;
            }

            $links[] = [
                'nombre' => (string) $item->name,
                'url' => url('/s/' . $share->token),
                'inicio' => $item->slot_inicio?->format('H:i:s'),
            ];
        }

        return $links;
    }

    /**
     * Estado en español para el texto plano.
     */
    private function estadoLegible(string $estado): string
    {
        return [
            'ready' => 'vigente',
            'expired' => 'expirada',
            'revoked' => 'revocada',
            'unavailable' => 'sin material',
            'partial' => 'parcial',
        ][$estado] ?? $estado;
    }

    private function etiquetaEstado(string $estado): string
    {
        return [
            'todas' => 'todas las solicitudes',
            'entregadas' => 'solo las que entregaron material',
            'vigentes' => 'solo las vigentes',
            'revocadas' => 'solo las revocadas',
            'sin_material' => 'solo las que no tenian material',
        ][$estado] ?? 'todas las solicitudes';
    }

    private function parseDate(?string $valor): ?Carbon
    {
        if ($valor === null || trim($valor) === '') {
            return null;
        }

        try {
            return Carbon::parse($valor)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function periodo(array $reporte): string
    {
        $ventana = $reporte['ventana'] ?? [];
        $desde = $ventana['desde'] ?? $reporte['desde'] ?? null;
        $hasta = $ventana['hasta'] ?? $reporte['hasta'] ?? null;

        if ($desde === null && $hasta === null) {
            $texto = 'todo el registro';
        } elseif ($hasta === null) {
            $texto = 'desde ' . Carbon::parse($desde)->format('d/m/Y');
        } elseif ($desde === null) {
            $texto = 'hasta ' . Carbon::parse($hasta)->format('d/m/Y');
        } else {
            $texto = Carbon::parse($desde)->format('d/m/Y') . ' a ' . Carbon::parse($hasta)->format('d/m/Y');
        }

        $origen = (string) ($ventana['origen'] ?? 'filtro');

        if ($origen === 'por_defecto') {
            $texto .= ' (ventana por defecto)';
        } elseif ($origen === 'sin_ventana') {
            $texto .= ' (sin ventana)';
        } elseif (str_starts_with($origen, 'preset:')) {
            $texto .= ' (preset ' . substr($origen, strlen('preset:')) . ')';
        }

        return $texto;
    }

    private function fecha(?string $valor): string
    {
        return $valor !== null ? Carbon::parse($valor)->format('d/m/Y') : '—';
    }

    /**
     * Bytes en formato legible, con coma decimal (es-CO).
     */
    private function bytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }

        if ($bytes < 1048576) {
            return number_format($bytes / 1024, 1, ',', '.') . ' KB';
        }

        if ($bytes < 1073741824) {
            return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
        }

        return number_format($bytes / 1073741824, 2, ',', '.') . ' GB';
    }

    private function recortar(string $texto, int $largo): string
    {
        if (mb_strlen($texto) <= $largo) {
            return $texto;
        }

        return mb_substr($texto, 0, $largo - 1) . '…';
    }
}
