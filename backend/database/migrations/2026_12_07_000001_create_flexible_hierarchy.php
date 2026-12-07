<?php

use App\Support\DefaultHierarchy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A hierarchy each organization defines (docs/DATABASE_SCHEMA.md,
 * "Hierarchy"): its own levels (org_levels), the units at each level
 * (org_units, a tree), and roles with the operations they may perform
 * (roles). Facilities and stores belong to a unit at any level; accounts get
 * a role, and a unit or facility to work in.
 *
 * Every existing organization is moved onto the default template — Federal
 * → State → LGA with facilities in the LGAs, and the five existing roles —
 * so nothing changes for it. facilities.is_store replaces store_level as the
 * "this is a store" flag (store_level stays, for the default levels' names).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->unsignedTinyInteger('depth'); // 0 = top
            $table->string('key', 30)->nullable(); // national | state | lga on the default template
            $table->boolean('has_store')->default(true);
            $table->boolean('store_supplies_subtree')->default(false);
            $table->timestamps();
            $table->index(['organization_id', 'depth']); // kept unique by the code: inserting a level shifts the ones below
            $table->unique(['organization_id', 'key']);
        });

        Schema::create('org_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('org_level_id')->constrained()->restrictOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('org_units')->restrictOnDelete();
            $table->string('name');
            $table->foreignId('state_id')->nullable()->constrained()->nullOnDelete(); // optional link to a real state
            $table->foreignId('lga_id')->nullable()->constrained()->nullOnDelete(); // optional link to a real LGA
            $table->string('geo_key', 30)->nullable(); // national | state:12 | lga:345 on the default template
            $table->string('path', 255)->default('/'); // ancestors and itself: /1/5/40/
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'geo_key']);
            $table->index(['organization_id', 'path']);
            $table->index(['organization_id', 'parent_id']);
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('key', 30)->nullable(); // admin | federal_officer | state_officer | lga_officer | sdp_staff
            $table->string('scope', 20); // organization | unit | facility
            $table->foreignId('org_level_id')->nullable()->constrained()->nullOnDelete(); // unit-scoped roles
            $table->json('permissions');
            $table->json('manageable_role_ids');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'key']);
            $table->unique(['organization_id', 'name']);
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->string('outlet_label', 50)->default('SDP')->after('notes'); // what its facilities are called
        });

        Schema::table('facilities', function (Blueprint $table) {
            $table->foreignId('org_unit_id')->nullable()->after('state_id')->constrained()->restrictOnDelete();
            $table->boolean('is_store')->default(false)->after('store_level');
            $table->index(['organization_id', 'org_unit_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 30)->change(); // a role key, or officer / staff for an organization's own roles
            $table->foreignId('role_id')->nullable()->after('role')->constrained()->restrictOnDelete();
            $table->foreignId('org_unit_id')->nullable()->after('state_id')->constrained()->restrictOnDelete();
        });

        Schema::table('audit_events', function (Blueprint $table) {
            $table->foreignId('org_unit_id')->nullable()->after('state_id')->constrained()->nullOnDelete();
            $table->index(['organization_id', 'org_unit_id']);
        });

        DB::table('facilities')->whereNotNull('store_level')->update(['is_store' => true]);
        foreach (DB::table('organizations')->pluck('id') as $organizationId) {
            DefaultHierarchy::install($organizationId);
        }
    }

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'org_unit_id']);
            $table->dropConstrainedForeignId('org_unit_id');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('org_unit_id');
            $table->dropConstrainedForeignId('role_id');
        });
        DB::table('users')->whereIn('role', ['officer', 'staff'])->update(['role' => 'sdp_staff']);
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['sdp_staff', 'lga_officer', 'state_officer', 'federal_officer', 'admin', 'owner'])->change();
        });
        Schema::table('facilities', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'org_unit_id']);
            $table->dropConstrainedForeignId('org_unit_id');
            $table->dropColumn('is_store');
        });
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('outlet_label');
        });
        // The unit tree refers to itself; drop it without checking those references row by row.
        Schema::withoutForeignKeyConstraints(function () {
            Schema::dropIfExists('roles');
            Schema::dropIfExists('org_units');
            Schema::dropIfExists('org_levels');
        });
    }
};
