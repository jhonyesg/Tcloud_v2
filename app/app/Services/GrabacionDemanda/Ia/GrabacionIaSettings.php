<?php

namespace App\Services\GrabacionDemanda\Ia;

use App\Models\SystemSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Configuración del extractor con IA, en `system_settings` con prefijo
 * `grabacion.ia.*`.
 *
 * La virtual key vive CIFRADA (app key). Este reader es el único lugar que
 * la descifra; la UI nunca la recibe en claro (ver `enmascarar()`).
 *
 * Regla de guardado: un campo omitido o vacío NO pisa el valor anterior.
 * En particular, la key: se guarda SOLO si el admin escribió una nueva;
 * guardar con la key vacía conserva la cifrada existente (spec
 * `grabacion-ia-admin-config`).
 */
final class GrabacionIaSettings
{
    public const KEYS = [
        'gateway_url',
        'virtual_key',
        'model_primary',
        'model_fallback',
        'tiempo_max_seg',
        'ia_activa',
        'tecnologias',
        'browser_cmd_playwright',
        'browser_cmd_selenium',
        'max_tokens_input',
        'skill_umbral_fallos',
    ];

    private const DEFAULTS = [
        'gateway_url' => 'https://base.mediaserver.com.co',
        'model_primary' => 'opencode_go/deepseek-v4.1-flash',
        'model_fallback' => 'opencode_go/glm-5.3-flash',
        'tiempo_max_seg' => 45,
        'ia_activa' => true,
        'max_tokens_input' => 120000,
        'skill_umbral_fallos' => 3,
    ];

    public static function gatewayUrl(): string
    {
        return rtrim((string) (SystemSetting::get('grabacion.ia.gateway_url') ?: self::DEFAULTS['gateway_url']), '/');
    }

    /**
     * La key en claro: SOLO para armar el header del cliente HTTP. Nunca va
     * a una respuesta JSON, un log ni el markup.
     */
    public static function virtualKey(): string
    {
        $guardada = (string) (SystemSetting::get('grabacion.ia.virtual_key') ?? '');

        if ($guardada === '') {
            return '';
        }

        try {
            return (string) Crypt::decryptString($guardada);
        } catch (\Throwable) {
            // App key rotada o valor corrupto: la IA queda apagada hasta que
            // el admin re-ingrese la key. Nunca se propaga el valor crudo.
            return '';
        }
    }

    public static function modelPrimary(): string
    {
        return (string) (SystemSetting::get('grabacion.ia.model_primary') ?: self::DEFAULTS['model_primary']);
    }

    public static function modelFallback(): string
    {
        return (string) (SystemSetting::get('grabacion.ia.model_fallback') ?: self::DEFAULTS['model_fallback']);
    }

    public static function tiempoMaxSeg(): int
    {
        $v = SystemSetting::get('grabacion.ia.tiempo_max_seg');

        return $v !== null ? max(5, (int) $v) : self::DEFAULTS['tiempo_max_seg'];
    }

    public static function activa(): bool
    {
        $v = SystemSetting::get('grabacion.ia.ia_activa');

        return $v === null ? self::DEFAULTS['ia_activa'] : $v === '1';
    }

    /**
     * Tecnologías en orden de intento. Un valor corrupto cae al default.
     *
     * @return list<string>
     */
    public static function tecnologias(): array
    {
        $crudo = SystemSetting::get('grabacion.ia.tecnologias');
        $orden = ['html', 'playwright', 'selenium'];

        if (! is_string($crudo) || $crudo === '') {
            return $orden;
        }

        $decode = json_decode($crudo, true);
        $lista = is_array($decode) ? ($decode['orden'] ?? []) : [];
        $lista = array_values(array_filter(array_map('strval', $lista), fn ($t) => in_array($t, $orden, true)));

        return $lista === [] ? $orden : array_merge($lista, array_values(array_diff($orden, $lista)));
    }

    /**
     * Comando del sidecar de navegador. Vacío = usar el script embebido del
     * repo (`app/scripts/ia/renderizar_pagina.py`).
     */
    public static function browserCommand(string $tecnologia): string
    {
        $clave = match ($tecnologia) {
            'playwright' => 'grabacion.ia.browser_cmd_playwright',
            'selenium' => 'grabacion.ia.browser_cmd_selenium',
            default => null,
        };

        if ($clave === null) {
            return '';
        }

        return trim((string) (SystemSetting::get($clave) ?? ''));
    }

    public static function maxTokensInput(): int
    {
        $v = SystemSetting::get('grabacion.ia.max_tokens_input');

        return $v !== null ? max(2000, (int) $v) : self::DEFAULTS['max_tokens_input'];
    }

    public static function umbralFallos(): int
    {
        $v = SystemSetting::get('grabacion.ia.skill_umbral_fallos');

        return $v !== null ? max(1, (int) $v) : self::DEFAULTS['skill_umbral_fallos'];
    }

    /**
     * Key en forma visible para la UI: `sk-Ffct…hpxng`.
     */
    public static function enmascarar(?string $key = null): string
    {
        $key ??= self::virtualKey();

        if ($key === '' || $key === null) {
            return '';
        }

        if (strlen($key) <= 12) {
            return str_repeat('•', strlen($key));
        }

        return substr($key, 0, 7) . '…' . substr($key, -5);
    }

    /**
     * Persiste cambios. Un valor `null` (o la key vacía) NO pisa lo existente.
     *
     * @param  array<string,mixed>  $cambios
     * @return list<string> claves efectivamente escritas
     */
    public static function guardar(array $cambios): array
    {
        $escritas = [];

        if (isset($cambios['gateway_url'])) {
            $url = trim((string) $cambios['gateway_url']);

            if ($url !== '' && preg_match('#^https?://#i', $url) === 1) {
                SystemSetting::set('grabacion.ia.gateway_url', rtrim($url, '/'));
                $escritas[] = 'gateway_url';
            }
        }

        // La key SOLO se re-escribe si el admin envió una nueva.
        if (! empty($cambios['virtual_key'])) {
            $nueva = trim((string) $cambios['virtual_key']);

            if ($nueva !== '' && ! str_contains($nueva, '…')) {
                SystemSetting::set('grabacion.ia.virtual_key', Crypt::encryptString($nueva));
                $escritas[] = 'virtual_key';
            }
        }

        foreach (['model_primary', 'model_fallback'] as $campo) {
            if (! empty($cambios[$campo])) {
                $v = trim((string) $cambios[$campo]);

                if ($v !== '') {
                    SystemSetting::set('grabacion.ia.' . $campo, $v);
                    $escritas[] = $campo;
                }
            }
        }

        if (isset($cambios['tiempo_max_seg'])) {
            SystemSetting::set('grabacion.ia.tiempo_max_seg', (string) max(5, (int) $cambios['tiempo_max_seg']));
            $escritas[] = 'tiempo_max_seg';
        }

        if (isset($cambios['ia_activa'])) {
            SystemSetting::set('grabacion.ia.ia_activa', $cambios['ia_activa'] ? '1' : '0');
            $escritas[] = 'ia_activa';
        }

        if (isset($cambios['tecnologias']) && is_array($cambios['tecnologias'])) {
            $orden = array_values(array_filter(
                array_map('strval', $cambios['tecnologias']),
                fn ($t) => in_array($t, ['html', 'playwright', 'selenium'], true)
            ));

            if ($orden !== []) {
                SystemSetting::set('grabacion.ia.tecnologias', json_encode(['orden' => $orden]));
                $escritas[] = 'tecnologias';
            }
        }

        foreach (['browser_cmd_playwright', 'browser_cmd_selenium'] as $campo) {
            if (array_key_exists($campo, $cambios)) {
                SystemSetting::set('grabacion.ia.' . $campo, trim((string) $cambios[$campo]));
                $escritas[] = $campo;
            }
        }

        if (isset($cambios['max_tokens_input'])) {
            SystemSetting::set('grabacion.ia.max_tokens_input', (string) max(2000, (int) $cambios['max_tokens_input']));
            $escritas[] = 'max_tokens_input';
        }

        if (isset($cambios['skill_umbral_fallos'])) {
            SystemSetting::set('grabacion.ia.skill_umbral_fallos', (string) max(1, (int) $cambios['skill_umbral_fallos']));
            $escritas[] = 'skill_umbral_fallos';
        }

        return $escritas;
    }

    /**
     * Shape para la UI: sin la key cruda.
     *
     * @return array<string,mixed>
     */
    public static function paraUI(): array
    {
        $actualizado = null;

        try {
            $max = DB::table('system_settings')
                ->where('key', 'like', 'grabacion.ia.%')
                ->max('updated_at');

            if ($max !== null && $max !== '') {
                $actualizado = Carbon::parse($max)->toIso8601String();
            }
        } catch (\Throwable) {
            // sin timestamp si falla la lectura; la config sigue funcionando
        }

        return [
            'gateway_url' => self::gatewayUrl(),
            'virtual_key_set' => self::virtualKey() !== '',
            'virtual_key_mascara' => self::enmascarar(),
            'model_primary' => self::modelPrimary(),
            'model_fallback' => self::modelFallback(),
            'tiempo_max_seg' => self::tiempoMaxSeg(),
            'ia_activa' => self::activa(),
            'tecnologias' => self::tecnologias(),
            'browser_cmd_playwright' => self::browserCommand('playwright'),
            'browser_cmd_selenium' => self::browserCommand('selenium'),
            'max_tokens_input' => self::maxTokensInput(),
            'skill_umbral_fallos' => self::umbralFallos(),
            'actualizado_at' => $actualizado,
        ];
    }
}
