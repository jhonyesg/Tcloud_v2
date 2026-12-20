<?php

namespace App\Services\Soporte;

use App\Models\Soporte\TkClientUser;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Muro de tenant del módulo de soporte.
 *
 * DOS NIVELES ORTOGONALES (design D5):
 *
 *   NIVEL 1 · MURO (este servicio)
 *     user_id → tk_client_user → remote_code → tk_chats → tk_tickets
 *     No es opcional. Un cliente JAMÁS ve tickets de otro, ni por query
 *     string, ni por id adivinado. Se aplica SIEMPRE en el servidor.
 *
 *   NIVEL 2 · LENTE (ChannelLensService)
 *     medio → storage → user_storages
 *     Es un filtro SUAVE, opcional. Nunca reduce el conjunto del nivel 1 a
 *     cero por un mapeo incompleto (36 de 59 medios no tienen vínculo).
 *
 * EL ORDEN IMPORTA: si la lente fuera nivel 1, un medio sin mapear escondería
 * tickets legítimos del cliente.
 *
 * ADMIN: bypass total, incluidos los tickets sin cliente (los 127 semilla).
 * El bypass es DELIBERADO y está documentado: `EnsureMisAvisosEnabled` no lo
 * tiene y por eso `santiago` (admin con `enabled=0`) hoy queda fuera de ese
 * módulo. Este change no repite ese patrón.
 */
class TenantScopeService
{
    /**
     * Códigos de cliente que puede ver el usuario.
     *
     *  - Admin  → `['*']` (comodín: sin filtro)
     *  - Cliente → sus `remote_code` con `enabled=true` (puede ser `[]`)
     *
     * @return array<int, string>
     */
    public function codesFor(User $user): array
    {
        if ($user->isAdmin()) {
            return ['*'];
        }

        $codes = TkClientUser::query()
            ->where('user_id', $user->id)
            ->where('enabled', true)
            ->pluck('remote_code')
            ->all();

        return array_values(array_unique(array_filter($codes)));
    }

    /**
     * ¿El usuario tiene acceso al módulo? Es la MISMA condición que usa el
     * middleware `EnsureSoporteEnabled` y el view composer del sidebar.
     */
    public function hasAccess(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return TkClientUser::query()
            ->where('user_id', $user->id)
            ->where('enabled', true)
            ->exists();
    }

    /**
     * Aplica el muro a una query.
     *
     * Si el usuario es cliente y no tiene ningún código habilitado, LANZA
     * `SoporteForbiddenException`. Una lista vacía silenciosa es peor que un
     * 403: oculta el intento.
     *
     * @template T of Builder
     *
     * @param  T  $query
     * @param  string  $column  columna que lleva el `remote_code`
     * @return T
     */
    public function apply(Builder $query, User $user, string $column = 'client_code'): Builder
    {
        $codes = $this->codesFor($user);

        if ($codes === ['*']) {
            return $query;
        }

        if ($codes === []) {
            throw new SoporteForbiddenException(
                'No tienes acceso al módulo de soporte: no hay un cliente asignado a tu usuario.'
            );
        }

        return $query->whereIn($column, $codes);
    }

    /**
     * Verifica que un ticket pertenezca al alcance del usuario.
     *
     * Los tickets con `client_code IS NULL` (los 127 semilla) sólo pasan para
     * admin. Cualquier otro caso lanza `SoporteForbiddenException`, que el
     * handler global convierte en 403.
     */
    public function assertTicketAccess(int $ticketId, User $user): void
    {
        $ticket = DB::table('tk_tickets')
            ->where('id', $ticketId)
            ->select(['id', 'client_code'])
            ->first();

        if ($ticket === null) {
            throw new SoporteForbiddenException('El ticket solicitado no existe.', 404);
        }

        if ($user->isAdmin()) {
            return;
        }

        $codes = $this->codesFor($user);

        if ($codes === [] || $codes === ['*']) {
            throw new SoporteForbiddenException('No tienes acceso al módulo de soporte.');
        }

        if ($ticket->client_code === null || !in_array($ticket->client_code, $codes, true)) {
            // Un ticket de otro cliente o sin cliente: 403 explícito, no una
            // lista vacía ni un 404 que ocultaría la existencia del recurso.
            throw new SoporteForbiddenException('No tienes acceso a este ticket.');
        }
    }

    /**
     * Verifica que el `client_code` solicitado esté dentro del alcance del
     * usuario.
     *
     * Se usa para el parámetro `?client_id=` de la bandeja: si piden uno
     * ajeno, 403 (no lista vacía).
     */
    public function assertClientAccess(?string $clientCode, User $user): void
    {
        if ($clientCode === null || $clientCode === '') {
            return;
        }

        if ($user->isAdmin()) {
            return;
        }

        $codes = $this->codesFor($user);

        if ($codes === [] || $codes === ['*']) {
            throw new SoporteForbiddenException('No tienes acceso al módulo de soporte.');
        }

        if (!in_array($clientCode, $codes, true)) {
            throw new SoporteForbiddenException('No tienes acceso a los tickets de ese cliente.');
        }
    }
}
