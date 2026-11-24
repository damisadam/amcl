<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Exceptions\DomainException;
use App\Http\Resources\Api\Present;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Audit\Auditor;
use App\Services\Identity\ApiTokenService;
use App\Services\Identity\AuthService;
use App\Services\Identity\OtpService;
use App\Services\Kyc\OnboardingService;
use App\Services\Notifications\Notifier;
use App\Services\Tenancy\TenantSettings;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Customer authentication for the mobile app (docs/modules/customer-api.md §Auth).
 *
 * Guest endpoints need X-Tenant-Code (the institution chosen in the app). Sessions are bound to a
 * device record keyed by the app's installation id. A device the customer has not verified before
 * needs a one-time code sent to the registered mobile before tokens are issued (new-device check).
 * OTP values are never logged; in demo mode they are returned as demo_otp for the labelled
 * "Simulated SMS" box, exactly like the web portal.
 */
class AuthController extends ApiController
{
    public function __construct(private ApiTokenService $tokens, private OtpService $otp) {}

    private function tenant()
    {
        return TenantContext::get() ?? abort(400, __('Choose your institution first.'));
    }

    private function deviceRules(): array
    {
        return [
            'device' => 'required|array',
            'device.installation_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{16,64}$/'],
            'device.name' => 'nullable|string|max:80',
            'device.platform' => 'required|in:android,ios',
            'device.app_version' => ['nullable', 'regex:/^\d+\.\d+\.\d+$/'],
        ];
    }

    private function device(User $user, array $d): UserDevice
    {
        $device = UserDevice::firstOrNew(['user_id' => $user->id, 'fingerprint' => UserDevice::mobileFingerprint($d['installation_id'], $user->id)]);
        $device->fill(['tenant_id' => $user->tenant_id, 'label' => trim(($d['name'] ?? '') ?: ucfirst($d['platform']).' device').' (app)',
            'platform' => $d['platform'], 'app_version' => $d['app_version'] ?? null, 'user_agent' => substr((string) request()->userAgent(), 0, 500),
            'ip' => request()->ip(), 'last_seen_at' => now()])->save();

        return $device;
    }

    private function sessionPayload(User $user, UserDevice $device): array
    {
        return $this->tokens->issue($user, $device) + ['user' => ['id' => $user->id, 'name' => $user->name, 'locale' => $user->locale,
            'mobile_verified' => (bool) $user->mobile_verified_at], 'tenant' => Present::tenant($user->tenant, true)];
    }

    private function demoOtp(?string $code): array
    {
        return config('integrations.demo_mode') && $code ? ['demo_otp' => $code] : [];
    }

    // ------------------------------------------------------------------ registration

    public function register(Request $request, OnboardingService $onboarding)
    {
        $tenant = $this->tenant();
        $data = $request->validate([
            'name' => 'required|string|min:3|max:100',
            'mobile' => ['required', 'regex:/^(\+92|92|0)3\d{9}$/'],
            'email' => 'nullable|email|max:150',
            'password' => AuthService::passwordRules($tenant->id),
            'accept_terms' => 'accepted',
        ], ['mobile.regex' => __('Enter a valid Pakistani mobile number, e.g. 03001234567.')]);

        $user = $onboarding->register($tenant, ['name' => $data['name'], 'mobile' => $data['mobile'], 'email' => $data['email'] ?? null,
            'password' => $data['password'], 'locale' => app()->getLocale()]);
        $onboarding->recordConsents($user->customer, ['terms_of_use' => true, 'privacy_policy' => true], app()->getLocale(), $request->ip(), $request->userAgent());
        $code = $this->otp->issue($user->mobile, 'registration');

        return $this->ok(['registration_token' => Crypt::encryptString(json_encode(['uid' => $user->id, 't' => $tenant->id, 'exp' => now()->addMinutes(30)->timestamp])),
            'mobile' => $user->mobile, 'otp_ttl_seconds' => (int) TenantSettings::get('security', 'otp_ttl_minutes') * 60, 'resend_after_seconds' => 30] + $this->demoOtp($code), 201);
    }

    private function registrant(string $token): User
    {
        try {
            $p = json_decode(Crypt::decryptString($token), true);
        } catch (\Throwable) {
            $p = null;
        }
        if (! $p || ($p['exp'] ?? 0) < time() || (int) ($p['t'] ?? 0) !== (int) $this->tenant()->id) {
            throw new DomainException(__('Your registration session expired. Please start again.'));
        }

        return User::where('type', 'customer')->findOrFail($p['uid']);
    }

    public function resendRegistrationOtp(Request $request)
    {
        $request->validate(['registration_token' => 'required|string']);
        $user = $this->registrant($request->input('registration_token'));
        if ($user->mobile_verified_at) {
            throw new DomainException(__('Your mobile number is already verified. Please sign in.'));
        }

        return $this->ok(['resend_after_seconds' => 30] + $this->demoOtp($this->otp->issue($user->mobile, 'registration')));
    }

    public function verifyRegistration(Request $request, OnboardingService $onboarding)
    {
        $request->validate(['registration_token' => 'required|string', 'otp' => 'required|digits:6'] + $this->deviceRules());
        $user = $this->registrant($request->input('registration_token'));
        if (! $user->mobile_verified_at) {
            $this->otp->verify($user->mobile, 'registration', $request->input('otp'));
            $onboarding->markMobileVerified($user);
        }
        $device = $this->device($user, $request->input('device'));
        $device->forceFill(['is_trusted' => true])->save();
        Auditor::record('auth.api_login', $user, [], ['device' => $device->label, 'via' => 'registration']);

        return $this->ok($this->sessionPayload($user, $device), 201);
    }

    // ------------------------------------------------------------------ login

    public function login(Request $request, AuthService $auth)
    {
        $tenant = $this->tenant();
        $request->validate(['login' => 'required|string|max:100', 'password' => 'required|string|max:200'] + $this->deviceRules());
        $user = $auth->verifyCredentials($tenant, $request->input('login'), $request->input('password'), ['customer']);
        $device = $this->device($user, $request->input('device'));
        if ($device->revoked_at) {
            // A device signed out from another device must prove possession of the mobile again (OTP below).
            $device->forceFill(['is_trusted' => false])->save();
        }

        if (! $device->is_trusted) {
            // New device: prove possession of the registered mobile before any token is issued.
            $code = $this->otp->issue($user->mobile, 'device_verify');

            return $this->ok(['status' => 'device_verification_required', 'challenge_token' => Crypt::encryptString(json_encode([
                'uid' => $user->id, 'd' => $device->id, 't' => $tenant->id, 'exp' => now()->addMinutes(10)->timestamp])),
                'mobile_masked' => substr($user->mobile, 0, 4).'*****'.substr($user->mobile, -2)] + $this->demoOtp($code));
        }

        Auditor::record('auth.api_login', $user, [], ['device' => $device->label]);

        return $this->ok(['status' => 'authenticated'] + $this->sessionPayload($user, $device));
    }

    public function verifyDevice(Request $request, Notifier $notifier)
    {
        $request->validate(['challenge_token' => 'required|string', 'otp' => 'required|digits:6']);
        try {
            $p = json_decode(Crypt::decryptString($request->input('challenge_token')), true);
        } catch (\Throwable) {
            $p = null;
        }
        if (! $p || ($p['exp'] ?? 0) < time() || (int) ($p['t'] ?? 0) !== (int) $this->tenant()->id) {
            throw new DomainException(__('Your sign-in session expired. Please sign in again.'));
        }
        $user = User::where('type', 'customer')->findOrFail($p['uid']);
        $device = UserDevice::where('user_id', $user->id)->findOrFail($p['d']);
        $this->otp->verify($user->mobile, 'device_verify', $request->input('otp'));
        $device->forceFill(['is_trusted' => true, 'revoked_at' => null, 'last_seen_at' => now()])->save();
        Auditor::record('auth.api_device_verified', $user, [], ['device' => $device->label]);
        if ($user->customer) {
            $notifier->toCustomer($user->customer, 'security_new_device', ['title' => __('New device signed in'),
                'body' => __('Your account was accessed from :d. If this was not you, contact us immediately.', ['d' => $device->label])]);
        }

        return $this->ok(['status' => 'authenticated'] + $this->sessionPayload($user, $device));
    }

    public function resendDeviceOtp(Request $request)
    {
        $request->validate(['challenge_token' => 'required|string']);
        try {
            $p = json_decode(Crypt::decryptString($request->input('challenge_token')), true);
        } catch (\Throwable) {
            $p = null;
        }
        if (! $p || ($p['exp'] ?? 0) < time()) {
            throw new DomainException(__('Your sign-in session expired. Please sign in again.'));
        }
        $user = User::where('type', 'customer')->findOrFail($p['uid']);

        return $this->ok(['resend_after_seconds' => 30] + $this->demoOtp($this->otp->issue($user->mobile, 'device_verify')));
    }

    public function refresh(Request $request)
    {
        $request->validate(['refresh_token' => 'required|string|max:128', 'installation_id' => ['required', 'regex:/^[A-Za-z0-9-]{16,64}$/']]);
        [$old, $tokens] = $this->tokens->refresh($request->input('refresh_token'), $request->input('installation_id'));

        return $this->ok($tokens);
    }

    public function logout(Request $request)
    {
        $s = $request->attributes->get('api_session');
        $this->tokens->revoke($s, 'logout');
        Auditor::record('auth.api_logout', $this->user());

        return $this->ok(['signed_out' => true]);
    }

    // ------------------------------------------------------------------ password reset (same anti-enumeration as web)

    public function forgotPassword(Request $request)
    {
        $tenant = $this->tenant();
        $request->validate(['mobile' => ['required', 'regex:/^(\+92|92|0)3\d{9}$/']]);
        $mobile = OnboardingService::normaliseMobile($request->input('mobile'));
        $user = User::where('tenant_id', $tenant->id)->where('type', 'customer')->where('mobile', $mobile)->first();
        $code = $user ? $this->otp->issue($mobile, 'password_reset') : null;

        return $this->ok(['sent' => true, 'resend_after_seconds' => 30] + $this->demoOtp($code));
    }

    public function resetPassword(Request $request)
    {
        $tenant = $this->tenant();
        $request->validate(['mobile' => 'required|string', 'otp' => 'required|digits:6', 'password' => AuthService::passwordRules($tenant->id)]);
        $mobile = OnboardingService::normaliseMobile($request->input('mobile'));
        $user = User::where('tenant_id', $tenant->id)->where('type', 'customer')->where('mobile', $mobile)->first();
        if (! $user) {
            throw new DomainException(__('Incorrect code.'));
        }
        $this->otp->verify($mobile, 'password_reset', $request->input('otp'));
        $user->forceFill(['password' => $request->input('password'), 'password_changed_at' => now(), 'failed_login_attempts' => 0, 'locked_until' => null])->save();
        $this->tokens->revokeUser($user, 'password_reset');
        Auditor::record('auth.password_reset', $user, tenantId: $tenant->id);

        return $this->ok(['reset' => true]);
    }

    // ------------------------------------------------------------------ biometric login (device-bound key pair)

    /**
     * Enrol the current device for biometric sign-in. The app creates a key pair inside the Android
     * Keystore / iOS Secure Enclave (unlocked only by the OS biometric prompt) and sends the PUBLIC key.
     * Requires the account password (re-authentication). Biometric sign-in never authorises payments:
     * money actions always need the wallet PIN.
     */
    public function enrollBiometric(Request $request, AuthService $auth)
    {
        $request->validate(['public_key' => 'required|string|max:2000', 'password' => 'required|string|max:200']);
        if (! TenantSettings::get('mobile', 'biometric_login_enabled')) {
            throw new DomainException(__('Biometric sign-in is not available at this institution.'));
        }
        $user = $this->user();
        if (! \Illuminate\Support\Facades\Hash::check($request->input('password'), $user->password)) {
            throw new DomainException(__('Your password is incorrect.'));
        }
        $pem = self::publicKeyPem($request->input('public_key'));
        if (! $pem) {
            throw new DomainException(__('The device key could not be read. Please try again.'));
        }
        $device = $request->attributes->get('api_session')->device;
        $device->forceFill(['biometric_public_key' => $pem, 'biometric_enrolled_at' => now()])->save();
        Auditor::record('auth.biometric_enrolled', $user, [], ['device' => $device->label]);

        return $this->ok(['enrolled' => true]);
    }

    public function disableBiometric(Request $request)
    {
        $device = $request->attributes->get('api_session')->device;
        $device->forceFill(['biometric_public_key' => null, 'biometric_enrolled_at' => null])->save();
        Auditor::record('auth.biometric_disabled', $this->user(), [], ['device' => $device->label]);

        return $this->ok(['enrolled' => false]);
    }

    private function biometricDevice(Request $request): ?UserDevice
    {
        $mobile = OnboardingService::normaliseMobile((string) $request->input('login'));
        $user = User::where('tenant_id', $this->tenant()->id)->where('type', 'customer')->where('mobile', $mobile)->first();
        if (! $user || $user->status->value !== 'active') {
            return null;
        }
        $d = UserDevice::where('user_id', $user->id)->where('fingerprint', UserDevice::mobileFingerprint($request->input('installation_id'), $user->id))->first();

        return $d && $d->is_trusted && ! $d->revoked_at && $d->biometric_public_key ? $d : null;
    }

    public function biometricChallenge(Request $request)
    {
        $request->validate(['login' => 'required|string|max:20', 'installation_id' => ['required', 'regex:/^[A-Za-z0-9-]{16,64}$/']]);
        $challenge = bin2hex(random_bytes(32));
        // Always answer with a challenge (no account/device enumeration); only a real enrolled device can use it.
        if ($d = $this->biometricDevice($request)) {
            Cache::put('api-bio:'.$d->id, $challenge, now()->addMinutes(2));
        }

        return $this->ok(['challenge' => $challenge, 'expires_in' => 120]);
    }

    public function biometricLogin(Request $request)
    {
        $request->validate(['login' => 'required|string|max:20', 'installation_id' => ['required', 'regex:/^[A-Za-z0-9-]{16,64}$/'],
            'challenge' => 'required|string|size:64', 'signature' => 'required|string|max:2000', 'app_version' => ['nullable', 'regex:/^\d+\.\d+\.\d+$/']]);
        $key = 'api-bio-fail:'.$request->input('installation_id');
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new DomainException(__('Too many attempts. Sign in with your password.'));
        }
        $d = $this->biometricDevice($request);
        $expected = $d ? Cache::pull('api-bio:'.$d->id) : null;
        $sig = base64_decode((string) $request->input('signature'), true);
        $valid = $d && $expected && hash_equals($expected, $request->input('challenge')) && $sig !== false
            && openssl_verify($expected, $sig, $d->biometric_public_key, OPENSSL_ALGO_SHA256) === 1;
        if (! $valid) {
            RateLimiter::hit($key, 900);
            throw new DomainException(__('Biometric sign-in failed. Sign in with your password.'));
        }
        RateLimiter::clear($key);
        $user = $d->user;
        $d->forceFill(['last_seen_at' => now(), 'ip' => $request->ip(), 'app_version' => $request->input('app_version') ?? $d->app_version])->save();
        Auditor::record('auth.api_login', $user, [], ['device' => $d->label, 'via' => 'biometric']);

        return $this->ok(['status' => 'authenticated'] + $this->sessionPayload($user, $d));
    }

    /** Accepts a base64 SubjectPublicKeyInfo (Android) or PKCS#1 RSA key (iOS) or a PEM; returns a PEM openssl can use. */
    public static function publicKeyPem(string $key): ?string
    {
        $key = trim($key);
        if (str_starts_with($key, '-----BEGIN')) {
            return openssl_pkey_get_public($key) ? $key : null;
        }
        $der = base64_decode(preg_replace('/\s+/', '', $key), true);
        if ($der === false) {
            return null;
        }
        $spki = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        if (openssl_pkey_get_public($spki)) {
            return $spki;
        }
        $rsa = "-----BEGIN RSA PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END RSA PUBLIC KEY-----\n";
        $k = openssl_pkey_get_public($rsa);

        return $k ? openssl_pkey_get_details($k)['key'] : null;
    }
}
