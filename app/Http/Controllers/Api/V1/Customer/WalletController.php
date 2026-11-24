<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Exceptions\DomainException;
use App\Http\Resources\Api\Present;
use App\Models\BillPayment;
use App\Models\Customer;
use App\Models\Vendor;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Audit\Auditor;
use App\Services\Identity\ApiTokenService;
use App\Services\Identity\OtpService;
use App\Services\Kyc\OnboardingService;
use App\Services\Notifications\Notifier;
use App\Services\Payments\PaymentOrchestrator;
use App\Services\Payments\Simulation;
use App\Services\Tenancy\TenantSettings;
use App\Services\Wallet\LinkedAccountService;
use App\Services\Wallet\WalletService;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Digital wallet (Wallet §1–§10). Balances, limits and statuses come from WalletService / WalletLedger;
 * the app never computes a balance. Every debit needs the wallet PIN (verified server-side, 5 attempts
 * then locked) and an Idempotency-Key; retries with the same key return the original transaction.
 */
class WalletController extends ApiController
{
    /** Same pre-checks as the web wallet screens (QA M5): a clear reason instead of failing at the PIN step. */
    private function blockReason(?Wallet $w): ?string
    {
        if (! $w) {
            return __('You do not have a wallet yet. Complete identity verification first.');
        }

        return match ($w->status->value) {
            'active' => $w->pin_attempts >= 5 ? __('Your wallet PIN is locked after too many incorrect attempts.') : null,
            'pending' => __('Your wallet is not active yet. Complete identity verification (KYC) to activate it.'),
            'restricted' => __('Your wallet is restricted: :r', ['r' => $w->status_reason ?: __('under review by the institution')]),
            'suspended' => __('Your wallet is suspended: :r', ['r' => $w->status_reason ?: __('contact support')]),
            default => __('Your wallet is closed.'),
        };
    }

    private function usable(): Wallet
    {
        $w = $this->myWallet();
        if ($r = $this->blockReason($w)) {
            throw new DomainException($r);
        }

        return $w;
    }

    private function debits(Wallet $w, $since): string
    {
        return Money::of(WalletTransaction::where('wallet_id', $w->id)->where('direction', 'debit')->whereIn('status', ['pending', 'processing', 'succeeded'])
            ->whereNotIn('type', ['reversal', 'refund', 'instalment_payment'])->where('created_at', '>=', $since)->sum('amount'));
    }

    public function show(WalletService $wallets)
    {
        $w = $this->wallet();
        if (! $w) {
            return $this->ok(['wallet' => null, 'block_reason' => $this->blockReason(null)]);
        }

        return $this->ok([
            'wallet' => Present::wallet($w),
            'block_reason' => $this->blockReason($w),
            'unmet_prerequisites' => array_map(fn ($m) => __($m), $wallets->unmetPrerequisites($w)),
            'used_today' => $this->debits($w, today()), 'used_this_month' => $this->debits($w, now()->startOfMonth()),
            'pending' => WalletTransaction::where('wallet_id', $w->id)->whereIn('status', ['pending', 'processing'])->latest('id')->get()->map(fn ($t) => Present::txn($t, true))->values(),
            'recent' => WalletTransaction::where('wallet_id', $w->id)->latest('id')->take(10)->get()->map(fn ($t) => Present::txn($t))->values(),
            'topup_sources' => collect(['raast' => __('Bank account via Raast'), 'easypaisa' => __('Easypaisa'), 'jazzcash' => __('JazzCash'), 'sponsor_bank' => __('Sponsor bank transfer (IBFT)')])
                ->map(fn ($l, $k) => ['code' => $k, 'label' => $l])->values(),
            'banks' => LinkedAccountService::BANKS,
        ]);
    }

    public function activate(WalletService $wallets)
    {
        $wallets->activate($this->myWallet(), $this->user());

        return $this->show($wallets);
    }

    // ------------------------------------------------------------------ top-up (bank → wallet)

    public function topUp(Request $request, WalletService $wallets)
    {
        $w = $this->usable();
        $d = $request->validate(['amount' => 'required|numeric|min:100|max:'.$w->per_transaction_limit, 'source' => 'required|in:raast,easypaisa,jazzcash,sponsor_bank',
            'bank' => 'required_if:source,raast,sponsor_bank|nullable|string|in:'.implode(',', LinkedAccountService::BANKS)]);
        $bank = in_array($d['source'], ['raast', 'sponsor_bank'], true) ? $d['bank'] : ucfirst($d['source']);
        $txn = $wallets->topUp($w, $d['amount'], $d['source'], $this->idem($request, 'topup'), $this->scenario($request), $this->user(), $bank);

        return $this->ok(Present::txn($txn->fresh(['paymentOrder']), true), 201);
    }

    // ------------------------------------------------------------------ wallet → wallet

    /** Recipient lookup: masked name only, rate-limited against mobile-number enumeration (QA S7). */
    public function lookupRecipient(Request $request)
    {
        $w = $this->usable();
        $key = 'wallet-lookup:'.$this->user()->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw new DomainException(__('Too many recipient lookups. Try again in :s seconds.', ['s' => RateLimiter::availableIn($key)]));
        }
        RateLimiter::hit($key, 60);
        $request->validate(['mobile' => ['required', 'regex:/^(\+92|92|0)3\d{9}$/']], ['mobile.regex' => __('Enter a valid Pakistani mobile number.')]);
        $mobile = OnboardingService::normaliseMobile($request->input('mobile'));
        $to = Wallet::where('mobile', $mobile)->where('owner_type', (new Customer)->getMorphClass())->first(); // tenant-scoped
        if (! $to || $to->id === $w->id || ! $to->isActive()) {
            throw new DomainException($to && $to->id === $w->id ? __('You cannot transfer to your own wallet.') : __('No active wallet is registered to that mobile number at this institution.'));
        }

        return $this->ok(['mobile' => $mobile, 'name_masked' => WalletService::maskName($to->title), 'fee' => '0.00']);
    }

    public function transfer(Request $request, WalletService $wallets)
    {
        $w = $this->usable();
        $d = $request->validate(['mobile' => ['required', 'regex:/^(\+92|92|0)3\d{9}$/'], 'amount' => 'required|numeric|min:1|max:'.$w->per_transaction_limit,
            'note' => 'nullable|string|max:100', 'pin' => 'required|digits_between:4,6']);
        $txn = $wallets->transfer($w, OnboardingService::normaliseMobile($d['mobile']), $d['amount'], $this->idem($request, 'transfer'), $d['pin'], $this->user(), $d['note'] ?? null);

        return $this->ok(Present::txn($txn->fresh(['counterpartyWallet']), true), 201);
    }

    // ------------------------------------------------------------------ withdraw (wallet → own verified bank account)

    public function withdraw(Request $request, WalletService $wallets)
    {
        $w = $this->usable();
        $d = $request->validate(['bank_account_id' => 'required|integer', 'amount' => 'required|numeric|min:100|max:'.$w->per_transaction_limit, 'pin' => 'required|digits_between:4,6']);
        $acc = $this->customer()->linkedBankAccounts()->findOrFail($d['bank_account_id']);
        $txn = $wallets->withdraw($w, $d['amount'], $acc, $this->idem($request, 'withdraw'), $d['pin'], $this->scenario($request), $this->user());

        return $this->ok(Present::txn($txn->fresh(['paymentOrder']), true), 201);
    }

    // ------------------------------------------------------------------ bills (1Bill)

    public function billers()
    {
        return $this->ok(collect(WalletService::billers())->map(fn ($b, $code) => ['code' => $code, 'name' => $b['name'], 'type' => $b['type'] ?? null])->values());
    }

    public function billInquiry(Request $request, WalletService $wallets)
    {
        $d = $request->validate(['biller' => 'required|in:'.implode(',', array_keys(WalletService::billers())), 'consumer_ref' => 'required|digits_between:8,14'],
            ['consumer_ref.digits_between' => __('Enter the 8–14 digit reference number printed on your bill.')]);
        $res = $wallets->inquireBill($d['biller'], $d['consumer_ref']);
        if (! $res->successful()) {
            throw new DomainException($res->message ?: __('Bill not found.'));
        }

        return $this->ok(['biller' => $d['biller'], 'consumer_ref' => $d['consumer_ref'], 'biller_name' => $res->data['biller'] ?? null,
            'consumer_name' => $res->data['consumer_name'] ?? null, 'amount_due' => Money::of($res->data['amount_due'] ?? 0), 'due_date' => $res->data['due_date'] ?? null,
            'status' => $res->data['status'] ?? 'unpaid', 'simulated' => Simulation::enabled()]);
    }

    public function payBill(Request $request, WalletService $wallets)
    {
        $w = $this->usable();
        $d = $request->validate(['biller' => 'required|in:'.implode(',', array_keys(WalletService::billers())), 'consumer_ref' => 'required|digits_between:8,14', 'pin' => 'required|digits_between:4,6']);
        $bp = $wallets->payBill($w, $d['biller'], $d['consumer_ref'], $this->idem($request, 'bill'), $d['pin'], $this->scenario($request), $this->user());
        $txn = $bp->wallet_transaction_id ? WalletTransaction::with('paymentOrder')->find($bp->wallet_transaction_id) : null;

        return $this->ok(['bill_payment' => ['reference' => $bp->reference, 'biller_name' => $bp->biller_name, 'consumer_ref' => $bp->consumer_ref, 'amount' => Money::of($bp->amount), 'status' => $bp->status],
            'transaction' => $txn ? Present::txn($txn, true) : null], 201);
    }

    public function billHistory()
    {
        return $this->ok(BillPayment::where('customer_id', $this->customer()->id)->latest('id')->take(20)->get()
            ->map(fn ($b) => ['reference' => $b->reference, 'biller_name' => $b->biller_name, 'consumer_ref' => $b->consumer_ref, 'amount' => Money::of($b->amount),
                'status' => $b->status, 'created_at' => Present::date($b->created_at)])->values());
    }

    // ------------------------------------------------------------------ merchant (QR / code)

    /**
     * Resolve a merchant from a code typed or scanned. QR payloads are parsed and validated here, never
     * trusted on the device: only an active merchant of THIS institution resolves.
     */
    public function merchantLookup(Request $request)
    {
        $request->validate(['code' => 'required|string|max:300']);
        $raw = trim($request->input('code'));
        $code = preg_match('/MRC-[A-Z0-9-]{2,24}/i', $raw, $m) ? strtoupper($m[0]) : strtoupper($raw);
        $merchant = preg_match('/^[A-Z0-9-]{3,30}$/', $code) ? Vendor::where('merchant_code', $code)->where('is_merchant', true)->where('status', 'active')->first() : null;
        if (! $merchant) {
            throw new DomainException(__('Merchant not found at this institution.'));
        }

        return $this->ok(['merchant_code' => $merchant->merchant_code, 'name' => $merchant->business_name, 'city' => $merchant->city, 'verified' => true]);
    }

    public function merchants()
    {
        return $this->ok(Vendor::where('is_merchant', true)->where('status', 'active')->orderBy('business_name')->take(20)->get(['business_name', 'merchant_code', 'city'])
            ->map(fn ($m) => ['merchant_code' => $m->merchant_code, 'name' => $m->business_name, 'city' => $m->city])->values());
    }

    public function payMerchant(Request $request, WalletService $wallets)
    {
        $w = $this->usable();
        $d = $request->validate(['merchant_code' => 'required|string|max:30', 'amount' => 'required|numeric|min:1|max:'.$w->per_transaction_limit, 'pin' => 'required|digits_between:4,6']);
        $txn = $wallets->payMerchant($w, strtoupper(trim($d['merchant_code'])), $d['amount'], $this->idem($request, 'merchant'), $d['pin'], $this->scenario($request), $this->user());

        return $this->ok(Present::txn($txn->fresh(['paymentOrder']), true), 201);
    }

    // ------------------------------------------------------------------ pending external transactions

    private function txn(int $id): WalletTransaction
    {
        return WalletTransaction::with(['paymentOrder', 'counterpartyWallet'])->where('wallet_id', $this->myWallet()->id)->findOrFail($id);
    }

    public function inquire(int $transaction, PaymentOrchestrator $orchestrator)
    {
        $t = $this->txn($transaction);
        if ($t->paymentOrder && in_array($t->status->value, ['pending', 'processing'], true)) {
            $orchestrator->inquire($t->paymentOrder);
        }

        return $this->ok(Present::txn($t->fresh(['paymentOrder', 'counterpartyWallet']), true));
    }

    public function simulate(Request $request, int $transaction, PaymentOrchestrator $orchestrator)
    {
        abort_unless(Simulation::enabled(), 403);
        $request->validate(['status' => 'required|in:succeeded,failed']);
        $t = $this->txn($transaction);
        $orchestrator->simulate($t->paymentOrder ?? abort(404), $request->input('status'));

        return $this->ok(Present::txn($t->fresh(['paymentOrder', 'counterpartyWallet']), true));
    }

    // ------------------------------------------------------------------ settings: PIN, biometric flag, limits

    /** Set the first PIN, or change it with the current PIN. */
    public function setPin(Request $request, WalletService $wallets, Notifier $notifier)
    {
        $w = $this->myWallet();
        $request->validate(['new_pin' => 'required|digits_between:4,6|confirmed', 'current_pin' => $w->pin_hash ? 'required|digits_between:4,6' : 'nullable']);
        if ($w->pin_hash) {
            if ($w->pin_attempts >= 5) {
                throw new DomainException(__('Your wallet PIN is locked. Use "Forgot PIN" to reset it.'));
            }
            if (! Hash::check((string) $request->input('current_pin'), $w->pin_hash)) {
                $w->increment('pin_attempts');
                throw new DomainException(__('Current PIN is incorrect.'));
            }
        }
        $wallets->setPin($w, $request->input('new_pin'));
        $notifier->toCustomer($this->customer(), 'security_pin_changed', ['title' => __('Wallet PIN changed'), 'body' => __('Your wallet PIN was changed. If this was not you, contact us immediately.')]);

        return $this->ok(Present::wallet($w->fresh()));
    }

    /**
     * Forgot / locked PIN, step 1: re-authenticate with the account password, then a one-time code is
     * sent to the registered mobile. Possession of an app session alone is never enough.
     */
    public function pinResetStart(Request $request, OtpService $otp)
    {
        $request->validate(['password' => 'required|string|max:200']);
        $key = 'pin-reset:'.$this->user()->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new DomainException(__('Too many attempts. Try again in :s seconds.', ['s' => RateLimiter::availableIn($key)]));
        }
        RateLimiter::hit($key, 900);
        if (! Hash::check($request->input('password'), $this->user()->password)) {
            throw new DomainException(__('Your password is incorrect.'));
        }
        $this->myWallet();
        $code = $otp->issue($this->user()->mobile, 'pin_reset');

        return $this->ok(['sent' => true, 'resend_after_seconds' => 30] + (config('integrations.demo_mode') && $code ? ['demo_otp' => $code] : []));
    }

    /** Step 2: OTP + new PIN. Other app sessions are signed out and the customer is notified. */
    public function pinResetConfirm(Request $request, OtpService $otp, WalletService $wallets, ApiTokenService $tokens, Notifier $notifier)
    {
        $request->validate(['otp' => 'required|digits:6', 'new_pin' => 'required|digits_between:4,6|confirmed']);
        $w = $this->myWallet();
        $otp->verify($this->user()->mobile, 'pin_reset', $request->input('otp'));
        $wallets->setPin($w, $request->input('new_pin'));
        $tokens->revokeUser($this->user(), 'pin_reset', $request->attributes->get('api_session')->family);
        Auditor::record('wallet.pin_reset', $w);
        $notifier->toCustomer($this->customer(), 'security_pin_reset', ['title' => __('Wallet PIN reset'), 'body' => __('Your wallet PIN was reset and other devices were signed out. If this was not you, contact us immediately.')]);

        return $this->ok(Present::wallet($w->fresh()));
    }

    /** Customers may only LOWER their daily limit beyond the institution default; raising needs the institution. */
    public function updateLimit(Request $request, WalletService $wallets)
    {
        $w = $this->myWallet();
        $request->validate(['daily_limit' => 'required|numeric|min:1000']);
        $max = TenantSettings::get('wallet', 'default_daily_limit');
        if (Money::gt($request->input('daily_limit'), $w->daily_limit) && Money::gt($request->input('daily_limit'), $max)) {
            throw new DomainException(__('Maximum daily limit is :m. Contact support for higher limits.', ['m' => Money::format($max)]));
        }
        $wallets->updateLimits($w, ['daily_limit' => Money::of($request->input('daily_limit'))], 'Changed by customer (mobile app)');

        return $this->ok(Present::wallet($w->fresh()));
    }

    // ------------------------------------------------------------------ linked bank accounts

    public function bankAccounts()
    {
        return $this->ok($this->customer()->linkedBankAccounts()->orderByDesc('is_default')->get()->map(fn ($a) => ['id' => $a->id, 'bank_name' => $a->bank_name,
            'iban_masked' => substr($a->iban, 0, 4).' **** **** '.substr($a->iban, -4), 'account_title' => $a->account_title, 'is_verified' => (bool) $a->is_verified,
            'is_default' => (bool) $a->is_default])->values());
    }

    public function linkBankAccount(Request $request, LinkedAccountService $svc)
    {
        $d = $request->validate(['bank_name' => 'required|in:'.implode(',', LinkedAccountService::BANKS), 'iban' => ['required', 'regex:/^PK\d{2}[A-Za-z]{4}\d{16}$/']],
            ['iban.regex' => __('Enter a 24-character Pakistani IBAN, e.g. PK36MEZN0001234567890123.')]);
        $svc->link($this->customer(), $d['bank_name'], strtoupper($d['iban']));

        return $this->bankAccounts();
    }

    public function unlinkBankAccount(int $account, LinkedAccountService $svc)
    {
        $svc->unlink($this->customer()->linkedBankAccounts()->findOrFail($account));

        return $this->bankAccounts();
    }

    public function defaultBankAccount(int $account)
    {
        $c = $this->customer();
        $acc = $c->linkedBankAccounts()->findOrFail($account);
        $c->linkedBankAccounts()->update(['is_default' => false]);
        $acc->update(['is_default' => true]);

        return $this->bankAccounts();
    }
}
