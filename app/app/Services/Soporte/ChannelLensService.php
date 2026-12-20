<?php

namespace App\Services\Soporte;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * LENTE por canal (nivel 2 del alcance, ver `TenantScopeService`).
 *
 * Es un filtro SUAVE y OPCIONAL: restringe el conjunto a los canales que el
 * usuario alcanza por sus permisos de almacenamiento. NUNCA es un muro:
 *
 *  - Un medio SIN vínculo declarado (`tk_medium_storage`) NO desaparece:
 *    sigue visible, marcado `linked: false`. Ocultarlo escondería tickets
 *    legítimos del cliente, porque 36 de los 59 medios de los tickets no
 *    tienen un storage equivalente.
 *  - Aplicarla NUNCA deja el listado vacío por culpa de un mapeo incompleto:
 *    el conjunto del nivel 1 (cliente) manda.
 *
 * El vínculo es DECLARADO por el administrador en `/admin/soporte`; el
 * normalizador compartido es el de `MediumLinkService`.
 */
class ChannelLensService
{
    public function __construct(
        private readonly MediumLinkService $mediumLink
    ) {}

    /**
     * Storages sobre los que el usuario tiene permiso de lectura (o más).
     * Admin → todos los storages con vínculo declarado.
     *
     * @return array<int, int>
     */
    public function storagesFor(User $user): array
    {
        if ($user->isAdmin()) {
            return DB::table('tk_medium_storage')
                ->pluck('storage_provider_id')
                ->map(fn ($v) => (int) $v)
                ->all();
        }

        return DB::table('user_storages')
            ->where('user_id', $user->id)
            ->whereIn('permissions', ['read', 'write', 'full'])
            ->pluck('storage_provider_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * Selector de canales para la UI.
     *
     * Devuelve TODOS los medios presentes en el conjunto del usuario, con:
     *  - `linked`: true si tiene vínculo declarado
     *  - `in_scope`: true si el storage está entre los permisos del usuario
     *                (o si no hay vínculo → siempre true: no se puede afirmar
     *                lo contrario sin vínculo)
     *
     * El frontend ofrece el filtro pero nunca oculta por defecto los
     * `linked: false`.
     *
     * @param  array<int, string>|null  $clientCodes  limita a ciertos clientes
     * @return array<int, array{medium: string, medium_norm: string, tickets: int, linked: bool, in_scope: bool, storage_id: ?int, storage_name: ?string}>
     */
    public function channelsFor(User $user, ?array $clientCodes = null): array
    {
        $query = DB::table('tk_tickets')
            ->selectRaw('medium_norm, MIN(medium) AS medium, COUNT(*) AS tickets')
            ->whereNotNull('medium_norm')
            ->where('medium_norm', '<>', '');

        if ($clientCodes !== null && $clientCodes !== ['*']) {
            $query->whereIn('client_code', $clientCodes);
        }

        $rows = $query->groupBy('medium_norm')->orderByDesc('tickets')->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $declared = $this->mediumLink->declaredMap();
        $storages = $this->storagesFor($user);
        $storageSet = array_flip($storages);

        $storageNames = [];
        if ($declared !== []) {
            $storageNames = DB::table('storage_providers')
                ->whereIn('id', array_values($declared))
                ->pluck('name', 'id')
                ->all();
        }

        $out = [];

        foreach ($rows as $r) {
            $norm = (string) $r->medium_norm;
            $storageId = $declared[$norm] ?? null;

            $out[] = [
                'medium' => (string) $r->medium,
                'medium_norm' => $norm,
                'tickets' => (int) $r->tickets,
                'linked' => $storageId !== null,
                'in_scope' => $storageId === null ? true : isset($storageSet[$storageId]),
                'storage_id' => $storageId,
                'storage_name' => $storageId !== null ? ($storageNames[$storageId] ?? null) : null,
            ];
        }

        return $out;
    }

    /**
     * Aplica la lente a una query de tickets.
     *
     * `$onlyLinked=true` es la única forma de restringir. Si el usuario no
     * tiene ningún vínculo en alcance, se devuelve la query SIN tocar (nunca
     * un listado vacío por culpa del mapeo).
     */
    public function applyTo(\Illuminate\Database\Query\Builder $query, User $user, bool $onlyLinked = false): \Illuminate\Database\Query\Builder
    {
        if (!$onlyLinked) {
            return $query;
        }

        $storages = $this->storagesFor($user);
        if ($storages === []) {
            return $query;
        }

        $norms = DB::table('tk_medium_storage')
            ->whereIn('storage_provider_id', $storages)
            ->pluck('medium_norm')
            ->all();

        if ($norms === []) {
            return $query;
        }

        return $query->whereIn('medium_norm', $norms);
    }
}
