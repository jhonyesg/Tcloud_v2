<?php

namespace App\Services\Soporte;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Corrección MANUAL del acuse de un ticket.
 *
 * PROBLEMA QUE RESUELVE (verificado sobre datos reales):
 *
 * El segmentador del origen agrupa un ticket con los mensajes de la mención
 * que lo originó. Cuando la mención es anterior a la solicitud real, el
 * "inicio" del ticket queda DESPUÉS del primer mensaje del hilo:
 *
 *   TKT-0748 · fecha 21:52 · primer mensaje del hilo 17:14
 *   → `marks[1] - fecha` da negativo o absurdo, y el ticket reporta 48 h
 *     cuando el operador, leyendo el chat, sabe que fueron 2 minutos.
 *
 * El operador corrige el instante del acuse a mano. Esta corrección:
 *
 *   1. Se guarda en `tk_ticket_clock.ack_manual_at` y MANDA sobre el calculado.
 *   2. Se replica al origen con `PATCH /api/v1/tickets/{id}`, escribiendo
 *      `first_response_seconds` para que el panel del 8080 también quede bien.
 *   3. Si el origen falla, la corrección NO se pierde: queda `pending` y se
 *      reintenta. Perder trabajo manual porque un servicio está caído es
 *      inaceptable.
 *
 * VALIDACIÓN: el origen NO valida nada (verificado: aceptó `state:
 * "estado_inventado"` y `first_response_seconds: -500` con HTTP 200). Toda la
 * validación vive acá. Un solo punto, y no depende de la buena voluntad del
 * otro sistema.
 */
class TicketCorrectionService
{
    /**
     * Campos de corrección que la UI puede enviar.
     *
     * Solo el TIEMPO: es lo que el operador necesita arreglar cuando revisa
     * el chat. El estado y el resto se curan en el panel del origen, que tiene
     * su propio flujo de revisión y su vocabulario.
     */
    public const EDITABLE = [
        'ack_minutes',   // minutos desde la creación del ticket hasta el acuse
        'note',          // motivo obligatorio
    ];

    public function __construct(
        private readonly TicketsApiClient $api
    ) {}

    /**
     * Corrige el acuse de un ticket.
     *
     * @param  int  $ticketId
     * @param  array{ack_minutes: int|float, note: string, push_to_origin?: bool}  $payload
     * @param  User  $actor  administrador que corrige
     * @return array{
     *     ticket_id: int,
     *     ack_manual_at: string,
     *     ack_minutes: float,
     *     previous_ack_at: ?string,
     *     previous_minutes: ?float,
     *     sync_status: string,
     *     sync_error: ?string
     * }
     */
    public function correctAck(int $ticketId, array $payload, User $actor): array
    {
        if (!$actor->isAdmin()) {
            throw new SoporteForbiddenException('Solo un administrador puede corregir el tiempo de un ticket.');
        }

        $ticket = DB::table('tk_tickets')->where('id', $ticketId)->first();

        if ($ticket === null) {
            throw new SoporteForbiddenException('El ticket no existe.', 404);
        }

        if ($ticket->fecha === null) {
            throw new RuntimeException(
                'El ticket no tiene fecha de creación: no hay contra qué medir el acuse.'
            );
        }

        $minutes = $this->validateMinutes($payload['ack_minutes'] ?? null);
        $note = $this->validateNote($payload['note'] ?? null);

        $ticketAt = Carbon::parse($ticket->fecha);
        $ackAt = $ticketAt->copy()->addSeconds((int) round($minutes * 60));

        // No puede ser futuro: un acuse no ocurrió mañana.
        if ($ackAt->isFuture()) {
            throw new RuntimeException(sprintf(
                'El acuse calculado (%s) cae en el futuro. La fecha del ticket es %s.',
                $ackAt->format('d/m/Y H:i'),
                $ticketAt->format('d/m/Y H:i')
            ));
        }

        // Tope de cordura: 30 días. Más que eso indica un error de tipeo, no
        // un acuse lento (el máximo real medido es de 48 h, y es justamente el
        // bug que esta corrección arregla).
        if ($minutes > 30 * 24 * 60) {
            throw new RuntimeException(
                'Un acuse de más de 30 días no es plausible. Verifica los minutos.'
            );
        }

        // Estado actual, para reportar el cambio
        $clock = DB::table('tk_ticket_clock')->where('ticket_id', $ticketId)->first();
        $previousAckAt = $clock?->ack_at;
        $previousMinutes = ($previousAckAt !== null)
            ? round($ticketAt->diffInSeconds(Carbon::parse($previousAckAt), false) / 60, 2)
            : null;

        // 1. Guardar en el espejo (siempre, aunque el origen falle).
        $syncStatus = 'local_only';
        $syncError = null;

        if (!empty($payload['push_to_origin'])) {
            [$syncStatus, $syncError] = $this->pushToOrigin($ticketId, $ackAt, $ticketAt, $note, $actor);
        }

        DB::table('tk_ticket_clock')->updateOrInsert(
            ['ticket_id' => $ticketId],
            [
                // `ack_at` se escribe ACÁ también, no sólo `ack_manual_at`:
                // las consultas del tablero y la bandeja leen `ack_at`. Que el
                // valor aparezca en el reloj VISIBLE es la razón de existir de
                // la corrección; depender del siguiente recálculo dejaría al
                // operador viendo el número equivocado después de corregirlo.
                'ack_at' => $ackAt->format('Y-m-d H:i:sP'),
                'ack_confidence' => 'manual',
                'ack_source' => 'manual_correction',

                'ack_manual_at' => $ackAt->format('Y-m-d H:i:sP'),
                'ack_manual_by' => $actor->id,
                'ack_manual_at_recorded' => now(),
                'ack_manual_note' => $note,
                'ack_sync_status' => $syncStatus,
                'ack_synced_at' => $syncStatus === 'synced' ? now() : null,
                'ack_sync_error' => $syncError,
                'computed_at' => now(),
            ]
        );

        Log::info('soporte.ticket.ack_corrected', [
            'ticket_id' => $ticketId,
            'actor' => $actor->username,
            'actor_id' => $actor->id,
            'ack_at' => $ackAt->toIso8601String(),
            'minutes' => $minutes,
            'previous_ack_at' => $previousAckAt,
            'previous_minutes' => $previousMinutes,
            'sync_status' => $syncStatus,
            'sync_error' => $syncError,
            'note' => $note,
        ]);

        return [
            'ticket_id' => $ticketId,
            'ack_manual_at' => $ackAt->toIso8601String(),
            'ack_minutes' => $minutes,
            'previous_ack_at' => $previousAckAt !== null ? Carbon::parse($previousAckAt)->toIso8601String() : null,
            'previous_minutes' => $previousMinutes,
            'sync_status' => $syncStatus,
            'sync_error' => $syncError,
        ];
    }

    /**
     * Quita la corrección y vuelve al valor calculado por el sistema.
     *
     * No empuja nada al origen: el origen no tiene un "deshacer", y su
     * `first_response_seconds` es suyo. Si se quiere corregir el origen
     * también, se hace con una nueva corrección.
     */
    public function clearAck(int $ticketId, User $actor): void
    {
        if (!$actor->isAdmin()) {
            throw new SoporteForbiddenException('Solo un administrador puede quitar una corrección.');
        }

        DB::table('tk_ticket_clock')->where('ticket_id', $ticketId)->update([
            'ack_manual_at' => null,
            'ack_manual_by' => null,
            'ack_manual_at_recorded' => null,
            'ack_manual_note' => null,
            'ack_sync_status' => null,
            'ack_synced_at' => null,
            'ack_sync_error' => null,
            'computed_at' => now(),
        ]);

        Log::info('soporte.ticket.ack_correction_cleared', [
            'ticket_id' => $ticketId,
            'actor' => $actor->username,
        ]);
    }

    /**
     * Reintenta las correcciones que quedaron pendientes de replicar.
     *
     * Lo llama `soporte:sync` al final. Devuelve el conteo por resultado.
     *
     * @return array{attempted: int, synced: int, failed: int}
     */
    public function retryPending(int $limit = 50): array
    {
        $pending = DB::table('tk_ticket_clock as c')
            ->join('tk_tickets as t', 't.id', '=', 'c.ticket_id')
            ->whereIn('c.ack_sync_status', ['pending', 'failed'])
            ->whereNotNull('c.ack_manual_at')
            ->whereNotNull('t.fecha')
            ->orderBy('c.computed_at')
            ->limit($limit)
            ->select(['c.ticket_id', 'c.ack_manual_at', 'c.ack_manual_note', 't.fecha'])
            ->get();

        $stats = ['attempted' => 0, 'synced' => 0, 'failed' => 0];

        foreach ($pending as $row) {
            $stats['attempted']++;

            $ackAt = Carbon::parse($row->ack_manual_at);
            $ticketAt = Carbon::parse($row->fecha);

            try {
                [$status, $error] = $this->pushToOrigin(
                    (int) $row->ticket_id,
                    $ackAt,
                    $ticketAt,
                    (string) ($row->ack_manual_note ?? ''),
                    null
                );
            } catch (\Throwable $e) {
                $status = 'failed';
                $error = $e->getMessage();
            }

            DB::table('tk_ticket_clock')->where('ticket_id', $row->ticket_id)->update([
                'ack_sync_status' => $status,
                'ack_synced_at' => $status === 'synced' ? now() : null,
                'ack_sync_error' => $error,
            ]);

            $stats[$status === 'synced' ? 'synced' : 'failed']++;
        }

        return $stats;
    }

    /**
     * Empuja el acuse al origen.
     *
     * Escribe `first_response_seconds` (segundos desde la creación del ticket
     * hasta el acuse), que es el campo que el panel del 8080 muestra como
     * "1ª respuesta".
     *
     * NUNCA lanza: devuelve `[status, error]`. La corrección local ya está
     * hecha y no se pierde.
     *
     * @return array{0: string, 1: ?string}
     */
    private function pushToOrigin(
        int $ticketId,
        Carbon $ackAt,
        Carbon $ticketAt,
        string $note,
        ?User $actor
    ): array {
        // Carbon 3: `$a->diffInSeconds($b)` = b - a. Queremos
        // acuse - creacion, o sea `$ticketAt->diffInSeconds($ackAt)`.
        $seconds = (int) $ticketAt->diffInSeconds($ackAt, false);

        // El origen acepta negativos sin chistar (verificado). No se le manda
        // uno: un acuse anterior al ticket no es un acuse.
        if ($seconds < 0) {
            return ['failed', 'El acuse es anterior a la fecha del ticket; no se envió al origen.'];
        }

        $actorLabel = $actor !== null
            ? "correccion manual Tcloud ({$actor->username})"
            : 'correccion manual Tcloud (reintento)';

        try {
            $response = $this->api->patchTicket($ticketId, [
                'first_response_seconds' => $seconds,
                'note' => $actorLabel . ': ' . $note,
            ]);

            // El origen devuelve el ticket; se verifica que el valor quedó.
            $saved = $response['first_response_seconds'] ?? null;

            if ($saved === null || (int) $saved !== $seconds) {
                return ['failed', sprintf(
                    'El origen aceptó la petición pero guardó %s en lugar de %d.',
                    var_export($saved, true),
                    $seconds
                )];
            }

            return ['synced', null];
        } catch (\Throwable $e) {
            return ['failed', $e->getMessage()];
        }
    }

    // =================================================================
    // Validación (la única barrera: el origen no valida nada)
    // =================================================================

    /**
     * @return float minutos
     */
    private function validateMinutes(mixed $value): float
    {
        if ($value === null || $value === '') {
            throw new RuntimeException('Falta el tiempo del acuse en minutos.');
        }

        if (!is_numeric($value)) {
            throw new RuntimeException('El tiempo debe ser un número de minutos.');
        }

        $minutes = (float) $value;

        if ($minutes < 0) {
            throw new RuntimeException('El acuse no puede ser anterior a la creación del ticket (minutos negativos).');
        }

        if ($minutes == 0.0) {
            throw new RuntimeException('Un acuse de 0 minutos no es plausible; usa al menos 1.');
        }

        return round($minutes, 2);
    }

    private function validateNote(mixed $value): string
    {
        $note = trim((string) $value);

        if (mb_strlen($note) < 5) {
            throw new RuntimeException(
                'Escribe el motivo de la corrección (mínimo 5 caracteres). '
                . 'Sin motivo, la corrección no se puede revisar después.'
            );
        }

        if (mb_strlen($note) > 500) {
            throw new RuntimeException('El motivo no puede superar 500 caracteres.');
        }

        return $note;
    }
}
