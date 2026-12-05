<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\SaleStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSaleRequest;
use App\Http\Resources\SaleCollection;
use App\Http\Resources\SaleResource;
use App\Models\Facility;
use App\Models\Product;
use App\Models\Sale;
use App\Services\SaleService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Point of sale at an SDP: what can be sold and at what price, ringing up
 * a sale (posted to the Stock Card as issues), voiding one, the facility's
 * sales and takings, and its own selling prices.
 */
class SaleController extends Controller
{
    public const RELATIONS = ['items.product', 'items.batch', 'seller', 'voider'];

    public function __construct(private readonly SaleService $sales) {}

    /**
     * The till's product list: every active product in the catalog, by name,
     * with this facility's price (its own, else the catalog's; null = not
     * for sale yet) and how much is in stock unexpired.
     */
    public function items(Facility $facility): JsonResponse
    {
        Gate::authorize('viewAny', [Sale::class, $facility]);

        $products = Product::query()->where('is_active', true)->orderBy('name')->get();
        $prices = $this->sales->prices($facility, $products);
        $stock = $this->sales->sellable($facility);

        return response()->json([
            /** @var list<array{product: array{id: int, name: string, sku: string, category: string, unit_of_measure: string, requires_batch_tracking: bool}, price: int|null, price_source: 'facility'|'catalog'|null, catalog_price: int|null, quantity_available: int}> */
            'data' => $products->map(fn (Product $p) => [
                'product' => [
                    'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'category' => $p->category,
                    'unit_of_measure' => $p->unit_of_measure->value, 'requires_batch_tracking' => $p->requires_batch_tracking,
                ],
                'price' => $prices[$p->id]['price'],
                'price_source' => $prices[$p->id]['source'],
                'catalog_price' => $p->selling_price,
                'quantity_available' => $stock[$p->id] ?? 0,
            ])->values()->all(),
        ]);
    }

    /** The facility's sales, newest first. */
    public function index(Request $request, Facility $facility): SaleCollection
    {
        Gate::authorize('viewAny', [Sale::class, $facility]);

        $filters = $request->validate([
            /** First day (Y-m-d, Lagos time). */
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            /** Last day (Y-m-d, Lagos time). */
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'status' => ['nullable', Rule::enum(SaleStatus::class)],
            /** Sale number or customer name contains. */
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $tz = config('app.business_timezone');

        $sales = Sale::query()
            ->where('facility_id', $facility->id)
            ->with(self::RELATIONS)
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('sold_at', '>=', CarbonImmutable::parse($d, $tz)->startOfDay()->utc()))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('sold_at', '<=', CarbonImmutable::parse($d, $tz)->endOfDay()->utc()))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($w) => $w->where('sale_no', 'like', "%{$term}%")->orWhere('customer_name', 'like', "%{$term}%")))
            ->orderByDesc('sold_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25);

        return new SaleCollection($sales);
    }

    /** Takings for a period (default today): completed sales only, by payment method and by product (top 10). */
    public function summary(Request $request, Facility $facility): JsonResponse
    {
        Gate::authorize('viewAny', [Sale::class, $facility]);

        $filters = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);
        $tz = config('app.business_timezone');
        $today = CarbonImmutable::today($tz)->toDateString();
        $from = CarbonImmutable::parse($filters['date_from'] ?? $today, $tz);
        $to = CarbonImmutable::parse($filters['date_to'] ?? $filters['date_from'] ?? $today, $tz);

        return response()->json([
            'data' => [
                'date_from' => $from->toDateString(),
                'date_to' => $to->toDateString(),
                ...$this->sales->summary($facility, $from, $to),
            ],
        ]);
    }

    /**
     * Ring up a sale: each line is issued off the Stock Card at the
     * facility's price. 201 with the receipt; 200 with the sale already
     * made when client_reference repeats one.
     */
    public function store(StoreSaleRequest $request, Facility $facility): SaleResource
    {
        $sale = $this->sales->sell($facility, $request->validated(), $request->user(), $request->input('client_reference'));

        // A just-created model makes Laravel answer 201; a replayed one 200.
        return SaleResource::make($sale->load(self::RELATIONS));
    }

    public function show(Sale $sale): SaleResource
    {
        Gate::authorize('view', $sale);

        return SaleResource::make($sale->load(self::RELATIONS));
    }

    /** Cancel a sale: its stock goes back on the Stock Card (adjustment_in); the sale stays, voided. */
    public function void(Request $request, Sale $sale): SaleResource
    {
        Gate::authorize('void', $sale);
        $data = $request->validate([
            /** Why (wrong item, customer returned it…); shown on the Stock Card row. */
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return SaleResource::make($this->sales->void($sale, $data['reason'], $request->user())->load(self::RELATIONS));
    }

    /** Set this facility's own selling price for a product, in place of the catalog's. */
    public function setPrice(Request $request, Facility $facility, Product $product): JsonResponse
    {
        Gate::authorize('setPrices', [Sale::class, $facility]);
        $data = $request->validate([
            /** Whole naira per unit. */
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
        ]);
        $this->sales->setPrice($facility, $product, $data['price'], $request->user());

        return $this->priceRow($facility, $product);
    }

    /** Drop this facility's own price; the catalog's applies again. */
    public function clearPrice(Request $request, Facility $facility, Product $product): Response
    {
        Gate::authorize('setPrices', [Sale::class, $facility]);
        $this->sales->setPrice($facility, $product, null, $request->user());

        return response()->noContent();
    }

    private function priceRow(Facility $facility, Product $product): JsonResponse
    {
        $price = $this->sales->prices($facility, collect([$product]))[$product->id];

        return response()->json([
            'data' => [
                'product_id' => $product->id,
                /** The price in force here; null = not for sale. */
                'price' => $price['price'],
                /** @var 'facility'|'catalog'|null */
                'price_source' => $price['source'],
                'catalog_price' => $product->selling_price,
            ],
        ]);
    }
}
