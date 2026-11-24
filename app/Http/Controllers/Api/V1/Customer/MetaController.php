<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Enums\TenantStatus;
use App\Http\Resources\Api\Present;
use App\Models\Tenant;
use App\Services\Payments\Simulation;
use App\Services\Tenancy\TenantSettings;
use App\Support\TenantContext;

/** Public app bootstrap data: the institution picker and the per-tenant app configuration. */
class MetaController extends ApiController
{
    /** Institution selector (same list as the public web landing page). */
    public function tenants()
    {
        $tenants = TenantContext::bypass(fn () => Tenant::where('status', TenantStatus::Active->value)->orderBy('name')->get());

        return $this->ok($tenants->map(fn ($t) => Present::tenant($t))->values());
    }

    /** App configuration: versions, maintenance, languages, policies. Tenant-specific when X-Tenant-Code is sent. */
    public function config()
    {
        $t = TenantContext::get();
        $tid = $t?->id;

        return $this->ok([
            'tenant' => $t ? Present::tenant($t, true) : null,
            'min_app_version' => TenantSettings::get('mobile', 'min_app_version', null, $tid),
            'latest_app_version' => TenantSettings::get('mobile', 'latest_app_version', null, $tid),
            'maintenance' => (bool) TenantSettings::get('mobile', 'maintenance', null, $tid),
            'maintenance_message' => TenantSettings::get('mobile', 'maintenance_message', null, $tid),
            'languages' => [['code' => 'en', 'name' => 'English', 'rtl' => false], ['code' => 'ur', 'name' => 'اردو', 'rtl' => true]],
            'password_min_length' => (int) TenantSettings::get('security', 'password_min_length', null, $tid),
            'otp_length' => 6,
            'otp_ttl_seconds' => (int) TenantSettings::get('security', 'otp_ttl_minutes', null, $tid) * 60,
            'pin_length' => ['min' => 4, 'max' => 6],
            'biometric_login_enabled' => (bool) TenantSettings::get('mobile', 'biometric_login_enabled', null, $tid),
            'complaint_resolution_days' => (int) TenantSettings::get('complaints', 'resolution_days', null, $tid),
            // Demo mode: every provider (NADRA, Raast, 1Bill, e-sign, SMS) is simulated and the app must say so.
            'demo_mode' => Simulation::enabled(),
            'demo_scenarios' => Simulation::enabled() ? ['payment' => config('integrations.payment_scenarios'), 'kyc' => config('integrations.kyc_scenarios')] : null,
        ]);
    }
}
