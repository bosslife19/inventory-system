<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product (and batch) on a sale, with the issue it posted to the Stock Card. */
class SaleItem extends Model
{
    protected $fillable = [
        'sale_id', 'product_id', 'batch_id', 'quantity', 'unit_price', 'unit_cost', 'line_total', 'cost_total', 'stock_transaction_id', 'void_transaction_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'line_total' => 'integer',
            'unit_cost' => 'integer',
            'cost_total' => 'integer',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }
}
