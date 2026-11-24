<?php

namespace App\Http\Middleware\Api;

use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Identity\ApiTokenService;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Authenticates a customer mobile API request:
 *  Authorization: Bearer <access token>  +  X-Device-Id: <app installation id>
 * The token must be live, its device not revoked, and the installation id must match the device the
 * token was issued to (a copied token is useless on another installation). Tenant context is set from
 * the user's tenant only; a conflicting X-Tenant-Code header is rejected.
 */
class AuthenticateApiToken
{
    public function __construct(private ApiTokenService $tokens) {}

    public function handle(Request $request, Closure $next)
    {
        $unauth = fn () => ApiContext::error('unauthenticated', __('Your session has expired. Please sign in again.'), 401);
        $token = $request->bearerToken();
        $installation = (string) $request->header('X-Device-Id', '');
        if (! $token || ! preg_match('/^[A-Za-z0-9-]{16,64}$/', $installation)) {
            return $unauth();
        }
        $session = $this->tokens->resolveAccess($token);
        if (! $session || ! $session->device || ! hash_equals($session->device->fingerprint, UserDevice::mobileFingerprint($installation, $session->user_id))) {
            return $unauth();
        }
        $header = TenantContext::get();
        if ($header && (int) $header->id !== (int) $session->tenant_id) {
            return $unauth();
        }
        $tenant = Tenant::find($session->tenant_id);
        if (! $tenant || $tenant->status !== TenantStatus::Active) {
            $this->tokens->revoke($session, 'tenant_unavailable');

            return ApiContext::error('tenant_unavailable', __('This institution is currently unavailable.'), 403);
        }
        TenantContext::set($tenant);
        if ($blocked = ApiContext::gate($request, $tenant->id)) {
            return $blocked;
        }
        $user = User::find($session->user_id); // tenant-scoped by the context set above
        if (! $user || ! $user->isCustomer() || ! $user->customer_id || (int) $user->tenant_id !== (int) $tenant->id) {
            return $unauth();
        }
        if ($user->status !== UserStatus::Active) {
            $this->tokens->revoke($session, 'user_'.$user->status->value);

            return ApiContext::error('account_unavailable', __('Your account is :s. Please contact support.', ['s' => strtolower($user->status->label())]), 403);
        }
        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('api_session', $session);
        if ($user->locale && ! $request->hasHeader('Accept-Language')) {
            app()->setLocale($user->locale);
        }

        return $next($request);
    }
}
