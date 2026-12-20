<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Share extends Model
{
    protected $fillable = ['file_id', 'path_snapshot', 'token', 'password_hash', 'expires_at', 'permissions', 'created_by'];

    /**
     * El hash de la contraseña nunca se serializa. Es la segunda barrera:
     * el serializador `ShareController::sharePayload()` ya lo excluye, pero
     * cualquier respuesta que devuelva el modelo crudo queda protegida aqui.
     */
    protected $hidden = ['password_hash'];

    protected $casts = ['expires_at' => 'datetime'];

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function accessLogs(): HasMany
    {
        return $this->hasMany(ShareAccessLog::class);
    }

    /**
     * Solicitud de backup que originó este enlace, si la hay.
     *
     * Los enlaces de backup los administra el submódulo de Mis Archivos: su
     * vigencia (2 días) y su alcance (solo lectura) son parte del contrato de
     * la solicitud, no una opción del propietario del enlace. Por eso el
     * módulo de compartidos se niega a editarlos o borrarlos: la vía es
     * revocar la solicitud.
     */
    public function backupRequest(): HasOne
    {
        return $this->hasOne(BackupRequest::class, 'share_id');
    }

    /**
     * Item de solicitud puntual que originó este enlace, si lo hay.
     *
     * En el flujo de TV y Radio cada archivo entregado lleva su propio
     * enlace, y ese enlace hereda la vigencia de la solicitud (3 días) en
     * lugar de la política general de compartidos. La vía para desactivarlo
     * es revocar la solicitud, no editar el enlace: por eso el módulo de
     * compartidos se niega a editarlo o borrarlo.
     */
    public function solicitudPuntualItem(): HasOne
    {
        return $this->hasOne(SolicitudPuntualItem::class, 'share_id');
    }

    /**
     * Solicitud puntual que originó este enlace, si lo hay.
     *
     * Es el caso del modo "día": un único enlace sobre la carpeta del día,
     * con la solicitud referenciada desde `solicitud_puntual.share_id`.
     */
    public function solicitudPuntual(): HasOne
    {
        return $this->hasOne(SolicitudPuntual::class, 'share_id');
    }

    /**
     * Ítem de grabación a demanda que originó este enlace, si lo hay.
     *
     * Mismo criterio que los enlaces de solicitud puntual y de backup: la
     * vigencia del enlace (3 días) es parte del contrato del flujo, no una
     * opción del propietario. La vía para desactivarlo es revocar la
     * solicitud, así que el módulo de compartidos no permite editarlo.
     */
    public function grabacionReservaItem(): HasOne
    {
        return $this->hasOne(GrabacionReservaItem::class, 'share_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at && $this->expires_at->isPast();
    }

    public static function generateToken(): string
    {
        return bin2hex(random_bytes(16));
    }
}