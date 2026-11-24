<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Payments\Simulation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Base for customer mobile API controllers. Like the web portal's CustomerContext, every record is
 * resolved through the authenticated customer: another customer's id answers 404, never data.
 * Business-rule failures throw App\Exceptions\DomainException → JSON 422 (bootstrap/app.php).
 */
abstract class ApiController extends Controller
{
    protected function user(): User
    {
        $u = auth()->user();
        abort_unless($u && $u->isCustomer() && $u->customer_id, 401);

        return $u;
    }

    protected function customer(): Customer
    {
        return Customer::findOrFail($this->user()->customer_id);
    }

    protected function wallet(): ?Wallet
    {
        return $this->customer()->wallet()->first();
    }

    protected function myWallet(): Wallet
    {
        return $this->wallet() ?? abort(404, __('You do not have a wallet yet. Complete identity verification first.'));
    }

    /** Abort 404 unless the model belongs to the logged-in customer. */
    protected function own($model, string $column = 'customer_id')
    {
        abort_unless($model && (int) $model->{$column} === (int) $this->user()->customer_id, 404);

        return $model;
    }

    /**
     * Idempotency key for a money action. The client sends one UUID per logical attempt (Idempotency-Key header)
     * and reuses it on retries; it is namespaced per user so one customer's key can never replay another's transaction.
     */
    protected function idem(Request $request, string $action): string
    {
        $key = (string) $request->header('Idempotency-Key', '');
        if (! preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $key)) {
            abort(400, __('An Idempotency-Key header (UUID) is required for this request.'));
        }

        return 'api:'.$this->user()->id.':'.$action.':'.strtolower($key);
    }

    /** Demo-only provider scenario; ignored (null) outside demo mode. */
    protected function scenario(Request $request, string $configKey = 'payment_scenarios'): ?string
    {
        $s = $request->input('scenario');

        return Simulation::enabled() && is_string($s) && array_key_exists($s, config("integrations.$configKey")) ? $s : null;
    }

    protected function ok(mixed $data = null, int $status = 200, array $meta = []): JsonResponse
    {
        return response()->json(array_filter(['data' => $data, 'meta' => $meta ?: null], fn ($v) => $v !== null) ?: ['data' => null], $status);
    }

    /** Laravel paginator → {data, meta}. */
    protected function paged($paginator, callable $map): JsonResponse
    {
        return response()->json([
            'data' => collect($paginator->items())->map($map)->values(),
            'meta' => ['page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total(), 'last_page' => $paginator->lastPage()],
        ]);
    }
}
