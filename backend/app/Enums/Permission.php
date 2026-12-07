<?php

namespace App\Enums;

/**
 * The operations a role may be given (docs/ROLES_AND_PERMISSIONS.md). An
 * organization's admin ticks which ones each of its roles has; where a
 * person may use them is their role's scope (their facility, their unit and
 * everything below it, or the whole organization).
 */
enum Permission: string
{
    /** Stock Card entries (receipts, issues, losses, adjustments, physical inventories) at the facility or store they keep. */
    case RecordStock = 'record_stock';
    /** Capture delivery notes (the mobile scan or the web form). */
    case CaptureDeliveries = 'capture_deliveries';
    /** Confirm or reject a delivery sent to them. */
    case ConfirmDeliveries = 'confirm_deliveries';
    /** Issue stock from their store down the hierarchy. */
    case Dispatch = 'dispatch';
    /** Ask a store above for stock. */
    case RequestReorders = 'request_reorders';
    /** Fulfil or decline requests made of their store. */
    case FulfilReorders = 'fulfil_reorders';
    /** Point of sale: ring up sales. */
    case Sell = 'sell';
    case VoidSales = 'void_sales';
    /** A facility's own selling prices. */
    case SetPrices = 'set_prices';
    /** A facility's or store's own min / EOP / max and starting AMCs. */
    case SetLevels = 'set_levels';
    /** Add products to the catalog, and change the ones they added. */
    case AddProducts = 'add_products';
    /** Change or retire any product in the catalog. */
    case ManageCatalog = 'manage_catalog';
    /** Add, change and close facilities (outlets). */
    case ManageFacilities = 'manage_facilities';
    /** Levels, units and roles: the organization's hierarchy. */
    case ManageHierarchy = 'manage_hierarchy';
    /** Create and manage accounts with the roles their role may manage, in their area. */
    case ManageUsers = 'manage_users';
    /** Acknowledge and resolve alerts in their area. */
    case ManageAlerts = 'manage_alerts';
    case ViewReports = 'view_reports';
    case ViewAuditLog = 'view_audit_log';
    /** CSV imports. */
    case ImportData = 'import_data';
    /** The organization's plan and payments. */
    case ManageBilling = 'manage_billing';

    public function label(): string
    {
        return match ($this) {
            self::RecordStock => 'Record Stock Card entries',
            self::CaptureDeliveries => 'Capture delivery notes',
            self::ConfirmDeliveries => 'Confirm or reject deliveries',
            self::Dispatch => 'Dispatch stock down the hierarchy',
            self::RequestReorders => 'Request stock from a store above',
            self::FulfilReorders => 'Fulfil or decline stock requests',
            self::Sell => 'Sell at the point of sale',
            self::VoidSales => 'Void sales',
            self::SetPrices => 'Set selling prices',
            self::SetLevels => 'Set stock levels and starting AMCs',
            self::AddProducts => 'Add products',
            self::ManageCatalog => 'Edit any product',
            self::ManageFacilities => 'Manage facilities',
            self::ManageHierarchy => 'Manage levels, units and roles',
            self::ManageUsers => 'Manage accounts',
            self::ManageAlerts => 'Acknowledge and resolve alerts',
            self::ViewReports => 'View reports',
            self::ViewAuditLog => 'View the activity log',
            self::ImportData => 'Import CSV files',
            self::ManageBilling => 'Manage billing',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }
}
