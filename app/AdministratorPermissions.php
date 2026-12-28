<?php

namespace App;

/** Owner-approved initial set only; no wildcard, finance, posting or permission-administration grant. */
final class AdministratorPermissions
{
    /** @return list<string> */
    public static function all(): array
    {
        $abilities = [];
        foreach (['products', 'warehouses', 'customers', 'suppliers', 'categories', 'brands'] as $module) {
            foreach (['view', 'create', 'edit', 'deactivate'] as $action) {
                $abilities[] = 'catalog.'.$module.'.'.$action;
            }
        }

        foreach (['view', 'create', 'edit', 'submit', 'approve', 'return'] as $action) {
            $abilities[] = 'stock.openings.'.$action;
        }

        foreach (['view', 'create', 'invite', 'disable', 'reactivate'] as $action) {
            $abilities[] = 'security.users.'.$action;
        }

        return [...$abilities, 'security.warehouse-assignments.view', 'security.warehouse-assignments.manage'];
    }

    public static function contains(string $ability): bool
    {
        return in_array($ability, self::all(), true);
    }
}
