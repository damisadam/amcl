<?php

namespace App\Services\Identity;

use App\Exceptions\DomainException;
use App\Models\ApiSession;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Audit\Auditor;
use App\Services\Tenancy\TenantSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bearer tokens for the customer mobile API.
 *
 * - Tokens are 256-bit random values; only SHA-256 hashes are stored.
 * - Access tokens are short-lived (tenant setting mobile.access_token_minutes).
 * - Refresh tokens are single-use and rotate on every refresh. Presenting an already-used refresh
 *   token is treated as theft: every session in that token family is revoked and audited.
 * - Every session is bound to one registered device; a refresh must come from the same installation.
 */
class ApiTokenService
{
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return array{access_token:string, refresh_token:string, expires_in:int, token_type:string} */
    public function issue(User $user, UserDevice $device, ?string $family = null): array
    {
        $access = Str::random(64);
        $refresh = Str::random(64);
        $minutes = (int) TenantSettings::get('mobile', 'access_token_minutes', null, $user->tenant_id);
        $days = (int) TenantSettings::get('mobile', 'refresh_token_days', null, $user->tenant_id);

        ApiSession::create([
            'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'user_device_id' => $device->id,
            'family' => $family ?? (string) Str::uuid(),
            'access_hash' => self::hash($access), 'access_expires_at' => now()->addMinutes($minutes),
            'refresh_hash' => self::hash($refresh), 'refresh_expires_at' => now()->addDays($days),
            'ip' => request()->ip(), 'last_used_at' => now(),
        ]);

        return ['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => $minutes * 60, 'token_type' => 'Bearer'];
    }

    /** Resolve a live, unexpired access token. Returns null for anything else (the caller answers 401). */
    public function resolveAccess(string $token): ?ApiSession
    {
        $s = ApiSession::with('device')->where('access_hash', self::hash($token))->first();
        if (! $s || ! $s->isLive() || $s->access_expires_at->isPast()) {
            return null;
        }
        if ($s->device?->revoked_at) {
            return null;
        }
        if (! $s->last_used_at || $s->last_used_at->lt(now()->subMinute())) {
            $s->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $s;
    }

    /**
     * Exchange a refresh token for a new pair (rotation). The device installation id must match the
     * device the session was issued to.
     *
     * @return array{0: ApiSession, 1: array}
     */
    public function refresh(string $refreshToken, string $installationId): array
    {
        $invalid = fn () => new DomainException(__('Your session has expired. Please sign in again.'));
        $result = DB::transaction(function () use ($refreshToken, $installationId) {
            $s = ApiSession::with(['user', 'device'])->where('refresh_hash', self::hash($refreshToken))->lockForUpdate()->first();
            if (! $s) {
                return null;
            }
            if ($s->refreshed_at) {
                return ['reuse', $s];
            }
            if ($s->revoked_at || $s->refresh_expires_at->isPast() || ! $s->device || $s->device->revoked_at
                || ! hash_equals($s->device->fingerprint, UserDevice::mobileFingerprint($installationId, $s->user_id))) {
                return null;
            }
            $s->forceFill(['refreshed_at' => now()])->save();

            return ['ok', $s, $this->issue($s->user, $s->device, $s->family)];
        });
        if (! $result) {
            throw $invalid();
        }
        if ($result[0] === 'reuse') {
            // Reuse of a rotated refresh token: assume it leaked and kill the whole family. Committed outside
            // the transaction above so the revocation is not rolled back by the error that follows.
            $s = $result[1];
            $this->revokeFamily($s->family, 'refresh_token_reuse');
            Auditor::record('auth.api_refresh_reuse_detected', $s->user, [], ['session' => $s->id], tenantId: $s->tenant_id);
            throw $invalid();
        }

        return [$result[1], $result[2]];
    }

    public function revoke(ApiSession $s, string $reason): void
    {
        $this->revokeFamily($s->family, $reason);
    }

    public function revokeFamily(string $family, string $reason): void
    {
        ApiSession::where('family', $family)->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
    }

    public function revokeDevice(UserDevice $device, string $reason): void
    {
        ApiSession::where('user_device_id', $device->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
    }

    /** Revoke every API session of a user, optionally keeping one family (the caller's own session). */
    public function revokeUser(User $user, string $reason, ?string $exceptFamily = null): void
    {
        ApiSession::where('user_id', $user->id)->whereNull('revoked_at')
            ->when($exceptFamily, fn ($q) => $q->where('family', '!=', $exceptFamily))
            ->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
    }
}
