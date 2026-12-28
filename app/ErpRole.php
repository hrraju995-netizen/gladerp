<?php

declare(strict_types=1);

namespace App;

/**
 * Built-in organizational ERP roles for role-based baseline permissions.
 */
enum ErpRole: string
{
    case SystemAdministrator = 'system_administrator';
    case ExecutiveViewer = 'executive_viewer';
    case OperationsManager = 'operations_manager';
    case Accountant = 'accountant';
    case PurchaseOfficer = 'purchase_officer';
    case SalesOfficer = 'sales_officer';
    case WarehouseKeeper = 'warehouse_keeper';
    case Auditor = 'auditor';

    public function label(): string
    {
        return match ($this) {
            self::SystemAdministrator => 'System Administrator',
            self::ExecutiveViewer => 'Executive Viewer',
            self::OperationsManager => 'Operations Manager',
            self::Accountant => 'Accountant',
            self::PurchaseOfficer => 'Purchase Officer',
            self::SalesOfficer => 'Sales Officer',
            self::WarehouseKeeper => 'Warehouse Keeper',
            self::Auditor => 'Auditor',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $role): string => $role->value, self::cases());
    }
}
