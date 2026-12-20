<?php

namespace App\Services\Guias;

use App\Models\Soporte\TkClientUser;
use App\Models\StorageProvider;
use App\Models\User;

/**
 * Contenido de la guía interactiva del dashboard.
 *
 * La visibilidad NO se deduce del rol únicamente: cada módulo depende de una
 * capacidad real del usuario (flag, mapeo o permiso de storage). Así la guía
 * muestra exactamente lo mismo que el sidebar y no ofrece atajos a módulos
 * que el usuario no puede abrir.
 */
class GuiaPlataformaService
{
    /** @var array<string, array<string, array{file: string, voice: string}>> guion indexado por módulo y título del paso */
    private static ?array $guion = null;

    public static function capacidades(User $user): array
    {
        $admin = $user->isAdmin();

        $backupStorages = StorageProvider::query()
            ->whereNotNull('backup_storage_id')
            ->pluck('id');

        $puedeBackup = $admin;
        if (!$puedeBackup) {
            foreach ($backupStorages as $storageId) {
                if ($user->hasStoragePermission((int) $storageId, 'read')) {
                    $puedeBackup = true;
                    break;
                }
            }
        }

        $avisos = $user->alertsInteligente;

        return [
            'admin' => $admin,
            'archivos' => true,
            'compartidos' => true,
            'puntual' => true,
            'grabacion' => true,
            'medios_puntuales' => true,
            'backup' => $puedeBackup,
            'mis_avisos' => (bool) ($avisos->enabled ?? false),
            'editor' => $user->canUseMediaEditor(),
            'soporte' => $admin || TkClientUser::query()
                ->where('user_id', $user->id)
                ->where('enabled', true)
                ->exists(),
            'admin_usuarios' => $admin,
            'admin_backup' => $admin,
            'admin_medios' => $admin,
            'admin_ia' => $admin,
            'admin_grabadores' => $admin,
            'admin_soporte' => $admin,
            'admin_sistema' => $admin,
        ];
    }

    public static function modulos(User $user): array
    {
        $capacidades = self::capacidades($user);
        $admin = (bool) $capacidades['admin'];
        $modulos = [];

        foreach (config('guia_plataforma.modules', []) as $id => $modulo) {
            $capacidad = $modulo['capability'] ?? null;
            if ($capacidad !== null && empty($capacidades[$capacidad])) {
                continue;
            }

            $pasos = [];
            foreach ($modulo['steps'] ?? [] as $paso) {
                if (!empty($paso['admin_only']) && !$admin) {
                    continue;
                }
                $requiere = $paso['requires'] ?? null;
                if ($requiere !== null && empty($capacidades[$requiere])) {
                    continue;
                }
                $pasos[] = [
                    'title' => (string) ($paso['title'] ?? ''),
                    'text' => (string) ($paso['text'] ?? ''),
                    'image' => (string) ($paso['image'] ?? ''),
                    'caption' => (string) ($paso['caption'] ?? ''),
                    'highlight' => $paso['highlight'] ?? null,
                    'audio' => self::audioDelPaso($id, (string) ($paso['title'] ?? ''), $paso),
                    'link' => $paso['link'] ?? null,
                ];
            }

            if ($pasos === []) {
                continue;
            }

            $modulos[] = [
                'id' => $id,
                'title' => (string) ($modulo['title'] ?? $id),
                'icon' => (string) ($modulo['icon'] ?? 'fa-circle-info'),
                'color' => (string) ($modulo['color'] ?? '#4654a8'),
                'route' => (string) ($modulo['route'] ?? '#'),
                'summary' => (string) ($modulo['summary'] ?? ''),
                'steps' => $pasos,
            ];
        }

        return $modulos;
    }

    /**
     * Ruta pública del mp3 de un paso, o null si todavía no está en disco.
     *
     * El guion (el texto que se narra) vive en `config/guia_narracion.php` y NO
     * viaja al navegador: al front solo sale la ruta del audio, y solo cuando el
     * archivo existe. Así, mientras la generación esté pendiente, la interfaz no
     * muestra un reproductor roto, y el costo de leer el guion se queda en el
     * servidor (es el insumo de `php scripts/guia-narracion-generar.php`).
     *
     * El emparejamiento es por TÍTULO EXACTO del paso, no por posición: los pasos
     * se filtran por capacidad (`capability`, `admin_only`, `requires`), así que el
     * índice del paso visible no coincide con el índice del catálogo.
     *
     * Un `audio` declarado en el catálogo mismo sigue teniendo prioridad (compat
     * con la ronda anterior, que dejó el campo preparado).
     */
    public static function audioDelPaso(string $moduloId, string $titulo, array $paso): ?string
    {
        if (!empty($paso['audio']) && is_string($paso['audio'])) {
            return self::publicar((string) $paso['audio']);
        }

        $file = self::guion()[$moduloId][$titulo]['file'] ?? null;
        if (!is_string($file) || $file === '') {
            return null;
        }

        $base = rtrim((string) config('guia_narracion.ruta_audio', 'audio/guia-plataforma'), '/');
        $ruta = public_path($base . '/' . ltrim($file, '/'));

        return is_file($ruta) ? '/' . $base . '/' . ltrim($file, '/') : null;
    }

    /** @return array<string, array<string, array{file: string}>> */
    private static function guion(): array
    {
        if (self::$guion !== null) {
            return self::$guion;
        }

        $index = [];
        foreach ((array) config('guia_narracion.modulos', []) as $id => $entradas) {
            foreach ((array) $entradas as $e) {
                $titulo = (string) ($e['for'] ?? '');
                if ($titulo === '') {
                    continue;
                }
                $index[$id][$titulo] = ['file' => (string) ($e['file'] ?? '')];
            }
        }

        return self::$guion = $index;
    }

    private static function publicar(string $ruta): ?string
    {
        if (!str_starts_with($ruta, '/')) {
            return $ruta;
        }

        return is_file(public_path(ltrim($ruta, '/'))) ? $ruta : null;
    }

    public static function paraFrontend(User $user): array
    {
        return [
            'modulos' => self::modulos($user),
            'autoplay_ms' => (int) config('guia_plataforma.autoplay_ms', 16000),
            'autoplay_default' => (bool) config('guia_plataforma.autoplay_default', false),
            // Ritmo gobernado por la narración (spec S3 de `guia-plataforma-narracion`):
            // al terminar el audio se espera `cola_ms` antes de avanzar, y un paso sin
            // audio cae a `fallback_ms`. La narración arranca sola al mostrar el punto.
            'cola_ms' => (int) config('guia_narracion.cola_ms', 1500),
            'fallback_ms' => (int) config('guia_narracion.fallback_ms', 16000),
            'narracion_autoplay' => (bool) config('guia_narracion.narracion_autoplay', true),
        ];
    }
}
