<?php

namespace App\Services;

use App\Enums\Permission;
use App\Enums\RoleScope;
use App\Enums\StoreLevel;
use App\Models\Facility;
use App\Models\Organization;
use App\Models\OrgLevel;
use App\Models\OrgUnit;
use App\Models\Role;
use App\Models\User;
use App\Support\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An organization's own hierarchy (docs/ROLES_AND_PERMISSIONS.md): its
 * levels, the units at each level, and its roles. Run by whoever has
 * manage_hierarchy (the admin by default).
 *
 * Levels are ordered top-down by depth; adding one between two others
 * shifts the ones below. A unit sits under a unit of any higher level (so a
 * new level can be slotted in and units moved under it bit by bit). Each
 * unit whose level has stores gets one. Nothing is ever deleted that
 * facilities, accounts or history point at: units are deactivated, levels
 * removed only while empty.
 */
class HierarchyService
{
    // ---------------------------------------------------------------- levels

    /** @param array{name: string, depth?: int|null, has_store?: bool, store_supplies_subtree?: bool} $data */
    public function addLevel(Organization $organization, array $data, User $by): OrgLevel
    {
        return DB::transaction(function () use ($organization, $data, $by) {
            $levels = OrgLevel::query()->where('organization_id', $organization->id)->lockForUpdate()->orderBy('depth')->get();
            $depth = min($data['depth'] ?? $levels->count(), $levels->count());

            // Shift the levels below, deepest first, to keep depths distinct.
            foreach ($levels->where('depth', '>=', $depth)->sortByDesc('depth') as $below) {
                $below->update(['depth' => $below->depth + 1]);
            }

            $level = OrgLevel::create([
                'organization_id' => $organization->id,
                'name' => $data['name'],
                'depth' => $depth,
                'has_store' => $data['has_store'] ?? true,
                'store_supplies_subtree' => $data['store_supplies_subtree'] ?? false,
            ]);
            AuditLog::record('hierarchy.level_added', "Level {$level->name} added", $level, actor: $by);

            return $level;
        });
    }

    /** @param array{name?: string, has_store?: bool, store_supplies_subtree?: bool} $data */
    public function updateLevel(OrgLevel $level, array $data, User $by): OrgLevel
    {
        return DB::transaction(function () use ($level, $data, $by) {
            $level->update($data);
            if ($changes = AuditLog::diff($level)) {
                AuditLog::record('hierarchy.level_updated', "Level {$level->name} changed", $level, changes: $changes, actor: $by);
            }
            if ($level->wasChanged('has_store') && $level->has_store) {
                $level->units()->where('is_active', true)->each(fn (OrgUnit $unit) => $this->ensureStore($unit));
            }

            return $level;
        });
    }

    public function removeLevel(OrgLevel $level, User $by): void
    {
        DB::transaction(function () use ($level, $by) {
            if ($level->units()->exists() || Role::where('org_level_id', $level->id)->exists()) {
                throw ValidationException::withMessages(['level' => "{$level->name} still has units or roles; move or change them first."]);
            }
            if ($level->key !== null) {
                throw ValidationException::withMessages(['level' => "{$level->name} is part of the default hierarchy and stays; rename it if you like."]);
            }
            $depth = $level->depth;
            $level->delete();
            OrgLevel::query()->where('organization_id', $level->organization_id)->where('depth', '>', $depth)->orderBy('depth')
                ->each(fn (OrgLevel $below) => $below->update(['depth' => $below->depth - 1]));
            AuditLog::record('hierarchy.level_removed', "Level {$level->name} removed", null, actor: $by);
        });
    }

    // ---------------------------------------------------------------- units

    /** @param array{name: string, org_level_id: int, parent_id?: int|null, state_id?: int|null, lga_id?: int|null} $data */
    public function addUnit(Organization $organization, array $data, User $by): OrgUnit
    {
        return DB::transaction(function () use ($organization, $data, $by) {
            $level = OrgLevel::findOrFail($data['org_level_id']);
            $parent = isset($data['parent_id']) ? OrgUnit::findOrFail($data['parent_id']) : null;
            $this->assertPlacement($level, $parent);

            $unit = OrgUnit::create([
                'organization_id' => $organization->id,
                'org_level_id' => $level->id,
                'parent_id' => $parent?->id,
                'name' => $data['name'],
                'state_id' => $data['state_id'] ?? null,
                'lga_id' => $data['lga_id'] ?? null,
            ]);
            $unit->update(['path' => ($parent?->path ?? '/')."{$unit->id}/"]);
            $this->ensureStore($unit);
            AuditLog::record('hierarchy.unit_added', "Unit {$unit->label()} added", $unit, $unit, actor: $by);

            return $unit;
        });
    }

    /** @param array{name?: string, parent_id?: int|null, state_id?: int|null, lga_id?: int|null, is_active?: bool} $data */
    public function updateUnit(OrgUnit $unit, array $data, User $by): OrgUnit
    {
        return DB::transaction(function () use ($unit, $data, $by) {
            if (array_key_exists('parent_id', $data) && $data['parent_id'] !== $unit->parent_id) {
                $parent = $data['parent_id'] ? OrgUnit::findOrFail($data['parent_id']) : null;
                if ($parent && $unit->contains($parent)) {
                    throw ValidationException::withMessages(['parent_id' => 'A unit can’t be moved under itself or a unit below it.']);
                }
                $this->assertPlacement($unit->level, $parent);
                $this->move($unit, $parent);
            }

            if (($data['is_active'] ?? true) === false && $unit->is_active) {
                $this->assertEmpty($unit);
            }

            $unit->update(array_intersect_key($data, array_flip(['name', 'state_id', 'lga_id', 'is_active'])));
            if ($changes = AuditLog::diff($unit)) {
                AuditLog::record('hierarchy.unit_updated', "Unit {$unit->label()} changed", $unit, $unit, changes: $changes, actor: $by);
            }
            if ($unit->wasChanged('is_active')) {
                Facility::where('org_unit_id', $unit->id)->where('is_store', true)->update(['is_active' => $unit->is_active]);
            }

            return $unit->refresh();
        });
    }

    /** A unit's parent must be at a higher level; only the top level's units may have none. */
    private function assertPlacement(OrgLevel $level, ?OrgUnit $parent): void
    {
        if ($parent === null) {
            $top = OrgLevel::query()->where('organization_id', $level->organization_id)->min('depth');
            if ($level->depth !== (int) $top) {
                throw ValidationException::withMessages(['parent_id' => 'Choose the unit this one sits under.']);
            }

            return;
        }
        if ($parent->level->depth >= $level->depth) {
            throw ValidationException::withMessages(['parent_id' => "A {$level->name} sits under a unit of a higher level than {$parent->level->name}."]);
        }
    }

    private function move(OrgUnit $unit, ?OrgUnit $parent): void
    {
        $old = $unit->path;
        $new = ($parent?->path ?? '/')."{$unit->id}/";
        OrgUnit::query()->subtreeOf($unit)->get()->each(fn (OrgUnit $u) => $u->update(['path' => $new.substr($u->path, strlen($old))]));
        $unit->forceFill(['parent_id' => $parent?->id, 'path' => $new])->save();
    }

    /** Deactivating: nothing active may still depend on it. */
    private function assertEmpty(OrgUnit $unit): void
    {
        $blocking = match (true) {
            $unit->children()->where('is_active', true)->exists() => 'it still has active units below it',
            Facility::where('org_unit_id', $unit->id)->where('is_store', false)->where('is_active', true)->exists() => 'it still has open facilities',
            User::where('org_unit_id', $unit->id)->where('is_active', true)->exists() => 'accounts still work in it',
            default => null,
        };
        if ($blocking) {
            throw ValidationException::withMessages(['is_active' => "{$unit->name} can’t be closed: {$blocking}."]);
        }
    }

    /** Give a unit its store when its level has stores (idempotent). Default-hierarchy LGA / state units get the usual LGA / state store. */
    public function ensureStore(OrgUnit $unit): ?Facility
    {
        $unit->loadMissing('level');
        if (! $unit->level?->has_store) {
            return null;
        }
        if ($store = $unit->store()) {
            return $store;
        }

        [$level, $key] = match (true) {
            $unit->level->key === OrgLevel::LGA && $unit->lga_id => [StoreLevel::Lga, "lga:{$unit->lga_id}"],
            $unit->level->key === OrgLevel::STATE && $unit->state_id => [StoreLevel::State, "state:{$unit->state_id}"],
            $unit->level->key === OrgLevel::NATIONAL && $unit->isRoot() => [StoreLevel::National, 'national'],
            default => [null, "unit:{$unit->id}"],
        };

        return Facility::withoutGlobalScope(Facility::ORGANIZATION_SCOPE)->firstOrCreate(
            ['organization_id' => $unit->organization_id, 'store_key' => $key],
            [
                'org_unit_id' => $unit->id, 'name' => "{$unit->label()} Store", 'type' => 'warehouse', 'store_level' => $level, 'is_store' => true,
                'lga_id' => $level === StoreLevel::Lga ? $unit->lga_id : null,
                'state_id' => $level === StoreLevel::State ? $unit->state_id : null,
                'is_active' => true,
            ],
        );
    }

    // ---------------------------------------------------------------- roles

    /** @param array{name: string, scope: string, org_level_id?: int|null, permissions?: list<string>, manageable_role_ids?: list<int>} $data */
    public function addRole(Organization $organization, array $data, User $by): Role
    {
        return DB::transaction(function () use ($organization, $data, $by) {
            $role = Role::create([
                'organization_id' => $organization->id,
                'name' => $data['name'],
                'scope' => RoleScope::from($data['scope']),
                'org_level_id' => RoleScope::from($data['scope']) === RoleScope::Unit ? $data['org_level_id'] : null,
                'permissions' => self::permissions($data['permissions'] ?? []),
                'manageable_role_ids' => array_values(array_map('intval', $data['manageable_role_ids'] ?? [])),
            ]);
            AuditLog::record('hierarchy.role_added', "Role {$role->name} added", $role, actor: $by);

            return $role;
        });
    }

    /**
     * Rename, change what it may do and manage, or withdraw it. The admin
     * role keeps every permission; the default roles keep their scope and
     * level (they define the default hierarchy).
     *
     * @param  array{name?: string, scope?: string, org_level_id?: int|null, permissions?: list<string>, manageable_role_ids?: list<int>, is_active?: bool}  $data
     */
    public function updateRole(Role $role, array $data, User $by): Role
    {
        return DB::transaction(function () use ($role, $data, $by) {
            if ($role->isAdmin() && array_diff(array_keys($data), ['name'])) {
                throw ValidationException::withMessages(['role' => 'The admin role always has every permission; only its name can change.']);
            }
            if ($role->isSystem() && (isset($data['scope']) && $data['scope'] !== $role->scope->value
                || array_key_exists('org_level_id', $data) && $data['org_level_id'] !== $role->org_level_id)) {
                throw ValidationException::withMessages(['scope' => "{$role->name} is part of the default hierarchy; its scope and level stay."]);
            }
            if (($data['is_active'] ?? true) === false && User::where('role_id', $role->id)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['is_active' => "Accounts still have the {$role->name} role; give them another one first."]);
            }

            $fields = array_intersect_key($data, array_flip(['name', 'is_active']));
            if (isset($data['scope'])) {
                $fields['scope'] = RoleScope::from($data['scope']);
                $fields['org_level_id'] = $fields['scope'] === RoleScope::Unit ? ($data['org_level_id'] ?? $role->org_level_id) : null;
            } elseif (array_key_exists('org_level_id', $data) && $role->scope === RoleScope::Unit) {
                $fields['org_level_id'] = $data['org_level_id'];
            }
            if (isset($data['permissions'])) {
                $fields['permissions'] = self::permissions($data['permissions']);
            }
            if (isset($data['manageable_role_ids'])) {
                $fields['manageable_role_ids'] = array_values(array_map('intval', $data['manageable_role_ids']));
            }

            $role->update($fields);
            if ($changes = AuditLog::diff($role)) {
                AuditLog::record('hierarchy.role_updated', "Role {$role->name} changed", $role, changes: $changes, actor: $by);
            }

            return $role;
        });
    }

    /** @return list<string> known permissions, in catalog order */
    private static function permissions(array $given): array
    {
        return array_values(array_filter(Permission::values(), fn (string $p) => in_array($p, $given, true)));
    }
}
