<?php

namespace App\Http\Middleware;

use App\Models\Soporte\TkClientUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate del módulo de soporte.
 *
 * REGLA: la existencia de una fila `tk_client_user(enabled=true)` ES el
 * acceso. No hay un flag separado en `users` que pueda desincronizarse.
 *
 * DIFERENCIA DELIBERADA CON `EnsureMisAvisosEnabled`:
 *  - Mis Avisos NO tiene bypass de admin: `santiago` (admin con
 *    `user_alerts_inteligentes.enabled=0`) hoy recibe 403 y nadie lo nota
 *    hasta que lo reporta.
 *  - Soporte SÍ tiene bypass de admin: un administrador siempre entra, porque
 *    necesita el panel de asignaciones y el estado de sincronización para
 *    poder configurar el módulo de los demás.
 *
 * Ese bypass NO se hereda al cliente: un `role='user'` sin fila habilitada
 * recibe 403 y su sidebar no renderiza la entrada.
 */
class EnsureSoporteEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $userId = Session::get('user_id');

        if (!$userId) {
            return $this->deny($request, 'Sesión no válida.');
        }

        // Bypass de admin (deliberado, ver docblock).
        if (Session::get('user_role') === 'admin') {
            return $next($request);
        }

        $enabled = TkClientUser::query()
            ->where('user_id', (int) $userId)
            ->where('enabled', true)
            ->exists();

        if (!$enabled) {
            return $this->deny($request, 'No tienes acceso al módulo de soporte.');
        }

        return $next($request);
    }

    private function deny(Request $request, string $message): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['error' => $message], 403);
        }

        abort(403, $message);
    }
}
