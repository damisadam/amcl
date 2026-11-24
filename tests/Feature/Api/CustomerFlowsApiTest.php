<?php

namespace Tests\Feature\Api;

use App\Models\LoanApplication;
use App\Models\WalletTransaction;
use App\Services\Lending\AgreementService;
use App\Services\Lending\ApplicationService;
use App\Support\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Feature\Customer\ProcessesApplications;

class CustomerFlowsApiTest extends CustomerApiTestCase
{
    use ProcessesApplications;

    private function fundedLogin($tenant, string $amount = '20000')
    {
        $u = $this->customer($tenant);
        TenantContext::clear();
        $this->login($u);
        $this->api('PUT', '/wallet/pin', ['new_pin' => '4826', 'new_pin_confirmation' => '4826'])->assertOk()->assertJsonPath('data.pin_set', true);
        $this->money('POST', '/wallet/top-ups', ['amount' => $amount, 'source' => 'raast', 'bank' => 'HBL', 'scenario' => 'success'])->assertCreated()
            ->assertJsonPath('data.status.value', 'succeeded');

        return $u;
    }

    public function test_onboarding_to_verified_with_wallet(): void
    {
        $this->tenant = $this->makeTenant('alpha');
        TenantContext::clear();
        $r = $this->guest('POST', '/auth/register', ['name' => 'Bilal Ahmed', 'mobile' => '03214445566', 'password' => 'Secret#Pass99', 'password_confirmation' => 'Secret#Pass99', 'accept_terms' => true]);
        $v = $this->guest('POST', '/auth/register/verify', ['registration_token' => $r->json('data.registration_token'), 'otp' => $r->json('data.demo_otp'), 'device' => $this->device()]);
        $this->access = $v->json('data.access_token');

        $this->api('GET', '/onboarding')->assertOk()->assertJsonPath('data.step', 'personal');
        $this->api('PUT', '/onboarding/personal', ['full_name' => 'Bilal Ahmed', 'cnic' => '12345-1234567', 'date_of_birth' => '1990-01-01', 'gender' => 'male', 'father_husband_name' => 'Ahmed'])
            ->assertStatus(422)->assertJsonPath('error.fields.cnic.0', 'CNIC must be in the format 12345-1234567-1.');
        $this->api('PUT', '/onboarding/personal', ['full_name' => 'Bilal Ahmed', 'cnic' => '35202-7654321-3', 'date_of_birth' => '1990-01-01', 'gender' => 'male', 'father_husband_name' => 'Ahmed'])
            ->assertOk()->assertJsonPath('data.step', 'address');
        $this->api('PUT', '/onboarding/address', ['current_address' => 'House 1, Lahore', 'permanent_address' => 'House 1, Lahore', 'city' => 'Lahore', 'employment_type' => 'salaried',
            'employer_name' => 'Acme', 'monthly_income' => 90000])->assertOk()->assertJsonPath('data.step', 'kin');
        $this->api('PUT', '/onboarding/kin', ['name' => 'Ahmed', 'relation' => 'father', 'mobile' => '03001234567'])->assertOk()->assertJsonPath('data.step', 'documents');
        $headers = ['Authorization' => 'Bearer '.$this->access, 'X-Device-Id' => $this->installation];
        $this->post('/api/v1/onboarding/documents', ['cnic_front' => UploadedFile::fake()->image('f.jpg'), 'cnic_back' => UploadedFile::fake()->image('b.jpg'),
            'selfie' => UploadedFile::fake()->image('s.jpg')], $headers + ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.step', 'consents');
        $this->api('POST', '/onboarding/consents', ['consents' => ['nadra_verification' => true, 'credit_bureau' => false]])->assertStatus(422);
        $this->api('POST', '/onboarding/consents', ['consents' => ['nadra_verification' => true, 'credit_bureau' => true, 'esignature' => true]])->assertOk()->assertJsonPath('data.step', 'kyc');
        $res = $this->api('POST', '/onboarding/verify')->assertOk();
        $res->assertJsonPath('data.kyc_status.value', 'passed')->assertJsonPath('data.wallet.status.value', 'active');
        // Identity locked after verification
        $this->api('PUT', '/onboarding/personal', ['full_name' => 'X Y Z', 'cnic' => '35202-7654321-3', 'date_of_birth' => '1990-01-01', 'gender' => 'male', 'father_husband_name' => 'A'])->assertStatus(422);
        $this->api('GET', '/home')->assertOk()->assertJsonPath('data.next_step.kind', 'browse');
    }

    public function test_aml_hit_is_never_exposed(): void
    {
        $u = $this->customer($this->makeTenant('alpha'), true, 9);
        TenantContext::clear();
        $this->login($u);
        $body = $this->api('GET', '/onboarding')->assertOk()->json('data');
        $this->assertSame('pending_review', $body['kyc_status']['value']);
        $this->assertStringNotContainsStringIgnoringCase('potential_match', json_encode($body));
        $this->assertStringNotContainsStringIgnoringCase('aml_status', json_encode($this->api('GET', '/me')->json()));
    }

    public function test_wallet_transfer_is_idempotent_pin_protected_and_tenant_scoped(): void
    {
        $t = $this->makeTenant('alpha');
        $receiver = $this->customer($t);
        $foreign = $this->customer($this->makeTenant('bravo'));
        $this->fundedLogin($t);

        $this->api('POST', '/wallet/transfers/lookup', ['mobile' => $receiver->mobile])->assertOk()->assertJsonPath('data.name_masked', 'Test C.');
        $this->api('POST', '/wallet/transfers/lookup', ['mobile' => $foreign->mobile])->assertStatus(422); // other institution invisible

        // Missing Idempotency-Key is refused
        $this->api('POST', '/wallet/transfers', ['mobile' => $receiver->mobile, 'amount' => 500, 'pin' => '4826'])->assertStatus(400);
        // Wrong PIN → 422 with attempts left, no money moved
        $this->money('POST', '/wallet/transfers', ['mobile' => $receiver->mobile, 'amount' => 500, 'pin' => '9999'])->assertStatus(422)
            ->assertJsonPath('error.message', fn ($m) => str_contains($m, 'attempt'));

        $key = (string) Str::uuid();
        $a = $this->money('POST', '/wallet/transfers', ['mobile' => $receiver->mobile, 'amount' => 500, 'pin' => '4826', 'note' => 'Rent'], $key)->assertCreated();
        $b = $this->money('POST', '/wallet/transfers', ['mobile' => $receiver->mobile, 'amount' => 500, 'pin' => '4826', 'note' => 'Rent'], $key)->assertCreated();
        $this->assertSame($a->json('data.id'), $b->json('data.id'));
        $this->assertSame(1, WalletTransaction::where('type', 'transfer_out')->count());
        $this->api('GET', '/wallet')->assertJsonPath('data.wallet.available_balance', '19500.00');

        // Another customer cannot replay this customer's key to read the transaction
        $other = $this->customer($t);
        TenantContext::clear();
        $this->installation = (string) Str::uuid();
        $this->login($other);
        $this->api('GET', '/transactions/'.$a->json('data.id'))->assertNotFound();
    }

    public function test_pin_lock_and_reset_requires_password_and_otp(): void
    {
        $t = $this->makeTenant('alpha');
        $receiver = $this->customer($t);
        $this->fundedLogin($t);
        for ($i = 0; $i < 5; $i++) {
            $this->money('POST', '/wallet/transfers', ['mobile' => $receiver->mobile, 'amount' => 100, 'pin' => '1111'])->assertStatus(422);
        }
        $this->api('GET', '/wallet')->assertJsonPath('data.wallet.pin_locked', true);
        $this->money('POST', '/wallet/transfers', ['mobile' => $receiver->mobile, 'amount' => 100, 'pin' => '4826'])->assertStatus(422);

        $this->api('POST', '/wallet/pin/reset', ['password' => 'nope'])->assertStatus(422);
        $code = $this->api('POST', '/wallet/pin/reset', ['password' => 'Password@123'])->assertOk()->json('data.demo_otp');
        $this->api('POST', '/wallet/pin/reset/confirm', ['otp' => '000000', 'new_pin' => '5937', 'new_pin_confirmation' => '5937'])->assertStatus(422);
        $this->api('POST', '/wallet/pin/reset/confirm', ['otp' => $code, 'new_pin' => '5937', 'new_pin_confirmation' => '5937'])->assertOk()->assertJsonPath('data.pin_locked', false);
        $this->money('POST', '/wallet/transfers', ['mobile' => $receiver->mobile, 'amount' => 100, 'pin' => '5937'])->assertCreated();
    }

    public function test_pending_topup_needs_callback_and_bills_merchant_withdraw(): void
    {
        $t = $this->makeTenant('alpha');
        $this->fundedLogin($t);
        $p = $this->money('POST', '/wallet/top-ups', ['amount' => 1000, 'source' => 'raast', 'bank' => 'HBL', 'scenario' => 'pending'])->assertCreated();
        $p->assertJsonPath('data.status.value', 'pending')->assertJsonPath('data.awaiting_provider', true);
        $this->api('GET', '/wallet')->assertJsonPath('data.wallet.available_balance', '20000.00'); // nothing credited yet
        $this->api('POST', '/wallet/transactions/'.$p->json('data.id').'/simulate', ['status' => 'succeeded'])->assertOk()->assertJsonPath('data.status.value', 'succeeded');
        $this->api('GET', '/wallet')->assertJsonPath('data.wallet.available_balance', '21000.00');

        $bill = $this->api('POST', '/wallet/bills/inquiry', ['biller' => 'LESCO', 'consumer_ref' => '12345678912'])->assertOk()->json('data');
        $this->money('POST', '/wallet/bills/pay', ['biller' => 'LESCO', 'consumer_ref' => '12345678912', 'pin' => '4826', 'scenario' => 'success'])->assertCreated();
        $this->api('GET', '/wallet/bills')->assertOk()->assertJsonCount(1, 'data');

        $this->api('POST', '/wallet/bank-accounts', ['bank_name' => 'HBL', 'iban' => 'PK36HABB0001234567890123'])->assertOk()->assertJsonPath('data.0.iban_masked', fn ($m) => str_contains($m, '****'));
        $acc = $this->api('GET', '/wallet/bank-accounts')->json('data.0.id');
        $this->money('POST', '/wallet/withdrawals', ['bank_account_id' => $acc, 'amount' => 1000, 'pin' => '4826', 'scenario' => 'success'])->assertCreated();
        $this->api('POST', '/wallet/merchants/lookup', ['code' => 'MRC-NOPE'])->assertStatus(422);
        $tx = $this->api('GET', '/transactions?per_page=50')->assertOk();
        $this->assertGreaterThanOrEqual(4, $tx->json('meta.total'));
        $this->assertNotNull($bill['amount_due']);
    }

    public function test_cross_customer_and_cross_tenant_records_are_404(): void
    {
        $ta = $this->makeTenant('alpha');
        $product = $this->product($ta, ['requires_vendor' => false, 'disbursement_mode' => 'customer_bank', 'down_payment_pct' => 0]);
        $a = $this->customer($ta);
        $b = $this->customer($ta);
        $tb = $this->makeTenant('bravo');
        $productB = $this->product($tb, ['requires_vendor' => false, 'disbursement_mode' => 'customer_bank', 'down_payment_pct' => 0]);
        TenantContext::set($ta);
        $appB = app(ApplicationService::class)->createDraft($b->customer, $product, ['requested_amount' => '100000', 'tenure' => 12, 'purpose' => 'x'], $b);
        $docB = $b->customer->documents()->first();
        TenantContext::clear();
        $this->login($a);
        $this->api('GET', '/applications/'.$appB->id)->assertNotFound();
        $this->api('POST', '/applications/'.$appB->id.'/withdraw', ['reason' => 'stealing'])->assertNotFound();
        $this->api('GET', '/documents/'.$docB->id.'/file')->assertNotFound();
        $this->api('GET', '/products/'.$productB->id)->assertNotFound();
        $this->api('GET', '/applications')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_full_financing_journey_through_api(): void
    {
        $t = $this->makeTenant('alpha');
        $product = $this->product($t, ['requires_vendor' => false, 'disbursement_mode' => 'customer_bank', 'down_payment_pct' => 0, 'cooling_off_hours' => 24]);
        $u = $this->customer($t);
        TenantContext::clear();
        $this->login($u);

        $this->api('GET', '/products')->assertOk()->assertJsonPath('data.products.0.id', $product->id);
        $q = $this->api('POST', '/products/'.$product->id.'/quote', ['amount' => 100000, 'tenure' => 12])->assertOk();
        $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $q->json('data.quote.instalment')); // money is a string

        $app = $this->api('POST', '/applications', ['product_id' => $product->id, 'requested_amount' => 100000, 'tenure' => 12, 'purpose' => 'Shop stock'])->assertCreated()->json('data');
        $this->assertSame('draft', $app['status']['value']);
        foreach ($app['required_documents'] as $d) {
            if (! $d['uploaded']) {
                $this->post('/api/v1/applications/'.$app['id'].'/documents', ['document_type_id' => $d['document_type_id'], 'file' => UploadedFile::fake()->image('d.jpg')],
                    ['Authorization' => 'Bearer '.$this->access, 'X-Device-Id' => $this->installation, 'Accept' => 'application/json'])->assertCreated();
            }
        }
        TenantContext::set($t);
        $this->api('POST', '/applications/'.$app['id'].'/submit')->assertOk()->assertJsonPath('data.status.value', 'submitted');

        // Ops side approves (outside the API), then the customer acknowledges the KFS and signs.
        $model = TenantContext::run($t, fn () => $this->approveThroughOps($t, LoanApplication::find($app['id'])));
        TenantContext::run($t, fn () => $this->confirmAssetOwnership($model));
        $d = $this->api('GET', '/applications/'.$app['id'])->assertOk()->json('data');
        $this->assertSame('approved', $d['status']['value']);
        $this->assertNotNull($d['kfs']['terms']);
        $this->api('POST', '/applications/'.$app['id'].'/kfs/acknowledge', ['locale' => 'ur'])->assertStatus(422);
        $this->api('POST', '/applications/'.$app['id'].'/kfs/acknowledge', ['locale' => 'ur', 'confirm' => true])->assertOk()->assertJsonPath('data.status.value', 'kfs_acknowledged');

        $this->api('POST', '/applications/'.$app['id'].'/sign/otp')->assertStatus(422); // documents not opened yet
        $sigs = collect($this->api('GET', '/applications/'.$app['id'])->json('data.signatures'))->where('can_read', true);
        foreach ($sigs as $s) {
            $this->get('/api/v1/applications/'.$app['id'].'/signatures/'.$s['id'].'/document', ['Authorization' => 'Bearer '.$this->access, 'X-Device-Id' => $this->installation])
                ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        }
        TenantContext::set($t);
        $otp = $this->api('POST', '/applications/'.$app['id'].'/sign/otp')->assertOk()->json('data.demo_otp');
        $signed = $this->api('POST', '/applications/'.$app['id'].'/sign', ['otp' => $otp])->assertOk()->json('data');
        $this->assertContains($signed['status']['value'], ['kfs_acknowledged', 'cooling_off']); // wet-ink docs may still be pending at branch
    }

    public function test_repay_from_wallet_and_external_channel_stays_pending_until_callback(): void
    {
        $t = $this->makeTenant('alpha');
        [$user, $loan] = $this->disbursedLoan($t);
        TenantContext::clear();
        $this->login($user);
        $this->api('PUT', '/wallet/pin', ['new_pin' => '4826', 'new_pin_confirmation' => '4826'])->assertOk();
        $this->money('POST', '/wallet/top-ups', ['amount' => 20000, 'source' => 'raast', 'bank' => 'HBL', 'scenario' => 'success'])->assertCreated();

        $opts = $this->api('GET', '/loans/'.$loan->id.'/pay')->assertOk()->json('data');
        $amount = $opts['suggested_amount'];
        $this->money('POST', '/loans/'.$loan->id.'/payments', ['amount' => $amount, 'channel' => 'wallet', 'pin' => '4826'])->assertCreated()
            ->assertJsonPath('data.payment.status.value', 'succeeded');

        $ext = $this->money('POST', '/loans/'.$loan->id.'/payments', ['amount' => '1000', 'channel' => 'raast', 'scenario' => 'pending'])->assertCreated();
        $ext->assertJsonPath('data.payment.status.value', 'pending')->assertJsonPath('data.payment.instructions.simulated', true);
        $pid = $ext->json('data.payment.id');
        $this->api('GET', '/repayments/'.$pid.'/receipt')->assertNotFound(); // no receipt before settlement
        $this->api('POST', '/repayments/'.$pid.'/simulate', ['status' => 'succeeded'])->assertOk()->assertJsonPath('data.status.value', 'succeeded');
        $this->api('GET', '/repayments/'.$pid.'/receipt')->assertOk()->assertJsonStructure(['data' => ['allocations']]);
        $this->api('GET', '/loans/'.$loan->id)->assertOk()->assertJsonStructure(['data' => ['schedule' => [['number', 'due_date', 'remaining', 'status']]]]);
    }

    public function test_support_notifications_profile_devices(): void
    {
        $t = $this->makeTenant('alpha');
        $this->fundedLogin($t);
        $txn = $this->api('GET', '/transactions')->json('data.0.id');
        $this->api('POST', '/support/complaints', ['category' => 'transaction_dispute', 'subject' => 'Top-up issue', 'description' => 'The amount looks wrong to me.'])->assertStatus(422);
        $c = $this->api('POST', '/support/complaints', ['category' => 'transaction_dispute', 'subject' => 'Top-up issue', 'description' => 'The amount looks wrong to me.', 'transaction_id' => $txn])
            ->assertCreated()->json('data');
        $this->api('POST', '/support/complaints/'.$c['id'].'/messages', ['message' => 'Any update?'])->assertOk()->assertJsonPath('data.messages.0.mine', true);
        $this->api('GET', '/notifications')->assertOk()->assertJsonStructure(['data', 'meta' => ['unread']]);
        $this->api('POST', '/notifications/read-all')->assertOk()->assertJsonPath('data.unread', 0);
        $this->api('DELETE', '/profile/consents/credit_bureau')->assertStatus(422); // mandatory
        $this->api('PUT', '/me/locale', ['locale' => 'ur'])->assertOk();
        $this->api('GET', '/devices')->assertOk()->assertJsonPath('data.0.is_current', true);
        $this->api('PUT', '/devices/current', ['push_token' => 'fcm-token-demo'])->assertOk();
        $this->assertStringNotContainsString('fcm-token-demo', $this->api('GET', '/devices')->getContent());
    }
}
