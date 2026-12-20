<?php

namespace App\Services\Soporte;

use App\Models\StorageProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Vínculo entre el nombre de un medio en los tickets y un `storage_providers`
 * de Tcloud.
 *
 * REGLA DURA (design D5): el vínculo es DECLARADO, nunca deducido del nombre.
 * Precedente exacto del proyecto: `storage_providers.backup_folder_name`
 * (`09 Redmas` ↔ `05_Redmas` no se parecen y son el mismo canal; `13_Telecafe_BK`
 * y `13_Telepacifico_Bk` comparten prefijo y son distintos).
 *
 * Por qué importa: sólo 23 de 59 medios de los tickets tienen un storage con
 * nombre equivalente. Si el vínculo se dedujera, 36 medios esconderían tickets
 * legítimos de un cliente. Por eso el filtro de canal del módulo es una LENTE
 * (opcional) y no un muro: `resolveStorageId()` devuelve `null` cuando no hay
 * vínculo, y el llamador debe mostrar el medio igual.
 *
 * El normalizador es la pieza que SÍ se comparte: lo usan el sync (para
 * materializar `tk_tickets.medium_norm`) y el panel de administración (para
 * sugerir). Un solo normalizador evita que `Bésame` y `Besame` sean dos medios.
 */
class MediumLinkService
{
    /** Cache de la tabla declarada completa: el vínculo cambia rara vez. */
    private const CACHE_KEY = 'soporte:medium_links';

    /**
     * Normaliza el nombre de un medio para compararlo consigo mismo a través
     * del tiempo y de las variantes de escritura del chat.
     *
     * Pasos, en orden:
     *  1. minúsculas
     *  2. tildes y diéresis fuera (`Bésame` → `besame`)
     *  3. prefijo numérico de orden fuera (`09 Redmas` → `redmas`,
     *     `01 Caracol Tv` → `caracol tv`)
     *  4. sufijos de naturaleza fuera (`_bk`, ` bk`, `_backup`)
     *  5. todo lo que no sea letra/dígito fuera, colapsando a un espacio
     *
     * NO quita palabras significativas: `La FM Medellín` y `La FM` siguen
     * siendo distintos, porque son canales distintos.
     */
    public function normalize(?string $name): string
    {
        if ($name === null) {
            return '';
        }

        $s = mb_strtolower(trim($name), 'UTF-8');

        $s = strtr($s, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
            'ä' => 'a', 'ë' => 'e', 'ï' => 'i', 'ö' => 'o', 'ü' => 'u',
            'â' => 'a', 'ê' => 'e', 'î' => 'i', 'ô' => 'o', 'û' => 'u',
            'ñ' => 'n', 'ç' => 'c',
        ]);

        // Prefijo numérico de orden: "09 ", "05_", "1. ", "1104-".
        // Exige un separador detrás para no comerse un canal que EMPIECE con
        // dígitos ("500 Millas" es un nombre, no un orden).
        $s = preg_replace('/^\s*\d{1,4}(?:\s*[\.\-_)]\s*|\s+)/u', '', $s) ?? $s;

        // Sufijos de naturaleza que no identifican el canal
        $s = preg_replace('/(?:[\s_\-]+(?:bk|backup|respaldo))+\s*$/u', '', $s) ?? $s;

        // Todo lo que no sea letra/dígito → espacio
        $s = preg_replace('/[^a-z0-9]+/u', ' ', $s) ?? $s;

        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /**
     * Storage declarado para un medio, o `null`.
     *
     * NUNCA deduce: si no hay fila en `tk_medium_storage`, devuelve `null`.
     * El llamador (filtro, tablero) debe tratar el medio como "sin vínculo"
     * y mostrarlo igual.
     */
    public function resolveStorageId(string $mediumNorm): ?int
    {
        if ($mediumNorm === '') {
            return null;
        }

        $map = $this->declaredMap();
        $id = $map[$mediumNorm] ?? null;

        return $id === null ? null : (int) $id;
    }

    /**
     * Mapa completo `medium_norm => storage_provider_id` con el que se declaró.
     * Cacheado; la escritura (panel admin) invalida con `forget()`.
     */
    public function declaredMap(): array
    {
        $ttl = (int) config('soporte.medium_link_cache_ttl', 300);

        if ($ttl <= 0) {
            return $this->loadMap();
        }

        return Cache::remember(self::CACHE_KEY, $ttl, fn () => $this->loadMap());
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function loadMap(): array
    {
        return DB::table('tk_medium_storage')
            ->select(['medium_norm', 'storage_provider_id'])
            ->get()
            ->mapWithKeys(fn ($row) => [$row->medium_norm => (int) $row->storage_provider_id])
            ->all();
    }

    /**
     * Propone vínculos por coincidencia EXACTA de nombre normalizado contra
     * `storage_providers.name` y `medios.name`. SÓLO LECTURA: no escribe ni
     * un registro. El operador confirma en `/admin/soporte`.
     *
     * Devuelve una fila por medio presente en los tickets, con:
     *  - `medium`         nombre crudo más frecuente
     *  - `medium_norm`
     *  - `tickets`        cuántos tickets lo mencionan
     *  - `declared`       storage_id ya declarado (o null)
     *  - `candidate_*`    propuesta (o null)
     *  - `reason`         por qué se propone, en lenguaje humano
     */
    public function suggestions(): array
    {
        // Medios presentes en el espejo, con su frecuencia
        $mediums = DB::table('tk_tickets')
            ->selectRaw('medium_norm, MIN(medium) AS medium, COUNT(*) AS tickets')
            ->whereNotNull('medium_norm')
            ->where('medium_norm', '<>', '')
            ->groupBy('medium_norm')
            ->orderByDesc('tickets')
            ->get();

        if ($mediums->isEmpty()) {
            return [];
        }

        $declared = $this->declaredMap();

        // Índice de storages por nombre normalizado. `orderBy('id')` es
        // OBLIGATORIO: sin él, con dos storages de la misma ruta el resultado
        // depende del plan de PostgreSQL (ver AGENTS.md, invariante de
        // `files.owner_id`).
        $storageIndex = [];
        foreach (StorageProvider::query()->orderBy('id')->get(['id', 'name']) as $sp) {
            $norm = $this->normalize($sp->name);
            if ($norm !== '' && !isset($storageIndex[$norm])) {
                $storageIndex[$norm] = ['id' => (int) $sp->id, 'name' => $sp->name];
            }
        }

        // Índice de medios del catálogo, que también son fuente legítima
        $medioIndex = [];
        foreach (DB::table('medios')->orderBy('id')->get(['storage_id', 'name']) as $m) {
            $norm = $this->normalize($m->name);
            if ($norm !== '' && !isset($medioIndex[$norm])) {
                $medioIndex[$norm] = ['id' => (int) $m->storage_id, 'name' => $m->name];
            }
        }

        $out = [];

        foreach ($mediums as $row) {
            $norm = (string) $row->medium_norm;
            $already = $declared[$norm] ?? null;

            $candidateId = null;
            $candidateName = null;
            $reason = 'sin candidato por nombre';

            if (isset($storageIndex[$norm])) {
                $candidateId = $storageIndex[$norm]['id'];
                $candidateName = $storageIndex[$norm]['name'];
                $reason = 'nombre idéntico a un storage';
            } elseif (isset($medioIndex[$norm])) {
                $candidateId = $medioIndex[$norm]['id'];
                $candidateName = $medioIndex[$norm]['name'];
                $reason = 'nombre idéntico a un medio del catálogo';
            }

            $out[] = [
                'medium' => $row->medium,
                'medium_norm' => $norm,
                'tickets' => (int) $row->tickets,
                'declared_storage_id' => $already,
                'candidate_storage_id' => $candidateId,
                'candidate_name' => $candidateName,
                'reason' => $reason,
                'is_linked' => $already !== null,
            ];
        }

        return $out;
    }
}
