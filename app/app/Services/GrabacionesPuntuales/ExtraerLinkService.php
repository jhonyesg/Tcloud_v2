<?php

namespace App\Services\GrabacionesPuntuales;

use App\Models\Canal;
use App\Models\Grabador;
use App\Models\User;
use App\Services\GrabacionDemanda\Ia\SkillExtractor;

/**
 * Extrae el URL del stream a partir de la página que pega el cliente en
 * Editar Canal de Medios Puntuales.
 *
 * Reutiliza la cadena centralizada de Grabación a demanda (`SkillExtractor`:
 * skill guardado → determinista → IA con navegador) y su configuración IA
 * (`grabacion.ia.*`), sin crear configuración ni extractor propios. La sonda
 * se hace contra el grabador del canal.
 */
class ExtraerLinkService
{
    public function __construct(
        private readonly SkillExtractor $extractor,
    ) {
    }

    /**
     * @return array{
     *   success:bool,
     *   url_stream:string,
     *   nombre_sugerido:string,
     *   media_kind:string,
     *   veredicto:string,
     *   motivo:?string,
     *   tecnica:string,
     *   reservable:bool
     * }
     */
    public function extraer(Canal $canal, User $user, string $url, ?callable $onProgreso = null): array
    {
        $canal->loadMissing('grabador');
        $grabador = $canal->grabador instanceof Grabador ? $canal->grabador : null;

        $resultado = $this->extractor->analizar(
            $url,
            (int) $user->id,
            null,
            $onProgreso,
            $grabador,
        );

        $reservable = (bool) ($resultado['reservable'] ?? false);
        $stream = (string) ($resultado['url_stream'] ?? '');

        return [
            'success' => $reservable && $stream !== '',
            'url_stream' => $reservable ? $stream : '',
            'nombre_sugerido' => (string) ($resultado['nombre_sugerido'] ?? ''),
            'media_kind' => (string) ($resultado['media_kind'] ?? ''),
            'veredicto' => (string) ($resultado['veredicto'] ?? 'no_grabable'),
            'motivo' => $resultado['veredicto_motivo'] ?? null,
            'tecnica' => (string) ($resultado['tecnica'] ?? ''),
            'reservable' => $reservable,
        ];
    }
}
