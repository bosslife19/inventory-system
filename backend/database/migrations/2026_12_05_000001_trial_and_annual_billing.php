<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * No free plan any more (docs/DATABASE_SCHEMA.md, "Organizations"): a new
 * organization gets a 30-day trial with everything, then pays monthly or
 * annually. Past its last day (trial or paid) it's read-only until it pays.
 *
 * Every organization on the free plan today starts a fresh 30-day trial.
 * Each tier gains an annual price, set by the owner; until they do, it's
 * ten months' worth. Payments record which billing cycle they bought.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('plan', 20)->default('trial')->change();
            $table->date('trial_ends_at')->nullable()->after('plan_tier_id'); // last day of the trial
        });

        $today = now(config('app.business_timezone'))->startOfDay();
        DB::table('organizations')->where('plan', 'free')->update([
            'plan' => 'trial',
            'trial_ends_at' => $today->copy()->addDays(29)->toDateString(),
        ]);

        Schema::table('plan_tiers', function (Blueprint $table) {
            $table->unsignedInteger('annual_price')->default(0)->after('monthly_price'); // whole naira
        });
        DB::table('plan_tiers')->update(['annual_price' => DB::raw('monthly_price * 10')]);

        Schema::table('payments', function (Blueprint $table) {
            $table->string('billing_cycle', 10)->default('monthly')->after('plan_tier_id'); // monthly | annual
        });
        DB::table('payments')->where('months', 12)->update(['billing_cycle' => 'annual']);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('billing_cycle');
        });
        Schema::table('plan_tiers', function (Blueprint $table) {
            $table->dropColumn('annual_price');
        });
        DB::table('organizations')->where('plan', 'trial')->update(['plan' => 'free']);
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('trial_ends_at');
            $table->enum('plan', ['free', 'paid'])->default('free')->change();
        });
    }
};
