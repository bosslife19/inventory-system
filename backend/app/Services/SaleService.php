<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\SaleStatus;
use App\Enums\TransactionType;
use App\Models\Facility;
use App\Models\FacilityProductPrice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockBalance;
use App\Models\User;
use App\Support\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Point of sale at an SDP (docs/API_CONTRACT.md, "Point of sale").
 *
 * A sale posts one `issue` per line through StockLedgerService, all or
 * nothing, so the Stock Card stays the one record of stock and every ledger
 * rule (enough stock, no expired batch, no back-dating) applies. A
 * batch-tracked product sold without a batch is taken from the batches on
 * hand that expire first (FEFO), split across them if need be. Prices come
 * from the server — the facility's own, else the catalog's — never the
 * client. Voiding posts an `adjustment_in` per line; nothing is deleted.
 */
class SaleService
{
    public function __construct(private readonly StockLedgerService $ledger, private readonly CostBasis $costs) {}

    /**
     * What the facility's price for each product is: its own, else the
     * catalog's; null when neither is set (it can't be sold).
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, array{price: int|null, source: 'facility'|'catalog'|null}>
     */
    public function prices(Facility $facility, Collection $products): array
    {
        $own = FacilityProductPrice::query()->where('facility_id', $facility->id)
            ->whereIn('product_id', $products->pluck('id'))->pluck('price', 'product_id');

        return $products->mapWithKeys(fn (Product $p) => [$p->id => match (true) {
            $own->has($p->id) => ['price' => (int) $own[$p->id], 'source' => 'facility'],
            $p->selling_price !== null => ['price' => $p->selling_price, 'source' => 'catalog'],
            default => ['price' => null, 'source' => null],
        }])->all();
    }

    /**
     * Stock that can be sold today per product: unbatched stock, plus
     * batches that haven't expired.
     *
     * @return array<int, int> product_id => quantity
     */
    public function sellable(Facility $facility, ?CarbonImmutable $on = null): array
    {
        $on ??= CarbonImmutable::today(config('app.business_timezone'));

        return StockBalance::query()
            ->where('stock_balances.facility_id', $facility->id)
            ->where('stock_balances.quantity_on_hand', '>', 0)
            ->leftJoin('batches', 'batches.id', '=', 'stock_balances.batch_id')
            ->where(fn ($q) => $q->whereNull('stock_balances.batch_id')->orWhere('batches.expiry_date', '>', $on->toDateString()))
            ->groupBy('stock_balances.product_id')
            ->selectRaw('stock_balances.product_id, SUM(stock_balances.quantity_on_hand) as qty')
            ->pluck('qty', 'product_id')
            ->map(fn ($q) => (int) $q)
            ->all();
    }

    /**
     * Ring up a sale. 422 keyed items.N.field, discount or amount_tendered
     * when something doesn't add up. A repeated client_reference returns the
     * sale already made (wasRecentlyCreated false).
     *
     * @param  array{sold_at?: string|null, payment_method: string, amount_tendered?: int|null, discount?: int|null, customer_name?: string|null, payment_reference?: string|null, notes?: string|null, items: list<array{product_id: int, quantity: int, batch_no?: string|null}>}  $data
     */
    public function sell(Facility $facility, array $data, User $user, ?string $clientReference = null): Sale
    {
        return DB::transaction(function () use ($facility, $data, $user, $clientReference) {
            // Same lock the ledger takes, so a replayed client_reference can't race the first request.
            Facility::whereKey($facility->id)->lockForUpdate()->firstOrFail();

            if ($clientReference !== null) {
                $existing = Sale::query()->where('facility_id', $facility->id)->where('client_reference', $clientReference)->first();
                if ($existing) {
                    return $existing;
                }
            }

            $tz = config('app.business_timezone');
            $soldAt = isset($data['sold_at']) ? CarbonImmutable::parse($data['sold_at'])->setTimezone($tz) : CarbonImmutable::now($tz);
            $date = $soldAt->startOfDay();

            $products = Product::whereKey(array_column($data['items'], 'product_id'))->get()->keyBy('id');
            $prices = $this->prices($facility, $products);

            // Price every line, and split batch-tracked ones across batches, before anything is posted.
            $lines = [];
            foreach (array_values($data['items']) as $i => $item) {
                $product = $products[$item['product_id']];
                $price = $prices[$product->id]['price'];
                if ($price === null) {
                    throw ValidationException::withMessages(["items.{$i}.product_id" => 'Line '.($i + 1)." ({$product->name}): no selling price is set for it here."]);
                }
                foreach ($this->allocate($facility, $product, (int) $item['quantity'], $item['batch_no'] ?? null, $date, $i) as [$batchNo, $qty]) {
                    $lines[] = ['i' => $i, 'product' => $product, 'batch_no' => $batchNo, 'quantity' => $qty, 'unit_price' => $price];
                }
            }

            $subtotal = array_sum(array_map(fn ($l) => $l['quantity'] * $l['unit_price'], $lines));
            $discount = (int) ($data['discount'] ?? 0);
            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['discount' => 'The discount can’t be more than the sale ('.self::naira($subtotal).').']);
            }
            $total = $subtotal - $discount;

            $method = PaymentMethod::from($data['payment_method']);
            $tendered = isset($data['amount_tendered']) ? (int) $data['amount_tendered'] : null;
            if ($method === PaymentMethod::Cash && $tendered !== null && $tendered < $total) {
                throw ValidationException::withMessages(['amount_tendered' => 'The cash handed over is less than the total ('.self::naira($total).').']);
            }

            $sale = Sale::create([
                'facility_id' => $facility->id,
                'sold_at' => $soldAt->utc(), // stored in UTC like every timestamp
                'sold_by' => $user->id,
                'customer_name' => $data['customer_name'] ?? null,
                'payment_method' => $method,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'total' => $total,
                'amount_tendered' => $tendered,
                'change_due' => $tendered !== null ? max(0, $tendered - $total) : 0,
                'payment_reference' => $data['payment_reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'client_reference' => $clientReference,
            ]);
            $sale->update(['sale_no' => sprintf('SALE-%06d', $sale->id)]);

            foreach ($lines as $line) {
                try {
                    $issue = $this->ledger->record(
                        facility: $facility,
                        product: $line['product'],
                        type: TransactionType::Issue,
                        quantity: $line['quantity'],
                        transactionDate: $date,
                        performedBy: $user,
                        batchNo: $line['batch_no'],
                        voucherNo: $sale->sale_no,
                        counterparty: $sale->customer_name ?: 'Point of sale',
                    );
                } catch (ValidationException $e) {
                    throw DispatchService::lineError($e, $line['i'], $line['product'], 'sold_at');
                }

                // The cost is fixed at the sale, like the price, so later receipts don't move its profit.
                $unitCost = $this->costs->unitCost($facility->id, $line['product'], $issue->batch_id);
                $sale->items()->create([
                    'product_id' => $line['product']->id,
                    'batch_id' => $issue->batch_id,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'unit_cost' => $unitCost,
                    'line_total' => $line['quantity'] * $line['unit_price'],
                    'cost_total' => $unitCost !== null ? $line['quantity'] * $unitCost : null,
                    'stock_transaction_id' => $issue->id,
                ]);
            }

            AuditLog::record('sale.created', "Sale {$sale->sale_no}: ".self::naira($total).' by '.$method->label(), $sale, $facility, actor: $user);

            return $sale;
        });
    }

    /** Cancel a sale: its stock goes back on the Stock Card (adjustment_in per line). The sale stays, marked voided. */
    public function void(Sale $sale, string $reason, User $user): Sale
    {
        return DB::transaction(function () use ($sale, $reason, $user) {
            $facility = Facility::whereKey($sale->facility_id)->lockForUpdate()->firstOrFail();
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->isVoided()) {
                throw ValidationException::withMessages(['reason' => "{$sale->sale_no} is already voided."]);
            }

            $today = CarbonImmutable::today(config('app.business_timezone'));
            foreach ($sale->items()->with(['product', 'batch'])->get() as $item) {
                $back = $this->ledger->record(
                    facility: $facility,
                    product: $item->product,
                    type: TransactionType::AdjustmentIn,
                    quantity: $item->quantity,
                    transactionDate: $today,
                    performedBy: $user,
                    batchNo: $item->batch?->batch_no,
                    voucherNo: $sale->sale_no,
                    comments: "Sale {$sale->sale_no} voided: {$reason}",
                );
                $item->update(['void_transaction_id' => $back->id]);
            }

            $sale->update(['status' => SaleStatus::Voided, 'voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $reason]);
            AuditLog::record('sale.voided', "Sale {$sale->sale_no} voided ({$reason}); stock put back", $sale, $facility, actor: $user);

            return $sale;
        });
    }

    /**
     * Takings over a period: completed sales only, with voided ones counted
     * apart, by payment method and by product.
     *
     * @return array{sales: int, voided: int, items_sold: int, subtotal: int, discounts: int, total: int, by_method: array{cash: int, card: int, transfer: int}, top_products: list<array{product_id: int, name: string, quantity: int, total: int}>}
     */
    public function summary(Facility $facility, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $range = fn ($q) => $q->where('sales.facility_id', $facility->id)
            ->whereBetween('sales.sold_at', [$from->startOfDay()->utc(), $to->endOfDay()->utc()]);

        $completed = Sale::query()->tap($range)->where('status', SaleStatus::Completed);
        $totals = (clone $completed)->selectRaw('COUNT(*) as n, COALESCE(SUM(subtotal),0) as subtotal, COALESCE(SUM(discount),0) as discount, COALESCE(SUM(total),0) as total')->first();
        $byMethod = (clone $completed)->groupBy('payment_method')->selectRaw('payment_method, SUM(total) as total')->pluck('total', 'payment_method');

        $products = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->tap($range)->where('sales.status', SaleStatus::Completed->value)
            ->groupBy('sale_items.product_id', 'products.name')
            ->selectRaw('sale_items.product_id, products.name, SUM(sale_items.quantity) as quantity, SUM(sale_items.line_total) as total')
            ->orderByDesc('total')
            ->get();

        return [
            'sales' => (int) $totals->n,
            'voided' => Sale::query()->tap($range)->where('status', SaleStatus::Voided)->count(),
            'items_sold' => (int) $products->sum('quantity'),
            'subtotal' => (int) $totals->subtotal,
            'discounts' => (int) $totals->discount,
            'total' => (int) $totals->total,
            'by_method' => [
                'cash' => (int) ($byMethod[PaymentMethod::Cash->value] ?? 0),
                'card' => (int) ($byMethod[PaymentMethod::Card->value] ?? 0),
                'transfer' => (int) ($byMethod[PaymentMethod::Transfer->value] ?? 0),
            ],
            'top_products' => $products->take(10)->map(fn ($p) => [
                'product_id' => (int) $p->product_id, 'name' => $p->name, 'quantity' => (int) $p->quantity, 'total' => (int) $p->total,
            ])->values()->all(),
        ];
    }

    /** Set (or with null, clear) a facility's own selling price for a product. */
    public function setPrice(Facility $facility, Product $product, ?int $price, User $user): void
    {
        DB::transaction(function () use ($facility, $product, $price, $user) {
            $key = ['facility_id' => $facility->id, 'product_id' => $product->id];
            if ($price === null) {
                if (FacilityProductPrice::where($key)->delete()) {
                    AuditLog::record('product.price_cleared', "Own price for {$product->sku} at {$facility->name} cleared", $product, $facility, actor: $user);
                }

                return;
            }
            FacilityProductPrice::updateOrCreate($key, ['price' => $price, 'updated_by' => $user->id]);
            AuditLog::record('product.price_set', "Price for {$product->sku} at {$facility->name} set to ".self::naira($price), $product, $facility, actor: $user);
        });
    }

    /**
     * Which batch(es) a line comes from: the one named, or for a batch-tracked
     * product without one, the unexpired batches on hand, soonest expiry first.
     *
     * @return list<array{string|null, int}> [batch_no, quantity]
     */
    private function allocate(Facility $facility, Product $product, int $quantity, ?string $batchNo, CarbonImmutable $date, int $i): array
    {
        if (! $product->requires_batch_tracking || $batchNo !== null) {
            return [[$batchNo, $quantity]];
        }

        $batches = StockBalance::query()
            ->join('batches', 'batches.id', '=', 'stock_balances.batch_id')
            ->where('stock_balances.facility_id', $facility->id)
            ->where('stock_balances.product_id', $product->id)
            ->where('stock_balances.quantity_on_hand', '>', 0)
            ->where('batches.expiry_date', '>', $date->toDateString())
            ->orderBy('batches.expiry_date')->orderBy('batches.id')
            ->get(['batches.batch_no', 'stock_balances.quantity_on_hand']);

        $left = $quantity;
        $out = [];
        foreach ($batches as $b) {
            if ($left === 0) {
                break;
            }
            $take = min($left, (int) $b->quantity_on_hand);
            $out[] = [$b->batch_no, $take];
            $left -= $take;
        }
        if ($left > 0) {
            $have = $quantity - $left;
            throw ValidationException::withMessages(["items.{$i}.quantity" => 'Line '.($i + 1)." ({$product->name}): only {$have} unexpired in stock."]);
        }

        return $out;
    }

    public static function naira(int $amount): string
    {
        return '₦'.number_format($amount);
    }
}
