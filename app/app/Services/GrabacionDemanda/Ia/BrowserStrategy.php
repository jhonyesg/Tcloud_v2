<?php

namespace App\Services\GrabacionDemanda\Ia;

use Illuminate\Support\Facades\Log;

/**
 * Wrapper del sidecar del navegador headless (T4.2).
 *
 * Corre `python3 scripts/ia/renderizar_pagina.py {url} --espera-ms N` y
 * parsea el JSON que imprime. PHP-FPM corre como `www` (mismo usuario del
 * script), así que es un `exec()` directo, sin sudo y sin sudoers.
 *
 * Regla: si el runner no está disponible (falta python3, Playwright, Chrome
 * o el script) o falla, se SALTA la tecnología y se registra el motivo.
 * Nunca se lanza excepción hacia arriba: el extractor sigue con la siguiente
 * tecnología o responde `no_grabable`.
 */
class BrowserStrategy
{
    private const TIMEOUT_SEGUNDOS = 35;

    /**
     * @return array{ok:bool,html:string,encontre:list<string>,media:list<string>,media_status:array<string,int>,reproducido:bool,error:?string}
     */
    public function renderizar(string $url, string $tecnologia = 'playwright', int $esperaMs = 3000): array
    {
        if ($tecnologia !== 'playwright') {
            return $this->falla('tecnologia_sin_runner: ' . $tecnologia);
        }

        $comandoCustom = GrabacionIaSettings::browserCommand('playwright');
        $script = $comandoCustom !== ''
            ? $comandoCustom
            : $this->scriptEmbebido();

        if ($script === null) {
            return $this->falla('script_ausente');
        }

        $esquema = $this->comando($script, $url, $esperaMs);

        if ($esquema === null) {
            return $this->falla('shell_no_disponible');
        }

        $salida = [];

        @exec($esquema, $salida, $codigo);

        if ($salida === []) {
            return $this->falla('runner_sin_salida (codigo=' . $codigo . ')');
        }

        $json = LiteLLMClient::extraerJson(implode("\n", $salida));

        if ($json === null) {
            return $this->falla('runner_json_invalido');
        }

        $estado = (string) ($json['estado'] ?? 'error');

        if ($estado !== 'ok') {
            return $this->falla(mb_substr((string) ($json['error'] ?? 'error_desconocido'), 0, 300));
        }

        $encontre = [];

        foreach ((array) ($json['encontre'] ?? []) as $u) {
            if (is_string($u) && $u !== '') {
                $encontre[] = $u;
            }
        }

        $media = [];

        foreach ((array) ($json['media'] ?? []) as $u) {
            if (is_string($u) && $u !== '') {
                $media[] = $u;
            }
        }

        $mediaStatus = [];

        foreach ((array) ($json['media_status'] ?? []) as $u => $st) {
            if (is_string($u) && $u !== '' && is_numeric($st)) {
                $mediaStatus[$u] = (int) $st;
            }
        }

        return [
            'ok' => true,
            'html' => (string) ($json['html'] ?? ''),
            'encontre' => $encontre,
            'media' => $media,
            'media_status' => $mediaStatus,
            'reproducido' => (bool) ($json['reproducido'] ?? false),
            'error' => null,
        ];
    }

    /**
     * @return array{ok:bool,html:string,encontre:list<string>,media:list<string>,media_status:array<string,int>,reproducido:bool,error:?string}
     */
    private function falla(string $error): array
    {
        return [
            'ok' => false,
            'html' => '',
            'encontre' => [],
            'media' => [],
            'media_status' => [],
            'reproducido' => false,
            'error' => $error,
        ];
    }

    /**
     * Ruta absoluta del script embebido en el repo.
     */
    private function scriptEmbebido(): ?string
    {
        $candidato = base_path('scripts/ia/renderizar_pagina.py');

        return is_file($candidato) ? $candidato : null;
    }

    /**
     * Arma el comando con las URLs escapadas (shellescape).
     */
    private function comando(string $script, string $url, int $esperaMs): ?string
    {
        if (str_contains($script, ' ') && is_file($script) === false) {
            // Un comando custom del admin ("python3 /ruta/algo.py ...") se
            // toma como prefijo; la URL se le agrega al final.
            $prefijo = $script;
        } elseif (is_file($script)) {
            $prefijo = 'python3 ' . escapeshellarg($script);
        } else {
            return null;
        }

        $comando = $prefijo . ' ' . escapeshellarg($url) . ' --espera-ms ' . max(500, min(20000, $esperaMs));

        // timeout() de coreutils por seguridad: aunque el script ignore el
        // timeout interno, el proceso no puede quedarse colgado del FPM.
        return 'timeout ' . self::TIMEOUT_SEGUNDOS . 's ' . $comando . ' 2>/dev/null';
    }

    /**
     * Diagnóstico para la pestaña de configuración del admin.
     *
     * @return array{disponible:bool,script:?string,motivo:?string}
     */
    public function estado(): array
    {
        $script = $this->scriptEmbebido();

        if ($script === null) {
            return ['disponible' => false, 'script' => null, 'motivo' => 'script renderizar_pagina.py ausente'];
        }

        $salida = [];
        @exec('timeout 10s python3 -c "import playwright; print(\'ok\')" 2>/dev/null', $salida, $codigo);

        if ($codigo !== 0 || ($salida[0] ?? '') !== 'ok') {
            return ['disponible' => false, 'script' => $script, 'motivo' => 'Playwright no importa'];
        }

        @exec('test -x /usr/bin/google-chrome && echo ok', $salida2, $codigo2);

        if ($codigo2 !== 0) {
            return ['disponible' => false, 'script' => $script, 'motivo' => 'Chrome del sistema ausente'];
        }

        return ['disponible' => true, 'script' => $script, 'motivo' => null];
    }

    public function log(string $motivo, array $contexto = []): void
    {
        Log::warning('grabacion.ia.browser', ['motivo' => $motivo] + $contexto);
    }
}
