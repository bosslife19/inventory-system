<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Point of sale (docs/DATABASE_SCHEMA.md, "Point of sale"): an SDP selling
 * over the counter. Each sale line is posted as an `issue` on the Stock Card
 * through StockLedgerService, so the Stock Card stays the one record of
 * stock; sales only add the money side. Voiding a sale never deletes it — it
 * posts an `adjustment_in` per line that puts the stock back.
 *
 * Prices are whole naira: the catalog's selling_price, unless the facility
 * sets its own in facility_product_prices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('selling_price')->nullable()->after('reorder_level'); // whole naira per unit
        });

        Schema::create('facility_product_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('price'); // whole naira per unit
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['facility_id', 'product_id']);
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained()->restrictOnDelete();
            $table->string('sale_no', 30)->nullable(); // SALE-000123, set once the id is known
            $table->dateTime('sold_at'); // when the cashier rang it up (may be earlier than created_at, offline)
            $table->foreignId('sold_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('customer_name')->nullable();
            $table->string('payment_method', 20); // cash | card | transfer
            $table->unsignedBigInteger('subtotal'); // whole naira
            $table->unsignedBigInteger('discount')->default(0);
            $table->unsignedBigInteger('total');
            $table->unsignedBigInteger('amount_tendered')->nullable(); // cash handed over
            $table->unsignedBigInteger('change_due')->default(0);
            $table->string('payment_reference', 100)->nullable(); // terminal slip / transfer reference
            $table->string('notes', 1000)->nullable();
            $table->string('status', 20)->default('completed'); // completed | voided
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 500)->nullable();
            $table->string('client_reference', 64)->nullable(); // the mobile outbox's idempotency key
            $table->timestamps();
            $table->unique(['facility_id', 'client_reference']);
            $table->index(['facility_id', 'sold_at']);
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('unit_price'); // whole naira, fixed at the sale
            $table->unsignedBigInteger('line_total');
            $table->foreignId('stock_transaction_id')->nullable()->constrained()->nullOnDelete(); // the issue it posted
            $table->foreignId('void_transaction_id')->nullable()->constrained('stock_transactions')->nullOnDelete(); // the adjustment_in a void posted
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
        Schema::dropIfExists('facility_product_prices');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('selling_price');
        });
    }
};
