<?php

namespace App\Support;

use App\Enums\Permission;
use App\Enums\RoleScope;
use App\Models\OrgLevel;
use Illuminate\Support\Facades\DB;

/**
 * The hierarchy every organization starts with (and keeps unless its admin
 * changes it): Federal → State → LGA, with facilities (SDPs) in the LGAs, a
 * store per unit, and the five roles admin, federal / state / LGA officer and
 * facility staff (docs/ROLES_AND_PERMISSIONS.md).
 *
 * Written with the query builder, not models, so migrations can call it and
 * it runs the same with or without a Tenant. Everything here is idempotent:
 * install() fills in whatever is missing (new states or LGAs too), and
 * unitFor() creates a single unit and its ancestors on demand, which is how
 * a facility or officer saved with only an LGA / state finds its unit.
 * Neither touches an organization that has replaced the default levels.
 */
final class DefaultHierarchy
{
    public const OFFICER_PERMISSIONS = [
        Permission::RecordStock, Permission::CaptureDeliveries, Permission::ConfirmDeliveries, Permission::Dispatch,
        Permission::RequestReorders, Permission::FulfilReorders, Permission::SetLevels, Permission::AddProducts,
        Permission::ManageUsers, Permission::ManageAlerts, Permission::ViewReports, Permission::ViewAuditLog, Permission::ImportData,
    ];

    public const STAFF_PERMISSIONS = [
        Permission::RecordStock, Permission::CaptureDeliveries, Permission::ConfirmDeliveries, Permission::RequestReorders,
        Permission::Sell, Permission::VoidSales, Permission::SetPrices, Permission::SetLevels, Permission::AddProducts,
        Permission::ManageAlerts, Permission::ViewReports, Permission::ViewAuditLog, Permission::ImportData,
    ];

    /** Role key => [name, scope, level key, permissions, the key of the role it manages]. */
    private const ROLES = [
        'admin' => ['Admin', RoleScope::Organization, null, 'all', null],
        'federal_officer' => ['Federal officer', RoleScope::Unit, OrgLevel::NATIONAL, 'officer', 'state_officer'],
        'state_officer' => ['State officer', RoleScope::Unit, OrgLevel::STATE, 'officer', 'lga_officer'],
        'lga_officer' => ['LGA officer', RoleScope::Unit, OrgLevel::LGA, 'officer', 'sdp_staff'],
        'sdp_staff' => ['Facility staff', RoleScope::Facility, null, 'staff', null],
    ];

    /** Level key => [name, depth, store_supplies_subtree]. The national store supplies only state stores. */
    private const LEVELS = [
        OrgLevel::NATIONAL => ['Federal', 0, false],
        OrgLevel::STATE => ['State', 1, true],
        OrgLevel::LGA => ['LGA', 2, true],
    ];

    /**
     * Levels and roles, when the organization has no levels yet.
     *
     * @return array<string, int> level key => id (empty when the organization uses its own levels)
     */
    public static function ensureTemplate(int $organizationId): array
    {
        $now = now();
        if (! DB::table('org_levels')->where('organization_id', $organizationId)->exists()) {
            foreach (self::LEVELS as $key => [$name, $depth, $subtree]) {
                DB::table('org_levels')->insert([
                    'organization_id' => $organizationId, 'name' => $name, 'depth' => $depth, 'key' => $key,
                    'has_store' => true, 'store_supplies_subtree' => $subtree, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $levels = DB::table('org_levels')->where('organization_id', $organizationId)->whereNotNull('key')->pluck('id', 'key')->all();

        if (! DB::table('roles')->where('organization_id', $organizationId)->exists()) {
            foreach (self::ROLES as $key => [$name, $scope, $level]) {
                DB::table('roles')->insert([
                    'organization_id' => $organizationId, 'name' => $name, 'key' => $key, 'scope' => $scope->value,
                    'org_level_id' => $level ? ($levels[$level] ?? null) : null,
                    'permissions' => json_encode(self::permissionsFor($key)), 'manageable_role_ids' => '[]',
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $ids = DB::table('roles')->where('organization_id', $organizationId)->pluck('id', 'key');
            foreach (self::ROLES as $key => [, , , , $manages]) {
                if ($manages) {
                    DB::table('roles')->where('id', $ids[$key])->update(['manageable_role_ids' => json_encode([$ids[$manages]])]);
                }
            }
        }

        return $levels;
    }

    /** @return list<string> */
    public static function permissionsFor(string $roleKey): array
    {
        $list = match (self::ROLES[$roleKey][3]) {
            'all' => Permission::cases(),
            'officer' => self::OFFICER_PERMISSIONS,
            'staff' => self::STAFF_PERMISSIONS,
        };

        return array_map(fn (Permission $p) => $p->value, $list);
    }

    public static function roleId(int $organizationId, string $key): ?int
    {
        self::ensureTemplate($organizationId);

        return DB::table('roles')->where('organization_id', $organizationId)->where('key', $key)->value('id');
    }

    /**
     * The default unit for "national", "state:{id}" or "lga:{id}", created
     * with its ancestors if missing. Null when the organization has dropped
     * that level, or the state / LGA doesn't exist.
     */
    public static function unitFor(int $organizationId, string $geoKey): ?int
    {
        $existing = DB::table('org_units')->where('organization_id', $organizationId)->where('geo_key', $geoKey)->value('id');
        if ($existing) {
            return $existing;
        }

        $levels = self::ensureTemplate($organizationId);
        [$kind, $id] = array_pad(explode(':', $geoKey, 2), 2, null);
        if (! isset($levels[$kind])) {
            return null;
        }

        [$name, $parentKey, $stateId, $lgaId] = match ($kind) {
            OrgLevel::NATIONAL => ['Nigeria', null, null, null],
            OrgLevel::STATE => [DB::table('states')->where('id', $id)->value('name'), OrgLevel::NATIONAL, (int) $id, null],
            OrgLevel::LGA => (function () use ($id) {
                $lga = DB::table('lgas')->where('id', $id)->first(['name', 'state_id']);

                return [$lga?->name, $lga ? "state:{$lga->state_id}" : null, $lga?->state_id, (int) $id];
            })(),
        };
        if ($name === null) {
            return null;
        }

        $parentId = $parentKey ? self::unitFor($organizationId, $parentKey) : null;
        if ($parentKey && $parentId === null) {
            return null;
        }
        $parentPath = $parentId ? DB::table('org_units')->where('id', $parentId)->value('path') : '/';

        $unitId = DB::table('org_units')->insertGetId([
            'organization_id' => $organizationId, 'org_level_id' => $levels[$kind], 'parent_id' => $parentId, 'name' => $name,
            'state_id' => $stateId, 'lga_id' => $lgaId, 'geo_key' => $geoKey, 'path' => '/', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('org_units')->where('id', $unitId)->update(['path' => "{$parentPath}{$unitId}/"]);

        return $unitId;
    }

    /**
     * The whole default tree for an organization — the nation, every state and
     * LGA — with its stores, and every facility and account placed in it.
     * Fills in only what's missing. Does nothing to an organization whose
     * levels aren't the default ones.
     */
    public static function install(int $organizationId): void
    {
        // One transaction: ~800 small path updates commit together rather than one by one.
        DB::transaction(fn () => self::installTree($organizationId));
    }

    private static function installTree(int $organizationId): void
    {
        $levels = self::ensureTemplate($organizationId);
        if (count($levels) < 3) {
            return;
        }
        $now = now();
        $national = self::unitFor($organizationId, OrgLevel::NATIONAL);
        $nationalPath = "/{$national}/";

        // States, then their paths under the nation.
        $haveStates = DB::table('org_units')->where('organization_id', $organizationId)->where('org_level_id', $levels[OrgLevel::STATE])->pluck('state_id');
        DB::table('org_units')->insert(DB::table('states')->whereNotIn('id', $haveStates)->orderBy('id')->get(['id', 'name'])->map(fn ($s) => [
            'organization_id' => $organizationId, 'org_level_id' => $levels[OrgLevel::STATE], 'parent_id' => $national, 'name' => $s->name,
            'state_id' => $s->id, 'lga_id' => null, 'geo_key' => "state:{$s->id}", 'path' => '/', 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ])->all());
        foreach (DB::table('org_units')->where('organization_id', $organizationId)->where('parent_id', $national)->where('path', '/')->pluck('id') as $id) {
            DB::table('org_units')->where('id', $id)->update(['path' => "{$nationalPath}{$id}/"]);
        }

        // LGAs under their states.
        $states = DB::table('org_units')->where('organization_id', $organizationId)->where('org_level_id', $levels[OrgLevel::STATE])->get(['id', 'state_id', 'path'])->keyBy('state_id');
        $haveLgas = DB::table('org_units')->where('organization_id', $organizationId)->where('org_level_id', $levels[OrgLevel::LGA])->pluck('lga_id');
        DB::table('lgas')->whereNotIn('id', $haveLgas)->orderBy('id')->get(['id', 'name', 'state_id'])->chunk(500)->each(fn ($chunk) => DB::table('org_units')->insert(
            $chunk->filter(fn ($l) => isset($states[$l->state_id]))->map(fn ($l) => [
                'organization_id' => $organizationId, 'org_level_id' => $levels[OrgLevel::LGA], 'parent_id' => $states[$l->state_id]->id, 'name' => $l->name,
                'state_id' => $l->state_id, 'lga_id' => $l->id, 'geo_key' => "lga:{$l->id}", 'path' => '/', 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ])->values()->all()
        ));
        foreach ($states as $state) {
            $pending = DB::table('org_units')->where('parent_id', $state->id)->where('path', '/')->pluck('id');
            foreach ($pending as $id) {
                DB::table('org_units')->where('id', $id)->update(['path' => "{$state->path}{$id}/"]);
            }
        }

        self::placeRows($organizationId, $levels, $national);
    }

    /**
     * Put facilities, accounts and audit entries saved with only their LGA /
     * state onto their units, and give accounts their role.
     *
     * @param  array<string, int>  $levels
     */
    private static function placeRows(int $organizationId, array $levels, int $national): void
    {
        $unitBy = fn (string $level, string $column, string $outer) => DB::table('org_units')->select('id')
            ->where('org_level_id', $levels[$level])->whereColumn('org_units.'.$column, $outer)->limit(1);

        $facilities = fn () => DB::table('facilities')->where('organization_id', $organizationId)->whereNull('org_unit_id');
        DB::table('facilities')->where('organization_id', $organizationId)->whereNotNull('store_level')->where('is_store', false)->update(['is_store' => true]);
        $facilities()->where('store_level', 'national')->update(['org_unit_id' => $national]);
        $facilities()->where('store_level', 'state')->update(['org_unit_id' => $unitBy(OrgLevel::STATE, 'state_id', 'facilities.state_id')]);
        $facilities()->whereNotNull('lga_id')->update(['org_unit_id' => $unitBy(OrgLevel::LGA, 'lga_id', 'facilities.lga_id')]);

        $users = fn () => DB::table('users')->where('organization_id', $organizationId);
        foreach (array_keys(self::ROLES) as $key) {
            $users()->whereNull('role_id')->where('role', $key)->update(['role_id' => self::roleId($organizationId, $key)]);
        }
        $users()->whereNull('org_unit_id')->where('role', 'federal_officer')->update(['org_unit_id' => $national]);
        $users()->whereNull('org_unit_id')->where('role', 'state_officer')->update(['org_unit_id' => $unitBy(OrgLevel::STATE, 'state_id', 'users.state_id')]);
        $users()->whereNull('org_unit_id')->where('role', 'lga_officer')->update(['org_unit_id' => $unitBy(OrgLevel::LGA, 'lga_id', 'users.lga_id')]);

        $events = fn () => DB::table('audit_events')->where('organization_id', $organizationId)->whereNull('org_unit_id');
        $events()->whereNotNull('facility_id')->update(['org_unit_id' => DB::table('facilities')->select('org_unit_id')->whereColumn('facilities.id', 'audit_events.facility_id')->limit(1)]);
        $events()->whereNull('facility_id')->whereNotNull('lga_id')->update(['org_unit_id' => $unitBy(OrgLevel::LGA, 'lga_id', 'audit_events.lga_id')]);
        $events()->whereNull('facility_id')->whereNull('lga_id')->whereNotNull('state_id')->update(['org_unit_id' => $unitBy(OrgLevel::STATE, 'state_id', 'audit_events.state_id')]);
    }
}
