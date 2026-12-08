<?php

namespace App\Reports;

use App\Enums\SaleStatus;
use App\Services\SalesAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Point-of-sale takings and profit over a period, three ways (`view`):
 * by product (default: what sold, what it took and made), by sale (the
 * register, voided sales included and marked) or by day. Same arithmetic as
 * the sales dashboard (SalesAnalytics): a sale's discount is spread over its
 * lines by value, and profit counts only lines whose cost is known.
 */
class SalesReport extends Report
{
    private string $view = 'product';

    public function title(): string
    {
        return 'Sales';
    }

    public function rules(): array
    {
        return [
            /** product (default): one row per facility + product · sale: one row per sale · day: one row per facility + day. */
            'view' => ['nullable', 'in:product,sale,day'],
            /** First day (Y-m-d, Lagos). Default 29 days before `to`. */
            'from' => ['nullable', 'date_format:Y-m-d'],
            /** Last day (Y-m-d, Lagos). Default today. */
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    public function configure(array $filters): void
    {
        $this->view = $filters['view'] ?? 'product';
    }

    public function columns(ReportScope $scope): array
    {
        $money = fn (string $key, string $label) => ['key' => $key, 'label' => $label, 'type' => 'number'];

        return match ($this->view) {
            'sale' => [
                ...$this->placeColumns($scope),
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                ['key' => 'time', 'label' => 'Time', 'type' => 'text'],
                ['key' => 'sale_no', 'label' => 'Sale no.', 'type' => 'text'],
                ['key' => 'customer', 'label' => 'Customer', 'type' => 'text'],
                ['key' => 'payment', 'label' => 'Paid by', 'type' => 'text'],
                ['key' => 'items', 'label' => 'Items', 'type' => 'number'],
                $money('subtotal', 'Subtotal ₦'),
                $money('discount', 'Discount ₦'),
                $money('total', 'Total ₦'),
                $money('cost', 'Cost ₦'),
                $money('profit', 'Profit ₦'),
                ['key' => 'status', 'label' => 'Status', 'type' => 'text'],
                ['key' => 'sold_by', 'label' => 'Sold by', 'type' => 'text'],
            ],
            'day' => [
                ...$this->placeColumns($scope),
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                ['key' => 'sales', 'label' => 'Sales', 'type' => 'number'],
                ['key' => 'items', 'label' => 'Items', 'type' => 'number'],
                $money('takings', 'Takings ₦'),
                $money('discounts', 'Discounts ₦'),
                $money('cash', 'Cash ₦'),
                $money('card', 'Card ₦'),
                $money('transfer', 'Transfer ₦'),
                $money('cost', 'Cost ₦'),
                $money('profit', 'Profit ₦'),
            ],
            default => [
                ...$this->placeColumns($scope),
                ['key' => 'sku', 'label' => 'SKU', 'type' => 'text'],
                ['key' => 'product', 'label' => 'Product', 'type' => 'text'],
                ['key' => 'category', 'label' => 'Category', 'type' => 'text'],
                ['key' => 'quantity', 'label' => 'Sold', 'type' => 'number'],
                ['key' => 'unit', 'label' => 'Unit', 'type' => 'text'],
                ['key' => 'sales', 'label' => 'Sales', 'type' => 'number'],
                $money('takings', 'Takings ₦'),
                $money('cost', 'Cost ₦'),
                $money('profit', 'Profit ₦'),
                ['key' => 'margin', 'label' => 'Margin %', 'type' => 'number'],
                ['key' => 'uncosted', 'label' => 'Sold without a cost', 'type' => 'number'],
            ],
        };
    }

    public function query(ReportScope $scope, array $filters): Builder
    {
        $tz = config('app.business_timezone');
        $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to'], $tz) : CarbonImmutable::today($tz);
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'], $tz) : $to->subDays(29);

        $sales = DB::table('sales')
            ->whereIn('sales.facility_id', $scope->facilityIds())
            ->whereBetween('sales.sold_at', [$from->startOfDay()->utc(), $to->endOfDay()->utc()]);

        return match ($this->view) {
            'sale' => $this->bySale($sales, $filters),
            'day' => $this->byDay($sales, $filters),
            default => $this->byProduct($sales, $filters),
        };
    }

    /** Completed sales' lines, grouped per facility + product, most takings first. */
    private function byProduct(Builder $sales, array $filters): Builder
    {
        $query = $sales->where('sales.status', SaleStatus::Completed->value)
            ->join('sale_items as si', 'si.sale_id', '=', 'sales.id')
            ->join('products as p', 'p.id', '=', 'si.product_id')
            ->groupBy('sales.facility_id', 'f.name', 'l.name', 's.name', 'p.id', 'p.sku', 'p.name', 'p.category', 'p.unit_of_measure')
            ->select([
                'p.sku', 'p.name as product_name', 'p.category', 'p.unit_of_measure',
                DB::raw('SUM(si.quantity) as quantity'),
                DB::raw('COUNT(DISTINCT sales.id) as sales'),
                DB::raw('SUM('.self::line(SalesAnalytics::NET_LINE).') as takings'),
                DB::raw('SUM('.self::line(SalesAnalytics::NET_COSTED).') as costed'),
                DB::raw('SUM(si.cost_total) as cost'),
                DB::raw('SUM(CASE WHEN si.cost_total IS NULL THEN si.quantity ELSE 0 END) as uncosted'),
            ]);
        ReportScope::joinPlace($query, 'sales.facility_id');

        return $this->filterProducts($query, $filters)->orderBy('f.name')->orderByDesc('takings')->orderBy('p.name');
    }

    /** One row per sale, voided ones included and marked, in the order they were made. */
    private function bySale(Builder $sales, array $filters): Builder
    {
        $lines = DB::table('sale_items as si')
            ->groupBy('si.sale_id')
            ->select(['si.sale_id', DB::raw('SUM(si.quantity) as items'), DB::raw('SUM(si.cost_total) as cost'), DB::raw('COUNT(*) - COUNT(si.cost_total) as uncosted_lines')]);

        $query = $sales
            ->joinSub($lines, 'lines', 'lines.sale_id', '=', 'sales.id')
            ->leftJoin('users as u', 'u.id', '=', 'sales.sold_by')
            ->select([
                'sales.id', 'sales.sale_no', 'sales.sold_at', 'sales.customer_name', 'sales.payment_method', 'sales.subtotal',
                'sales.discount', 'sales.total', 'sales.status', 'u.name as sold_by_name', 'lines.items', 'lines.cost', 'lines.uncosted_lines',
            ]);
        ReportScope::joinPlace($query, 'sales.facility_id');

        // Product / category filters: sales with at least one such line.
        if (! empty($filters['product_id']) || ! empty($filters['category'])) {
            $query->whereExists(fn ($q) => $this->filterProducts(
                $q->from('sale_items as fi')->join('products as p', 'p.id', '=', 'fi.product_id')->whereColumn('fi.sale_id', 'sales.id'),
                $filters,
            ));
        }

        return $query->orderBy('sales.sold_at')->orderBy('sales.id');
    }

    /** Completed sales per facility + Lagos day, oldest first. */
    private function byDay(Builder $sales, array $filters): Builder
    {
        $day = SalesAnalytics::localDate();
        $lines = DB::table('sale_items as si')
            ->join('products as p', 'p.id', '=', 'si.product_id')
            ->groupBy('si.sale_id')
            ->select(['si.sale_id', DB::raw('SUM(si.quantity) as items'), DB::raw('SUM(si.cost_total) as cost'), DB::raw('SUM(CASE WHEN si.cost_total IS NOT NULL THEN si.line_total ELSE 0 END) as costed_lines_total')]);
        $this->filterProducts($lines, $filters);

        $query = $sales->where('sales.status', SaleStatus::Completed->value)
            ->joinSub($lines, 'lines', 'lines.sale_id', '=', 'sales.id')
            ->groupBy('sales.facility_id', 'f.name', 'l.name', 's.name', DB::raw($day))
            ->select([
                DB::raw("{$day} as day"),
                DB::raw('COUNT(*) as sales'),
                DB::raw('SUM(lines.items) as items'),
                DB::raw('SUM(sales.total) as takings'),
                DB::raw('SUM(sales.discount) as discounts'),
                DB::raw("SUM(CASE WHEN sales.payment_method = 'cash' THEN sales.total ELSE 0 END) as cash"),
                DB::raw("SUM(CASE WHEN sales.payment_method = 'card' THEN sales.total ELSE 0 END) as card"),
                DB::raw("SUM(CASE WHEN sales.payment_method = 'transfer' THEN sales.total ELSE 0 END) as transfer"),
                // The costed lines' share of each sale's total, after its discount.
                DB::raw('SUM(CASE WHEN sales.subtotal > 0 THEN lines.costed_lines_total * 1.0 * sales.total / sales.subtotal ELSE 0 END) as costed'),
                DB::raw('SUM(lines.cost) as cost'),
                DB::raw('COUNT(lines.cost) as costed_sales'),
            ]);
        ReportScope::joinPlace($query, 'sales.facility_id');

        return $query->orderBy('day')->orderBy('f.name');
    }

    public function row(object $r): array
    {
        $place = $this->place($r);

        if ($this->view === 'sale') {
            $soldAt = CarbonImmutable::parse($r->sold_at, 'UTC')->setTimezone(config('app.business_timezone'));
            $known = (int) $r->uncosted_lines === 0 && $r->cost !== null;

            return [
                ...$place,
                'date' => $soldAt->toDateString(),
                'time' => $soldAt->format('H:i'),
                'sale_no' => $r->sale_no,
                'customer' => $r->customer_name,
                'payment' => ucfirst($r->payment_method),
                'items' => (int) $r->items,
                'subtotal' => (int) $r->subtotal,
                'discount' => (int) $r->discount,
                'total' => (int) $r->total,
                // Cost and profit only when every line's cost is known.
                'cost' => $known ? (int) $r->cost : null,
                'profit' => $known ? (int) $r->total - (int) $r->cost : null,
                'status' => $r->status === SaleStatus::Voided->value ? 'Voided' : 'Completed',
                'sold_by' => $r->sold_by_name,
            ];
        }

        if ($this->view === 'day') {
            $costed = (int) $r->costed_sales > 0;

            return [
                ...$place,
                'date' => substr((string) $r->day, 0, 10),
                'sales' => (int) $r->sales,
                'items' => (int) $r->items,
                'takings' => (int) $r->takings,
                'discounts' => (int) $r->discounts,
                'cash' => (int) $r->cash,
                'card' => (int) $r->card,
                'transfer' => (int) $r->transfer,
                'cost' => $costed ? (int) $r->cost : null,
                'profit' => $costed ? (int) round((float) $r->costed - (int) $r->cost) : null,
            ];
        }

        $costed = $r->cost !== null;
        $profit = $costed ? (int) round((float) $r->costed - (int) $r->cost) : null;

        return [
            ...$place,
            'sku' => $r->sku,
            'product' => $r->product_name,
            'category' => $r->category,
            'quantity' => (int) $r->quantity,
            'unit' => $r->unit_of_measure,
            'sales' => (int) $r->sales,
            'takings' => (int) round((float) $r->takings),
            'cost' => $costed ? (int) $r->cost : null,
            'profit' => $profit,
            'margin' => $costed && (float) $r->costed > 0 ? round($profit / (float) $r->costed * 100, 1) : null,
            'uncosted' => (int) $r->uncosted,
        ];
    }

    /** SalesAnalytics' line expressions, on this query's sale_items alias. */
    private static function line(string $expression): string
    {
        return str_replace('sale_items.', 'si.', $expression);
    }
}
