<?php

namespace Tests\Feature\Api;

use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Helpers for the customer mobile API tests: device-bound login and authenticated JSON calls. */
abstract class CustomerApiTestCase extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected string $installation;

    protected ?string $access = null;

    protected ?string $refresh = null;

    protected ?Tenant $tenant = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installation = (string) Str::uuid();
    }

    protected function device(?string $installation = null): array
    {
        return ['installation_id' => $installation ?? $this->installation, 'name' => 'Pixel Test', 'platform' => 'android', 'app_version' => '1.0.0'];
    }

    protected function guest(string $method, string $uri, array $data = [], ?Tenant $tenant = null)
    {
        $tenant ??= $this->tenant;

        return $this->json($method, '/api/v1'.$uri, $data, array_filter(['X-Tenant-Code' => $tenant?->code, 'Accept-Language' => 'en']));
    }

    protected function api(string $method, string $uri, array $data = [], array $headers = [])
    {
        $r = $this->json($method, '/api/v1'.$uri, $data, array_merge(['Authorization' => 'Bearer '.$this->access, 'X-Device-Id' => $this->installation, 'Accept-Language' => 'en'], $headers));
        if ($this->tenant) {
            TenantContext::set($this->tenant); // the request cleared it; restore for assertions in the test body
        }

        return $r;
    }

    protected function money(string $method, string $uri, array $data, ?string $key = null)
    {
        return $this->api($method, $uri, $data, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    /** Full new-device login: password → device OTP (demo code) → tokens. */
    protected function login(User $user, string $password = 'Password@123'): array
    {
        $this->tenant = $user->tenant;
        $r = $this->guest('POST', '/auth/login', ['login' => $user->mobile, 'password' => $password, 'device' => $this->device()])->assertOk();
        if ($r->json('data.status') === 'device_verification_required') {
            $r = $this->guest('POST', '/auth/login/verify-device', ['challenge_token' => $r->json('data.challenge_token'), 'otp' => $r->json('data.demo_otp')])->assertOk();
        }
        $this->access = $r->json('data.access_token');
        $this->refresh = $r->json('data.refresh_token');
        TenantContext::set($this->tenant);

        return $r->json('data');
    }
}
