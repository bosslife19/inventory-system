<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Shape validation for POST /facilities/{facility}/sales. Prices, stock,
 * batches and dates are checked by SaleService / StockLedgerService as the
 * sale is posted.
 */
class StoreSaleRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::forUser($this->user())->inspect('create', [Sale::class, $this->route('facility')]);
    }

    protected function prepareForValidation(): void
    {
        // Same normalization as stock transactions: "al2401a " and "AL2401A" are one batch.
        $items = $this->input('items');
        if (is_array($items)) {
            $this->merge(['items' => array_map(function ($item) {
                if (is_array($item) && is_string($item['batch_no'] ?? null)) {
                    $batch = strtoupper(trim($item['batch_no']));
                    $item['batch_no'] = $batch === '' ? null : $batch;
                }

                return $item;
            }, $items)]);
        }
    }

    public function rules(): array
    {
        return [
            /** When it was rung up (ISO 8601); defaults to now. An offline phone sends its own time. Not in the future. */
            'sold_at' => ['nullable', 'date', 'before_or_equal:'.CarbonImmutable::now()->addMinutes(5)->toIso8601String()],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            /** Cash handed over, whole naira; at least the total when given. */
            'amount_tendered' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            /** Whole naira off the whole sale. */
            'discount' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            /** POS terminal slip or transfer reference. */
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            /** Idempotency key: re-sending it returns the sale already made. */
            'client_reference' => ['nullable', 'string', 'max:64'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('organization_id', Tenant::id())->where('is_active', true)],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            /** Optional even for batch-tracked products: without it, the batches expiring soonest are sold first. */
            'items.*.batch_no' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $items = $this->input('items');
                if (! is_array($items)) {
                    return;
                }
                $products = Product::whereKey(array_filter(array_column($items, 'product_id'), 'is_int'))->get()->keyBy('id');
                foreach ($items as $i => $item) {
                    $product = $products[$item['product_id'] ?? null] ?? null;
                    if ($product && ! $product->requires_batch_tracking && ! empty($item['batch_no'])) {
                        $validator->errors()->add("items.{$i}.batch_no", 'Line '.($i + 1).": {$product->name} is not batch-tracked; omit batch_no.");
                    }
                }
            },
        ];
    }
}
