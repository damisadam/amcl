<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A mobile API session (one access/refresh token pair). Identity infrastructure like the web session
 * store: looked up by token hash before any tenant context exists, so it is not tenant-scoped itself;
 * the tenant is taken from the session row and re-checked against the user.
 */
class ApiSession extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['access_hash', 'refresh_hash'];

    protected function casts(): array
    {
        return ['access_expires_at' => 'datetime', 'refresh_expires_at' => 'datetime', 'refreshed_at' => 'datetime',
            'revoked_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(UserDevice::class, 'user_device_id');
    }

    public function isLive(): bool
    {
        return ! $this->revoked_at && ! $this->refreshed_at;
    }
}
