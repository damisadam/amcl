<?php

namespace App\Http\Middleware\Api;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Services\Tenancy\TenantSettings;
use App\Support\Correlation;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;

/**
 * Request context for the customer mobile API (every /api/v1 route):
 *  - correlation id (X-Correlation-Id, echoed back),
 *  - locale from Accept-Language (en|ur),
 *  - guest tenant entry from X-Tenant-Code: the institution the customer picked in the app. Like the web
 *    /t/{code} entry it is only a starting point for guest flows; authenticated requests always take the
 *    tenant from the token's user (AuthenticateApiToken) and the header must agree with it,
 *  - maintenance mode (503) and forced upgrade (426, X-App-Version below the tenant's minimum).
 */
class ApiContext
{
    public function handle(Request $request, Closure $next)
    {
        TenantContext::clear();
        $cid = $request->header('X-Correlation-Id');
        Correlation::set($cid && preg_match('/^[A-Za-z0-9-]{8,64}$/', $cid) ? $cid : null);

        $lang = strtolower(substr((string) $request->header('Accept-Language', 'en'), 0, 2));
        app()->setLocale(in_array($lang, ['en', 'ur'], true) ? $lang : 'en');

        $tenant = null;
        if ($code = $request->header('X-Tenant-Code')) {
            $tenant = preg_match('/^[a-z0-9-]{2,40}$/', $code) ? Tenant::where('code', $code)->first() : null;
            if (! $tenant || $tenant->status !== TenantStatus::Active) {
                return self::error('tenant_unavailable', __('This institution is currently unavailable.'), 404);
            }
            TenantContext::set($tenant);
        }

        if ($blocked = self::gate($request, $tenant?->id)) {
            return $blocked;
        }

        $response = $next($request);
        $response->headers->set('X-Correlation-Id', Correlation::id());
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /** Maintenance (503) and forced upgrade (426) for a tenant; also applied after authentication with the token's tenant. */
    public static function gate(Request $request, ?int $tid)
    {
        if ($request->routeIs('api.v1.config', 'api.v1.tenants')) {
            return null;
        }
        if (TenantSettings::get('mobile', 'maintenance', null, $tid)) {
            return self::error('maintenance', TenantSettings::get('mobile', 'maintenance_message', null, $tid) ?: __('The service is under maintenance. Please try again later.'), 503);
        }
        $version = (string) $request->header('X-App-Version', '');
        $min = (string) TenantSettings::get('mobile', 'min_app_version', null, $tid);
        if ($version !== '' && preg_match('/^\d+\.\d+\.\d+$/', $version) && version_compare($version, $min, '<')) {
            return self::error('upgrade_required', __('Please update the app to continue.'), 426);
        }

        return null;
    }

    public static function error(string $code, string $message, int $status, array $fields = [])
    {
        return response()->json(['error' => array_filter(['code' => $code, 'message' => $message, 'fields' => $fields ?: null,
            'correlation_id' => Correlation::id()])], $status);
    }
}
