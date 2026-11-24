<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserDevice extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['push_token', 'biometric_public_key'];

    protected function casts(): array
    {
        return ['is_trusted' => 'boolean', 'last_seen_at' => 'datetime', 'revoked_at' => 'datetime', 'biometric_enrolled_at' => 'datetime'];
    }

    /** Mobile devices are identified by an app-generated installation id, never by hardware identifiers. */
    public static function mobileFingerprint(string $installationId, int $userId): string
    {
        return hash('sha256', 'mobile|'.$installationId.'|'.$userId);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
