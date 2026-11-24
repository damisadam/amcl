<?php

namespace App\Http\Resources\Api;

use App\Models\Complaint;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Instalment;
use App\Models\LoanAccount;
use App\Models\LoanApplication;
use App\Models\LoanPayment;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\UserDevice;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Support\Money;

/**
 * JSON shapes for the customer mobile API. Rules: money is always a decimal string ("1234.50", never a
 * float); enums are {value, label, tone}; dates ISO-8601; CNICs/IBANs masked; no internal staff data,
 * AML results or credit scores.
 */
final class Present
{
    public static function enum($e): ?array
    {
        return $e ? ['value' => $e->value, 'label' => __($e->label()), 'tone' => $e->tone()] : null;
    }

    public static function date($d): ?string
    {
        return $d?->toIso8601String();
    }

    public static function day($d): ?string
    {
        return $d?->toDateString();
    }

    public static function tenant(Tenant $t, bool $full = false): array
    {
        $words = array_values(array_filter(preg_split('/\s+/', preg_replace('/\b(Demo|Ltd|Pvt)\b/i', '', $t->name))));
        $out = ['code' => $t->code, 'name' => $t->name, 'primary_color' => $t->primary_color ?? '#15803d',
            // data:image/svg+xml URI (generated) or https URL – the same logo the web portal shows
            'logo' => \App\Support\TenantLogo::for($t),
            'initials' => mb_strtoupper(count($words) > 1 ? mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1) : mb_substr($t->name, 0, 2)), 'city' => $t->city];
        if ($full) {
            $out += ['legal_name' => $t->legal_name, 'license_ref' => $t->license_ref, 'tagline' => $t->tagline, 'tagline_ur' => $t->tagline_ur,
                'default_locale' => $t->default_locale, 'currency' => $t->base_currency, 'support_phone' => $t->support_phone, 'support_email' => $t->support_email,
                'features' => ['dfs' => $t->hasFeature('dfs'), 'wallet' => $t->hasFeature('wallet')]];
        }

        return $out;
    }

    public static function customer(Customer $c): array
    {
        return [
            'id' => $c->id, 'cif_no' => $c->cif_no, 'full_name' => $c->full_name, 'mobile' => $c->mobile, 'email' => $c->email,
            'cnic_masked' => $c->maskedCnic(), 'date_of_birth' => self::day($c->date_of_birth), 'father_husband_name' => $c->father_husband_name,
            'gender' => $c->gender, 'city' => $c->city, 'current_address' => $c->current_address,
            'kyc_status' => self::enum($c->kyc_status), 'identity_locked' => $c->kyc_status?->value === 'passed',
            'member_since' => self::day($c->created_at), 'preferred_locale' => $c->preferred_locale ?? null,
        ];
    }

    public static function wallet(Wallet $w): array
    {
        return [
            'id' => $w->id, 'wallet_no' => $w->wallet_no, 'title' => $w->title, 'status' => self::enum($w->status), 'status_reason' => $w->status_reason,
            'currency' => $w->currency, 'balance' => Money::of($w->balance), 'held_balance' => Money::of($w->held_balance), 'available_balance' => $w->availableBalance(),
            'limits' => ['daily' => Money::of($w->daily_limit), 'per_transaction' => Money::of($w->per_transaction_limit), 'monthly' => Money::of($w->monthly_limit), 'max_balance' => Money::of($w->max_balance)],
            'pin_set' => (bool) $w->pin_hash, 'pin_locked' => $w->pin_attempts >= 5, 'biometric_enabled' => (bool) $w->biometric_enabled,
        ];
    }

    public static function txn(WalletTransaction $t, bool $detail = false): array
    {
        $out = [
            'id' => $t->id, 'reference' => $t->reference, 'type' => self::enum($t->type), 'direction' => $t->direction, 'amount' => Money::of($t->amount),
            'fee' => Money::of($t->fee), 'status' => self::enum($t->status), 'description' => $t->description ?? __($t->type->label()),
            'is_external' => (bool) $t->is_external, 'created_at' => self::date($t->created_at), 'completed_at' => self::date($t->completed_at),
            'has_receipt' => $t->status->value === 'succeeded',
        ];
        if ($detail) {
            $out += ['provider' => $t->provider, 'provider_ref' => $t->paymentOrder?->provider_ref, 'failure_reason' => $t->failure_reason,
                'channel_label' => $t->is_external ? strtoupper((string) $t->provider).' ('.__('simulated').')' : __('Internal wallet ledger'),
                'counterparty' => $t->counterpartyWallet ? \App\Services\Wallet\WalletService::maskName($t->counterpartyWallet->title) : null,
                'awaiting_provider' => in_array($t->status->value, ['pending', 'processing'], true) && (bool) $t->payment_order_id];
        }

        return $out;
    }

    public static function product(Product $p, bool $detail = false): array
    {
        $v = $p->currentVersion;
        $rep = $v?->representativeQuote();
        $out = [
            'id' => $p->id, 'code' => $p->code, 'name' => $p->localizedName(), 'description' => $p->localizedDescription(),
            'category' => self::enum($p->category), 'shariah_structure' => self::enum($p->shariah_structure), 'shariah_board_approved' => (bool) $p->shariah_board_approved,
            'terms' => $v ? [
                'min_amount' => Money::of($v->min_amount), 'max_amount' => Money::of($v->max_amount), 'min_tenure' => (int) $v->min_tenure, 'max_tenure' => (int) $v->max_tenure,
                'frequency' => $v->frequency, 'profit_rate' => (string) $v->profit_rate, 'profit_method' => $v->profit_method,
                'representative' => $rep ? ['instalment' => $rep['instalment'], 'apr' => (string) $rep['apr'], 'amount' => $rep['amount'], 'tenure' => $rep['tenure']] : null,
            ] : null,
        ];
        if ($detail && $v) {
            $out['terms'] += [
                'down_payment_pct' => (string) $v->down_payment_pct, 'min_income' => Money::of($v->min_income), 'guarantors_required' => (int) $v->guarantors_required,
                'requires_vendor' => (bool) $v->requires_vendor, 'cooling_off_hours' => (int) $v->cooling_off_hours, 'cooling_off_waivable' => (bool) $v->cooling_off_waivable,
                'late_payment' => __($v->latePaymentDisclosure()), 'min_age' => (int) $v->min_age, 'max_age' => (int) $v->max_age,
            ];
            $out['required_documents'] = $v->requiredDocuments()->with('documentType')->where('applies_to', 'applicant')->get()->map(fn ($d) => [
                'document_type_id' => $d->document_type_id, 'name' => app()->getLocale() === 'ur' && $d->documentType->name_ur ? $d->documentType->name_ur : $d->documentType->name,
                'mandatory' => (bool) $d->is_mandatory, 'min_amount' => $d->min_amount !== null ? Money::of($d->min_amount) : null,
            ])->values();
        }

        return $out;
    }

    /** Calculator output (server-computed; the app never calculates terms itself). */
    public static function quote(array $q): array
    {
        return [
            'principal' => $q['principal'], 'instalment' => $q['instalment'], 'profit_total' => $q['profit_total'], 'total_payable' => $q['total_payable'],
            'apr' => (string) $q['apr'], 'charges_upfront' => $q['charges_upfront'], 'charges_spread' => $q['charges_spread'], 'net_disbursed' => $q['net_disbursed'],
            'tenure' => (int) $q['tenure'], 'frequency' => $q['frequency'], 'first_due_date' => $q['first_due_date'], 'maturity_date' => $q['maturity_date'],
            'charges' => collect($q['charge_lines'] ?? [])->map(fn ($c) => ['name' => $c['name'], 'amount' => $c['amount'], 'basis' => $c['basis'] ?? null])->values(),
            'schedule' => collect($q['schedule'] ?? [])->map(fn ($r) => ['number' => $r['number'], 'due_date' => $r['due_date'], 'total_due' => $r['total_due']])->values(),
        ];
    }

    /** Customer-facing next action for an application (mirrors the web tracker). */
    public static function applicationAction(LoanApplication $a): ?string
    {
        return match ($a->status->value) {
            'draft' => 'complete_draft', 'returned' => 'respond_objection', 'approved' => 'acknowledge_kfs',
            'kfs_acknowledged' => 'sign_documents', 'cooling_off' => 'cooling_off', default => null,
        };
    }

    /** Tracker stage index 0..7 (Submitted, Review, Approval, KFS, Sign, Cooling-off, Disbursed), null for terminal states. */
    public static function stage(LoanApplication $a): ?int
    {
        return match ($a->status->value) {
            'draft' => -1, 'submitted', 'returned' => 0, 'under_review' => 1, 'pending_approval' => 2, 'approved' => 3, 'kfs_acknowledged' => 4,
            'cooling_off' => 5, 'ready_for_disbursement', 'disbursement_in_progress' => 6, 'disbursed' => 7, default => null,
        };
    }

    public static function application(LoanApplication $a): array
    {
        return [
            'id' => $a->id, 'application_no' => $a->application_no, 'status' => self::enum($a->status), 'stage' => self::stage($a), 'next_action' => self::applicationAction($a),
            'product' => ['id' => $a->product_id, 'name' => $a->product?->localizedName(), 'category' => self::enum($a->product?->category)],
            'requested_amount' => Money::of($a->requested_amount), 'approved_amount' => $a->approved_amount !== null ? Money::of($a->approved_amount) : null,
            'tenure' => (int) $a->tenure, 'frequency' => $a->frequency, 'indicative_instalment' => $a->indicative_instalment !== null ? Money::of($a->indicative_instalment) : null,
            'asset_description' => $a->asset_description, 'asset_price' => $a->asset_price !== null ? Money::of($a->asset_price) : null, 'down_payment' => Money::of($a->down_payment),
            'purpose' => $a->purpose, 'vendor' => $a->vendor ? ['id' => $a->vendor_id, 'name' => $a->vendor->business_name] : null, 'vendor_item_id' => $a->vendor_item_id,
            'created_at' => self::date($a->created_at), 'submitted_at' => self::date($a->first_submitted_at ?? $a->submitted_at),
            'approved_at' => self::date($a->approved_at), 'kfs_acknowledged_at' => self::date($a->kfs_acknowledged_at), 'signed_at' => self::date($a->signed_at),
            'cooling_off_ends_at' => self::date($a->cooling_off_ends_at), 'disbursed_at' => self::date($a->disbursed_at),
            'loan_account_id' => $a->loanAccount?->id,
        ];
    }

    public static function instalment(Instalment $i): array
    {
        return [
            'number' => (int) $i->number, 'due_date' => self::day($i->due_date), 'principal_due' => Money::of($i->principal_due), 'profit_due' => Money::of($i->profit_due),
            'charges_due' => Money::of($i->charges_due), 'late_charge_due' => Money::of($i->late_charge_due), 'total_due' => Money::add($i->total_due, $i->late_charge_due),
            'total_paid' => Money::of($i->total_paid), 'remaining' => Money::sub(Money::add($i->total_due, $i->late_charge_due), $i->total_paid),
            'status' => self::enum($i->status), 'paid_at' => self::date($i->paid_at),
        ];
    }

    public static function loan(LoanAccount $l, bool $detail = false): array
    {
        $next = $l->nextInstalment();
        $total = $l->instalments->count();
        $paid = $l->instalments->filter(fn ($i) => $i->status->value === 'paid')->count();
        $out = [
            'id' => $l->id, 'account_no' => $l->account_no, 'status' => self::enum($l->status), 'is_open' => $l->isOpen(),
            'product' => ['id' => $l->product_id, 'name' => $l->product?->localizedName(), 'category' => self::enum($l->product?->category)],
            'shariah_structure' => self::enum($l->shariah_structure), 'principal' => Money::of($l->principal), 'total_paid' => Money::of($l->total_paid),
            'total_outstanding' => $l->totalOutstanding(), 'overdue_amount' => $l->overdueAmount(), 'dpd' => (int) $l->dpd,
            'next_instalment' => $next ? self::instalment($next) : null, 'instalments_total' => $total, 'instalments_paid' => $paid,
            'disbursed_at' => self::date($l->disbursed_at), 'maturity_date' => self::day($l->maturity_date),
            'noc' => ['no' => $l->noc_no, 'issued_at' => self::date($l->noc_issued_at)],
            'application_id' => $l->loan_application_id,
        ];
        if ($detail) {
            $out += [
                'profit_rate' => (string) $l->profit_rate, 'profit_total' => Money::of($l->profit_total), 'charges_total' => Money::of($l->charges_total),
                'total_receivable' => Money::of($l->total_receivable), 'principal_outstanding' => Money::of($l->principal_outstanding),
                'profit_outstanding' => Money::of($l->profit_outstanding), 'late_charges_outstanding' => Money::of($l->late_charges_outstanding),
                'vendor' => $l->vendor?->business_name, 'tenure' => (int) $l->tenure, 'frequency' => $l->frequency,
                'schedule' => $l->instalments->map(fn ($i) => self::instalment($i))->values(),
            ];
        }

        return $out;
    }

    public static function loanPayment(LoanPayment $p, bool $detail = false): array
    {
        $out = [
            'id' => $p->id, 'reference' => $p->reference, 'receipt_no' => $p->receipt_no, 'amount' => Money::of($p->amount), 'channel' => self::enum($p->channel),
            'status' => self::enum($p->status), 'loan_account_id' => $p->loan_account_id, 'account_no' => $p->loanAccount?->account_no,
            'received_at' => self::date($p->received_at), 'created_at' => self::date($p->created_at), 'failure_reason' => $p->failure_reason,
            'has_receipt' => in_array($p->status->value, ['succeeded', 'reversed'], true),
        ];
        if ($detail) {
            $out['provider_ref'] = $p->paymentOrder?->provider_ref;
            $out['instructions'] = $p->status->value === 'pending' ? self::paymentInstructions($p) : null;
        }

        return $out;
    }

    /** Simulated external payment instructions (clearly labelled; never a live instruction in release 1). */
    public static function paymentInstructions(LoanPayment $p): array
    {
        $acc = (string) $p->loanAccount?->account_no;

        return ['simulated' => true, 'channel' => $p->channel->value] + match ($p->channel->value) {
            'qr_iban' => ['iban' => \App\Models\BankAccount::where('purpose', 'collection')->value('iban'), 'reference' => $acc,
                'qr_payload' => 'SIMULATED|'.$p->reference.'|'.Money::of($p->amount)],
            'one_bill' => ['consumer_number' => preg_replace('/\D/', '', $acc)],
            'easypaisa', 'jazzcash' => ['approve_in_app' => ucfirst($p->channel->value), 'mobile' => $p->customer?->mobile],
            default => ['raast_request_to_pay' => true],
        };
    }

    public static function document(Document $d): array
    {
        return [
            'id' => $d->id, 'title' => $d->title, 'type' => $d->type ? ['code' => $d->type->code, 'name' => app()->getLocale() === 'ur' && $d->type->name_ur ? $d->type->name_ur : $d->type->name] : null,
            'version' => (int) $d->version, 'status' => $d->status, 'mime' => $d->mime, 'size' => (int) $d->size,
            'expires_on' => self::day($d->expires_on), 'is_expired' => method_exists($d, 'isExpired') ? $d->isExpired() : false,
            'expires_soon' => method_exists($d, 'expiresSoon') ? $d->expiresSoon() : false, 'created_at' => self::date($d->created_at),
        ];
    }

    public static function complaint(Complaint $c): array
    {
        return [
            'id' => $c->id, 'ticket_no' => $c->ticket_no, 'subject' => $c->subject, 'category' => self::enum($c->category), 'status' => self::enum($c->status),
            'created_at' => self::date($c->created_at), 'sla_due_at' => self::date($c->sla_due_at), 'resolved_at' => self::date($c->resolved_at), 'resolution' => $c->resolution,
        ];
    }

    public static function device(UserDevice $d, ?UserDevice $current = null): array
    {
        return ['id' => $d->id, 'label' => $d->label, 'platform' => $d->platform, 'app_version' => $d->app_version, 'last_seen_at' => self::date($d->last_seen_at),
            'revoked' => (bool) $d->revoked_at, 'is_current' => $current && $current->id === $d->id, 'biometric_enrolled' => (bool) $d->biometric_enrolled_at];
    }
}
