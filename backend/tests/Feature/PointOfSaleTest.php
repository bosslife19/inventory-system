<?php

use App\Enums\TransactionType;
use App\Models\Facility;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Services\StockLedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-09-26 10:00:00');
    $this->h = hierarchyFixture();
    $this->kawo = $this->h['facilities']['kawo'];
    $this->sdp = $this->h['users']['sdp'];
    $this->al = Product::create([
        'name' => 'AL 20/120', 'sku' => 'AL', 'category' => 'Antimalarials', 'unit_of_measure' => 'pack', 'pack_size' => 1,
        'requires_batch_tracking' => true, 'min_stock_level' => 30, 'max_stock_level' => 60, 'reorder_level' => 20, 'selling_price' => 1500,
    ]);
    $this->ors = Product::create([
        'name' => 'ORS', 'sku' => 'ORS', 'category' => 'Diarrhoea', 'unit_of_measure' => 'sachet',
        'requires_batch_tracking' => false, 'min_stock_level' => 40, 'max_stock_level' => 100, 'reorder_level' => 10, 'selling_price' => 200,
    ]);
    $this->receive = function (Product $product, int $qty, ?string $batch = null, ?string $expiry = null, ?Facility $at = null) {
        app(StockLedgerService::class)->record(
            facility: $at ?? $this->kawo, product: $product, type: TransactionType::Receipt, quantity: $qty,
            transactionDate: CarbonImmutable::parse('2026-09-20'), performedBy: $this->h['users']['admin'],
            batchNo: $batch, expiryDate: $batch ? ($expiry ?? '2027-08-31') : null, counterparty: 'Supplier',
        );
    };
    $this->sell = fn (array $body) => $this->actingAs($this->sdp)->postJson("/api/v1/facilities/{$this->kawo->id}/sales", [
        'payment_method' => 'cash', ...$body,
    ]);
});

it('rings up a sale at the catalog price and issues it off the Stock Card', function () {
    ($this->receive)($this->ors, 50);

    $res = ($this->sell)(['items' => [['product_id' => $this->ors->id, 'quantity' => 3]], 'amount_tendered' => 1000, 'customer_name' => 'Musa'])
        ->assertCreated()
        ->assertJsonPath('data.subtotal', 600)->assertJsonPath('data.total', 600)->assertJsonPath('data.change_due', 400)
        ->assertJsonPath('data.items.0.unit_price', 200)->assertJsonPath('data.items.0.line_total', 600)
        ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.sold_by.id', $this->sdp->id);

    $saleNo = $res->json('data.sale_no');
    expect($saleNo)->toStartWith('SALE-');
    $issue = StockTransaction::latest('id')->first();
    expect($issue->transaction_type)->toBe(TransactionType::Issue)
        ->and($issue->quantity)->toBe(3)->and($issue->voucher_no)->toBe($saleNo)
        ->and($issue->counterparty)->toBe('Musa')->and($issue->running_balance)->toBe(47);
});

it('uses the facility’s own price over the catalog’s, and won’t sell what has no price', function () {
    ($this->receive)($this->ors, 50);
    $this->actingAs($this->sdp)->putJson("/api/v1/facilities/{$this->kawo->id}/product-prices/{$this->ors->id}", ['price' => 250])
        ->assertOk()->assertJsonPath('data.price', 250)->assertJsonPath('data.price_source', 'facility')->assertJsonPath('data.catalog_price', 200);

    ($this->sell)(['items' => [['product_id' => $this->ors->id, 'quantity' => 2]]])->assertCreated()->assertJsonPath('data.total', 500);

    $this->deleteJson("/api/v1/facilities/{$this->kawo->id}/product-prices/{$this->ors->id}")->assertNoContent();
    ($this->sell)(['items' => [['product_id' => $this->ors->id, 'quantity' => 1]]])->assertJsonPath('data.total', 200);

    $this->ors->update(['selling_price' => null]);
    ($this->sell)(['items' => [['product_id' => $this->ors->id, 'quantity' => 1]]])
        ->assertUnprocessable()->assertJsonValidationErrors('items.0.product_id');

    // Another facility's staff can't set Kawo's prices.
    $rimiStaff = App\Models\User::factory()->sdpStaff($this->h['facilities']['rimi']->id)->create();
    $this->actingAs($rimiStaff)->putJson("/api/v1/facilities/{$this->kawo->id}/product-prices/{$this->ors->id}", ['price' => 1])->assertForbidden();
});

it('sells batch-tracked stock from the batches expiring first, skipping expired ones', function () {
    ($this->receive)($this->al, 5, 'LATE', '2027-12-31');
    ($this->receive)($this->al, 4, 'SOON', '2026-12-31');
    ($this->receive)($this->al, 10, 'GONE', '2026-09-25'); // expired yesterday

    $res = ($this->sell)(['items' => [['product_id' => $this->al->id, 'quantity' => 6]]])->assertCreated()
        ->assertJsonPath('data.total', 9000)->assertJsonCount(2, 'data.items')
        ->assertJsonPath('data.items.0.batch.batch_no', 'SOON')->assertJsonPath('data.items.0.quantity', 4)
        ->assertJsonPath('data.items.1.batch.batch_no', 'LATE')->assertJsonPath('data.items.1.quantity', 2);

    // Only 3 unexpired left.
    ($this->sell)(['items' => [['product_id' => $this->al->id, 'quantity' => 4]]])
        ->assertUnprocessable()->assertJsonValidationErrors('items.0.quantity');
    $this->getJson("/api/v1/facilities/{$this->kawo->id}/sale-items")->assertOk()
        ->assertJsonFragment(['sku' => 'AL'])
        ->assertJsonPath('data.0.product.sku', 'AL')->assertJsonPath('data.0.quantity_available', 3)->assertJsonPath('data.0.price', 1500);
});

it('applies a discount, checks the cash, and is all or nothing', function () {
    ($this->receive)($this->ors, 2);
    ($this->receive)($this->al, 5, 'B1');

    ($this->sell)(['items' => [['product_id' => $this->ors->id, 'quantity' => 1]], 'discount' => 500])->assertJsonValidationErrors('discount');
    ($this->sell)(['items' => [['product_id' => $this->ors->id, 'quantity' => 1]], 'amount_tendered' => 100])->assertJsonValidationErrors('amount_tendered');

    // The second line is short: neither is sold.
    ($this->sell)(['items' => [
        ['product_id' => $this->al->id, 'quantity' => 1],
        ['product_id' => $this->ors->id, 'quantity' => 5],
    ]])->assertUnprocessable()->assertJsonValidationErrors('items.1.quantity');
    expect(Sale::count())->toBe(0)->and(StockBalance::where('product_id', $this->al->id)->sum('quantity_on_hand'))->toBe(5);

    ($this->sell)(['items' => [['product_id' => $this->al->id, 'quantity' => 2]], 'discount' => 500, 'payment_method' => 'card', 'payment_reference' => 'T-991'])
        ->assertCreated()->assertJsonPath('data.subtotal', 3000)->assertJsonPath('data.total', 2500)
        ->assertJsonPath('data.payment_method', 'card')->assertJsonPath('data.amount_tendered', null);
});

it('replays an offline sale with the same client_reference instead of selling twice', function () {
    ($this->receive)($this->ors, 10);
    $body = ['items' => [['product_id' => $this->ors->id, 'quantity' => 2]], 'client_reference' => 'phone-1', 'sold_at' => '2026-09-26T08:15:00+01:00'];

    ($this->sell)($body)->assertCreated()->assertJsonPath('data.sold_at', '2026-09-26T07:15:00+00:00');
    ($this->sell)($body)->assertOk();
    expect(Sale::count())->toBe(1)->and(StockBalance::where('product_id', $this->ors->id)->value('quantity_on_hand'))->toBe(8);
});

it('voids a sale by putting its stock back, keeping the sale and the Stock Card rows', function () {
    ($this->receive)($this->ors, 10);
    $sale = ($this->sell)(['items' => [['product_id' => $this->ors->id, 'quantity' => 4]]])->json('data');

    $this->postJson("/api/v1/sales/{$sale['id']}/void", [])->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/sales/{$sale['id']}/void", ['reason' => 'Rang up the wrong item'])->assertOk()
        ->assertJsonPath('data.status', 'voided')->assertJsonPath('data.void_reason', 'Rang up the wrong item');
    $this->postJson("/api/v1/sales/{$sale['id']}/void", ['reason' => 'Again'])->assertUnprocessable();

    $back = StockTransaction::latest('id')->first();
    expect($back->transaction_type)->toBe(TransactionType::AdjustmentIn)->and($back->quantity)->toBe(4)
        ->and($back->running_balance)->toBe(10)->and(StockTransaction::count())->toBe(3);
});

it('sums the day’s takings by payment method and product, leaving voided sales out', function () {
    ($this->receive)($this->ors, 20);
    ($this->receive)($this->al, 10, 'B1');
    ($this->sell)(['items' => [['product_id' => $this->ors->id, 'quantity' => 2]]]);
    ($this->sell)(['items' => [['product_id' => $this->al->id, 'quantity' => 1]], 'payment_method' => 'transfer']);
    $voided = ($this->sell)(['items' => [['product_id' => $this->ors->id, 'quantity' => 5]]])->json('data.id');
    $this->postJson("/api/v1/sales/{$voided}/void", ['reason' => 'Mistake']);

    $this->getJson("/api/v1/facilities/{$this->kawo->id}/sales-summary")->assertOk()
        ->assertJsonPath('data.date_from', '2026-09-26')
        ->assertJsonPath('data.sales', 2)->assertJsonPath('data.voided', 1)->assertJsonPath('data.total', 1900)
        ->assertJsonPath('data.by_method', ['cash' => 400, 'card' => 0, 'transfer' => 1500])
        ->assertJsonPath('data.top_products.0.name', 'AL 20/120');

    $this->getJson("/api/v1/facilities/{$this->kawo->id}/sales?status=voided")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/v1/facilities/{$this->kawo->id}/sales")->assertOk()->assertJsonPath('meta.pagination.total', 3);

    // The LGA officer sees them; can't sell or void.
    $lga = $this->h['users']['lga'];
    $this->actingAs($lga)->getJson("/api/v1/facilities/{$this->kawo->id}/sales")->assertOk();
    $this->actingAs($lga)->postJson("/api/v1/facilities/{$this->kawo->id}/sales", ['payment_method' => 'cash', 'items' => [['product_id' => $this->ors->id, 'quantity' => 1]]])->assertForbidden();
    $this->actingAs($lga)->postJson("/api/v1/sales/{$voided}/void", ['reason' => 'x'])->assertForbidden();
});

it('doesn’t sell from a store', function () {
    $store = Facility::storeForLga($this->h['lgas']['kadunaNorth']);
    $this->actingAs($this->h['users']['lga'])->postJson("/api/v1/facilities/{$store->id}/sales", [
        'payment_method' => 'cash', 'items' => [['product_id' => $this->ors->id, 'quantity' => 1]],
    ])->assertForbidden();
});
