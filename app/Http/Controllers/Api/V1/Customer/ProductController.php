<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Resources\Api\Present;
use App\Models\Product;
use App\Models\Vendor;
use App\Models\VendorItem;
use App\Services\Products\EligibilityService;
use App\Services\Products\FinancingCalculator;
use App\Support\Money;
use Illuminate\Http\Request;

/** Tenant product catalogue, server-side calculator and eligibility hints (DFS §1.2, §2.2). */
class ProductController extends ApiController
{
    private function catalog()
    {
        return Product::with('currentVersion')->where('is_active', true)->where('show_in_catalog', true)->whereNull('parent_id')->where('is_staff_product', false);
    }

    private function visible(Product $product): Product
    {
        abort_unless($product->is_active && $product->show_in_catalog && ! $product->is_staff_product && $product->currentVersion, 404);

        return $product;
    }

    public function index(Request $request)
    {
        $request->validate(['category' => 'nullable|string|max:40']);
        $products = $this->catalog()->when($request->input('category'), fn ($q, $c) => $q->where('category', $c))->orderBy('sort')->orderBy('name')->get();
        $categories = $this->catalog()->distinct()->pluck('category')->map(fn ($c) => Present::enum($c))->values();

        return $this->ok(['products' => $products->map(fn ($p) => Present::product($p))->values(), 'categories' => $categories]);
    }

    public function show(Product $product)
    {
        return $this->ok(Present::product($this->visible($product), true));
    }

    /** Indicative quote + eligibility issues. All figures are computed by the server's FinancingCalculator. */
    public function quote(Request $request, Product $product, FinancingCalculator $calc, EligibilityService $eligibility)
    {
        $v = $this->visible($product)->currentVersion;
        $data = $request->validate(['amount' => 'required|numeric|min:1|max:1000000000', 'tenure' => 'required|integer|min:1|max:520']);
        $amount = Money::of($data['amount']);
        $tenure = (int) $data['tenure'];
        if (Money::lt($amount, $v->min_amount) || Money::gt($amount, $v->max_amount) || $tenure < $v->min_tenure || $tenure > $v->max_tenure) {
            return $this->ok(['quote' => null, 'issues' => [__('Choose an amount between :a and :b and a tenure between :c and :d.', ['a' => Money::format($v->min_amount),
                'b' => Money::format($v->max_amount), 'c' => $v->min_tenure, 'd' => $v->max_tenure])], 'eligible' => false]);
        }
        $issues = $eligibility->check($this->customer(), $v, $amount, $tenure, null, false);

        return $this->ok(['quote' => Present::quote($calc->quote($v, $amount, $tenure)), 'issues' => array_values($issues), 'eligible' => ! $issues,
            'kyc_passed' => $this->customer()->kyc_status->value === 'passed']);
    }

    /** Dealers for vendor-financed products (only those matching this product's asset category). */
    public function vendors(Product $product)
    {
        $this->visible($product);

        return $this->ok(Vendor::forProduct($product)->where('kind', 'asset')->where('status', 'active')->orderBy('business_name')->get()
            ->map(fn ($v) => ['id' => $v->id, 'name' => $v->business_name, 'city' => $v->city])->values());
    }

    public function items(Product $product, int $vendor)
    {
        $this->visible($product);

        return $this->ok(VendorItem::forProduct($product)->where('vendor_id', $vendor)->orderBy('name')->get()
            ->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'price' => Money::of($i->price),
                'suggested_down_payment' => Money::pct($i->price, (string) $product->currentVersion->down_payment_pct)])->values());
    }
}
