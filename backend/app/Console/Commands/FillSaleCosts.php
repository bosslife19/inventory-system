<?php

namespace App\Console\Commands;

use App\Models\SaleItem;
use App\Services\CostBasis;
use Illuminate\Console\Command;

/**
 * Gives sale lines sold before their cost was known the cost known now (a
 * costed receipt there, else the product's cost_price), so profit covers
 * them. Only fills lines with no cost; a cost fixed at a sale never changes.
 * Scheduled nightly; safe to re-run.
 */
class FillSaleCosts extends Command
{
    protected $signature = 'sales:fill-costs';

    protected $description = 'Fill in the unit cost of sale lines sold before their cost was known';

    public function handle(CostBasis $costs): int
    {
        $filled = 0;

        SaleItem::query()->whereNull('unit_cost')->with(['product', 'sale:id,facility_id'])
            ->chunkById(500, function ($items) use ($costs, &$filled) {
                foreach ($items as $item) {
                    $cost = $costs->unitCost($item->sale->facility_id, $item->product, $item->batch_id);
                    if ($cost !== null) {
                        $item->update(['unit_cost' => $cost, 'cost_total' => $cost * $item->quantity]);
                        $filled++;
                    }
                }
            });

        $this->info("Filled the cost of {$filled} sale line".($filled === 1 ? '' : 's').'.');

        return self::SUCCESS;
    }
}
