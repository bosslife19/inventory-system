<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\DeliveryNote;
use App\Models\Facility;
use App\Models\User;
use App\Support\HierarchyScope;
use Illuminate\Auth\Access\Response;

/**
 * docs/ROLES_AND_PERMISSIONS.md: whoever keeps the facility's Stock Card
 * captures (capture_deliveries), confirms and rejects (confirm_deliveries)
 * its delivery notes, and dispatches from a store (dispatch). Anyone whose
 * scope contains the facility can view.
 */
class DeliveryNotePolicy
{
    public function viewAny(User $user, Facility $facility): bool
    {
        return HierarchyScope::for($user)->canViewFacility($facility);
    }

    public function view(User $user, DeliveryNote $note): bool
    {
        return HierarchyScope::for($user)->canViewFacility($note->facility);
    }

    public function create(User $user, Facility $facility): Response
    {
        return StockTransactionPolicy::operate($user, $facility, Permission::CaptureDeliveries, 'Your role can’t capture delivery notes.');
    }

    /** Issue stock down the chain from a store: whoever may record at that store. */
    public function dispatch(User $user, Facility $from): Response
    {
        if (! $from->isStore()) {
            return Response::deny('Only stores dispatch to other facilities; record an issue instead.');
        }

        return StockTransactionPolicy::operate($user, $from, Permission::Dispatch, 'Your role can’t dispatch stock.');
    }

    /** Confirm or reject. */
    public function update(User $user, DeliveryNote $note): Response
    {
        return StockTransactionPolicy::operate($user, $note->facility, Permission::ConfirmDeliveries, 'Your role can’t confirm or reject deliveries.');
    }
}
