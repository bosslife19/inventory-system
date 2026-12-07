<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\RoleScope;
use App\Models\Facility;
use App\Models\User;
use App\Support\HierarchyScope;
use Illuminate\Auth\Access\Response;

class FacilityPolicy
{
    /** Facility details and its current stock balances. */
    public function view(User $user, Facility $facility): bool
    {
        return HierarchyScope::for($user)->canViewFacility($facility);
    }

    /** Its own min / EOP / max per product: whoever keeps its Stock Card (own SDP, own store), or an admin. */
    public function setLevels(User $user, Facility $facility): Response
    {
        $scope = HierarchyScope::for($user);
        if ($scope->canOperate($facility)) {
            return $scope->can(Permission::SetLevels) ? Response::allow() : Response::deny('Your role can’t set stock levels.');
        }

        return Response::deny($scope->role()?->scope === RoleScope::Facility
            ? 'You can only set stock levels for your own facility.'
            : 'You can only set stock levels for your own store.');
    }
}
