<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Enums\ComplaintCategory;
use App\Enums\ConsentType;
use App\Enums\KycStatus;
use App\Http\Resources\Api\Present;
use App\Models\Complaint;
use App\Models\Consent;
use App\Models\ContentItem;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\LoanAccount;
use App\Models\LoanApplication;
use App\Models\UserDevice;
use App\Models\WalletTransaction;
use App\Policies\RecordAccess;
use App\Services\Audit\Auditor;
use App\Services\Documents\DocumentStore;
use App\Services\Identity\ApiTokenService;
use App\Services\Identity\AuthService;
use App\Services\Kyc\ContactChangeService;
use App\Services\Kyc\OnboardingService;
use App\Services\Support\ComplaintService;
use App\Services\Tenancy\TenantSettings;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Transactions, documents, notifications, complaints, profile, consents and devices for the mobile app.
 * Mirrors the web screens Transactions, Documents, Notifications, Support and Profile.
 */
class AccountController extends ApiController
{
    // ------------------------------------------------------------------ wallet transactions

    public function transactions(Request $request)
    {
        $request->validate(['type' => 'nullable|string|max:30', 'status' => 'nullable|string|max:20', 'from' => 'nullable|date', 'to' => 'nullable|date', 'per_page' => 'nullable|integer|min:5|max:50']);
        $w = $this->wallet();
        if (! $w) {
            return response()->json(['data' => [], 'meta' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'last_page' => 1, 'summary' => null]]);
        }
        $q = WalletTransaction::where('wallet_id', $w->id)
            ->when($request->input('type'), fn ($q, $v) => $q->where('type', $v))
            ->when($request->input('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->input('from'), fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($request->input('to'), fn ($q, $v) => $q->whereDate('created_at', '<=', $v));
        $summary = ['count' => (clone $q)->count(),
            'in' => Money::of((clone $q)->where('status', 'succeeded')->where('direction', 'credit')->sum('amount')),
            'out' => Money::of((clone $q)->where('status', 'succeeded')->where('direction', 'debit')->sum('amount'))];
        $p = $q->latest('id')->paginate((int) $request->input('per_page', 20));

        return response()->json(['data' => collect($p->items())->map(fn ($t) => Present::txn($t))->values(),
            'meta' => ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage(), 'summary' => $summary,
                'types' => collect(\App\Enums\WalletTransactionType::cases())->map(fn ($e) => Present::enum($e))->values(),
                'statuses' => collect(\App\Enums\WalletTransactionStatus::cases())->map(fn ($e) => Present::enum($e))->values()]]);
    }

    public function transaction(int $transaction)
    {
        $t = WalletTransaction::with(['paymentOrder', 'counterpartyWallet'])->where('wallet_id', $this->myWallet()->id)->findOrFail($transaction);

        return $this->ok(Present::txn($t, true) + ['receipt' => $t->status->value === 'succeeded' ? [
            'institution' => $t->tenant?->legal_name ?? $t->tenant?->name, 'wallet_no' => $t->wallet->wallet_no, 'customer_name' => $t->wallet->title] : null]);
    }

    // ------------------------------------------------------------------ documents

    private function documentQuery()
    {
        $c = $this->customer();
        $appIds = LoanApplication::where('customer_id', $c->id)->pluck('id');
        $loanIds = LoanAccount::where('customer_id', $c->id)->pluck('id');

        return Document::with('type')->where(function ($q) use ($c, $appIds, $loanIds) {
            $q->where(fn ($q) => $q->where('documentable_type', $c->getMorphClass())->where('documentable_id', $c->id))
                ->orWhere(fn ($q) => $q->where('documentable_type', (new LoanApplication)->getMorphClass())->whereIn('documentable_id', $appIds))
                ->orWhere(fn ($q) => $q->where('documentable_type', (new LoanAccount)->getMorphClass())->whereIn('documentable_id', $loanIds));
        });
    }

    public function documents()
    {
        $docs = $this->documentQuery()->latest('id')->get();

        return $this->ok([
            'current' => $docs->where('status', '!=', 'superseded')->map(fn ($d) => Present::document($d))->values(),
            'previous' => $docs->where('status', 'superseded')->map(fn ($d) => Present::document($d))->values(),
            'upload_types' => DocumentType::whereIn('category', ['identity', 'income', 'business'])->where('is_active', true)->orderBy('name')->get()
                ->map(fn ($t) => ['id' => $t->id, 'code' => $t->code, 'name' => app()->getLocale() === 'ur' && $t->name_ur ? $t->name_ur : $t->name])->values(),
        ]);
    }

    public function uploadDocument(Request $request, DocumentStore $store)
    {
        $request->validate(['document_type_id' => 'required|integer', 'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:5120', 'expires_on' => 'nullable|date|after:today']);
        $type = DocumentType::whereIn('category', ['identity', 'income', 'business'])->findOrFail($request->input('document_type_id'));
        $doc = $store->store($request->file('file'), $this->customer(), $type, $this->user(), null, $request->input('expires_on'));

        return $this->ok(Present::document($doc->load('type')), 201);
    }

    /** Authorised, short-lived download (never a public URL): owner check via RecordAccess, no caching. */
    public function downloadDocument(int $document, DocumentStore $store)
    {
        $doc = Document::with('type')->findOrFail($document); // tenant-scoped
        abort_unless(RecordAccess::canDownload($this->user(), $doc), 404);
        Auditor::record('document.downloaded_mobile', $doc);

        return response($store->contents($doc), 200, [
            'Content-Type' => $doc->mime.($doc->mime === 'text/html' ? '; charset=utf-8' : ''),
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $doc->original_name).'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => $doc->mime === 'text/html' ? "default-src 'none'; style-src 'unsafe-inline'; img-src data:" : "default-src 'none'",
        ]);
    }

    // ------------------------------------------------------------------ notifications

    public function notifications(Request $request)
    {
        $request->validate(['filter' => 'nullable|in:all,unread,read', 'search' => 'nullable|string|max:80']);
        $u = $this->user();
        $p = $u->notifications()
            ->when($request->input('filter') === 'unread', fn ($q) => $q->whereNull('read_at'))
            ->when($request->input('filter') === 'read', fn ($q) => $q->whereNotNull('read_at'))
            ->when(trim((string) $request->input('search')) !== '', fn ($q) => $q->where('data', 'like', '%'.addcslashes(trim($request->input('search')), '%_\\').'%'))
            ->latest()->paginate(20);

        return response()->json(['data' => collect($p->items())->map(fn ($n) => [
            'id' => $n->id, 'event' => $n->data['event'] ?? null, 'title' => $n->data['title'] ?? \Illuminate\Support\Str::headline($n->data['event'] ?? ''),
            'body' => $n->data['body'] ?? null, 'link' => self::deepLink($n->data['url'] ?? null), 'read' => (bool) $n->read_at, 'created_at' => Present::date($n->created_at),
        ])->values(), 'meta' => ['page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'total' => $p->total(), 'unread' => $u->unreadNotifications()->count()]]);
    }

    /** Map a web portal path from a notification to an in-app route (no raw URLs reach the app). */
    public static function deepLink(?string $url): ?array
    {
        if (! $url || ! str_starts_with($url, '/')) {
            return null;
        }
        $path = parse_url($url, PHP_URL_PATH);

        return match (true) {
            (bool) preg_match('#^/app/applications/(\d+)#', $path, $m) => ['screen' => 'application', 'id' => (int) $m[1]],
            (bool) preg_match('#^/app/financing/(\d+)#', $path, $m) => ['screen' => 'loan', 'id' => (int) $m[1]],
            (bool) preg_match('#^/app/support/(\d+)#', $path, $m) => ['screen' => 'complaint', 'id' => (int) $m[1]],
            str_starts_with($path, '/app/wallet') => ['screen' => 'wallet'],
            str_starts_with($path, '/app/transactions') => ['screen' => 'transactions'],
            str_starts_with($path, '/app/pay') => ['screen' => 'pay'],
            str_starts_with($path, '/app/onboarding') => ['screen' => 'onboarding'],
            default => null,
        };
    }

    public function readNotification(string $notification)
    {
        $this->user()->notifications()->findOrFail($notification)->markAsRead();

        return $this->ok(['unread' => $this->user()->unreadNotifications()->count()]);
    }

    public function readAllNotifications()
    {
        $this->user()->unreadNotifications->markAsRead();

        return $this->ok(['unread' => 0]);
    }

    // ------------------------------------------------------------------ complaints & support

    public function complaints()
    {
        return $this->ok([
            'complaints' => Complaint::where('customer_id', $this->customer()->id)->latest('id')->get()->map(fn ($c) => Present::complaint($c))->values(),
            'categories' => collect(ComplaintCategory::cases())->map(fn ($c) => Present::enum($c))->values(),
            'faqs' => ContentItem::where('type', 'faq')->where('is_active', true)->orderBy('sort')->get()->map(fn ($f) => ['id' => $f->id,
                'question' => app()->getLocale() === 'ur' && $f->title_ur ? $f->title_ur : $f->title, 'answer' => app()->getLocale() === 'ur' && $f->body_ur ? $f->body_ur : $f->body])->values(),
            'contacts' => ['phone' => $this->user()->tenant->support_phone, 'email' => $this->user()->tenant->support_email,
                'grievance_officer' => __('Head of Customer Grievances, :t', ['t' => $this->user()->tenant->name]), 'escalation' => __('If unresolved, you may approach the SECP complaint portal.'),
                'resolution_days' => (int) TenantSettings::get('complaints', 'resolution_days')],
            'live_chat' => false,
        ]);
    }

    /** Things a dispute / refund request can be linked to (own wallet transactions and financing only). */
    public function complaintSubjects()
    {
        $c = $this->customer();
        $w = $c->wallet()->first();

        return $this->ok([
            'transactions' => $w ? WalletTransaction::where('wallet_id', $w->id)->latest('id')->take(30)->get()->map(fn ($t) => ['id' => $t->id, 'reference' => $t->reference,
                'label' => $t->reference.' – '.__($t->type->label()).' '.Money::format($t->amount).' ('.$t->created_at->format('d M').')'])->values() : [],
            'loans' => LoanAccount::where('customer_id', $c->id)->get()->map(fn ($l) => ['id' => $l->id, 'label' => $l->account_no.' – '.__('financing')])->values(),
        ]);
    }

    public function openComplaint(Request $request, ComplaintService $svc)
    {
        $d = $request->validate([
            'category' => 'required|in:'.implode(',', ComplaintCategory::values()),
            'subject' => 'required|string|min:5|max:150',
            'description' => 'required|string|min:10|max:3000',
            'transaction_id' => in_array($request->input('category'), ['transaction_dispute', 'refund_request'], true) && ! $request->input('loan_id') ? 'required|integer' : 'nullable|integer',
            'loan_id' => 'nullable|integer',
        ], ['transaction_id.required' => __('Select the transaction this is about.')]);
        $related = null;
        if (! empty($d['transaction_id'])) {
            $related = WalletTransaction::where('wallet_id', $this->myWallet()->id)->findOrFail($d['transaction_id']);
        } elseif (! empty($d['loan_id'])) {
            $related = $this->own(LoanAccount::find($d['loan_id']));
        }
        $c = $svc->open($this->customer(), ComplaintCategory::from($d['category']), $d['subject'], $d['description'], $related, 'mobile', $this->user());

        return $this->ok($this->complaintDetail($c), 201);
    }

    private function complaintDetail(Complaint $c): array
    {
        return Present::complaint($c) + [
            'description' => $c->description,
            'related' => $c->related ? ($c->related->reference ?? $c->related->account_no ?? null) : null,
            'handled_by' => __('Customer Grievances team'), // staff names are not exposed
            'messages' => $c->messages()->where('is_internal', false)->orderBy('id')->get()->map(fn ($m) => ['id' => $m->id, 'body' => $m->body,
                'mine' => (int) $m->user_id === (int) $this->user()->id, 'author' => (int) $m->user_id === (int) $this->user()->id ? __('You') : __('Support'),
                'at' => Present::date($m->created_at)])->values(),
            'can_reply' => $c->status->value !== 'closed',
        ];
    }

    public function complaint(int $complaint)
    {
        return $this->ok($this->complaintDetail($this->own(Complaint::find($complaint))));
    }

    public function replyComplaint(Request $request, int $complaint, ComplaintService $svc)
    {
        $c = $this->own(Complaint::find($complaint));
        $request->validate(['message' => 'required|string|min:2|max:3000']);
        $svc->reply($c, $this->user(), $request->input('message'));

        return $this->ok($this->complaintDetail($c->fresh()));
    }

    // ------------------------------------------------------------------ profile

    public function profile()
    {
        $c = $this->customer();
        $consents = Consent::where('customer_id', $c->id)->orderByDesc('recorded_at')->get();

        return $this->ok([
            'customer' => Present::customer($c),
            'next_of_kin' => ($k = $c->nextOfKins()->first()) ? ['name' => $k->name, 'relation' => $k->relation] : null,
            'change_requests' => $c->changeRequests()->latest()->get()->map(fn ($r) => ['field' => $r->field, 'status' => $r->status, 'created_at' => Present::date($r->created_at)])->values(),
            'consents' => collect(ConsentType::cases())->map(function ($t) use ($consents) {
                $a = $consents->first(fn ($x) => $x->consent_type === $t && $x->granted && ! $x->withdrawn_at);

                return ['type' => $t->value, 'label' => __($t->label()), 'granted' => (bool) $a, 'granted_at' => Present::date($a?->recorded_at),
                    'mandatory' => in_array($t->value, \App\Livewire\Customer\Profile::MANDATORY, true)];
            })->values(),
            'consent_history' => $consents->map(fn ($x) => ['type' => $x->consent_type->value, 'label' => __($x->consent_type->label()), 'granted' => (bool) $x->granted,
                'recorded_at' => Present::date($x->recorded_at), 'withdrawn_at' => Present::date($x->withdrawn_at), 'locale' => $x->locale])->values(),
        ]);
    }

    public function updateContact(Request $request, OnboardingService $onb)
    {
        $d = $request->validate(['current_address' => 'required|string|max:255', 'city' => 'required|string|max:80']);
        $onb->updateProfile($this->customer(), $d, $this->user());

        return $this->profile();
    }

    /** Change login email / mobile: a code is sent to the NEW contact (QA C3). */
    public function startContactChange(Request $request, ContactChangeService $svc)
    {
        $request->validate(['field' => 'required|in:email,mobile',
            'value' => $request->input('field') === 'email' ? 'required|email|max:150' : ['required', 'regex:/^(\+92|92|0)3\d{9}$/']],
            ['value.regex' => __('Enter a valid Pakistani mobile number, e.g. 03001234567.')]);
        $key = 'contact-change:'.$this->user()->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new \App\Exceptions\DomainException(__('Too many requests. Try again in :s seconds.', ['s' => RateLimiter::availableIn($key)]));
        }
        RateLimiter::hit($key, 600);
        $code = $svc->start($this->user(), $request->input('field'), $request->input('value'));

        return $this->ok(['sent' => true] + (config('integrations.demo_mode') && $code ? ['demo_otp' => $code] : []));
    }

    public function confirmContactChange(Request $request, ContactChangeService $svc)
    {
        $request->validate(['field' => 'required|in:email,mobile', 'value' => 'required|string|max:150', 'otp' => 'required|digits:6']);
        $svc->confirm($this->user(), $request->input('field'), $request->input('value'), $request->input('otp'));

        return $this->profile();
    }

    public function requestCorrection(Request $request, OnboardingService $onb)
    {
        $field = $request->input('field');
        $request->validate([
            'field' => 'required|in:cnic,full_name,date_of_birth,father_husband_name',
            'value' => $field === 'cnic' ? ['required', 'regex:/^\d{5}-\d{7}-\d$/'] : ($field === 'date_of_birth' ? 'required|date|before:-18 years' : 'required|string|max:100'),
            'reason' => 'required|string|min:10|max:500',
        ], ['value.regex' => __('CNIC must be in the format 12345-1234567-1.')]);
        abort_unless($this->customer()->kyc_status === KycStatus::Passed, 422, __('Complete your details during onboarding.'));
        $onb->requestChange($this->customer(), $field, $request->input('value'), $request->input('reason'), $this->user());

        return $this->profile();
    }

    public function grantConsent(string $type, Request $request, OnboardingService $onb)
    {
        $t = ConsentType::tryFrom($type) ?? abort(404);
        $onb->recordConsents($this->customer(), [$t->value => true], app()->getLocale(), $request->ip(), 'mobile-app');

        return $this->profile();
    }

    public function withdrawConsent(string $type)
    {
        $t = ConsentType::tryFrom($type) ?? abort(404);
        abort_if(in_array($t->value, \App\Livewire\Customer\Profile::MANDATORY, true), 422, __('Required consents cannot be withdrawn while you have an active account.'));
        $c = $this->customer();
        Consent::where('customer_id', $c->id)->where('consent_type', $t->value)->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);
        Auditor::record('customer.consent_withdrawn', $c, [], ['type' => $t->value]);

        return $this->profile();
    }

    public function changePassword(Request $request, AuthService $auth, ApiTokenService $tokens)
    {
        $request->validate(['current_password' => 'required|string', 'password' => AuthService::passwordRules($this->user()->tenant_id)]);
        $auth->changePassword($this->user(), $request->input('current_password'), $request->input('password'));
        $tokens->revokeUser($this->user(), 'password_changed', $request->attributes->get('api_session')->family);

        return $this->ok(['changed' => true]);
    }

    // ------------------------------------------------------------------ devices & sessions

    public function devices(Request $request)
    {
        $current = $request->attributes->get('api_session')->device;

        return $this->ok(UserDevice::where('user_id', $this->user()->id)->latest('last_seen_at')->get()->map(fn ($d) => Present::device($d, $current))->values());
    }

    public function revokeDevice(Request $request, int $device, ApiTokenService $tokens)
    {
        $d = UserDevice::where('user_id', $this->user()->id)->findOrFail($device);
        abort_if($d->id === $request->attributes->get('api_session')->device?->id, 422, __('Use Sign out to end the session on this device.'));
        $d->update(['revoked_at' => now(), 'is_trusted' => false, 'biometric_public_key' => null, 'biometric_enrolled_at' => null]);
        $tokens->revokeDevice($d, 'device_revoked');
        Auditor::record('auth.device_revoked', $this->user(), [], ['device' => $d->label]);

        return $this->devices($request);
    }

    /** Register/refresh the FCM/APNs push token for this device (stored only; delivery adapter is a backend dependency). */
    public function updateCurrentDevice(Request $request)
    {
        $request->validate(['push_token' => 'nullable|string|max:255', 'app_version' => ['nullable', 'regex:/^\d+\.\d+\.\d+$/']]);
        $d = $request->attributes->get('api_session')->device;
        $d->forceFill(array_filter(['push_token' => $request->input('push_token'), 'app_version' => $request->input('app_version'), 'last_seen_at' => now()], fn ($v) => $v !== null))->save();

        return $this->ok(Present::device($d, $d));
    }
}
