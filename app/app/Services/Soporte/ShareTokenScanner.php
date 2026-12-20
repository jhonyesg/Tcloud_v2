<?php

namespace App\Services\Soporte;

use Illuminate\Support\Facades\DB;

/**
 * Extrae los tokens de enlace de Tcloud citados en los mensajes de los chats.
 *
 * POR QUÉ ESTO ES EL CORAZÓN DEL MÓDULO:
 *
 * Los tiempos que el microservicio publica (`tickets.first_response_seconds`)
 * se deducen del TEXTO de los mensajes con reglas heurísticas. Verificado
 * sobre su base real:
 *   - 925 tickets tienen "primera respuesta" y CERO mensajes salientes.
 *   - `messages.sender` es nulo en las 14.242 filas.
 *   - 439 de 1.854 mensajes "outbound" son eco del inbound (mismo texto,
 *     mismo minuto), y en los chats de prensa "outbound" significa "aviso de
 *     PDF a las 03:00", no respuesta del operador.
 *
 * En cambio, los enlaces que el operador pega en WhatsApp SÍ son evidencia:
 * `shares.created_at` es un instante real, `shares.created_by` es un usuario
 * de Tcloud, y `files.path` dice qué material se entregó. Ese es el reloj de
 * entrega que este módulo mide.
 *
 * El escaneo es INCREMENTAL e IDEMPOTENTE: `tk_share_token_scan` guarda
 * `(chat_id, message_id, token)` con UNIQUE, así que re-escanear no duplica y
 * los mensajes ya procesados se saltan.
 */
class ShareTokenScanner
{
    /**
     * Extrae los tokens de un texto según `config('soporte.share_token_regex')`.
     *
     * @return array<int, string>  tokens únicos
     */
    public function extractTokens(?string $text): array
    {
        if ($text === null || $text === '') {
            return [];
        }

        $pattern = (string) config(
            'soporte.share_token_regex',
            '#cloud\.mediaserver\.com\.co/s/([A-Za-z0-9]{8,})#'
        );

        if (@preg_match_all($pattern, $text, $m) === false) {
            return [];
        }

        return array_values(array_unique($m[1] ?? []));
    }

    /**
     * Escanea los mensajes PENDIENTES (los que todavía no tienen fila en
     * `tk_share_token_scan`) en lotes. Idempotente.
     *
     * @param  int|null  $chatId  limita a un chat
     * @param  int  $budget  máximo de mensajes a procesar en esta corrida
     * @return array{scanned: int, with_tokens: int, tokens_found: int}
     */
    public function scanPending(?string $chatId = null, int $budget = 5000): array
    {
        $scanned = 0;
        $withTokens = 0;
        $tokensFound = 0;
        $now = now();

        // Bucle SIN offset: cada tanda insertada desaparece del conjunto
        // "pendiente", así que la siguiente consulta devuelve las que faltan.
        // Con `chunk()` por offset, los marcadores insertados desplazan el
        // conjunto y se saltarían filas (bug observado: 500 de 872).
        while ($scanned < $budget) {
            $remaining = $budget - $scanned;
            $take = min(500, $remaining);

            $messages = $this->pendingQuery($chatId)
                ->orderBy('m.id')
                ->limit($take)
                ->get(['m.id', 'm.chat_id', 'm.message_id', 'm.text', 'm.caption']);

            if ($messages->isEmpty()) {
                break;
            }

            $all = [];

            foreach ($messages as $m) {
                $scanned++;

                $tokens = array_unique(array_merge(
                    $this->extractTokens($m->text),
                    $this->extractTokens($m->caption)
                ));

                if ($tokens !== []) {
                    $withTokens++;
                    foreach ($tokens as $token) {
                        $all[] = [
                            'chat_id' => $m->chat_id,
                            'message_id' => $m->message_id,
                            'token' => $token,
                            'found_at' => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                        $tokensFound++;
                    }
                } else {
                    // Marca de "escaneado sin tokens": token centinela vacío
                    // para no re-escanizarlo. El UNIQUE incluye el token, así
                    // que '' no colisiona con tokens reales.
                    $all[] = [
                        'chat_id' => $m->chat_id,
                        'message_id' => $m->message_id,
                        'token' => '',
                        'found_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            if ($all !== []) {
                DB::table('tk_share_token_scan')->insertOrIgnore($all);
            }
        }

        return [
            'scanned' => $scanned,
            'with_tokens' => $withTokens,
            'tokens_found' => $tokensFound,
        ];
    }

    /**
     * Query base de mensajes pendientes de escanear.
     *
     * Pre-filtra por el literal del host del enlace: un mensaje sin
     * "mediaserver.com.co/s/" no puede tener token. El LIKE es un SUPERCONJUNTO
     * rápido; el filtro real lo hace `extractTokens()`.
     */
    private function pendingQuery(?string $chatId = null)
    {
        $query = DB::table('tk_messages as m')
            ->leftJoin('tk_share_token_scan as s', function ($join) {
                $join->on('s.chat_id', '=', 'm.chat_id')
                    ->on('s.message_id', '=', 'm.message_id');
            })
            ->whereNull('s.id')
            ->where(function ($q) {
                $q->where('m.text', 'like', '%mediaserver.com.co/s/%')
                    ->orWhere('m.caption', 'like', '%mediaserver.com.co/s/%');
            });

        if ($chatId !== null) {
            $query->where('m.chat_id', $chatId);
        }

        return $query;
    }

    /**
     * Tokens asociados a los mensajes de un ticket, en orden del hilo.
     *
     * @return array<int, array{token: string, chat_id: string, message_id: string}>
     */
    public function tokensForTicket(int $ticketId): array
    {
        return DB::table('tk_ticket_messages as tm')
            ->join('tk_tickets as t', 't.id', '=', 'tm.ticket_id')
            ->join('tk_share_token_scan as s', function ($join) {
                $join->on('s.chat_id', '=', 't.chat_id')
                    ->on('s.message_id', '=', 'tm.message_id');
            })
            ->where('tm.ticket_id', $ticketId)
            ->where('s.token', '<>', '')
            ->orderBy('tm.ordinal')
            ->select(['s.token', 's.chat_id', 's.message_id'])
            ->distinct()
            ->get()
            ->map(fn ($r) => [
                'token' => (string) $r->token,
                'chat_id' => (string) $r->chat_id,
                'message_id' => (string) $r->message_id,
            ])
            ->all();
    }

    /**
     * ¿Cuántos mensajes quedan pendientes de escanear? Lo usa la pestaña de
     * sincronización para mostrar el avance.
     */
    public function pendingCount(?string $chatId = null): int
    {
        return (int) $this->pendingQuery($chatId)->count();
    }
}
