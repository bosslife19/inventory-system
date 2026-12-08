<?php

use App\Enums\TransactionType;
use App\Models\Facility;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\User;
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
    $this->al = Product::create([
        'name' => 'AL 20/120', 'sku' => 'AL', 'category' => 'Antimalarials', 'unit_of_measure' => 'pack', 'pack_size' => 1,
        'requires_batch_tracking' => true, 'min_stock_level' => 30, 'max_stock_level' => 60, 'reorder_level' => 20, 'selling_price' => 1500,
    ]);
    $this->ors = Product::create([
        'name' => 'ORS', 'sku' => 'ORS', 'category' => 'Diarrhoea', 'unit_of_measure' => 'sachet',
        'requires_batch_tracking' => false, 'min_stock_level' => 40, 'max_stock_level' => 100, 'reorder_level' => 10, 'selling_price' => 200,
    ]);
    $this->receive = function (Product $product, int $qty, ?int $cost = null, ?string $batch = null, ?Facility $at = null) {
        app(StockLedgerService::class)->record(
            facility: $at ?? $this->kawo, product: $product, type: TransactionType::Receipt, quantity: $qty,
            transactionDate: CarbonImmutable::parse('2026-09-01'), performedBy: $this->admin,
            batchNo: $batch, expiryDate: $batch ? '2027-08-31' : null, counterparty: 'Supplier', unitCost: $cost,
        );
    };
    $this->sell = function (array $items, ?Facility $at = null, array $extra = []) {
        $at ??= $this->kawo;

        return $this->actingAs($this->admin)->postJson("/api/v1/facilities/{$at->id}/sales", ['payment_method' => 'cash', 'items' => $items, ...$extra]);
    };
});

it('takes a unit cost on receipts only, and fixes each sale line’s cost from the batch it came from', function () {
    $this->actingAs($this->admin)->postJson("/api/v1/facilities/{$this->kawo->id}/stock-transactions", [
        'product_id' => $this->ors->id, 'transaction_type' => 'receipt', 'quantity' => 50, 'counterparty' => 'Supplier',
        'transaction_date' => '2026-09-01', 'unit_cost' => 120,
    ])->assertCreated()->assertJsonPath('data.unit_cost', 120);
    $this->postJson("/api/v1/facilities/{$this->kawo->id}/stock-transactions", [
        'product_id' => $this->ors->id, 'transaction_type' => 'loss', 'quantity' => 1, 'transaction_date' => '2026-09-02', 'unit_cost' => 5,
    ])->assertUnprocessable()->assertJsonValidationErrors('unit_cost');

    ($this->receive)($this->al, 5, 900, 'CHEAP');
    ($this->receive)($this->al, 5, 1000, 'DEAR');

    ($this->sell)([['product_id' => $this->al->id, 'quantity' => 1, 'batch_no' => 'CHEAP'], ['product_id' => $this->ors->id, 'quantity' => 2]])->assertCreated();
    $lines = SaleItem::orderBy('id')->get();
    expect($lines[0]->unit_cost)->toBe(900)->and($lines[0]->cost_total)->toBe(900)
        ->and($lines[1]->unit_cost)->toBe(120)->and($lines[1]->cost_total)->toBe(240);
});

it('falls back to the product’s cost price, and fills in costs learnt later', function () {
    ($this->receive)($this->ors, 50);
    ($this->sell)([['product_id' => $this->ors->id, 'quantity' => 4]])->assertCreated();
    expect(SaleItem::first()->unit_cost)->toBeNull();

    $this->ors->update(['cost_price' => 150]);
    $this->artisan('sales:fill-costs')->assertSuccessful();
    expect(SaleItem::first()->unit_cost)->toBe(150)->and(SaleItem::first()->cost_total)->toBe(600);

    ($this->sell)([['product_id' => $this->ors->id, 'quantity' => 1]])->assertCreated();
    expect(SaleItem::latest('id')->first()->unit_cost)->toBe(150);
});

it('carries the sender’s cost down a dispatch', function () {
    $store = Facility::storeForLga($this->h['lgas']['kadunaNorth']);
    ($this->receive)($this->ors, 100, 110, null, $store);
    $officer = $this->h['users']['lga'];
    $note = $this->actingAs($officer)->postJson("/api/v1/facilities/{$store->id}/dispatches", [
        'destination_facility_id' => $this->kawo->id, 'dispatched_date' => '2026-09-25', 'items' => [['product_id' => $this->ors->id, 'quantity' => 10]],
    ])->assertCreated()->assertJsonPath('data.items.0.unit_cost', 110);

    $this->actingAs($this->admin)->postJson('/api/v1/delivery-notes/'.$note->json('data.id').'/confirm')->assertOk();
    ($this->sell)([['product_id' => $this->ors->id, 'quantity' => 1]])->assertCreated();
    expect(SaleItem::first()->unit_cost)->toBe(110);
});

it('shows a facility’s takings, profit, best sellers and slow movers', function () {
    ($this->receive)($this->ors, 50, 120);
    ($this->receive)($this->al, 20, 1000, 'B1');

    // Yesterday (first: the Stock Card can't be back-dated): 2 ORS.
    ($this->sell)([['product_id' => $this->ors->id, 'quantity' => 2]], null, ['sold_at' => '2026-09-25T09:00:00+01:00'])->assertCreated();
    // Today: 5 ORS (₦1,000, cost 600) + 1 AL (₦1,500, cost 1,000), ₦100 off → takings 2,400.
    ($this->sell)([['product_id' => $this->ors->id, 'quantity' => 5], ['product_id' => $this->al->id, 'quantity' => 1]], null, ['discount' => 100])->assertCreated();
    // A voided sale counts apart.
    $void = ($this->sell)([['product_id' => $this->ors->id, 'quantity' => 1]]);
    $this->postJson('/api/v1/sales/'.$void->json('data.id').'/void', ['reason' => 'mistake'])->assertOk();

    $res = $this->getJson("/api/v1/facilities/{$this->kawo->id}/sales-dashboard?date_from=2026-09-20&date_to=2026-09-26")->assertOk();
    $t = $res->json('data.totals');
    expect($t['sales'])->toBe(2)->and($t['voided'])->toBe(1)->and($t['revenue'])->toBe(2800)
        ->and($t['items_sold'])->toBe(8)->and($t['discounts'])->toBe(100)
        ->and($t['cost'])->toBe(600 + 1000 + 240)
        ->and($t['profit'])->toBe(2800 - 1840)
        ->and($t['cost_coverage'])->toEqual(1);

    $res->assertJsonCount(7, 'data.daily')
        ->assertJsonPath('data.daily.5.date', '2026-09-25')->assertJsonPath('data.daily.5.revenue', 400)->assertJsonPath('data.daily.5.profit', 160)
        ->assertJsonPath('data.daily.6.revenue', 2400)
        ->assertJsonPath('data.top_products.0.name', 'ORS')->assertJsonPath('data.top_products.0.quantity', 7)
        ->assertJsonPath('data.top_products.0.on_hand', 43)
        ->assertJsonPath('data.by_method.cash', 2800)
        ->assertJsonPath('data.top_facilities', [])
        ->assertJsonPath('data.previous.date_from', '2026-09-13');

    // AL sold one; nothing priced sits unsold, so no slow movers until a priced product with stock doesn't sell.
    $res->assertJsonPath('data.slow_movers', []);
    $gloves = Product::create([
        'name' => 'Gloves', 'sku' => 'GLV', 'category' => 'Consumables', 'unit_of_measure' => 'pair',
        'requires_batch_tracking' => false, 'min_stock_level' => 10, 'max_stock_level' => 50, 'reorder_level' => 5, 'selling_price' => 50,
    ]);
    ($this->receive)($gloves, 30);
    $this->getJson("/api/v1/facilities/{$this->kawo->id}/sales-dashboard?date_from=2026-09-20&date_to=2026-09-26")
        ->assertJsonPath('data.slow_movers.0.name', 'Gloves')->assertJsonPath('data.slow_movers.0.on_hand', 30);
});

it('says how much of the takings profit covers when some costs are unknown', function () {
    ($this->receive)($this->ors, 50, 100);
    ($this->receive)($this->al, 20, null, 'B1');
    ($this->sell)([['product_id' => $this->ors->id, 'quantity' => 5], ['product_id' => $this->al->id, 'quantity' => 1]])->assertCreated();

    $t = $this->getJson("/api/v1/facilities/{$this->kawo->id}/sales-dashboard")->assertOk()->json('data.totals');
    expect($t['revenue'])->toBe(2500)->and($t['profit'])->toBe(500)->and($t['cost_coverage'])->toEqual(0.4)->and($t['margin'])->toEqual(0.5);
});

it('rolls sales up across an area, ranked by facility, within the caller’s scope', function () {
    ($this->receive)($this->ors, 50, 100);
    ($this->receive)($this->ors, 50, 100, null, $this->rimi);
    ($this->receive)($this->ors, 50, 100, null, $this->h['facilities']['ikejaGh']);
    ($this->sell)([['product_id' => $this->ors->id, 'quantity' => 2]])->assertCreated();
    ($this->sell)([['product_id' => $this->ors->id, 'quantity' => 5]], $this->rimi)->assertCreated();
    ($this->sell)([['product_id' => $this->ors->id, 'quantity' => 9]], $this->h['facilities']['ikejaGh'])->assertCreated();

    $lga = $this->h['lgas']['kadunaNorth'];
    $this->actingAs($this->h['users']['lga'])->getJson("/api/v1/lgas/{$lga->id}/sales-dashboard")->assertOk()
        ->assertJsonPath('data.totals.revenue', 1400)->assertJsonPath('data.totals.profit', 700)
        ->assertJsonPath('data.top_facilities.0.name', 'Rimi PHC')->assertJsonPath('data.top_facilities.1.name', 'Kawo PHC')
        ->assertJsonPath('data.top_facilities.0.profit', 500)
        ->assertJsonPath('data.slow_movers', []);

    $this->actingAs($this->h['users']['state'])->getJson("/api/v1/states/{$this->h['states']['kaduna']->id}/sales-dashboard")
        ->assertOk()->assertJsonPath('data.totals.revenue', 1400);
    $this->actingAs($this->h['users']['federal'])->getJson('/api/v1/federal/sales-dashboard')
        ->assertOk()->assertJsonPath('data.totals.revenue', 3200)->assertJsonPath('data.top_facilities.0.name', 'Ikeja GH');

    // Outside the caller's area: 403.
    $this->actingAs($this->h['users']['lga'])->getJson("/api/v1/states/{$this->h['states']['lagos']->id}/sales-dashboard")->assertForbidden();
    $rimiStaff = User::factory()->sdpStaff($this->rimi->id)->create();
    $this->actingAs($rimiStaff)->getJson("/api/v1/facilities/{$this->kawo->id}/sales-dashboard")->assertForbidden();
});

it('takes a cost price on products', function () {
    $this->actingAs($this->admin)->putJson("/api/v1/products/{$this->ors->id}", ['cost_price' => 130])
        ->assertOk()->assertJsonPath('data.cost_price', 130);
});
