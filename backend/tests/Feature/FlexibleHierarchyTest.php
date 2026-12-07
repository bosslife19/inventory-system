<?php

use App\Enums\TransactionType;
use App\Models\Facility;
use App\Models\Organization;
use App\Models\OrgLevel;
use App\Models\OrgUnit;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\StockLedgerService;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-07 10:00:00');
    $this->h = hierarchyFixture(); // the default organization, on the default hierarchy
    $this->acme = Organization::create(['name' => 'Acme Pharmacies']);
    $this->admin = Tenant::run($this->acme, fn () => User::factory()->admin()->create(['organization_id' => $this->acme->id]));
    $this->as = fn (User $user) => $this->actingAs($user->fresh());
    Tenant::set($this->acme); // the test reads Acme's rows directly
});

/**
 * Acme reshapes the default template into Headquarters → Region → State →
 * LGA, with one branch outlet in Kaduna, a regional manager over the North
 * and a cashier at the branch.
 *
 * @return array<string, mixed>
 */
function acmeHierarchy($test): array
{
    $as = fn () => $test->actingAs($test->admin->fresh());
    $levels = $as()->getJson('/api/v1/hierarchy')->assertOk()->json('data.levels');
    $federal = collect($levels)->firstWhere('key', 'national')['id'];
    $state = collect($levels)->firstWhere('key', 'state')['id'];

    $as()->putJson("/api/v1/levels/{$federal}", ['name' => 'Headquarters'])->assertOk();
    $region = $as()->postJson('/api/v1/levels', ['name' => 'Region', 'depth' => 1])->assertCreated()->json('data.id');

    $hq = $as()->postJson('/api/v1/units', ['name' => 'Acme HQ', 'org_level_id' => $federal])->assertCreated()->json('data');
    $north = $as()->postJson('/api/v1/units', ['name' => 'North', 'org_level_id' => $region, 'parent_id' => $hq['id']])->assertCreated()->json('data');
    $branch = $as()->postJson('/api/v1/units', [
        'name' => 'Kaduna', 'org_level_id' => $state, 'parent_id' => $north['id'], 'state_id' => $test->h['states']['kaduna']->id,
    ])->assertCreated()->json('data');
    $pharmacy = $as()->postJson('/api/v1/facilities', ['org_unit_id' => $branch['id'], 'name' => 'Acme Pharmacy Kaduna', 'type' => 'pharmacy'])
        ->assertCreated()->json('data');

    $cashier = $as()->postJson('/api/v1/roles', ['name' => 'Cashier', 'scope' => 'facility', 'permissions' => ['record_stock', 'sell']])
        ->assertCreated()->json('data');
    $manager = $as()->postJson('/api/v1/roles', [
        'name' => 'Regional manager', 'scope' => 'unit', 'org_level_id' => $region,
        'permissions' => ['record_stock', 'dispatch', 'view_reports', 'manage_users'], 'manageable_role_ids' => [$cashier['id']],
    ])->assertCreated()->json('data');

    $managerUser = User::find($as()->postJson('/api/v1/users', [
        'name' => 'Ngozi Manager', 'email' => 'ngozi@acme.test', 'role_id' => $manager['id'], 'org_unit_id' => $north['id'],
    ])->assertCreated()->json('data.id'));
    $cashierUser = User::find($as()->postJson('/api/v1/users', [
        'name' => 'Bala Cashier', 'email' => 'bala@acme.test', 'role_id' => $cashier['id'], 'facility_id' => $pharmacy['id'],
    ])->assertCreated()->json('data.id'));

    // As if each had replaced the temporary password they were given.
    User::whereKey([$managerUser->id, $cashierUser->id])->update(['must_change_password' => false, 'email_verified_at' => now()]);
    $managerUser->refresh();
    $cashierUser->refresh();

    return compact('federal', 'state', 'region', 'hq', 'north', 'branch', 'pharmacy', 'cashier', 'manager', 'managerUser', 'cashierUser');
}

it('starts every organization on the default hierarchy and roles', function () {
    $this->actingAs($this->admin)->getJson('/api/v1/hierarchy')->assertOk()
        ->assertJsonPath('data.outlet_label', 'SDP')
        ->assertJsonPath('data.levels.0.name', 'Federal')->assertJsonPath('data.levels.1.name', 'State')->assertJsonPath('data.levels.2.name', 'LGA')
        ->assertJsonCount(5, 'data.roles')
        ->assertJsonPath('data.roles.0.key', 'admin')
        ->assertJsonCount(20, 'data.permissions');

    // The existing organization's people are on their default roles and units.
    [$lga, $kawo] = Tenant::run($this->h['facilities']['kawo']->organization_id, fn () => [$this->h['users']['lga']->fresh()->load('roleModel', 'orgUnit'), $this->h['facilities']['kawo']->fresh()->load('orgUnit')]);
    expect($lga->roleModel->key)->toBe('lga_officer')->and($lga->orgUnit->lga_id)->toBe($this->h['lgas']['kadunaNorth']->id)
        ->and($kawo->orgUnit->lga_id)->toBe($this->h['lgas']['kadunaNorth']->id);
    $this->actingAs($this->h['users']['lga'])->getJson('/api/v1/auth/me')
        ->assertJsonPath('data.role_name', 'LGA officer')->assertJsonPath('data.scope', 'unit')
        ->assertJsonPath('data.org_unit.name', 'Kaduna North')->assertJsonPath('data.org_unit.path', ['Nigeria', 'Kaduna', 'Kaduna North']);

    // A whole organization's tree is filled in at once: the nation, its states and LGAs, a store each.
    Facility::ensureStores($this->acme->id);
    expect(OrgUnit::withoutGlobalScopes()->where('organization_id', $this->acme->id)->count())->toBe(1 + 2 + 3)
        ->and(Facility::withoutGlobalScopes()->where('organization_id', $this->acme->id)->where('is_store', true)->whereNull('org_unit_id')->count())->toBe(0);
});

it('lets the admin reshape the hierarchy into its own levels, units and roles', function () {
    $a = acmeHierarchy($this);

    $this->actingAs($this->admin->fresh())->getJson('/api/v1/hierarchy')
        ->assertJsonPath('data.levels.0.name', 'Headquarters')->assertJsonPath('data.levels.1.name', 'Region')
        ->assertJsonPath('data.levels.1.depth', 1)->assertJsonPath('data.levels.2.depth', 2)->assertJsonPath('data.levels.3.depth', 3);

    // Every unit got its store; the branch outlet sits on its unit.
    expect(OrgUnit::find($a['north']['id'])->store()?->name)->toBe('North Region Store')
        ->and(Facility::find($a['pharmacy']['id'])->org_unit_id)->toBe($a['branch']['id']);

    // Accounts on the organization's own roles.
    expect($a['managerUser']->role->value)->toBe('officer')->and($a['managerUser']->org_unit_id)->toBe($a['north']['id'])
        ->and($a['cashierUser']->role->value)->toBe('staff')->and($a['cashierUser']->facility_id)->toBe($a['pharmacy']['id']);
    ($this->as)($a['managerUser'])->getJson('/api/v1/auth/me')
        ->assertJsonPath('data.node.level', 'unit')->assertJsonPath('data.node.path', ['Acme HQ', 'North'])
        ->assertJsonPath('data.role_name', 'Regional manager')
        ->assertJsonPath('data.store.name', 'North Region Store')
        ->assertJsonPath('data.permissions', ['record_stock', 'dispatch', 'manage_users', 'view_reports']);

    // Units read as a tree.
    // Clients send query booleans as "true" / "false".
    $this->actingAs($this->admin->fresh())->getJson("/api/v1/units?parent_id={$a['hq']['id']}&include_inactive=true")->assertOk()
        ->assertJsonPath('data.0.name', 'North');
    $this->getJson('/api/v1/facilities?stores=true&include_inactive=false')->assertOk();
    $this->actingAs($this->admin->fresh())->getJson("/api/v1/units?parent_id={$a['hq']['id']}")->assertOk()
        ->assertJsonPath('data.0.name', 'North')->assertJsonPath('data.0.child_count', 1);
    $this->getJson("/api/v1/units/{$a['branch']['id']}")->assertOk()
        ->assertJsonPath('data.facility_count', 1)->assertJsonPath('ancestors.0.name', 'Acme HQ')->assertJsonPath('ancestors.1.name', 'North');

    // Only the admin changes the hierarchy.
    ($this->as)($a['managerUser'])->postJson('/api/v1/levels', ['name' => 'Zone'])->assertForbidden();
    ($this->as)($a['managerUser'])->postJson('/api/v1/units', ['name' => 'South', 'org_level_id' => $a['region'], 'parent_id' => $a['hq']['id']])->assertForbidden();

    // A unit sits under a higher level; the admin role keeps every permission.
    $this->actingAs($this->admin->fresh())->postJson('/api/v1/units', ['name' => 'Loose', 'org_level_id' => $a['region']])
        ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    $adminRole = Role::where('organization_id', $this->acme->id)->where('key', 'admin')->value('id');
    $this->putJson("/api/v1/roles/{$adminRole}", ['permissions' => ['sell']])->assertUnprocessable();
    $this->putJson("/api/v1/roles/{$a['cashier']['id']}", ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('is_active');
});

it('scopes custom roles to their unit and holds them to their permissions', function () {
    $a = acmeHierarchy($this);
    $northStore = OrgUnit::find($a['north']['id'])->store();
    $branchStore = OrgUnit::find($a['branch']['id'])->store();
    $hqStore = OrgUnit::find($a['hq']['id'])->store();
    $ors = Tenant::run($this->acme, fn () => Product::create([
        'name' => 'ORS', 'sku' => 'ORS', 'category' => 'Diarrhoea', 'unit_of_measure' => 'sachet',
        'requires_batch_tracking' => false, 'min_stock_level' => 4, 'max_stock_level' => 100, 'reorder_level' => 1, 'selling_price' => 200,
    ]));
    $entry = fn (int $facility) => ['product_id' => $ors->id, 'transaction_type' => 'receipt', 'quantity' => 20, 'transaction_date' => '2026-12-07', 'counterparty' => 'Supplier'];

    // The manager sees their region and below, keeps the region's store only.
    $manager = fn () => ($this->as)($a['managerUser']);
    $manager()->getJson("/api/v1/facilities/{$a['pharmacy']['id']}")->assertOk();
    $manager()->getJson("/api/v1/facilities/{$branchStore->id}")->assertOk();
    $manager()->getJson("/api/v1/facilities/{$hqStore->id}")->assertForbidden();
    $manager()->postJson("/api/v1/facilities/{$northStore->id}/stock-transactions", $entry($northStore->id))->assertCreated();
    $manager()->postJson("/api/v1/facilities/{$branchStore->id}/stock-transactions", $entry($branchStore->id))->assertForbidden();
    // …and the default organization's facilities are another tenant's.
    $manager()->getJson("/api/v1/facilities/{$this->h['facilities']['kawo']->id}")->assertNotFound();

    // Facility search stays in their area.
    $manager()->getJson('/api/v1/facilities?q=Acme')->assertOk()->assertJsonPath('data.0.name', 'Acme Pharmacy Kaduna')->assertJsonCount(1, 'data');
    $manager()->getJson("/api/v1/facilities?within_unit_id={$a['north']['id']}&stores=1")->assertOk()->assertJsonCount(3, 'data');
    ($this->as)($a['cashierUser'])->getJson('/api/v1/facilities?stores=1')->assertOk()->assertJsonCount(1, 'data');

    // They may give the cashier role in their region, nothing else.
    $manager()->postJson('/api/v1/users', ['name' => 'Two', 'email' => 'two@acme.test', 'role_id' => $a['cashier']['id'], 'facility_id' => $a['pharmacy']['id']])->assertCreated();
    $manager()->postJson('/api/v1/users', ['name' => 'Three', 'email' => 'three@acme.test', 'role_id' => $a['manager']['id'], 'org_unit_id' => $a['north']['id']])
        ->assertUnprocessable()->assertJsonValidationErrors('role_id');
    $manager()->getJson('/api/v1/users')->assertOk()->assertJsonCount(2, 'data');

    // The cashier records and sells at the branch, but wasn't given stock levels.
    $cashier = fn () => ($this->as)($a['cashierUser']);
    $cashier()->postJson("/api/v1/facilities/{$a['pharmacy']['id']}/stock-transactions", $entry($a['pharmacy']['id']))->assertCreated();
    $cashier()->postJson("/api/v1/facilities/{$a['pharmacy']['id']}/sales", ['payment_method' => 'cash', 'items' => [['product_id' => $ors->id, 'quantity' => 2]]])->assertCreated();
    $cashier()->putJson("/api/v1/facilities/{$a['pharmacy']['id']}/product-levels/{$ors->id}", ['min_stock_level' => 5, 'reorder_level' => 2, 'max_stock_level' => 10])
        ->assertForbidden()->assertJsonPath('message', 'Your role can’t set stock levels.');
    $cashier()->getJson('/api/v1/reports/stock-status?area=facility&id='.$a['pharmacy']['id'])->assertForbidden();
});

it('dispatches down and asks up the organization’s own tree', function () {
    $a = acmeHierarchy($this);
    $hqStore = OrgUnit::find($a['hq']['id'])->store();
    $northStore = OrgUnit::find($a['north']['id'])->store();
    $branchStore = OrgUnit::find($a['branch']['id'])->store();

    $names = fn (Facility $from) => $this->actingAs($this->admin->fresh())->getJson("/api/v1/facilities/{$from->id}/dispatch-destinations")->assertOk()->json('data.*.name');
    expect($names($hqStore))->toBe(['North Region Store'])
        ->and($names($northStore))->toBe(['Kaduna State Store'])
        ->and($names($branchStore))->toBe(['Acme Pharmacy Kaduna']);

    $this->actingAs($this->admin->fresh())->getJson("/api/v1/facilities/{$a['pharmacy']['id']}/reorder-suppliers")->assertOk()
        ->assertJsonPath('data.*.name', ['Kaduna State Store', 'North Region Store', 'Acme HQ Headquarters Store']);
    $this->postJson("/api/v1/facilities/{$hqStore->id}/reorder-requests", [])->assertForbidden();
});

it('rolls any unit up from the outlets below it', function () {
    $a = acmeHierarchy($this);
    $ors = Tenant::run($this->acme, fn () => Product::create([
        'name' => 'ORS', 'sku' => 'ORS', 'category' => 'Diarrhoea', 'unit_of_measure' => 'sachet',
        'requires_batch_tracking' => false, 'min_stock_level' => 40, 'max_stock_level' => 100, 'reorder_level' => 10,
    ]));
    Tenant::run($this->acme, fn () => app(StockLedgerService::class)->record(
        Facility::find($a['pharmacy']['id']), $ors, TransactionType::Receipt, 5, CarbonImmutable::today(), $this->admin, counterparty: 'Supplier'));

    $this->actingAs($this->admin->fresh())->getJson("/api/v1/units/{$a['hq']['id']}/stock-summary")->assertOk()
        ->assertJsonPath('data.node.level_name', 'Headquarters')
        ->assertJsonPath('data.facility_count', 1)
        ->assertJsonPath('data.children.0.name', 'North')->assertJsonPath('data.children.0.level', 'unit')
        ->assertJsonPath('data.children.0.facility_count', 1)->assertJsonPath('data.children.0.flag_counts.low_stock', 1);
    $this->getJson("/api/v1/units/{$a['hq']['id']}/stock-activity")->assertOk()->assertJsonCount(12, 'data.weeks');
    $this->getJson('/api/v1/auth/me')->assertJsonPath('data.organization.custom_hierarchy', true)
        ->assertJsonPath('data.organization.root_unit_id', $a['hq']['id']);
    $this->actingAs($this->h['users']['admin'])->getJson('/api/v1/auth/me')->assertJsonPath('data.organization.custom_hierarchy', false);
    $this->actingAs($this->admin->fresh())->getJson("/api/v1/units/{$a['branch']['id']}/stock-summary")->assertOk()
        ->assertJsonPath('data.outlets.0.name', 'Acme Pharmacy Kaduna');

    $this->getJson("/api/v1/reports/stock-status?area=unit&id={$a['north']['id']}")->assertOk()
        ->assertJsonPath('data.scope.name', 'North Region')->assertJsonCount(1, 'data.rows');

    // The cashier has no area to roll up.
    ($this->as)($a['cashierUser'])->getJson("/api/v1/units/{$a['north']['id']}/stock-summary")->assertForbidden();
});

it('moves a unit and everything below it, and the scope follows', function () {
    $a = acmeHierarchy($this);
    $south = $this->actingAs($this->admin->fresh())->postJson('/api/v1/units', ['name' => 'South', 'org_level_id' => $a['region'], 'parent_id' => $a['hq']['id']])
        ->assertCreated()->json('data');

    $this->putJson("/api/v1/units/{$a['north']['id']}", ['parent_id' => $a['branch']['id']])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    $this->putJson("/api/v1/units/{$a['branch']['id']}", ['parent_id' => $south['id']])->assertOk()->assertJsonPath('data.parent_id', $south['id']);

    expect(OrgUnit::find($a['branch']['id'])->path)->toBe("/{$a['hq']['id']}/{$south['id']}/{$a['branch']['id']}/");
    ($this->as)($a['managerUser'])->getJson("/api/v1/facilities/{$a['pharmacy']['id']}")->assertForbidden();

    // A unit with open outlets can't be closed.
    $this->actingAs($this->admin->fresh())->putJson("/api/v1/units/{$a['branch']['id']}", ['is_active' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('is_active');
});
