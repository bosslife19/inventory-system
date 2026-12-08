<?php

use App\Enums\TransactionType;
use App\Models\Facility;
use App\Models\Product;
use App\Services\StockLedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-09-26 10:00:00');
    $this->h = hierarchyFixture();
    $this->kawo = $this->h['facilities']['kawo'];
    $this->rimi = $this->h['facilities']['rimi'];
    $this->admin = $this->h['users']['admin'];
    $this->ors = Product::create([
        'name' => 'ORS', 'sku' => 'ORS', 'category' => 'Diarrhoea', 'unit_of_measure' => 'sachet',
        'requires_batch_tracking' => false, 'min_stock_level' => 40, 'max_stock_level' => 100, 'reorder_level' => 10, 'selling_price' => 200,
    ]);
    $this->zinc = Product::create([
        'name' => 'Zinc', 'sku' => 'ZNC', 'category' => 'Diarrhoea', 'unit_of_measure' => 'tablet',
        'requires_batch_tracking' => false, 'min_stock_level' => 40, 'max_stock_level' => 100, 'reorder_level' => 10, 'selling_price' => 100,
    ]);
    foreach ([[$this->kawo, $this->ors, 120], [$this->kawo, $this->zinc, null], [$this->rimi, $this->ors, 150]] as [$at, $product, $cost]) {
        app(StockLedgerService::class)->record(
            facility: $at, product: $product, type: TransactionType::Receipt, quantity: 100,
            transactionDate: CarbonImmutable::parse('2026-09-01'), performedBy: $this->admin, counterparty: 'Supplier', unitCost: $cost,
        );
    }
    $this->sell = fn (Facility $at, array $items, array $extra = []) => $this->actingAs($this->admin)
        ->postJson("/api/v1/facilities/{$at->id}/sales", ['payment_method' => 'cash', 'items' => $items, ...$extra])->assertCreated();

    // Kawo, yesterday: 4 ORS by transfer. Today: 5 ORS + 2 zinc (no cost), ₦120 off; and a voided sale.
    ($this->sell)($this->kawo, [['product_id' => $this->ors->id, 'quantity' => 4]], ['payment_method' => 'transfer', 'sold_at' => '2026-09-25T15:00:00+01:00']);
    ($this->sell)($this->kawo, [['product_id' => $this->ors->id, 'quantity' => 5], ['product_id' => $this->zinc->id, 'quantity' => 2]], ['discount' => 120, 'customer_name' => 'Musa']);
    $void = ($this->sell)($this->kawo, [['product_id' => $this->ors->id, 'quantity' => 1]]);
    $this->postJson('/api/v1/sales/'.$void->json('data.id').'/void', ['reason' => 'mistake'])->assertOk();
    // Rimi, today: 3 ORS.
    ($this->sell)($this->rimi, [['product_id' => $this->ors->id, 'quantity' => 3]]);

    $this->report = fn (array $query) => $this->actingAs($this->admin)
        ->getJson('/api/v1/reports/sales?'.http_build_query($query))->assertOk()->json('data');
});

it('totals each product’s units, takings, cost and profit at a facility', function () {
    $d = ($this->report)(['area' => 'facility', 'id' => $this->kawo->id]);

    expect($d['title'])->toBe('Sales')->and(array_column($d['columns'], 'key'))->not->toContain('facility');
    $rows = collect($d['rows'])->keyBy('sku');
    // ORS: 4 × 200 + 5 × 200 less its share of the ₦120 discount (1000 of 1200 → 100) = 1,700; cost 9 × 120.
    expect($rows['ORS'])->toMatchArray(['quantity' => 9, 'sales' => 2, 'takings' => 1700, 'cost' => 1080, 'profit' => 620, 'uncosted' => 0])
        ->and($rows['ORS']['margin'])->toEqual(36.5)
        ->and($rows['ZNC'])->toMatchArray(['quantity' => 2, 'takings' => 180, 'cost' => null, 'profit' => null, 'margin' => null, 'uncosted' => 2]);
});

it('lists every sale, voided ones marked, with profit only when every line has a cost', function () {
    $rows = ($this->report)(['area' => 'facility', 'id' => $this->kawo->id, 'view' => 'sale'])['rows'];

    expect($rows)->toHaveCount(3)
        ->and($rows[0])->toMatchArray(['date' => '2026-09-25', 'time' => '15:00', 'payment' => 'Transfer', 'items' => 4, 'total' => 800, 'cost' => 480, 'profit' => 320, 'status' => 'Completed'])
        ->and($rows[1])->toMatchArray(['customer' => 'Musa', 'items' => 7, 'subtotal' => 1200, 'discount' => 120, 'total' => 1080, 'cost' => null, 'profit' => null])
        ->and($rows[2]['status'])->toBe('Voided');

    // Only sales with a zinc line.
    expect(($this->report)(['area' => 'facility', 'id' => $this->kawo->id, 'view' => 'sale', 'product_id' => $this->zinc->id])['rows'])->toHaveCount(1);
});

it('totals each facility’s days across an area', function () {
    $d = ($this->report)(['area' => 'lga', 'id' => $this->h['lgas']['kadunaNorth']->id, 'view' => 'day']);

    expect(array_column($d['columns'], 'key'))->toContain('facility');
    $rows = collect($d['rows']);
    expect($rows)->toHaveCount(3)
        ->and($rows[0])->toMatchArray(['date' => '2026-09-25', 'facility' => 'Kawo PHC', 'sales' => 1, 'takings' => 800, 'transfer' => 800, 'cash' => 0, 'profit' => 320])
        ->and($rows->firstWhere('facility', 'Rimi PHC'))->toMatchArray(['date' => '2026-09-26', 'sales' => 1, 'items' => 3, 'takings' => 600, 'cash' => 600, 'cost' => 450, 'profit' => 150]);
    // Kawo today: the voided sale is left out; profit counts the ORS lines (₦1,000 less ₦100 discount − ₦600 cost).
    expect($rows->where('facility', 'Kawo PHC')->firstWhere('date', '2026-09-26'))->toMatchArray(['sales' => 1, 'takings' => 1080, 'discounts' => 120, 'cost' => 600, 'profit' => 300]);
});

it('takes a period and downloads as CSV', function () {
    expect(($this->report)(['area' => 'facility', 'id' => $this->kawo->id, 'view' => 'sale', 'from' => '2026-09-26', 'to' => '2026-09-26'])['rows'])->toHaveCount(2);

    $csv = $this->actingAs($this->admin)->get('/api/v1/reports/sales?'.http_build_query(['area' => 'national', 'format' => 'csv']))->assertOk()->streamedContent();
    expect($csv)->toContain('Takings ₦')->toContain('Rimi PHC');

    $this->actingAs($this->admin)->getJson('/api/v1/reports/sales?area=national&view=week')->assertUnprocessable()->assertJsonValidationErrors('view');
});
