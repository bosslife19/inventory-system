<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Product;
use App\Models\StockTransaction;

/**
 * What a unit of stock cost at a facility, for profit on sales and for
 * dispatches carrying their cost down the chain: the unit cost on the
 * latest receipt (or transfer in) of that batch there, else of the product
 * there, else the product's catalog cost_price; null when none is known.
 */
class CostBasis
{
    public function unitCost(int $facilityId, Product $product, ?int $batchId): ?int
    {
        $costed = StockTransaction::query()
            ->where('facility_id', $facilityId)
            ->where('product_id', $product->id)
            ->whereIn('transaction_type', [TransactionType::Receipt, TransactionType::TransferIn])
            ->whereNotNull('unit_cost')
            ->orderByDesc('transaction_date')->orderByDesc('id');

        if ($batchId !== null) {
            $cost = (clone $costed)->where('batch_id', $batchId)->value('unit_cost');
            if ($cost !== null) {
                return (int) $cost;
            }
        }

        $cost = $costed->value('unit_cost');

        return $cost !== null ? (int) $cost : $product->cost_price;
    }
}
