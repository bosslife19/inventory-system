<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\SaleStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One point-of-sale receipt at an SDP. Its lines were posted as `issue`
 * rows on the Stock Card (SaleService); a voided sale stays, with its
 * stock put back by `adjustment_in` rows. Amounts are whole naira.
 */
class Sale extends Model
{
    protected $fillable = [
        'facility_id', 'sale_no', 'sold_at', 'sold_by', 'customer_name', 'payment_method', 'subtotal', 'discount', 'total',
        'amount_tendered', 'change_due', 'payment_reference', 'notes', 'status', 'voided_at', 'voided_by', 'void_reason', 'client_reference',
    ];

    protected $attributes = [
        'status' => 'completed',
        'discount' => 0,
        'change_due' => 0,
    ];

    protected function casts(): array
    {
        return [
            'sold_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'payment_method' => PaymentMethod::class,
            'status' => SaleStatus::class,
            'subtotal' => 'integer',
            'discount' => 'integer',
            'total' => 'integer',
            'amount_tendered' => 'integer',
            'change_due' => 'integer',
        ];
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sold_by');
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function isVoided(): bool
    {
        return $this->status === SaleStatus::Voided;
    }
}
