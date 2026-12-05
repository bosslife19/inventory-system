<?php

namespace App\Enums;

/**
 * What a trial or paid plan includes (docs/ROLES_AND_PERMISSIONS.md, "Plans").
 * An expired organization is read-only anyway (EnsureSubscriptionActive);
 * these also stop what runs without anyone writing (push). A request needing
 * one answers 402 with code feature_unavailable when the plan lacks it.
 */
enum Feature: string
{
    /** CSV imports of products, facilities, accounts, levels and Stock Card entries. */
    case BulkImports = 'bulk_imports';
    /** Capturing delivery notes (the mobile scan); confirming one dispatched by a store stays open. */
    case DeliveryScanning = 'delivery_scanning';
    /** Push notifications to phones (alerts, digests, reorder requests); in-app notifications stay on. */
    case PushNotifications = 'push_notifications';
    /** Stores dispatching down the chain, and reorder requests up it. */
    case SupplyChain = 'supply_chain';

    public function label(): string
    {
        return match ($this) {
            self::BulkImports => 'Bulk CSV imports',
            self::DeliveryScanning => 'Delivery note scanning',
            self::PushNotifications => 'Push notifications',
            self::SupplyChain => 'Dispatches and reorder requests',
        };
    }
}
