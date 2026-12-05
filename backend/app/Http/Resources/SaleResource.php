<?php

namespace App\Http\Resources;

use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A point-of-sale receipt. Amounts are whole naira.
 *
 * @mixin Sale
 */
class SaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'facility_id' => $this->facility_id,
            /** SALE-000123: also the voucher number on the Stock Card rows it posted. */
            'sale_no' => $this->sale_no,
            'sold_at' => $this->sold_at->toIso8601String(),
            /** @var array{id: int, name: string}|null */
            'sold_by' => $this->seller ? ['id' => $this->seller->id, 'name' => $this->seller->name] : null,
            'customer_name' => $this->customer_name,
            'payment_method' => $this->payment_method,
            'subtotal' => $this->subtotal,
            'discount' => $this->discount,
            'total' => $this->total,
            /** Cash handed over; null when not recorded. */
            'amount_tendered' => $this->amount_tendered,
            'change_due' => $this->change_due,
            /** POS terminal slip or transfer reference. */
            'payment_reference' => $this->payment_reference,
            'notes' => $this->notes,
            'status' => $this->status,
            'voided_at' => $this->voided_at?->toIso8601String(),
            /** @var array{id: int, name: string}|null */
            'voided_by' => $this->voider ? ['id' => $this->voider->id, 'name' => $this->voider->name] : null,
            'void_reason' => $this->void_reason,
            /** @var list<array{id: int, product: array{id: int, name: string, sku: string, unit_of_measure: string}, batch: array{batch_no: string, expiry_date: string}|null, quantity: int, unit_price: int, line_total: int}> */
            'items' => $this->items->map(fn (SaleItem $item) => [
                'id' => $item->id,
                'product' => [
                    'id' => $item->product->id, 'name' => $item->product->name, 'sku' => $item->product->sku,
                    'unit_of_measure' => $item->product->unit_of_measure->value,
                ],
                'batch' => $item->batch ? ['batch_no' => $item->batch->batch_no, 'expiry_date' => $item->batch->expiry_date->toDateString()] : null,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'line_total' => $item->line_total,
            ])->values()->all(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
