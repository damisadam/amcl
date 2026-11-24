<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Exceptions\DomainException;
use App\Http\Resources\Api\Present;
use App\Models\LoanAccount;
use App\Models\LoanPayment;
use App\Services\Lending\RepaymentService;
use App\Services\Payments\PaymentOrchestrator;
use App\Services\Payments\Simulation;
use App\Services\Wallet\WalletService;
use App\Support\Money;
use Illuminate\Http\Request;

/**
 * Financing accounts, schedules, repayments and receipts (DFS §4). Wallet repayments are posted by
 * WalletService (PIN, ledger, GL); external rails create a payment order and stay PENDING until the
 * provider callback/inquiry confirms settlement — the app never marks anything paid.
 */
class FinancingController extends ApiController
{
    private function loan(int $id): LoanAccount
    {
        return $this->own(LoanAccount::with(['product', 'vendor', 'instalments'])->find($id));
    }

    public function index()
    {
        $loans = LoanAccount::with(['product', 'instalments'])->where('customer_id', $this->customer()->id)->latest('id')->get();

        return $this->ok($loans->map(fn ($l) => Present::loan($l))->values());
    }

    public function show(int $loan)
    {
        $l = $this->loan($loan);
        $noc = $l->noc_no ? $l->documents()->whereHas('type', fn ($q) => $q->where('code', 'NOC'))->latest('id')->first() : null;

        return $this->ok(Present::loan($l, true) + [
            'payments' => $l->payments()->with('loanAccount')->get()->map(fn ($p) => Present::loanPayment($p))->values(),
            'noc_document_id' => $noc?->id,
            'payment_channels' => $this->channels(),
        ]);
    }

    private function channels(): array
    {
        $w = $this->wallet();

        return collect(['wallet' => __('My wallet'), 'raast' => __('Raast (any bank app)'), 'qr_iban' => __('Merchant QR / IBAN alias'),
            'one_bill' => __('1Bill / 1LINK (bank, ATM, app)'), 'easypaisa' => __('Easypaisa'), 'jazzcash' => __('JazzCash')])
            ->map(fn ($label, $k) => ['code' => $k, 'label' => $label, 'available' => $k !== 'wallet' || (bool) $w?->isActive(),
                'available_balance' => $k === 'wallet' && $w ? $w->availableBalance() : null])->values()->all();
    }

    /** Suggested amount: the larger of the next instalment remainder and the overdue amount (server-computed). */
    public function payOptions(int $loan)
    {
        $l = $this->loan($loan);
        $next = $l->nextInstalment();
        $due = $next ? Money::sub(Money::add($next->total_due, $next->late_charge_due), $next->total_paid) : '0.00';

        return $this->ok(['loan' => Present::loan($l), 'suggested_amount' => Money::max($due, $l->overdueAmount()),
            'max_amount' => $l->totalOutstanding(), 'channels' => $this->channels()]);
    }

    public function pay(Request $request, int $loan, RepaymentService $repayments, WalletService $wallets)
    {
        $l = $this->loan($loan);
        $data = $request->validate(['amount' => 'required|numeric|min:1', 'channel' => 'required|in:wallet,raast,qr_iban,one_bill,easypaisa,jazzcash',
            'pin' => $request->input('channel') === 'wallet' ? 'required|digits_between:4,6' : 'nullable']);
        $key = $this->idem($request, 'repay');
        $amount = Money::of($data['amount']);
        if (Money::gt($amount, $l->totalOutstanding())) {
            throw new DomainException(__('Amount exceeds your total outstanding of :a.', ['a' => Money::format($l->totalOutstanding())]));
        }
        if ($data['channel'] === 'wallet') {
            $txn = $wallets->payInstalment($this->myWallet(), $l, $amount, $key, $data['pin'], $this->user());
            $payment = LoanPayment::where('wallet_transaction_id', $txn->id)->first();

            return $this->ok(['kind' => 'wallet', 'transaction' => Present::txn($txn->fresh(), true), 'payment' => $payment ? Present::loanPayment($payment->load('loanAccount'), true) : null], 201);
        }
        $p = $repayments->initiateCollection($l, $amount, $data['channel'], $key, $this->user(), $this->scenario($request));

        return $this->ok(['kind' => 'external', 'payment' => Present::loanPayment($p->fresh(['loanAccount', 'paymentOrder', 'customer']), true)], 201);
    }

    private function findPayment(int $id): LoanPayment
    {
        return $this->own(LoanPayment::with(['loanAccount', 'paymentOrder', 'customer'])->find($id));
    }

    public function payment(int $payment)
    {
        return $this->ok(Present::loanPayment($this->findPayment($payment), true));
    }

    /** Ask the provider for the authoritative status (used after timeouts / when the app returns to foreground). */
    public function inquire(int $payment, PaymentOrchestrator $orchestrator)
    {
        $p = $this->findPayment($payment);
        if ($p->paymentOrder && $p->status->value === 'pending') {
            $orchestrator->inquire($p->paymentOrder);
        }

        return $this->ok(Present::loanPayment($p->fresh(['loanAccount', 'paymentOrder', 'customer']), true));
    }

    /** Demo only: deliver a simulated provider callback (same as the web "Simulate: paid/failed" buttons). */
    public function simulate(Request $request, int $payment, PaymentOrchestrator $orchestrator)
    {
        abort_unless(Simulation::enabled(), 403);
        $request->validate(['status' => 'required|in:succeeded,failed']);
        $p = $this->findPayment($payment);
        $orchestrator->simulate($p->paymentOrder ?? abort(404), $request->input('status'));

        return $this->ok(Present::loanPayment($p->fresh(['loanAccount', 'paymentOrder', 'customer']), true));
    }

    public function repayments(Request $request)
    {
        $request->validate(['status' => 'nullable|string|max:20', 'from' => 'nullable|date', 'to' => 'nullable|date']);
        $q = LoanPayment::with('loanAccount')->where('customer_id', $this->customer()->id)
            ->when($request->input('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->input('from'), fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($request->input('to'), fn ($q, $d) => $q->whereDate('created_at', '<=', $d));

        return $this->paged($q->latest('id')->paginate(min(50, (int) $request->input('per_page', 20))), fn ($p) => Present::loanPayment($p));
    }

    /** Receipt data (allocation across instalments) for a settled or reversed repayment. */
    public function receipt(int $payment)
    {
        $p = $this->findPayment($payment);
        abort_unless(in_array($p->status->value, ['succeeded', 'reversed'], true), 404);
        $p->load(['allocations.instalment', 'loanAccount.product']);

        return $this->ok(Present::loanPayment($p, true) + [
            'customer_name' => $p->customer?->full_name, 'product' => $p->loanAccount->product?->localizedName(), 'institution' => $p->tenant?->legal_name ?? $p->tenant?->name,
            'allocations' => $p->allocations->map(fn ($a) => ['instalment' => $a->instalment?->number, 'due_date' => Present::day($a->instalment?->due_date),
                'component' => $a->component, 'label' => $a->component === 'late_charge' ? __('Late payment (charity)') : __(\Illuminate\Support\Str::headline($a->component)),
                'amount' => Money::of($a->amount)])->values(),
        ]);
    }
}
