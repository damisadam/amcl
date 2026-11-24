<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Enums\ApplicationStatus;
use App\Enums\VendorStatus;
use App\Exceptions\DomainException;
use App\Http\Resources\Api\Present;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\LoanApplication;
use App\Models\Objection;
use App\Models\Product;
use App\Models\SignatureRequest;
use App\Models\Vendor;
use App\Services\Audit\Auditor;
use App\Services\Documents\DocumentStore;
use App\Services\Identity\OtpService;
use App\Services\Lending\AgreementService;
use App\Services\Lending\ApplicationService;
use App\Services\Lending\CustomerApplicationActions;
use App\Services\Lending\MurabahaService;
use App\Services\Products\FinancingCalculator;
use App\Support\Money;
use Illuminate\Http\Request;

/**
 * Financing applications (DFS §2–§3) for the mobile app; mirrors the web Apply wizard and application
 * detail. Customers can only act on their own applications and only through ApplicationService /
 * AgreementService, which own every status transition. The app never approves, prices or changes status.
 */
class ApplicationController extends ApiController
{
    private function find(int $id): LoanApplication
    {
        return $this->own(LoanApplication::with(['product', 'productVersion', 'vendor', 'loanAccount'])->find($id));
    }

    public function index(Request $request)
    {
        $c = $this->customer();
        $p = LoanApplication::with(['product', 'vendor', 'loanAccount'])->where('customer_id', $c->id)->latest('id')->paginate(min(50, (int) $request->input('per_page', 20)));

        return $this->paged($p, fn ($a) => Present::application($a));
    }

    // ------------------------------------------------------------------ draft (terms → guarantors → documents → submit)

    private function termsData(Request $request, Product $product): array
    {
        $v = $product->currentVersion;
        $rules = ['tenure' => "required|integer|min:{$v->min_tenure}|max:{$v->max_tenure}", 'purpose' => 'required|string|min:3|max:500'];
        $rules += $v->requires_vendor
            ? ['vendor_id' => 'required|integer', 'vendor_item_id' => 'nullable|integer', 'asset_price' => 'required|numeric|min:1', 'down_payment' => 'required|numeric|min:0', 'asset_description' => 'required|string|max:255']
            : ['requested_amount' => "required|numeric|min:{$v->min_amount}|max:{$v->max_amount}", 'asset_description' => 'nullable|string|max:255'];
        $d = $request->validate($rules);
        if ($v->requires_vendor && ! Vendor::forProduct($product)->whereKey($d['vendor_id'])->where('status', VendorStatus::Active->value)->exists()) {
            throw new DomainException(__('Select an active vendor.'));
        }
        $data = ['tenure' => (int) $d['tenure'], 'purpose' => $d['purpose']];

        return $data + ($v->requires_vendor
            ? ['vendor_id' => $d['vendor_id'], 'vendor_item_id' => $d['vendor_item_id'] ?? null, 'asset_price' => $d['asset_price'], 'down_payment' => $d['down_payment'], 'asset_description' => $d['asset_description']]
            : ['requested_amount' => Money::of($d['requested_amount']), 'asset_description' => $d['asset_description'] ?? null]);
    }

    public function store(Request $request, ApplicationService $svc)
    {
        $request->validate(['product_id' => 'required|integer']);
        $product = Product::with('currentVersion')->where('is_active', true)->where('show_in_catalog', true)->where('is_staff_product', false)->findOrFail($request->input('product_id'));
        $c = $this->customer();
        if ($c->kyc_status->value !== 'passed') {
            throw new DomainException(__('Please complete identity verification first.'));
        }
        abort_unless($product->currentVersion, 404);
        $app = $svc->createDraft($c, $product, $this->termsData($request, $product), $this->user(), 'mobile');

        return $this->ok($this->detail($app->fresh()), 201);
    }

    public function update(Request $request, int $application, ApplicationService $svc)
    {
        $app = $this->find($application);
        if (! $app->isEditableByCustomer()) {
            throw new DomainException(__('This application can no longer be changed.'));
        }
        $svc->updateDraft($app, $this->termsData($request, $app->product), $this->user());

        return $this->ok($this->detail($app->fresh()));
    }

    public function addGuarantor(Request $request, int $application, ApplicationService $svc)
    {
        $app = $this->find($application);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'cnic' => ['required', 'regex:/^\d{5}-\d{7}-\d$/'],
            'mobile' => ['required', 'regex:/^(\+92|92|0)3\d{9}$/'],
            'relation' => 'required|string|max:30',
            'address' => 'nullable|string|max:255',
            'occupation' => 'nullable|string|max:100',
            'monthly_income' => 'nullable|numeric|min:0',
            'consent' => 'accepted',
        ], ['cnic.regex' => __('CNIC must be in the format 12345-1234567-1.'), 'consent.accepted' => __('The guarantor must consent to verification and credit checks.')]);
        $data['monthly_income'] = $data['monthly_income'] ?? 0;
        $data['mobile'] = \App\Services\Kyc\OnboardingService::normaliseMobile($data['mobile']);
        $svc->addGuarantor($app, $data, $this->user());

        return $this->ok($this->detail($app->fresh()), 201);
    }

    public function removeGuarantor(int $application, int $guarantor)
    {
        $app = $this->find($application);
        if (! $app->isEditableByCustomer()) {
            throw new DomainException(__('This application can no longer be changed.'));
        }
        $app->guarantors()->findOrFail($guarantor)->delete();
        Auditor::record('application.guarantor_removed', $app, [], ['guarantor_id' => $guarantor]);

        return $this->ok($this->detail($app->fresh()));
    }

    public function uploadDocument(Request $request, int $application, DocumentStore $store)
    {
        $app = $this->find($application);
        $request->validate(['document_type_id' => 'required|integer', 'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:5120']);
        // Only document types this product version asks for can be attached.
        $allowed = $app->productVersion->requiredDocuments()->where('applies_to', 'applicant')->pluck('document_type_id')->all();
        abort_unless(in_array((int) $request->input('document_type_id'), array_map('intval', $allowed), true) && $app->isEditableByCustomer(), 422, __('This document cannot be attached to the application.'));
        $store->store($request->file('file'), $app, DocumentType::findOrFail($request->input('document_type_id')), $this->user());

        return $this->ok($this->detail($app->fresh()), 201);
    }

    public function submit(int $application, ApplicationService $svc)
    {
        $app = $this->find($application);
        $svc->submit($app, $this->user());

        return $this->ok($this->detail($app->fresh()));
    }

    // ------------------------------------------------------------------ detail

    public function show(int $application)
    {
        $app = $this->find($application);
        if ($app->status === ApplicationStatus::CoolingOff && $app->isCoolingOffElapsed()) {
            app(AgreementService::class)->completeCoolingOff($app);
            $app = $this->find($application);
        }
        $app->objections()->where('visible_to_customer', true)->whereNull('seen_at')->update(['seen_at' => now()]);

        return $this->ok($this->detail($app));
    }

    private function unread(LoanApplication $app)
    {
        return SignatureRequest::with('documentType')->where('loan_application_id', $app->id)->where('signer_type', 'applicant')
            ->where('signing_method', 'digital')->whereIn('status', ['sent', 'pending'])->whereNull('viewed_at')->get();
    }

    private function detail(LoanApplication $app): array
    {
        $app->load(['product', 'productVersion', 'vendor', 'guarantors', 'kfs', 'signatureRequests.documentType', 'loanAccount']);
        $v = $app->productVersion;
        $kfs = $app->kfs;
        $editable = $app->isEditableByCustomer();
        $financed = $app->financedAmount();
        $required = $v->requiredDocuments()->with('documentType')->where('applies_to', 'applicant')
            ->where(fn ($q) => $q->whereNull('min_amount')->orWhere('min_amount', '<=', $financed))->get();
        $have = Document::where(function ($q) use ($app) {
            $q->where(fn ($q) => $q->where('documentable_type', $app->getMorphClass())->where('documentable_id', $app->id))
                ->orWhere(fn ($q) => $q->where('documentable_type', $app->customer->getMorphClass())->where('documentable_id', $app->customer_id));
        })->whereNotIn('status', ['rejected', 'superseded'])->get()->keyBy('document_type_id');
        $disb = $app->disbursements()->latest('id')->first();
        $status = $app->status->value;

        return Present::application($app) + [
            'terms' => ['requires_vendor' => (bool) $v->requires_vendor, 'guarantors_required' => (int) $v->guarantors_required, 'min_amount' => Money::of($v->min_amount),
                'max_amount' => Money::of($v->max_amount), 'min_tenure' => (int) $v->min_tenure, 'max_tenure' => (int) $v->max_tenure,
                'down_payment_pct' => (string) $v->down_payment_pct, 'cooling_off_waivable' => (bool) $v->cooling_off_waivable, 'cooling_off_hours' => (int) $v->cooling_off_hours],
            'editable' => $editable,
            'guarantors' => $app->guarantors->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'relation' => $g->relation,
                'cnic_masked' => substr($g->cnic, 0, 5).'-*******-'.substr($g->cnic, -1), 'mobile' => $g->mobile, 'verification_status' => $g->verification_status])->values(),
            'required_documents' => $required->map(fn ($r) => ['document_type_id' => $r->document_type_id,
                'name' => app()->getLocale() === 'ur' && $r->documentType->name_ur ? $r->documentType->name_ur : $r->documentType->name,
                'mandatory' => (bool) $r->is_mandatory, 'uploaded' => ($h = $have->get($r->document_type_id)) ? ['id' => $h->id, 'version' => (int) $h->version, 'status' => $h->status] : null])->values(),
            'checklist' => $editable ? array_values(app(ApplicationService::class)->submissionChecklist($app)) : [],
            'objections' => $app->objections()->where('visible_to_customer', true)->get()->map(fn (Objection $o) => ['id' => $o->id, 'body' => $o->body,
                'status' => $o->status, 'response' => $o->response, 'created_at' => Present::date($o->created_at)])->values(),
            'history' => $app->histories()->where('visible_to_customer', true)->get()->map(fn ($h) => ['status' => Present::enum($h->to_status),
                'comment' => $h->comment, 'at' => Present::date($h->created_at)])->values(),
            'kfs' => $kfs && in_array($status, ['approved', 'kfs_acknowledged', 'cooling_off', 'ready_for_disbursement', 'disbursement_in_progress', 'disbursed'], true) ? [
                'version' => (int) $kfs->version, 'generated_at' => Present::date($kfs->generated_at), 'acknowledged_at' => Present::date($kfs->acknowledged_at),
                'acknowledged_locale' => $kfs->acknowledged_locale, 'terms' => $kfs->terms,
                'awaiting_asset_purchase' => $status === 'approved' && ! app(MurabahaService::class)->assetOwnershipConfirmed($app),
            ] : null,
            'signatures' => $app->signatureRequests->map(fn ($s) => ['id' => $s->id, 'document' => __($s->documentType->name), 'document_code' => $s->documentType->code,
                'signer' => $s->signer_type === 'applicant' ? 'you' : 'guarantor', 'signer_name' => $s->signer_type === 'applicant' ? null : $s->signer_name,
                'method' => $s->signing_method, 'status' => $s->status, 'viewed_at' => Present::date($s->viewed_at), 'signed_at' => Present::date($s->signed_at),
                'signed_document_id' => $s->document_id,
                'can_read' => $s->signer_type === 'applicant' && $s->signing_method === 'digital' && in_array($s->status, ['sent', 'pending'], true)])->values(),
            'unread_documents' => $this->unread($app)->map(fn ($r) => __($r->documentType->name))->values(),
            'can_sign' => $status === 'kfs_acknowledged' && $app->signatureRequests->where('signer_type', 'applicant')->where('signing_method', 'digital')->whereIn('status', ['sent', 'pending'])->isNotEmpty(),
            'wet_ink_pending' => $app->signatureRequests->where('status', 'wet_ink_pending')->isNotEmpty(),
            'disbursement' => in_array($status, ['ready_for_disbursement', 'disbursement_in_progress', 'disbursed'], true) ? [
                'reference' => $disb?->reference, 'recipient_name' => $disb?->recipient_name, 'status' => $disb ? Present::enum($disb->status) : null,
                'loan_account_id' => $app->loanAccount?->id, 'loan_account_no' => $app->loanAccount?->account_no] : null,
            'rejection_reason' => $status === 'rejected' ? (ApplicationService::REJECTION_CODES[$app->rejection_code] ?? __('Outside credit policy')) : null,
            'can_withdraw' => in_array($status, ['submitted', 'under_review', 'pending_approval', 'returned'], true),
            'can_reapply' => in_array($status, ['rejected', 'withdrawn', 'cancelled'], true),
            'documents' => $app->documents()->with('type')->where('status', '!=', 'superseded')->latest()->get()->map(fn ($d) => Present::document($d))->values(),
        ];
    }

    // ------------------------------------------------------------------ objections, resubmit, withdraw, reapply

    public function respond(Request $request, int $application, int $objection, CustomerApplicationActions $actions, DocumentStore $store)
    {
        $app = $this->find($application);
        $request->validate(['response' => 'required|string|min:3|max:2000', 'file' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120']);
        $o = Objection::where('loan_application_id', $app->id)->where('visible_to_customer', true)->findOrFail($objection);
        if ($file = $request->file('file')) {
            $store->store($file, $app, DocumentType::where('code', 'JV_SUPPORT')->first(), $this->user(), __('Response to objection #:id', ['id' => $o->id]));
        }
        $actions->respondToObjection($o, $this->user(), $request->input('response'));

        return $this->ok($this->detail($app->fresh()));
    }

    public function resubmit(int $application, ApplicationService $svc)
    {
        $app = $this->find($application);
        $open = $app->objections()->where('visible_to_customer', true)->where('status', 'open')->count();
        if ($open) {
            throw new DomainException(trans_choice('{1} Please respond to the open request before resubmitting.|[2,*] Please respond to all :count open requests before resubmitting.', $open, ['count' => $open]));
        }
        $svc->submit($app, $this->user());

        return $this->ok($this->detail($app->fresh()));
    }

    public function withdraw(Request $request, int $application, ApplicationService $svc)
    {
        $app = $this->find($application);
        $request->validate(['reason' => 'required|string|min:3|max:300']);
        $svc->withdraw($app, $this->user(), $request->input('reason'));

        return $this->ok($this->detail($app->fresh()));
    }

    public function reapply(int $application, ApplicationService $svc)
    {
        $new = $svc->reapply($this->find($application), $this->user());

        return $this->ok($this->detail($new->fresh()), 201);
    }

    // ------------------------------------------------------------------ KFS, e-signature, cooling-off

    public function acknowledgeKfs(Request $request, int $application, AgreementService $agreements)
    {
        $app = $this->find($application);
        $request->validate(['confirm' => 'accepted', 'locale' => 'required|in:en,ur'], ['confirm.accepted' => __('Please confirm you have read and understood the Key Fact Statement.')]);
        $agreements->acknowledgeKfs($app, $this->user(), $request->input('locale'), $request->ip(), 'mobile-app '.substr((string) $request->userAgent(), 0, 400));

        return $this->ok($this->detail($app->fresh()));
    }

    /**
     * The exact document the customer signs (HTML generated by the server). Opening it records "viewed" and the
     * document hash; each document must be opened before the signing code can be requested (QA C4).
     */
    public function signatureDocument(int $application, int $signature, AgreementService $agreements)
    {
        $app = $this->find($application);
        $req = SignatureRequest::where('loan_application_id', $app->id)->where('signer_type', 'applicant')->where('signing_method', 'digital')->findOrFail($signature);
        if (in_array($req->status, ['sent', 'pending'], true)) {
            $agreements->markViewed($req, $this->user());
        }

        return response($agreements->guarantorDocumentHtml($req), 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:"]);
    }

    public function sendSignOtp(int $application, OtpService $otp)
    {
        $app = $this->find($application);
        if (($u = $this->unread($app))->isNotEmpty()) {
            throw new DomainException(__('Please open and read: :d.', ['d' => $u->map(fn ($r) => __($r->documentType->name))->join(', ')]));
        }
        if ($app->status !== ApplicationStatus::KfsAcknowledged) {
            throw new DomainException(__('There is nothing to sign right now.'));
        }
        $code = $otp->issue($this->user()->mobile, 'esign');

        return $this->ok(['sent' => true, 'resend_after_seconds' => 30] + (config('integrations.demo_mode') && $code ? ['demo_otp' => $code] : []));
    }

    public function sign(Request $request, int $application, OtpService $otp, AgreementService $agreements)
    {
        $app = $this->find($application);
        $request->validate(['otp' => 'required|digits:6']);
        if (($u = $this->unread($app))->isNotEmpty()) {
            throw new DomainException(__('Please open and read: :d.', ['d' => $u->map(fn ($r) => __($r->documentType->name))->join(', ')]));
        }
        $otp->verify($this->user()->mobile, 'esign', $request->input('otp'));
        $pending = SignatureRequest::where('loan_application_id', $app->id)->where('signer_type', 'applicant')->where('signing_method', 'digital')->whereIn('status', ['sent', 'pending'])->get();
        foreach ($pending as $req) {
            $agreements->sign($req, $this->user(), $request->ip(), 'mobile-app '.substr((string) $request->userAgent(), 0, 400), $req->viewed_hash);
        }

        return $this->ok($this->detail($app->fresh()));
    }

    public function cancel(Request $request, int $application, AgreementService $agreements)
    {
        $app = $this->find($application);
        $request->validate(['reason' => 'required|string|min:3|max:300']);
        $agreements->cancelDuringCoolingOff($app, $this->user(), $request->input('reason'));

        return $this->ok($this->detail($app->fresh()));
    }

    public function waiveCoolingOff(int $application, AgreementService $agreements)
    {
        $app = $this->find($application);
        $agreements->waiveCoolingOff($app, $this->user());

        return $this->ok($this->detail($app->fresh()));
    }
}
