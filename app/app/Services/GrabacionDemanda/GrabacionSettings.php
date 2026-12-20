<?php

namespace App\Services\GrabacionDemanda;

use App\Models\SystemSetting;

/**
 * Ajustes operativos del módulo con override por `system_settings`.
 *
 * El valor base vive en `config/grabacion.php` (se cambia con
 * `php artisan config:cache`). Este lector permite ajustar el módulo en
 * PRODUCCIÓN sin deploy: si el setting existe en `system_settings`, manda;
 * si no, se usa el de config.
 *
 * Reglas que se ajustan aquí:
 *  - `grabacion.link_days`        → vigencia de los enlaces (default 3)
 *  - `grabacion.pre_roll_minutes` → margen de encendido (default 5)
 *  - `grabacion.post_roll_minutes`→ margen de apagado (default 25)
 *  - `grabacion.max_temporales`   → tope de slots temporales (default 4)
 *  - `grabacion.auto_slot`        → aprovisionamiento automático (default 1)
 */
final class GrabacionSettings
{
    public static function linkDays(): int
    {
        $valor = SystemSetting::get('grabacion.link_days');

        return $valor !== null ? (int) $valor : (int) config('grabacion.link_validity_days', 3);
    }

    public static function preRollMinutos(): int
    {
        $valor = SystemSetting::get('grabacion.pre_roll_minutes');

        return $valor !== null ? (int) $valor : (int) config('grabacion.pre_roll_minutes', 5);
    }

    public static function postRollMinutos(): int
    {
        $valor = SystemSetting::get('grabacion.post_roll_minutes');

        return $valor !== null ? (int) $valor : (int) config('grabacion.post_roll_minutes', 25);
    }

    public static function maxTemporalesActivos(): int
    {
        $valor = SystemSetting::get('grabacion.max_temporales');

        return $valor !== null ? (int) $valor : (int) config('grabacion.pool.max_temporales_activos', 4);
    }

    public static function autoSlot(): bool
    {
        $valor = SystemSetting::get('grabacion.auto_slot');

        if ($valor === null) {
            return (bool) config('grabacion.pool.auto_provision', true);
        }

        return $valor === '1';
    }

    public static function todos(): array
    {
        return [
            'grabacion.link_days' => self::linkDays(),
            'grabacion.pre_roll_minutes' => self::preRollMinutos(),
            'grabacion.post_roll_minutes' => self::postRollMinutos(),
            'grabacion.max_temporales' => self::maxTemporalesActivos(),
            'grabacion.auto_slot' => self::autoSlot() ? '1' : '0',
        ];
    }
}
