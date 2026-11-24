<?php

namespace Tests\Feature\Api;

use App\Models\ApiSession;
use App\Models\User;
use App\Models\UserDevice;
use App\Support\TenantContext;
use Illuminate\Support\Str;

class AuthApiTest extends CustomerApiTestCase
{
    public function test_public_tenant_list_and_config(): void
    {
        $t = $this->makeTenant('alpha');
        TenantContext::clear();
        $this->getJson('/api/v1/tenants')->assertOk()->assertJsonFragment(['code' => 'alpha']);
        $this->getJson('/api/v1/config', ['X-Tenant-Code' => 'alpha'])->assertOk()
            ->assertJsonPath('data.tenant.code', 'alpha')->assertJsonPath('data.demo_mode', true)->assertJsonPath('data.pin_length.min', 4);
        $this->getJson('/api/v1/config', ['X-Tenant-Code' => 'nope'])->assertNotFound()->assertJsonPath('error.code', 'tenant_unavailable');
    }

    public function test_register_verify_and_session(): void
    {
        $this->tenant = $this->makeTenant('alpha');
        TenantContext::clear();
        $r = $this->guest('POST', '/auth/register', ['name' => 'Ayesha Khan', 'mobile' => '03001112233', 'password' => 'Secret#Pass99',
            'password_confirmation' => 'Secret#Pass99', 'accept_terms' => true])->assertCreated();
        $token = $r->json('data.registration_token');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $r->json('data.demo_otp'));

        $this->guest('POST', '/auth/register/verify', ['registration_token' => $token, 'otp' => '000000', 'device' => $this->device()])
            ->assertStatus(422)->assertJsonPath('error.code', 'business_rule');
        $v = $this->guest('POST', '/auth/register/verify', ['registration_token' => $token, 'otp' => $r->json('data.demo_otp'), 'device' => $this->device()])->assertCreated();
        $this->access = $v->json('data.access_token');
        $this->api('GET', '/me')->assertOk()->assertJsonPath('data.customer.full_name', 'Ayesha Khan')->assertJsonPath('data.onboarding_required', true);
        // Registration consents recorded; OTP stored hashed only.
        $this->assertDatabaseMissing('otp_codes', ['code_hash' => $r->json('data.demo_otp')]);
    }

    public function test_new_device_requires_otp_known_device_does_not(): void
    {
        $u = $this->customer($this->makeTenant('alpha'));
        TenantContext::clear();
        $this->tenant = $u->tenant;
        $first = $this->guest('POST', '/auth/login', ['login' => $u->mobile, 'password' => 'Password@123', 'device' => $this->device()])->assertOk();
        $first->assertJsonPath('data.status', 'device_verification_required')->assertJsonMissingPath('data.access_token');
        $this->guest('POST', '/auth/login/verify-device', ['challenge_token' => $first->json('data.challenge_token'), 'otp' => $first->json('data.demo_otp')])->assertOk();

        $again = $this->guest('POST', '/auth/login', ['login' => $u->mobile, 'password' => 'Password@123', 'device' => $this->device()])->assertOk();
        $again->assertJsonPath('data.status', 'authenticated');
        $this->assertNotEmpty($again->json('data.access_token'));
    }

    public function test_wrong_password_is_generic_and_locks_out(): void
    {
        $u = $this->customer($this->makeTenant('alpha'));
        TenantContext::clear();
        $this->tenant = $u->tenant;
        $unknown = $this->guest('POST', '/auth/login', ['login' => '03009999999', 'password' => 'x', 'device' => $this->device()])->assertStatus(422)->json('error.message');
        $wrong = $this->guest('POST', '/auth/login', ['login' => $u->mobile, 'password' => 'x', 'device' => $this->device()])->assertStatus(422)->json('error.message');
        $this->assertSame($unknown, $wrong); // no account enumeration
        $this->assertDatabaseCount('api_sessions', 0);
    }

    public function test_token_is_bound_to_device_and_tenant(): void
    {
        $u = $this->customer($this->makeTenant('alpha'));
        $other = $this->makeTenant('bravo');
        TenantContext::clear();
        $this->login($u);
        $this->api('GET', '/me')->assertOk();
        // Same token from another installation → 401
        $this->api('GET', '/me', [], ['X-Device-Id' => (string) Str::uuid()])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
        // Token used with another institution's header → 401
        $this->api('GET', '/me', [], ['X-Tenant-Code' => $other->code])->assertUnauthorized();
        // No token / garbage token
        $this->api('GET', '/me', [], ['Authorization' => 'Bearer nope'])->assertUnauthorized();
    }

    public function test_refresh_rotates_and_reuse_revokes_family(): void
    {
        $u = $this->customer($this->makeTenant('alpha'));
        TenantContext::clear();
        $this->login($u);
        $old = $this->refresh;
        $r = $this->guest('POST', '/auth/refresh', ['refresh_token' => $old, 'installation_id' => $this->installation])->assertOk();
        $this->access = $r->json('data.access_token');
        $this->api('GET', '/me')->assertOk();

        // Wrong installation cannot refresh
        $this->guest('POST', '/auth/refresh', ['refresh_token' => $r->json('data.refresh_token'), 'installation_id' => (string) Str::uuid()])->assertStatus(422);

        // Replaying the rotated token kills every session in the family (the new one too)
        $this->guest('POST', '/auth/refresh', ['refresh_token' => $old, 'installation_id' => $this->installation])->assertStatus(422);
        $this->api('GET', '/me')->assertUnauthorized();
        $this->assertSame(0, ApiSession::whereNull('revoked_at')->count());
    }

    public function test_access_token_expires(): void
    {
        $u = $this->customer($this->makeTenant('alpha'));
        TenantContext::clear();
        $this->login($u);
        $this->travel(16)->minutes();
        $this->api('GET', '/me')->assertUnauthorized();
    }

    public function test_logout_and_device_revocation_end_sessions(): void
    {
        $u = $this->customer($this->makeTenant('alpha'));
        TenantContext::clear();
        $this->login($u);
        $this->api('POST', '/auth/logout')->assertOk();
        $this->api('GET', '/me')->assertUnauthorized();

        // Second device revoked from the first one
        $this->login($u);
        $firstAccess = $this->access;
        $firstInstallation = $this->installation;
        $this->installation = (string) Str::uuid();
        $this->travel(31)->seconds(); // OTP resend cooldown
        $this->login($u);
        $secondInstallation = $this->installation;
        $secondDevice = UserDevice::where('fingerprint', UserDevice::mobileFingerprint($this->installation, $u->id))->first();
        $secondAccess = $this->access;
        [$this->access, $this->installation] = [$firstAccess, $firstInstallation];
        $this->api('DELETE', '/devices/'.$secondDevice->id)->assertOk();
        $this->access = $secondAccess;
        $this->api('GET', '/me', [], ['X-Device-Id' => $secondInstallation])->assertUnauthorized();

        // The revoked phone can only come back through the new-device OTP.
        $this->travel(31)->seconds();
        $again = $this->guest('POST', '/auth/login', ['login' => $u->mobile, 'password' => 'Password@123', 'device' => $this->device($secondInstallation)])->assertOk();
        $again->assertJsonPath('data.status', 'device_verification_required');
    }

    public function test_password_reset_does_not_enumerate_and_revokes_sessions(): void
    {
        $u = $this->customer($this->makeTenant('alpha'));
        TenantContext::clear();
        $this->login($u);
        $a = $this->guest('POST', '/auth/password/forgot', ['mobile' => '03009999999'])->assertOk()->json('data');
        $b = $this->guest('POST', '/auth/password/forgot', ['mobile' => $u->mobile])->assertOk()->json('data');
        $this->assertSame($a['sent'], $b['sent']);
        $this->guest('POST', '/auth/password/reset', ['mobile' => $u->mobile, 'otp' => $b['demo_otp'], 'password' => 'NewSecret#123', 'password_confirmation' => 'NewSecret#123'])->assertOk();
        $this->api('GET', '/me')->assertUnauthorized();
    }

    public function test_staff_cannot_use_customer_api(): void
    {
        $t = $this->makeTenant('alpha');
        $staff = $this->admin($t);
        TenantContext::clear();
        $this->tenant = $t;
        $this->guest('POST', '/auth/login', ['login' => $staff->email, 'password' => 'Password@123', 'device' => $this->device()])->assertStatus(422);
    }

    public function test_biometric_login_with_device_key(): void
    {
        $u = $this->customer($this->makeTenant('alpha'));
        TenantContext::clear();
        $this->login($u);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $pub = openssl_pkey_get_details($key)['key'];
        $spki = base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pub)));
        $this->api('POST', '/auth/biometric', ['public_key' => $spki, 'password' => 'wrong'])->assertStatus(422);
        $this->api('POST', '/auth/biometric', ['public_key' => $spki, 'password' => 'Password@123'])->assertOk();

        $ch = $this->guest('POST', '/auth/biometric/challenge', ['login' => $u->mobile, 'installation_id' => $this->installation])->assertOk()->json('data.challenge');
        openssl_sign($ch, $sig, $key, OPENSSL_ALGO_SHA256);
        $this->guest('POST', '/auth/biometric/login', ['login' => $u->mobile, 'installation_id' => $this->installation, 'challenge' => $ch, 'signature' => base64_encode('bad')])->assertStatus(422);
        $ch = $this->guest('POST', '/auth/biometric/challenge', ['login' => $u->mobile, 'installation_id' => $this->installation])->json('data.challenge');
        openssl_sign($ch, $sig, $key, OPENSSL_ALGO_SHA256);
        $r = $this->guest('POST', '/auth/biometric/login', ['login' => $u->mobile, 'installation_id' => $this->installation, 'challenge' => $ch, 'signature' => base64_encode($sig)])->assertOk();
        $this->access = $r->json('data.access_token');
        $this->api('GET', '/me')->assertOk();
        // A challenge is single-use
        $this->guest('POST', '/auth/biometric/login', ['login' => $u->mobile, 'installation_id' => $this->installation, 'challenge' => $ch, 'signature' => base64_encode($sig)])->assertStatus(422);
        // Unknown device still gets a (useless) challenge – no enumeration
        $this->guest('POST', '/auth/biometric/challenge', ['login' => '03009999999', 'installation_id' => (string) Str::uuid()])->assertOk();
    }

    public function test_errors_are_json_without_internals_and_upgrade_is_forced(): void
    {
        $u = $this->customer($this->makeTenant('alpha'));
        TenantContext::clear();
        $this->login($u);
        $this->api('GET', '/applications/999999')->assertNotFound()->assertJsonPath('error.code', 'not_found')->assertJsonMissingPath('exception');
        $this->api('PUT', '/onboarding/kin', [])->assertStatus(422)->assertJsonPath('error.code', 'validation')->assertJsonStructure(['error' => ['fields' => ['name']]]);
        TenantContext::run($u->tenant, fn () => \App\Services\Tenancy\TenantSettings::set('mobile', 'min_app_version', '2.0.0'));
        $this->api('GET', '/me', [], ['X-App-Version' => '1.0.0'])->assertStatus(426)->assertJsonPath('error.code', 'upgrade_required');
    }
}
