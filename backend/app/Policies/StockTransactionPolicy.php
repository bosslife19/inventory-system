<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\RoleScope;
use App\Models\Facility;
use App\Models\User;
use App\Support\HierarchyScope;
use Illuminate\Auth\Access\Response;

/**
 * See docs/ROLES_AND_PERMISSIONS.md. Recording takes the record_stock
 * operation, at the facility the user keeps: their own facility, their
 * unit's store, or anywhere for organization-wide roles (the admin). By
 * default: facility staff at their facility, officers at their LGA / state /
 * national store, plus the admin. Everything else they can see is read-only.
 */
class StockTransactionPolicy
{
    /** Ledger history for a facility: anyone whose scope contains it. */
    public function viewAny(User $user, Facility $facility): bool
    {
        return HierarchyScope::for($user)->canViewFacility($facility);
    }

    public function create(User $user, Facility $facility): Response
    {
        return self::operate($user, $facility, Permission::RecordStock, 'Your role can’t record Stock Card entries.');
    }

    /**
     * The shared rule for acting on a facility's Stock Card: active, kept by
     * the user, and their role has $permission.
     */
    public static function operate(User $user, Facility $facility, Permission $permission, string $lacking): Response
    {
        if (! $facility->is_active) {
            return Response::deny('This facility is inactive.');
        }

        $scope = HierarchyScope::for($user);
        if (! $scope->canOperate($facility)) {
            return Response::deny($scope->role()?->scope === RoleScope::Facility
                ? 'You can only record transactions for your own facility.'
                : 'You can only record transactions for your own store.');
        }

        return $scope->can($permission) ? Response::allow() : Response::deny($lacking);
    }
}
