<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\SaleStatus;
use App\Models\Facility;
use App\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The point of sale's numbers for a dashboard (docs/API_CONTRACT.md, "Sales
 * dashboard"): takings, profit, the fastest-selling products and, across an
 * area, the facilities selling most. Completed sales only.
 *
 * A sale's discount is spread over its lines by value, so a line's revenue is
 * what was actually taken for it. Profit counts only lines whose cost is
 * known (sale_items.cost_total, fixed at the sale); cost_coverage says what
 * share of revenue that is, so a dashboard can say how complete profit is.
 */
class SalesAnalytics
{
    /** A line's share of the sale's total after the discount. */
    public const NET_LINE = 'CASE WHEN sales.subtotal > 0 THEN sale_items.line_total * 1.0 * sales.total / sales.subtotal ELSE 0 END';

    public const NET_COSTED = 'CASE WHEN sale_items.cost_total IS NOT NULL AND sales.subtotal > 0 THEN sale_items.line_total * 1.0 * sales.total / sales.subtotal ELSE 0 END';

    public function __construct(private readonly SaleService $sales) {}

    /**
     * @param  Builder|\Illuminate\Database\Eloquent\Builder|list<int>  $facilityIds  the facilities to count (a subquery selecting ids, or ids)
     * @param  Facility|null  $facility  the one facility, when it is a facility's dashboard: adds stock on hand and slow movers
     * @return array{
     *     date_from: string,
     *     date_to: string,
     *     days: int,
     *     totals: array{sales: int, voided: int, items_sold: int, revenue: int, discounts: int, cost: int, profit: int, margin: float|null, cost_coverage: float|null, average_sale: int},
     *     previous: array{date_from: string, date_to: string, sales: int, revenue: int, profit: int},
     *     daily: list<array{date: string, sales: int, revenue: int, profit: int}>,
     *     by_method: array{cash: int, card: int, transfer: int},
     *     by_category: list<array{category: string, quantity: int, revenue: int}>,
     *     top_products: list<array{product_id: int, name: string, sku: string, unit_of_measure: string, quantity: int, revenue: int, profit: int|null, on_hand: int|null}>,
     *     most_profitable: list<array{product_id: int, name: string, sku: string, unit_of_measure: string, quantity: int, revenue: int, profit: int|null, on_hand: int|null}>,
     *     top_facilities: list<array{facility_id: int, name: string, sales: int, revenue: int, profit: int|null}>,
     *     slow_movers: list<array{product_id: int, name: string, unit_of_measure: string, on_hand: int}>
     * }
     */
    public function dashboard($facilityIds, CarbonImmutable $from, CarbonImmutable $to, ?Facility $facility = null): array
    {
        $days = (int) $from->diffInDays($to) + 1;
        $prevTo = $from->subDay();
        $prevFrom = $prevTo->subDays($days - 1);

        $totals = $this->totals($facilityIds, $from, $to);
        $previous = $this->totals($facilityIds, $prevFrom, $prevTo);

        $products = $this->products($facilityIds, $from, $to);
        $onHand = $facility ? $this->sales->sellable($facility) : null;

        $byProfit = array_values(array_filter($products, fn ($p) => $p['profit'] !== null));
        usort($byProfit, fn ($a, $b) => $b['profit'] <=> $a['profit']);

        return [
            'date_from' => $from->toDateString(),
            'date_to' => $to->toDateString(),
            'days' => $days,
            'totals' => $totals,
            'previous' => [
                'date_from' => $prevFrom->toDateString(),
                'date_to' => $prevTo->toDateString(),
                'sales' => $previous['sales'],
                'revenue' => $previous['revenue'],
                'profit' => $previous['profit'],
            ],
            'daily' => $this->daily($facilityIds, $from, $to),
            'by_method' => $this->byMethod($facilityIds, $from, $to),
            'by_category' => $this->byCategory($products),
            'top_products' => $this->productRows(array_slice($products, 0, 10), $onHand),
            'most_profitable' => $this->productRows(array_slice($byProfit, 0, 5), $onHand),
            'top_facilities' => $facility ? [] : $this->facilities($facilityIds, $from, $to),
            'slow_movers' => $facility ? $this->slowMovers($facility, $onHand ?? [], $products) : [],
        ];
    }

    /** Completed sales of these facilities in the period (Lagos days), joined to nothing. */
    private function sales($facilityIds, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return DB::table('sales')
            ->whereIn('sales.facility_id', $facilityIds)
            ->where('sales.status', SaleStatus::Completed->value)
            ->whereBetween('sales.sold_at', [$from->startOfDay()->utc(), $to->endOfDay()->utc()]);
    }

    private function items($facilityIds, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $this->sales($facilityIds, $from, $to)->join('sale_items', 'sale_items.sale_id', '=', 'sales.id');
    }

    /** @return array{sales: int, voided: int, items_sold: int, revenue: int, discounts: int, cost: int, profit: int, margin: float|null, cost_coverage: float|null, average_sale: int} */
    private function totals($facilityIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $s = $this->sales($facilityIds, $from, $to)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as revenue, COALESCE(SUM(discount), 0) as discounts')->first();
        $i = $this->items($facilityIds, $from, $to)
            ->selectRaw('COALESCE(SUM(sale_items.quantity), 0) as qty, COALESCE(SUM('.self::NET_COSTED.'), 0) as costed, COALESCE(SUM(sale_items.cost_total), 0) as cost')->first();

        $voided = DB::table('sales')
            ->whereIn('sales.facility_id', $facilityIds)
            ->where('sales.status', SaleStatus::Voided->value)
            ->whereBetween('sales.sold_at', [$from->startOfDay()->utc(), $to->endOfDay()->utc()])
            ->count();

        $revenue = (int) $s->revenue;
        $costed = (float) $i->costed;
        $cost = (int) $i->cost;
        $profit = (int) round($costed - $cost);

        return [
            'sales' => (int) $s->n,
            'voided' => $voided,
            'items_sold' => (int) $i->qty,
            'revenue' => $revenue,
            'discounts' => (int) $s->discounts,
            'cost' => $cost,
            'profit' => $profit,
            /** Profit as a share of the revenue whose cost is known; null when none is. */
            'margin' => $costed > 0 ? round($profit / $costed, 4) : null,
            /** Share of revenue whose cost is known (0–1); null without sales. */
            'cost_coverage' => $revenue > 0 ? round(min(1, $costed / $revenue), 4) : null,
            'average_sale' => (int) $s->n > 0 ? (int) round($revenue / (int) $s->n) : 0,
        ];
    }

    /** @return list<array{date: string, sales: int, revenue: int, profit: int}> every day of the period, quiet ones as zeros */
    private function daily($facilityIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $day = self::localDate();
        $sales = $this->sales($facilityIds, $from, $to)
            ->groupByRaw($day)->selectRaw("{$day} as d, COUNT(*) as n, SUM(sales.total) as revenue")
            ->get()->keyBy('d');
        $profit = $this->items($facilityIds, $from, $to)
            ->groupByRaw($day)->selectRaw("{$day} as d, SUM(".self::NET_COSTED.') - COALESCE(SUM(sale_items.cost_total), 0) as profit')
            ->pluck('profit', 'd');

        $out = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $key = $d->toDateString();
            $out[] = [
                'date' => $key,
                'sales' => (int) ($sales[$key]->n ?? 0),
                'revenue' => (int) ($sales[$key]->revenue ?? 0),
                'profit' => (int) round((float) ($profit[$key] ?? 0)),
            ];
        }

        return $out;
    }

    /** sold_at (UTC) as a Lagos calendar date, in SQL. Lagos keeps one offset all year. */
    public static function localDate(): string
    {
        $minutes = (int) (CarbonImmutable::now(config('app.business_timezone'))->getOffset() / 60);

        return DB::connection()->getDriverName() === 'sqlite'
            ? "date(sales.sold_at, '{$minutes} minutes')"
            : "DATE(DATE_ADD(sales.sold_at, INTERVAL {$minutes} MINUTE))";
    }

    /** @return array{cash: int, card: int, transfer: int} */
    private function byMethod($facilityIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $by = $this->sales($facilityIds, $from, $to)->groupBy('payment_method')->selectRaw('payment_method, SUM(total) as total')->pluck('total', 'payment_method');

        return [
            'cash' => (int) ($by[PaymentMethod::Cash->value] ?? 0),
            'card' => (int) ($by[PaymentMethod::Card->value] ?? 0),
            'transfer' => (int) ($by[PaymentMethod::Transfer->value] ?? 0),
        ];
    }

    /**
     * Every product sold in the period, fastest-selling (most units) first.
     *
     * @return list<array{product_id: int, name: string, sku: string, unit_of_measure: string, category: string, quantity: int, revenue: int, profit: int|null}>
     */
    private function products($facilityIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->items($facilityIds, $from, $to)
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->groupBy('sale_items.product_id', 'products.name', 'products.sku', 'products.unit_of_measure', 'products.category')
            ->selectRaw('sale_items.product_id, products.name, products.sku, products.unit_of_measure, products.category,
                SUM(sale_items.quantity) as quantity, SUM('.self::NET_LINE.') as revenue,
                SUM('.self::NET_COSTED.') as costed, SUM(sale_items.cost_total) as cost, COUNT(sale_items.cost_total) as costed_lines')
            ->orderByDesc('quantity')->orderByDesc('revenue')
            ->get()
            ->map(fn ($p) => [
                'product_id' => (int) $p->product_id,
                'name' => $p->name,
                'sku' => $p->sku,
                'unit_of_measure' => $p->unit_of_measure,
                'category' => (string) $p->category,
                'quantity' => (int) $p->quantity,
                'revenue' => (int) round((float) $p->revenue),
                'profit' => (int) $p->costed_lines > 0 ? (int) round((float) $p->costed - (int) $p->cost) : null,
            ])->all();
    }

    /**
     * Products as the dashboard lists them, with stock on hand at a facility
     * (null across an area). Written out key by key so the OpenAPI types know them.
     *
     * @param  list<array{product_id: int, name: string, sku: string, unit_of_measure: string, quantity: int, revenue: int, profit: int|null}>  $rows
     * @param  array<int, int>|null  $onHand
     * @return list<array{product_id: int, name: string, sku: string, unit_of_measure: string, quantity: int, revenue: int, profit: int|null, on_hand: int|null}>
     */
    private function productRows(array $rows, ?array $onHand): array
    {
        return collect($rows)->map(fn (array $p) => [
            'product_id' => (int) $p['product_id'],
            'name' => (string) $p['name'],
            'sku' => (string) $p['sku'],
            'unit_of_measure' => (string) $p['unit_of_measure'],
            'quantity' => (int) $p['quantity'],
            'revenue' => (int) $p['revenue'],
            'profit' => $p['profit'] === null ? null : (int) $p['profit'],
            'on_hand' => $onHand === null ? null : (int) ($onHand[$p['product_id']] ?? 0),
        ])->values()->all();
    }

    /**
     * @param  list<array{category: string, quantity: int, revenue: int}>  $products
     * @return list<array{category: string, quantity: int, revenue: int}>
     */
    private function byCategory(array $products): array
    {
        return collect($products)
            ->groupBy(fn (array $p) => $p['category'] !== '' ? $p['category'] : 'Uncategorised')
            ->map(fn ($rows, $category) => [
                'category' => (string) $category,
                'quantity' => (int) $rows->sum('quantity'),
                'revenue' => (int) $rows->sum('revenue'),
            ])
            ->sortByDesc('revenue')->values()->all();
    }

    /** @return list<array{facility_id: int, name: string, sales: int, revenue: int, profit: int|null}> the ten taking most */
    private function facilities($facilityIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sales = $this->sales($facilityIds, $from, $to)
            ->join('facilities', 'facilities.id', '=', 'sales.facility_id')
            ->groupBy('sales.facility_id', 'facilities.name')
            ->selectRaw('sales.facility_id, facilities.name, COUNT(*) as n, SUM(sales.total) as revenue')
            ->orderByDesc('revenue')->limit(10)->get();
        $profit = $this->items($facilityIds, $from, $to)
            ->whereIn('sales.facility_id', $sales->pluck('facility_id'))
            ->groupBy('sales.facility_id')
            ->selectRaw('sales.facility_id, SUM('.self::NET_COSTED.') - COALESCE(SUM(sale_items.cost_total), 0) as profit, COUNT(sale_items.cost_total) as costed_lines')
            ->get()->keyBy('facility_id');

        return $sales->map(fn ($f) => [
            'facility_id' => (int) $f->facility_id,
            'name' => $f->name,
            'sales' => (int) $f->n,
            'revenue' => (int) $f->revenue,
            // Null while nothing it sold has a known cost.
            'profit' => (int) ($profit[$f->facility_id]->costed_lines ?? 0) > 0 ? (int) round((float) $profit[$f->facility_id]->profit) : null,
        ])->all();
    }

    /**
     * Priced products with sellable stock that didn't sell at all in the
     * period, most stock first: money sitting on the shelf.
     *
     * @param  array<int, int>  $onHand
     * @param  list<array{product_id: int}>  $sold
     * @return list<array{product_id: int, name: string, unit_of_measure: string, on_hand: int}>
     */
    private function slowMovers(Facility $facility, array $onHand, array $sold): array
    {
        $soldIds = array_column($sold, 'product_id');
        $idle = array_filter($onHand, fn ($qty, $id) => $qty > 0 && ! in_array($id, $soldIds, true), ARRAY_FILTER_USE_BOTH);
        if (! $idle) {
            return [];
        }
        $products = Product::whereKey(array_keys($idle))->where('is_active', true)->get();
        $prices = $this->sales->prices($facility, $products);

        return $products
            ->filter(fn (Product $p) => $prices[$p->id]['price'] !== null)
            ->sortByDesc(fn (Product $p) => $idle[$p->id])
            ->take(10)
            ->map(fn (Product $p) => ['product_id' => $p->id, 'name' => $p->name, 'unit_of_measure' => $p->unit_of_measure, 'on_hand' => (int) $idle[$p->id]])
            ->values()->all();
    }
}
