<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Enums\ApplicationStatus;
use App\Enums\KycStatus;
use App\Http\Resources\Api\Present;
use App\Models\ContentItem;
use App\Models\LoanAccount;
use App\Models\LoanApplication;
use App\Models\LoanPayment;
use App\Models\WalletTransaction;
use App\Support\Money;
use Illuminate\Http\Request;

/** Session bootstrap (/me) and the home dashboard aggregate (mirrors App\Livewire\Customer\Home). */
class HomeController extends ApiController
{
    public function me()
    {
        $u = $this->user();
        $c = $this->customer();
        $w = $c->wallet()->first();

        return $this->ok([
            'user' => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'mobile' => $u->mobile, 'locale' => $u->locale, 'mobile_verified' => (bool) $u->mobile_verified_at],
            'customer' => Present::customer($c),
            'tenant' => Present::tenant($u->tenant, true),
            'wallet' => $w ? Present::wallet($w) : null,
            'onboarding_required' => ! $u->mobile_verified_at || $c->kyc_status === KycStatus::NotStarted,
            'unread_notifications' => $u->unreadNotifications()->count(),
        ]);
    }

    public function locale(Request $request)
    {
        $request->validate(['locale' => 'required|in:en,ur']);
        $u = $this->user();
        $u->forceFill(['locale' => $request->input('locale')])->save();
        $u->customer?->forceFill(['preferred_locale' => $request->input('locale')])->save();

        return $this->ok(['locale' => $u->locale]);
    }

    /** The one most important next step (same priority order as the web home). */
    private function nextStep($c, $actionable, $loans): array
    {
        if ($c->kyc_status !== KycStatus::Passed) {
            return match ($c->kyc_status) {
                KycStatus::Failed => ['kind' => 'kyc_failed', 'tone' => 'red', 'title' => __('We could not verify your identity'), 'body' => __('Please visit a branch with your original CNIC, or contact support.'), 'action' => 'support'],
                KycStatus::PendingReview => ['kind' => 'kyc_review', 'tone' => 'amber', 'title' => __('Your verification is under review'), 'body' => __('Our team is checking your details. We will notify you as soon as it is done.'), 'action' => 'onboarding'],
                default => ['kind' => 'kyc_start', 'tone' => 'amber', 'title' => __('Complete your identity verification'), 'body' => __('Verify your CNIC and selfie to apply for financing and activate your wallet.'), 'action' => 'onboarding'],
            };
        }
        $by = fn (ApplicationStatus $s) => $actionable->first(fn ($a) => $a->status === $s);
        if ($a = $by(ApplicationStatus::Returned)) {
            return ['kind' => 'application_returned', 'tone' => 'amber', 'title' => __('Your application needs your response'), 'body' => __(':no – our team asked for more information.', ['no' => $a->application_no]), 'action' => 'application', 'id' => $a->id];
        }
        if ($a = $by(ApplicationStatus::Approved)) {
            return ['kind' => 'kfs', 'tone' => 'green', 'title' => __('Your financing is approved'), 'body' => __('Read and acknowledge your Key Fact Statement for :no.', ['no' => $a->application_no]), 'action' => 'application', 'id' => $a->id];
        }
        if ($a = $by(ApplicationStatus::KfsAcknowledged)) {
            return ['kind' => 'sign', 'tone' => 'green', 'title' => __('Sign your financing documents'), 'body' => __('Read each document, then sign with a one-time code.'), 'action' => 'application', 'id' => $a->id];
        }
        if ($a = $by(ApplicationStatus::CoolingOff)) {
            return ['kind' => 'cooling_off', 'tone' => 'blue', 'title' => __('Cooling-off period'), 'body' => __('You can cancel free of charge until :t. After that we disburse.', ['t' => $a->cooling_off_ends_at?->format('d M H:i')]), 'action' => 'application', 'id' => $a->id];
        }
        $due = $loans->map(fn ($l) => [$l, $l->nextInstalment()])->filter(fn ($x) => $x[1])->sortBy(fn ($x) => $x[1]->due_date)->first();
        if ($due) {
            [$loan, $inst] = $due;
            $amount = Money::sub(Money::add($inst->total_due, $inst->late_charge_due), $inst->total_paid);
            $days = (int) today()->diffInDays($inst->due_date, false);
            $when = $days < 0 ? __('overdue by :n day(s)', ['n' => -$days]) : ($days === 0 ? __('due today') : __('due in :n day(s)', ['n' => $days]));

            return ['kind' => 'instalment', 'tone' => $days < 0 ? 'red' : ($days <= 5 ? 'amber' : 'green'), 'title' => __('Instalment :when', ['when' => $when]),
                'body' => Money::format($amount).' · '.$loan->product->localizedName().' · '.$inst->due_date->format('d M Y'), 'action' => 'pay', 'id' => $loan->id, 'amount' => $amount];
        }
        if ($a = $by(ApplicationStatus::Draft)) {
            return ['kind' => 'draft', 'tone' => 'blue', 'title' => __('Finish your application'), 'body' => __('Your :p application is saved as a draft.', ['p' => $a->product->localizedName()]), 'action' => 'draft', 'id' => $a->id, 'product_id' => $a->product_id];
        }

        return ['kind' => 'browse', 'tone' => 'green', 'title' => __('Own what you need, the halal way'), 'body' => __('Explore Shariah-compliant financing for bikes, rickshaws, laptops, solar and more.'), 'action' => 'products'];
    }

    public function home()
    {
        $c = $this->customer();
        $w = $c->wallet()->first();
        $loans = LoanAccount::where('customer_id', $c->id)->whereIn('status', ['active', 'overdue'])->with(['product', 'instalments'])->get();
        $actionable = LoanApplication::where('customer_id', $c->id)->with(['product', 'vendor'])
            ->whereIn('status', [ApplicationStatus::Draft, ApplicationStatus::Returned, ApplicationStatus::Approved, ApplicationStatus::KfsAcknowledged, ApplicationStatus::CoolingOff])->latest()->get();
        $inProgress = LoanApplication::where('customer_id', $c->id)->with(['product', 'vendor'])
            ->whereIn('status', [ApplicationStatus::Submitted, ApplicationStatus::UnderReview, ApplicationStatus::PendingApproval, ApplicationStatus::ReadyForDisbursement, ApplicationStatus::DisbursementInProgress])->latest()->get();
        $tracked = $actionable->first(fn ($a) => $a->status !== ApplicationStatus::Draft) ?? $inProgress->first();

        return $this->ok([
            'customer' => Present::customer($c),
            'next_step' => $this->nextStep($c, $actionable, $loans),
            'tracked_application' => $tracked ? Present::application($tracked) : null,
            'wallet' => $w ? Present::wallet($w) : null,
            'loans' => $loans->map(fn ($l) => Present::loan($l))->values(),
            'action_needed' => $actionable->map(fn ($a) => Present::application($a))->values(),
            'in_progress' => $inProgress->map(fn ($a) => Present::application($a))->values(),
            'recent_transactions' => $w ? WalletTransaction::where('wallet_id', $w->id)->latest('id')->take(5)->get()->map(fn ($t) => Present::txn($t))->values() : [],
            'recent_repayments' => LoanPayment::with('loanAccount')->where('customer_id', $c->id)->latest('id')->take(3)->get()->map(fn ($p) => Present::loanPayment($p))->values(),
            'banners' => ContentItem::whereIn('type', ['banner', 'notice'])->where('is_active', true)->orderBy('sort')->take(3)->get()
                ->map(fn ($b) => ['id' => $b->id, 'type' => $b->type, 'title' => app()->getLocale() === 'ur' && $b->title_ur ? $b->title_ur : $b->title,
                    'body' => app()->getLocale() === 'ur' && $b->body_ur ? $b->body_ur : $b->body])->values(),
            'unread_notifications' => $this->user()->unreadNotifications()->count(),
        ]);
    }
}
