<?php

namespace App\Services\GrabacionDemanda;

use App\Exceptions\GrabacionDemandaException;
use App\Models\GrabacionReserva;
use App\Models\GrabacionReservaItem;
use App\Models\User;
use App\Services\GrabacionDemanda\Ia\SkillExtractor;
use App\Services\GrabacionDemanda\Ia\SkillRepository;
use App\Services\Ia\BogotaTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Servicio de dominio de las reservas de grabación a demanda.
 *
 * Aquí vive la AUTORIZACIÓN y la VALIDACIÓN; el controller solo traduce
 * HTTP a dominio (mismo patrón que `PuntualRequestService`).
 *
 * Decisiones que este servicio implementa:
 *
 *  - El análisis de la URL se cachea 10 minutos por cliente+URL: el
 *    cliente puede pasar por la pantalla de la ventana y volver sin
 *    re-sondear el stream (la sonda del grabador cuesta segundos).
 *
 *  - La reserva se crea con el slot QUE EL SISTEMA ELIGE (el primero
 *    libre del tipo pedido). La exclusividad la garantiza el constraint
 *    EXCLUDE de PostgreSQL: si dos clientes piden a la vez, el segundo
 *    recibe conflicto en vez de una doble reserva.
 *
 *  - La ampliación HACIA ADELANTE (más ventana futura) revalida la
 *    exclusividad del slot en la franja nueva: si otro cliente ya la
 *    tiene, se rechaza con motivo.
 *
 *  - La ampliación HACIA ATRÁS (más material ya grabado del mismo día) no
 *    toca el slot: solo amplía el rango de entrega.
 */
class ReservaService
{
    private const CACHE_ANALISIS = 'grabacion_demanda:analisis:';

    public function __construct(
        private readonly StreamResolver $resolver,
        private readonly SondaRemotaService $sonda,
        private readonly PoolSlotsService $pool,
        private readonly EntregaService $entrega,
        private readonly SkillExtractor $extractor,
        private readonly GrabacionBusquedaService $busquedas,
    ) {
    }

    // ------------------------------------------------------------------
    // Análisis
    // ------------------------------------------------------------------

    /**
     * Analiza la URL pegada por el cliente.
     *
     * La EXTRACCIÓN vive en `SkillExtractor` (skill → StreamResolver → IA);
     * este servicio solo cachea el análisis y decide el veredicto con la
     * sonda. La extracción falla silenciosa (fracaso) cuando la IA no
     * respondió: el cliente puede reintentar.
     *
     * @return array<string,mixed>
     */
    public function analizar(User $user, string $url, ?callable $onProgreso = null): array
    {
        $clave = $this->cacheKey($user, $url);

        $cacheado = Cache::get($clave);

        if (is_array($cacheado)) {
            $this->registrarBusqueda($user, $url, $cacheado);

            if ($onProgreso !== null) {
                $onProgreso(['id' => 'cache', 'estado' => 'ok', 'texto' => 'Resultado reciente reutilizado']);
            }

            return $cacheado;
        }

        // Registro de medios conocidos: si esta MISMA URL ya se resolvió
        // antes, se reutiliza la extracción guardada revalidando solo la
        // sonda (sin descargar la página ni consultar IA).
        $extraccion = null;
        $previa = $this->busquedas->buscarReutilizable($user, $url);

        if ($previa !== null) {
            $extraccion = $this->extractor->reutilizarRegistro(
                $url,
                (string) $previa['url_stream'],
                (string) $previa['nombre_medio'],
                (int) $user->id,
                $onProgreso,
            );
        }

        if ($extraccion === null) {
            $extraccion = $this->extractor->analizar($url, (int) $user->id, null, $onProgreso);
        }

        $veredicto = $extraccion['veredicto']; // grabable | transcodificar | no_grabable
        $reservable = (bool) $extraccion['reservable'];

        $resultado = [
            'url_pagina' => (string) $extraccion['url_pagina'],
            'url_stream' => (string) $extraccion['url_stream'],
            'nombre_sugerido' => (string) $extraccion['nombre_sugerido'],
            'tipo_sugerido' => $extraccion['tipo_sugerido'],
            'origen' => (string) $extraccion['origen'],
            'candidatos' => $extraccion['candidatos'],
            'veredicto' => $veredicto,
            'veredicto_motivo' => $extraccion['veredicto_motivo'],
            'veredicto_detalle' => $extraccion['veredicto_detalle'] ?? null,
            'media_kind' => (string) $extraccion['media_kind'],
            'formato_salida' => (string) $extraccion['formato_salida'],
            'reservable' => $reservable,
            'tecnica' => (string) ($extraccion['tecnica'] ?? null),
            'skill' => $extraccion['skill'] ?? null,
        ];

        // Solo se cachea un análisis RESERVABLE: un fallo transitorio de sonda
        // o IA (grabador/gateway caídos) no debe bloquear al cliente por
        // 10 minutos. Reintentar debe volver a sondear.
        if ($reservable === true) {
            Cache::put($clave, $resultado, 600);
        }

        // Toda búsqueda (reservable o no) queda en el historial del usuario
        // y en el registro global de dominios.
        $this->registrarBusqueda($user, $url, $resultado);

        return $resultado;
    }

    /**
     * @param  array<string,mixed>  $resultado
     */
    private function registrarBusqueda(User $user, string $url, array $resultado): void
    {
        $reservable = (bool) ($resultado['reservable'] ?? false);

        $this->busquedas->registrar(
            $user,
            $url,
            (string) ($resultado['nombre_sugerido'] ?? ''),
            [
                'url_stream' => $reservable ? (string) ($resultado['url_stream'] ?? '') : null,
                'veredicto' => (string) ($resultado['veredicto'] ?? ''),
                'media_kind' => (string) ($resultado['media_kind'] ?? ''),
                'tecnica' => (string) ($resultado['tecnica'] ?? ''),
            ],
        );

        $hostNorm = SkillRepository::hostDeUrl($url);

        if ($hostNorm !== '') {
            $this->busquedas->registrarDominio(
                $hostNorm,
                $url,
                (string) ($resultado['nombre_sugerido'] ?? ''),
                (string) ($resultado['media_kind'] ?? ''),
                (string) ($resultado['veredicto'] ?? ''),
                (string) ($resultado['tecnica'] ?? ''),
                $reservable,
            );
        }
    }

    // ------------------------------------------------------------------
    // Creación
    // ------------------------------------------------------------------

    /**
     * Crea la reserva: analiza la URL, elige slot y programa la ventana.
     *
     * @param  array{url:string,nombre?:string,fecha:string,desde:string,hasta:string,motivo?:string}  $datos
     * @return array<string,mixed>
     *
     * @throws GrabacionDemandaException
     */
    public function crear(User $user, array $datos): array
    {
        $analisis = $this->analizar($user, (string) $datos['url']);

        if (! ($analisis['reservable'] ?? false)) {
            throw new GrabacionDemandaException(
                'no_grabable',
                (string) ($analisis['veredicto_motivo'] ?? 'Ese origen no se puede grabar.'),
                422,
            );
        }

        $ventana = $this->parseVentana(
            (string) $datos['fecha'],
            (string) $datos['desde'],
            (string) $datos['hasta'],
        );

        if ($ventana['inicio']->lessThanOrEqualTo(now())) {
            throw new GrabacionDemandaException(
                'ventana_pasada',
                'La ventana ya empezó: no se puede grabar en el pasado.',
                422,
            );
        }

        $nombre = trim((string) ($datos['nombre'] ?? ''));

        if ($nombre === '') {
            $nombre = (string) $analisis['nombre_sugerido'];
        }

        $nombre = mb_substr($nombre, 0, 150);

        $mediaKind = (string) ($analisis['media_kind'] ?? 'radio');
        $formato = (string) ($analisis['formato_salida'] ?? ($mediaKind === 'tv' ? '.mp4' : '.mp3'));

        $canal = $this->pool->asignar(
            $mediaKind,
            $ventana['inicio'],
            $ventana['fin'],
            (string) $analisis['url_stream'],
            $formato,
            $nombre,
            (int) $user->id,
        );

        try {
            $reserva = DB::transaction(function () use ($user, $analisis, $ventana, $nombre, $mediaKind, $canal, $formato, $datos) {
                return GrabacionReserva::create([
                    'user_id' => $user->id,
                    'canal_id' => $canal->id,
                    'grabador_id' => $canal->grabador_id,
                    'slot_nombre' => (string) $canal->slot_nombre,
                    'slot_temporal' => (bool) $canal->temporal,
                    'url_pagina' => (string) $analisis['url_pagina'],
                    'url_stream' => (string) $analisis['url_stream'],
                    'nombre_medio' => $nombre,
                    'media_kind' => $mediaKind,
                    'veredicto' => (string) $analisis['veredicto'],
                    'veredicto_detalle' => $analisis['veredicto_detalle'] ?? null,
                    'fecha' => $ventana['inicio']->toDateString(),
                    'inicio' => $ventana['inicio'],
                    'fin' => $ventana['fin'],
                    'duracion_minutos' => $ventana['minutos'],
                    'status' => GrabacionReserva::STATUS_PROGRAMADA,
                    'motivo' => mb_substr(trim((string) ($datos['motivo'] ?? '')), 0, 1000),
                    'ruta_destino' => $this->rutaDestino($user, $nombre),
                ]);
            });
        } catch (\Illuminate\Database\QueryException $e) {
            if (! $this->esViolationExclusividad($e)) {
                throw $e;
            }

            // Un constraint de BD hizo su trabajo:
            //  - 23505 (unique parcial) → el MISMO cliente envió DOS veces la
            //    MISMA ventana (doble clic): se devuelve la reserva existente.
            //  - 23P01 (EXCLUDE gist) → OTRO cliente ocupó el slot entre la
            //    lectura de disponibilidad y el INSERT: conflicto de agenda.
            $propia = GrabacionReserva::query()
                ->where('user_id', $user->id)
                ->where('canal_id', $canal->id)
                ->where('fecha', $ventana['inicio']->toDateString())
                ->where('inicio', $ventana['inicio'])
                ->where('fin', $ventana['fin'])
                ->whereIn('status', GrabacionReserva::STATUSES_VIVOS)
                ->first();

            if ($propia !== null) {
                return $this->payload($propia);
            }

            throw new GrabacionDemandaException(
                'slot_ocupado',
                'Ese slot se acaba de ocupar para tu franja. Elige otra ventana.',
                409,
            );
        }

        // La programación en el grabador (activar el canal en la ventana,
        // con su link y su ruta) la hace `grabacion:tick` al acercarse
        // `inicio - pre_roll` (design.md D4). Aquí solo se reserva.
        Log::info('grabacion.reserva.creada', [
            'reserva_id' => (int) $reserva->id,
            'user_id' => (int) $user->id,
            'canal_id' => (int) $canal->id,
            'inicio' => $reserva->inicio->toIso8601String(),
            'fin' => $reserva->fin->toIso8601String(),
        ]);

        return $this->payload($reserva->refresh());
    }

    /**
     * Ruta donde el grabador deja el material: por cliente y por medio,
     * para que dos clientes nunca compartan carpeta.
     */
    private function rutaDestino(User $user, string $nombreMedio): string
    {
        $base = rtrim((string) config('grabacion.pool.ruta_base'), '/');
        $usuario = Str::slug((string) ($user->username ?? 'cliente'));
        $medio = Str::slug($nombreMedio);

        return "{$base}/{$usuario}/{$medio}";
    }

    // ------------------------------------------------------------------
    // Disponibilidad
    // ------------------------------------------------------------------

    /**
     * @return array<string,mixed>
     */
    public function disponibilidad(string $tipo, string $fecha, string $desde, string $hasta): array
    {
        $ventana = $this->parseVentana($fecha, $desde, $hasta);

        if ($ventana['inicio']->lessThanOrEqualTo(now())) {
            throw new GrabacionDemandaException(
                'ventana_pasada',
                'La ventana ya empezó: elige una hora futura para grabar.',
                422,
            );
        }

        return $this->pool->disponibilidad($tipo, $ventana['inicio'], $ventana['fin']);
    }

    // ------------------------------------------------------------------
    // Ampliación
    // ------------------------------------------------------------------

    /**
     * Amplía una reserva.
     *
     * `hacia` = 'atras'  → más material YA GRABADO (mismo día, hacia atrás).
     * `hacia` = 'adelante' → más ventana FUTURA: revalida la exclusividad
     *                         del slot en la franja nueva.
     *
     * @param  array{hacia:string,desde?:string,hasta?:string}  $datos
     * @return array<string,mixed>
     *
     * @throws GrabacionDemandaException
     */
    public function ampliar(User $user, GrabacionReserva $reserva, array $datos): array
    {
        $this->assertDueña($user, $reserva);

        if (! $reserva->ampliable()) {
            throw new GrabacionDemandaException(
                'no_ampliable',
                'Esta solicitud ya no admite ampliación.',
                409,
            );
        }

        $hacia = (string) ($datos['hacia'] ?? '');

        if ($hacia === 'atras') {
            return $this->ampliarAtras($reserva, $datos);
        }

        if ($hacia === 'adelante') {
            return $this->ampliarAdelante($reserva, $datos);
        }

        throw new GrabacionDemandaException('hacia_invalida', 'No se entendió la dirección de la ampliación.', 422);
    }

    /**
     * Ampliación hacia atrás: más material del mismo día que ya está
     * grabado. No toca el slot (la grabación ya ocurrió), solo el rango
     * de entrega.
     *
     * @param  array{desde?:string,hasta?:string}  $datos
     * @return array<string,mixed>
     */
    private function ampliarAtras(GrabacionReserva $reserva, array $datos): array
    {
        $desde = (string) ($datos['desde'] ?? '');

        if ($desde === '') {
            throw new GrabacionDemandaException('rango_invalido', 'Indica hasta qué hora quieres el material.', 422);
        }

        $inicio = $this->horaEnFecha($reserva->fecha, $desde);

        if ($inicio->greaterThanOrEqualTo($reserva->inicio)) {
            throw new GrabacionDemandaException(
                'rango_invalido',
                'La ampliación hacia atrás empieza antes de la hora original.',
                422,
            );
        }

        $reserva->update(['inicio' => $inicio]);

        $this->entrega->entregar($reserva->refresh(), 'retro');

        Log::info('grabacion.ampliacion.atras', [
            'reserva_id' => (int) $reserva->id,
            'nuevo_inicio' => $inicio->toIso8601String(),
        ]);

        return $this->payload($reserva->refresh());
    }

    /**
     * Ampliación hacia adelante: extiende la ventana FUTURA. Revalida que
     * el slot siga libre en la franja nueva.
     *
     * @param  array{hasta?:string}  $datos
     * @return array<string,mixed>
     */
    private function ampliarAdelante(GrabacionReserva $reserva, array $datos): array
    {
        $hasta = (string) ($datos['hasta'] ?? '');

        if ($hasta === '') {
            throw new GrabacionDemandaException('rango_invalido', 'Indica hasta qué hora quieres la grabación.', 422);
        }

        $fin = $this->horaEnFecha($reserva->fecha, $hasta);

        if ($fin->lessThanOrEqualTo($reserva->fin)) {
            throw new GrabacionDemandaException(
                'rango_invalido',
                'La ampliación hacia adelante termina antes de la hora original.',
                422,
            );
        }

        $conflicto = GrabacionReserva::query()
            ->where('canal_id', $reserva->canal_id)
            ->where('id', '!=', $reserva->id)
            ->whereIn('status', GrabacionReserva::STATUSES_VIVOS)
            ->where('inicio', '<', $fin)
            ->where('fin', '>', $reserva->fin)
            ->first();

        if ($conflicto !== null) {
            throw new GrabacionDemandaException(
                'slot_ocupado',
                'Ese slot ya está reservado más adelante. No se puede ampliar: elige otra franja.',
                409,
            );
        }

        $maximo = (int) config('grabacion.max_franja_minutos', 720);

        if ($reserva->inicio->diffInMinutes($fin) > $maximo) {
            throw new GrabacionDemandaException(
                'franja_muy_larga',
                "Una reserva no puede superar {$maximo} minutos.",
                422,
            );
        }

        $reserva->update([
            'fin' => $fin,
            'duracion_minutos' => (int) $reserva->inicio->diffInMinutes($fin),
        ]);

        Log::info('grabacion.ampliacion.adelante', [
            'reserva_id' => (int) $reserva->id,
            'nuevo_fin' => $fin->toIso8601String(),
        ]);

        return $this->payload($reserva->refresh());
    }

    // ------------------------------------------------------------------
    // Revocación
    // ------------------------------------------------------------------

    /**
     * Revoca una solicitud propia: corta el acceso y deja el registro.
     *
     * @return array<string,mixed>
     */
    public function revocar(User $user, GrabacionReserva $reserva): array
    {
        $this->assertDueña($user, $reserva);

        if ($reserva->status === GrabacionReserva::STATUS_REVOCADA) {
            return $this->payload($reserva);
        }

        $shareIds = GrabacionReservaItem::query()
            ->where('reserva_id', $reserva->id)
            ->whereNotNull('share_id')
            ->pluck('share_id')
            ->all();

        foreach (\App\Models\Share::query()->whereIn('id', $shareIds)->get() as $share) {
            Cache::forget("share:meta:{$share->token}");
            $share->delete();
        }

        $reserva->update([
            'status' => GrabacionReserva::STATUS_REVOCADA,
            'links_total' => 0,
        ]);

        Log::info('grabacion.reserva.revocada', [
            'reserva_id' => (int) $reserva->id,
            'actor_id' => (int) $user->id,
        ]);

        return $this->payload($reserva->refresh());
    }

    // ------------------------------------------------------------------
    // Historial y payload
    // ------------------------------------------------------------------

    /**
     * @param  array{q?:string,estado?:string,page?:int,por_pagina?:int}  $filtros
     * @return array<string,mixed>
     */
    public function listFor(User $user, array $filtros = []): array
    {
        $busqueda = trim((string) ($filtros['q'] ?? ''));
        $estado = (string) ($filtros['estado'] ?? '');
        $porPagina = (int) ($filtros['por_pagina'] ?? config('grabacion.por_pagina', 20));
        $pagina = max(1, (int) ($filtros['page'] ?? 1));

        $query = GrabacionReserva::query()
            ->with(['items.share', 'canal'])
            ->where('user_id', $user->id);

        if ($busqueda !== '') {
            $query->where(function ($q) use ($busqueda) {
                $q->where('nombre_medio', 'ilike', '%' . $busqueda . '%')
                    ->orWhere('url_pagina', 'ilike', '%' . $busqueda . '%');
            });
        }

        if ($estado !== '' && $estado !== 'todas') {
            if ($estado === 'vigente') {
                $query->whereIn('status', [GrabacionReserva::STATUS_LISTA, GrabacionReserva::STATUS_PARCIAL]);
            } elseif ($estado === 'programada') {
                $query->whereIn('status', [GrabacionReserva::STATUS_PROGRAMADA, GrabacionReserva::STATUS_GRABANDO]);
            } else {
                $query->where('status', $estado);
            }
        }

        $total = (clone $query)->count();

        $reservas = $query
            ->orderByDesc('inicio')
            ->orderByDesc('id')
            ->forPage($pagina, $porPagina)
            ->get();

        return [
            'reservas' => $reservas->map(fn (GrabacionReserva $r) => $this->payload($r))->values(),
            'total' => $total,
            'pagina' => $pagina,
            'por_pagina' => $porPagina,
            'paginas' => (int) ceil($total / max(1, $porPagina)),
        ];
    }

    /**
     * Payload de una reserva para la interfaz.
     *
     * NO viaja el `file_id` ni la ruta física: son el oráculo que convierte
     * un id adivinable en la confirmación de material ajeno. El cliente ve
     * instante, nombre, tamaño y el enlace.
     *
     * @return array<string,mixed>
     */
    public function payload(GrabacionReserva $reserva): array
    {
        $reserva->loadMissing(['user', 'items.share']);

        $items = $reserva->items->map(function (GrabacionReservaItem $item) {
            $share = $item->share;
            $vigente = $share !== null && ($share->expires_at === null || $share->expires_at->isFuture());

            return [
                'id' => (int) $item->id,
                'name' => (string) $item->name,
                'slot_inicio' => $item->slot_inicio?->format('H:i:s'),
                'slot_fin' => $item->slot_fin?->format('H:i:s'),
                'capture_inicio' => $item->capture_inicio?->format('Y-m-d H:i:s'),
                'capture_fin' => $item->capture_fin?->format('Y-m-d H:i:s'),
                'size' => (int) $item->size,
                'origen' => (string) $item->origen,
                'disponible' => $item->disponible(),
                'url' => $vigente && $share !== null ? url('/s/' . $share->token) : null,
                'vence' => $share?->expires_at?->toIso8601String(),
            ];
        })->values();

        return [
            'id' => (int) $reserva->id,
            'nombre_medio' => (string) $reserva->nombre_medio,
            'media_kind' => (string) $reserva->media_kind,
            'slot_nombre' => (string) $reserva->slot_nombre,
            'slot_temporal' => (bool) $reserva->slot_temporal,
            'fecha' => $reserva->fecha->toDateString(),
            'inicio' => $reserva->inicio->format('H:i'),
            'fin' => $reserva->fin->format('H:i'),
            'inicio_iso' => $reserva->inicio->toIso8601String(),
            'fin_iso' => $reserva->fin->toIso8601String(),
            'duracion_minutos' => (int) $reserva->duracion_minutos,
            'status' => (string) $reserva->status,
            'estado' => $reserva->estado(),
            'veredicto' => (string) $reserva->veredicto,
            'motivo' => (string) $reserva->motivo,
            'falla_motivo' => $reserva->falla_motivo,
            'archivos_total' => (int) $reserva->archivos_total,
            'bytes_total' => (int) $reserva->bytes_total,
            'links_total' => (int) $reserva->links_total,
            'link_expires_at' => $reserva->link_expires_at?->toIso8601String(),
            'cobertura' => $reserva->cobertura,
            'ampliable' => $reserva->ampliable(),
            'links_vigentes' => $reserva->linksVigentes(),
            'creada' => $reserva->created_at?->toIso8601String(),
            'items' => $items,
        ];
    }

    // ------------------------------------------------------------------
    // Utilidades
    // ------------------------------------------------------------------

    /**
     * @throws GrabacionDemandaException
     */
    private function assertDueña(User $user, GrabacionReserva $reserva): void
    {
        if ((int) $reserva->user_id !== (int) $user->id && ! $user->isAdmin()) {
            throw new GrabacionDemandaException('sin_permiso', 'Esa solicitud no es tuya.', 403);
        }
    }

    /**
     * @return array{inicio:Carbon,fin:Carbon,minutos:int}
     *
     * @throws GrabacionDemandaException
     */
    private function parseVentana(string $fecha, string $desde, string $hasta): array
    {
        $inicio = $this->horaAbsoluta($fecha, $desde);
        $fin = $this->horaAbsoluta($fecha, $hasta);

        if ($fin->lessThanOrEqualTo($inicio)) {
            throw new GrabacionDemandaException('rango_invalido', 'La hora final debe ser posterior a la inicial.', 422);
        }

        $minutos = (int) $inicio->diffInMinutes($fin);
        $maximo = (int) config('grabacion.max_franja_minutos', 720);

        if ($minutos > $maximo) {
            throw new GrabacionDemandaException(
                'franja_muy_larga',
                "Una franja no puede superar {$maximo} minutos.",
                422,
            );
        }

        if ($minutos < 20) {
            throw new GrabacionDemandaException(
                'franja_muy_corta',
                'La franja mínima es de 20 minutos (es la duración de un bloque de grabación).',
                422,
            );
        }

        return ['inicio' => $inicio, 'fin' => $fin, 'minutos' => $minutos];
    }

    /**
     * Construye un instante absoluto en Bogotá a partir de `dd/mm/yyyy` y
     * `HH:MM`.
     *
     * @throws GrabacionDemandaException
     */
    private function horaAbsoluta(string $fecha, string $hora): Carbon
    {
        try {
            $fechaCarbon = Carbon::createFromFormat('d/m/Y', trim($fecha), BogotaTime::TIMEZONE)->startOfDay();
        } catch (\Throwable $e) {
            throw new GrabacionDemandaException('fecha_invalida', 'La fecha no es válida.', 422);
        }

        if (! preg_match('/^(\d{1,2}):(\d{2})$/', trim($hora), $m)) {
            throw new GrabacionDemandaException('hora_invalida', 'La hora no es válida.', 422);
        }

        $horaCarbon = $fechaCarbon->copy()->setTime((int) $m[1], (int) $m[2]);

        return $horaCarbon;
    }

    /**
     * Hora del día (HH:MM) aplicada a la FECHA de la reserva: las
     * ampliaciones trabajan sobre el mismo día, no sobre fechas nuevas.
     *
     * @throws GrabacionDemandaException
     */
    private function horaEnFecha(Carbon $fecha, string $hora): Carbon
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', trim($hora), $m)) {
            throw new GrabacionDemandaException('hora_invalida', 'La hora no es válida.', 422);
        }

        $h = (int) $m[1];
        $mi = (int) $m[2];

        if ($h > 23 || $mi > 59) {
            throw new GrabacionDemandaException('hora_invalida', 'La hora no es válida.', 422);
        }

        return $fecha->copy()->setTime($h, $mi);
    }

    private function cacheKey(User $user, string $url): string
    {
        return self::CACHE_ANALISIS . $user->id . ':' . sha1(trim($url));
    }

    /**
     * Los guards de exclusividad en BD: 23P01 (EXCLUDE gist, la carrera
     * entre clientes) y 23505 (unique parcial de reserva viva, el doble
     * clic del mismo cliente).
     */
    private function esViolationExclusividad(\Illuminate\Database\QueryException $e): bool
    {
        $codigo = $e->getCode();

        if ($codigo === '23P01' || $codigo === '23505') {
            return true;
        }

        return str_contains($e->getMessage(), 'grabacion_reservas_sin_solape')
            || str_contains($e->getMessage(), 'idx_grabacion_reservas_unique_live');
    }
}
