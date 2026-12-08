<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Profit on the point of sale (docs/DATABASE_SCHEMA.md, "Point of sale").
 *
 * What stock cost is recorded where it comes in: a unit cost on each receipt
 * (and transfer in), carried on delivery note lines, with the product's
 * cost_price as the fallback when none was entered. Each sale line keeps the
 * cost it was sold at (unit_cost / cost_total), fixed like its price, so
 * profit doesn't move when later receipts cost more. Whole naira; null =
 * not known.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('cost_price')->nullable()->after('selling_price');
        });

        Schema::table('stock_transactions', function (Blueprint $table) {
            $table->unsignedInteger('unit_cost')->nullable()->after('quantity');
        });

        Schema::table('delivery_note_items', function (Blueprint $table) {
            $table->unsignedInteger('unit_cost')->nullable()->after('quantity');
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->unsignedInteger('unit_cost')->nullable()->after('unit_price');
            $table->unsignedBigInteger('cost_total')->nullable()->after('line_total');
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->index(['facility_id', 'status', 'sold_at']);
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex(['facility_id', 'status', 'sold_at']);
        });
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn(['unit_cost', 'cost_total']);
        });
        Schema::table('delivery_note_items', function (Blueprint $table) {
            $table->dropColumn('unit_cost');
        });
        Schema::table('stock_transactions', function (Blueprint $table) {
            $table->dropColumn('unit_cost');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('cost_price');
        });
    }
};
