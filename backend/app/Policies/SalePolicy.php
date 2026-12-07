<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Facility;
use App\Models\Sale;
use App\Models\User;
use App\Support\HierarchyScope;
use Illuminate\Auth\Access\Response;

/**
 * Point of sale (docs/ROLES_AND_PERMISSIONS.md): outlets sell, stores don't.
 * Whoever keeps the facility's Stock Card (its staff, or an admin) rings up
 * (sell), voids (void_sales) and sets its prices (set_prices); anyone whose
 * scope contains the facility can see its sales.
 */
class SalePolicy
{
    public function viewAny(User $user, Facility $facility): bool
    {
        return HierarchyScope::for($user)->canViewFacility($facility);
    }

    public function view(User $user, Sale $sale): bool
    {
        // Another organization's facility is invisible (null) here.
        return $sale->facility !== null && HierarchyScope::for($user)->canViewFacility($sale->facility);
    }

    public function create(User $user, Facility $facility): Response
    {
        if ($facility->isStore()) {
            return Response::deny('Stores don’t sell; the point of sale is for facilities (SDPs).');
        }
        if (! $facility->is_active) {
            return Response::deny('This facility is inactive.');
        }

        $scope = HierarchyScope::for($user);

        return match (true) {
            ! $scope->canOperate($facility) => Response::deny('You can only sell at your own facility.'),
            ! $scope->can(Permission::Sell) => Response::deny('Your role can’t sell at the point of sale.'),
            default => Response::allow(),
        };
    }

    public function void(User $user, Sale $sale): Response
    {
        return $sale->facility !== null && HierarchyScope::for($user)->canDo(Permission::VoidSales, $sale->facility)
            ? Response::allow()
            : Response::deny('You can only void sales at your own facility.');
    }

    /** A facility's own selling prices. */
    public function setPrices(User $user, Facility $facility): Response
    {
        if ($facility->isStore()) {
            return Response::deny('Stores don’t sell, so they have no selling prices.');
        }

        return HierarchyScope::for($user)->canDo(Permission::SetPrices, $facility)
            ? Response::allow()
            : Response::deny('You can only set prices at your own facility.');
    }
}
