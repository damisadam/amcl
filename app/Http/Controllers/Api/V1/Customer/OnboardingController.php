<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Enums\ConsentType;
use App\Enums\KycStatus;
use App\Exceptions\DomainException;
use App\Http\Resources\Api\Present;
use App\Models\Consent;
use App\Models\DocumentType;
use App\Models\KycVerification;
use App\Services\Audit\Auditor;
use App\Services\Documents\DocumentStore;
use App\Services\Kyc\OnboardingService;
use Illuminate\Http\Request;

/**
 * DFS §1 onboarding & e-KYC for the mobile app; the same steps, rules and services as the web wizard
 * (App\Livewire\Customer\Onboarding): personal → address & income → next of kin → CNIC + selfie →
 * itemised consents → e-KYC (OCR, NADRA Verisys, liveness/face match, sanctions/PEP).
 * AML outcomes are never exposed: an AML hit is reported as a generic "under review".
 */
class OnboardingController extends ApiController
{
    public const STEPS = ['personal', 'address', 'kin', 'documents', 'consents', 'kyc'];

    private function hasDoc($c, string $code): bool
    {
        return $c->documents()->whereHas('type', fn ($q) => $q->where('code', $code))->where('status', '!=', 'superseded')->exists();
    }

    private function consentState($c): array
    {
        return collect(ConsentType::cases())->mapWithKeys(fn ($t) => [$t->value => Consent::where('customer_id', $c->id)->where('consent_type', $t->value)
            ->where('granted', true)->whereNull('withdrawn_at')->exists()])->all();
    }

    private function step($c, array $consents): string
    {
        if (in_array($c->kyc_status, [KycStatus::Passed, KycStatus::Failed, KycStatus::PendingReview, KycStatus::InProgress], true)) {
            return 'kyc';
        }

        return match (true) {
            ! $c->cnic || ! $c->date_of_birth => 'personal',
            ! $c->current_address || ! $c->employment_type => 'address',
            ! $c->nextOfKins()->exists() => 'kin',
            ! $this->hasDoc($c, 'CNIC_FRONT') => 'documents',
            ! $consents['nadra_verification'] || ! $consents['credit_bureau'] => 'consents',
            default => 'kyc',
        };
    }

    /** Identity data can only change before verification starts; afterwards Profile → correction request. */
    private function assertEditable($c): void
    {
        if (in_array($c->kyc_status, [KycStatus::Passed, KycStatus::PendingReview, KycStatus::Failed], true)) {
            throw new DomainException(__('Your identity is verified. Use Profile to request changes.'));
        }
    }

    public function show()
    {
        $u = $this->user();
        $c = $this->customer();
        $consents = $this->consentState($c);
        $kin = $c->nextOfKins()->first();
        $latest = KycVerification::where('customer_id', $c->id)->latest('id')->get()->unique(fn ($v) => $v->step->value)
            ->sortBy(fn ($v) => array_search($v->step->value, ['mobile_otp', 'cnic_ocr', 'nadra_verisys', 'liveness', 'aml_screening']));
        $w = $c->wallet()->first();

        return $this->ok([
            'mobile_verified' => (bool) $u->mobile_verified_at,
            'step' => $this->step($c, $consents),
            'steps' => self::STEPS,
            'kyc_status' => Present::enum($c->kyc_status),
            'personal' => ['full_name' => $c->full_name, 'cnic' => $c->kyc_status === KycStatus::Passed ? $c->maskedCnic() : $c->cnic,
                'cnic_issue_date' => Present::day($c->cnic_issue_date), 'cnic_expiry_date' => Present::day($c->cnic_expiry_date), 'date_of_birth' => Present::day($c->date_of_birth),
                'gender' => $c->gender, 'marital_status' => $c->marital_status, 'father_husband_name' => $c->father_husband_name, 'email' => $c->email],
            'address' => collect(['current_address', 'permanent_address', 'city', 'employment_type', 'occupation', 'employer_name', 'business_name', 'business_type', 'income_source'])
                ->mapWithKeys(fn ($k) => [$k => $c->{$k}])->all() + ['monthly_income' => (string) $c->monthly_income, 'other_income' => (string) $c->other_income, 'existing_obligations' => (string) $c->existing_obligations],
            'kin' => $kin ? $kin->only(['name', 'relation', 'cnic', 'mobile', 'address']) : null,
            'documents' => ['cnic_front' => $this->hasDoc($c, 'CNIC_FRONT'), 'cnic_back' => $this->hasDoc($c, 'CNIC_BACK'), 'selfie' => $this->hasDoc($c, 'SELFIE')],
            'consents' => collect(ConsentType::cases())->map(fn ($t) => ['type' => $t->value, 'label' => __($t->label()), 'text' => __('consents.'.$t->value),
                'mandatory' => in_array($t->value, ['nadra_verification', 'credit_bureau', 'terms_of_use', 'privacy_policy'], true), 'granted' => $consents[$t->value]])->values(),
            'verifications' => $latest->map(fn ($v) => ['step' => $v->step->value, 'label' => __($v->step->label()),
                // AML detail is never shown to the customer
                'status' => Present::enum($v->step->value === 'aml_screening' && $v->status->value === 'manual_review' ? KycStatus::PendingReview : $v->status),
                'score' => $v->step->value !== 'aml_screening' && $v->score ? (string) $v->score : null])->values(),
            'wallet' => $w ? ['wallet_no' => $w->wallet_no, 'status' => Present::enum($w->status), 'pin_set' => (bool) $w->pin_hash] : null,
        ]);
    }

    public function personal(Request $request, OnboardingService $onb)
    {
        $c = $this->customer();
        $this->assertEditable($c);
        $data = $request->validate([
            'full_name' => 'required|string|min:3|max:100',
            'cnic' => ['required', 'regex:/^\d{5}-\d{7}-\d$/'],
            'cnic_issue_date' => 'nullable|date|before_or_equal:today',
            'cnic_expiry_date' => 'nullable|date|after:today',
            'date_of_birth' => 'required|date|before:-18 years|after:-75 years',
            'gender' => 'required|in:male,female,other',
            'marital_status' => 'nullable|in:single,married,widowed,divorced',
            'father_husband_name' => 'required|string|max:100',
            'email' => 'nullable|email|max:150',
        ], [
            'cnic.regex' => __('CNIC must be in the format 12345-1234567-1.'),
            'date_of_birth.before' => __('You must be at least 18 years old.'),
            'cnic_expiry_date.after' => __('Your CNIC has expired. Please renew it with NADRA first.'),
        ]);
        $onb->updateProfile($c, array_map(fn ($v) => $v === '' ? null : $v, $data), $this->user(), 'address');

        return $this->show();
    }

    public function address(Request $request, OnboardingService $onb)
    {
        $c = $this->customer();
        $this->assertEditable($c);
        $data = $request->validate([
            'current_address' => 'required|string|max:255',
            'permanent_address' => 'required|string|max:255',
            'city' => 'required|string|max:80',
            'employment_type' => 'required|in:salaried,self_employed,business,unemployed',
            'occupation' => 'nullable|string|max:100',
            'employer_name' => 'required_if:employment_type,salaried|nullable|string|max:150',
            'business_name' => 'required_if:employment_type,business|nullable|string|max:150',
            'business_type' => 'nullable|string|max:100',
            'income_source' => 'nullable|string|max:100',
            'monthly_income' => 'required|numeric|min:0|max:100000000',
            'other_income' => 'nullable|numeric|min:0|max:100000000',
            'existing_obligations' => 'nullable|numeric|min:0|max:100000000',
        ]);
        $data = array_map(fn ($v) => $v === '' ? null : $v, $data);
        $data['other_income'] ??= 0;
        $data['existing_obligations'] ??= 0;
        $onb->updateProfile($c, $data, $this->user(), 'kin');

        return $this->show();
    }

    public function kin(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'relation' => 'required|in:father,mother,spouse,brother,sister,son,daughter,other',
            'cnic' => ['nullable', 'regex:/^\d{5}-\d{7}-\d$/'],
            'mobile' => ['required', 'regex:/^(\+92|92|0)3\d{9}$/'],
            'address' => 'nullable|string|max:255',
        ], ['mobile.regex' => __('Enter a valid Pakistani mobile number.'), 'cnic.regex' => __('CNIC must be in the format 12345-1234567-1.')]);
        $c = $this->customer();
        $data = array_map(fn ($v) => $v === '' ? null : $v, $data);
        $existing = $c->nextOfKins()->first();
        $existing ? $existing->update($data) : $c->nextOfKins()->create($data);
        Auditor::record('customer.next_of_kin_saved', $c);

        return $this->show();
    }

    /** CNIC front/back and live selfie, captured in-app with the camera and uploaded once (multipart). */
    public function documents(Request $request, DocumentStore $store)
    {
        $c = $this->customer();
        $this->assertEditable($c);
        $request->validate([
            'cnic_front' => ($this->hasDoc($c, 'CNIC_FRONT') ? 'nullable' : 'required').'|image|mimes:jpg,jpeg,png,webp|max:10240',
            'cnic_back' => ($this->hasDoc($c, 'CNIC_BACK') ? 'nullable' : 'required').'|image|mimes:jpg,jpeg,png,webp|max:10240',
            'selfie' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:10240',
        ]);
        foreach (['cnic_front' => 'CNIC_FRONT', 'cnic_back' => 'CNIC_BACK', 'selfie' => 'SELFIE'] as $field => $code) {
            if ($file = $request->file($field)) {
                $store->store($file, $c, DocumentType::where('code', $code)->first(), $this->user(), null, $code === 'CNIC_FRONT' ? $c->cnic_expiry_date?->toDateString() : null);
            }
        }

        return $this->show();
    }

    public function consents(Request $request, OnboardingService $onb)
    {
        $request->validate(['consents' => 'required|array', 'consents.*' => 'boolean']);
        $given = $request->input('consents');
        if (empty($given['nadra_verification']) || empty($given['credit_bureau'])) {
            throw new DomainException(__('NADRA verification and credit bureau consents are required to continue.'));
        }
        $c = $this->customer();
        $items = [];
        foreach (ConsentType::cases() as $t) {
            if (! array_key_exists($t->value, $given)) {
                continue;
            }
            $current = Consent::where('customer_id', $c->id)->where('consent_type', $t->value)->whereNull('withdrawn_at')->latest('id')->first();
            if (! $current || (bool) $current->granted !== (bool) $given[$t->value]) {
                $items[$t->value] = (bool) $given[$t->value];
            }
        }
        if ($items) {
            $onb->recordConsents($c, $items, app()->getLocale(), $request->ip(), 'mobile-app '.substr((string) $request->userAgent(), 0, 400));
        }

        return $this->show();
    }

    public function verify(Request $request, OnboardingService $onb)
    {
        $c = $this->customer();
        if (in_array($c->kyc_status, [KycStatus::Passed, KycStatus::PendingReview, KycStatus::Failed], true)) {
            return $this->show();
        }
        $onb->runEkyc($c, $this->scenario($request, 'kyc_scenarios') ?? 'auto', $this->user());

        return $this->show();
    }
}
