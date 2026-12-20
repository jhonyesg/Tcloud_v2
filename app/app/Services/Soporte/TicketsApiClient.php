<?php

namespace App\Services\Soporte;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente HTTP del microservicio de tickets (`Sistema_ticket_Tcloud`).
 *
 * Alcance:
 *  - LECTURA en todo el camino normal (`syncStatus`, `tickets`, `messages`…).
 *  - UNA sola escritura: `patchTicket()`, usada EXCLUSIVAMENTE por
 *    `TicketCorrectionService` cuando un administrador corrige a mano el
 *    tiempo de un ticket. Es la única vía por la que el módulo escribe en el
 *    origen, y está validada del lado Tcloud porque el origen no valida nada
 *    (verificado: acepta `state: "estado_inventado"` y tiempos negativos con
 *    HTTP 200).
 *  - Lo usan `soporte:sync`, el endpoint administrativo de estado y el
 *    endpoint de corrección. Ninguna pantalla de CLIENTE llama al origen.
 *
 * Autenticación: header `X-API-Key` con la clave dedicada
 * (`config('soporte.api_key')`, env `SOPORTE_API_KEY`). La cookie de sesión
 * del panel web NO se usa: el módulo no impersona a un humano.
 *
 * Contrato de errores: cualquier fallo se convierte en
 * `SoporteApiException`, que arrastra el status y el cuerpo para que el
 * comando de sync pueda registrar el motivo y el módulo siga sirviendo el
 * último espejo bueno.
 */
class TicketsApiClient
{
    /**
     * Estado de cobertura del origen. Es la llamada BARATA (20 ms medidos)
     * que decide si vale la pena descargar algo.
     *
     * Devuelve: {cobertura: {desde, hasta, mensajes, tickets, consultas},
     *            chats: [{chat_id, name, message_count, tickets,
     *                     last_sync_status, last_synced_at, last_error}]}
     */
    public function syncStatus(): array
    {
        return $this->get('/api/v1/admin/sync/status');
    }

    /**
     * Clientes del origen. 8 filas.
     * Cada uno: {id, code, name, description, color, active}
     */
    public function clients(): array
    {
        $payload = $this->get('/api/v1/admin/clients');

        // El endpoint devuelve `{items: [...]}` o la lista plana según la
        // versión. Normalizamos para que el sync no tenga dos caminos.
        return $this->unwrapItems($payload);
    }

    /**
     * Consultas/chats configurados. 8 filas.
     */
    public function chats(): array
    {
        $payload = $this->get('/api/v1/admin/chats');

        return $this->unwrapItems($payload);
    }

    /**
     * Página de tickets. Su API acepta `size` hasta 500.
     *
     * @param  array{page?: int, size?: int, chat_id?: ?string, date_from?: ?string, date_to?: ?string}  $params
     * @return array{total: int, page: int, size: int, items: array<int, array>}
     */
    public function tickets(array $params = []): array
    {
        $payload = $this->get('/api/v1/tickets', $params);

        return $this->unwrapPaged($payload);
    }

    /**
     * Página de mensajes crudos.
     *
     * @param  array{page?: int, size?: int, chat_id?: ?string, date_from?: ?string, date_to?: ?string}  $params
     * @return array{total: int, page: int, size: int, items: array<int, array>}
     */
    public function messages(array $params = []): array
    {
        $payload = $this->get('/api/v1/messages', $params);

        return $this->unwrapPaged($payload);
    }

    /**
     * Página de la bitácora. Usa `offset`/`limit` (hasta 1000), no `page`.
     *
     * @return array{total: int, total_changes: int, offset: int, limit: int, items: array<int, array>}
     */
    public function audit(int $offset = 0, int $limit = 1000): array
    {
        $payload = $this->get('/api/v1/tickets/audit', [
            'offset' => $offset,
            'limit' => $limit,
        ]);

        return [
            'total' => (int) ($payload['total'] ?? 0),
            'total_changes' => (int) ($payload['total_changes'] ?? 0),
            'offset' => (int) ($payload['offset'] ?? $offset),
            'limit' => (int) ($payload['limit'] ?? $limit),
            'items' => is_array($payload['items'] ?? null) ? $payload['items'] : [],
        ];
    }

    /**
     * Vocabulario completo: estados, estados de revisión, tipos de
     * requerimiento, fuentes y buckets de SLA.
     *
     * Se persiste en `tk_vocabulary` para que la UI no invente etiquetas ni
     * colores. Una segunda copia en PHP se desactualizaría sola.
     */
    public function catalog(): array
    {
        return $this->get('/api/v1/catalog');
    }

    /**
     * Detalle de un ticket. Se usa sólo desde el comando de sync cuando se
     * necesita re-verificar un registro puntual; el listado normal no
     * depende de este endpoint.
     */
    public function ticket(int $id): array
    {
        return $this->get('/api/v1/tickets/' . $id);
    }

    /**
     * Corrige campos de un ticket en el origen.
     *
     * ÚNICA escritura del módulo. La llama `TicketCorrectionService` después
     * de validar, y solo para el campo `first_response_seconds` (y su nota).
     *
     * Campos que el origen acepta (`EDITABLE_FIELDS` en su `tickets.py`):
     * requester_name, requester_phone, entity, medium, channel, time_slot,
     * requirement, response_time_text, first_response_seconds,
     * resolution_seconds, state, state_detail — más `note`, que va a la
     * bitácora del origen con el actor `apikey:<nombre de la clave>`.
     *
     * OJO: el origen NO valida. Un estado inexistente o un tiempo negativo se
     * guardan tal cual. La validación es responsabilidad del llamador.
     *
     * @param  array<string, mixed>  $fields
     * @return array  el ticket actualizado tal como lo devuelve el origen
     */
    public function patchTicket(int $ticketId, array $fields): array
    {
        return $this->send('PATCH', '/api/v1/tickets/' . $ticketId, $fields);
    }

    // -----------------------------------------------------------------
    // Transporte
    // -----------------------------------------------------------------

    private function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query);
    }

    /**
     * Escritura controlada. Solo `patchTicket()` la usa.
     *
     * @param  array<string, mixed>  $payload
     */
    private function send(string $method, string $path, array $payload): array
    {
        return $this->request($method, $path, $payload);
    }

    /**
     * Transporte único para lectura y escritura.
     *
     * @param  array<string, mixed>  $params  query en GET, body JSON en el resto
     */
    private function request(string $method, string $path, array $params = []): array
    {
        $url = rtrim((string) config('soporte.base_url'), '/') . $path;
        $apiKey = (string) config('soporte.api_key');

        if ($apiKey === '') {
            throw new SoporteApiException(
                'SOPORTE_API_KEY no está configurada. Crear una clave con '
                . 'POST /api/v1/admin/api-keys {name: "tcloud-v2-produccion"}.',
                0,
                $path
            );
        }

        try {
            $headers = ['X-API-Key' => $apiKey];
            $http = Http::timeout((int) config('soporte.http_timeout_seconds', 60))
                ->acceptJson()
                ->withHeaders($headers);

            /** @var Response $response */
            $response = $method === 'GET'
                ? $http->get($url, $params)
                : $http->send($method, $url, ['json' => $params]);
        } catch (ConnectionException $e) {
            Log::warning('soporte.api.connection_failed', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            throw new SoporteApiException(
                'No se pudo conectar con el microservicio de tickets: ' . $e->getMessage(),
                0,
                $path,
                $e
            );
        }

        if ($response->failed()) {
            Log::warning('soporte.api.http_error', [
                'path' => $path,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 300),
            ]);

            throw new SoporteApiException(
                'HTTP ' . $response->status() . ' al consultar ' . $path,
                $response->status(),
                $path
            );
        }

        $decoded = $response->json();

        if (!is_array($decoded)) {
            throw new SoporteApiException(
                'Respuesta no JSON al consultar ' . $path,
                $response->status(),
                $path
            );
        }

        return $decoded;
    }

    /**
     * Algunos endpoints devuelven `{items: [...]}`, otros la lista plana.
     * Un único punto de normalización evita dos caminos en el sync.
     */
    private function unwrapItems(array $payload): array
    {
        if (isset($payload['items']) && is_array($payload['items'])) {
            return $payload['items'];
        }

        // Lista plana (array de arrays) — detectado por llave 0.
        if (array_key_exists(0, $payload)) {
            return $payload;
        }

        return [];
    }

    private function unwrapPaged(array $payload): array
    {
        return [
            'total' => (int) ($payload['total'] ?? 0),
            'page' => (int) ($payload['page'] ?? 1),
            'size' => (int) ($payload['size'] ?? 0),
            'items' => is_array($payload['items'] ?? null) ? $payload['items'] : [],
        ];
    }
}
