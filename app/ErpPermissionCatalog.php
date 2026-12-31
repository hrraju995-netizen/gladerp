<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Canonical catalog of all ERP Gate abilities, built-in role baselines, and
 * deterministic effective-permission resolution (roles + grants - revokes).
 */
final class ErpPermissionCatalog
{
    private const EXTRA_ABILITIES = [
        'security.permissions.view',
        'security.permissions.manage',
        'company.settings.view',
        'company.settings.manage',
        'audit.history.view',
        'dashboard.view',
        'stock.openings.post',
        'stock.balances.view',
        'inventory.stock_ledger.view',
        'purchase.reports.view',
        'purchase.reports.export',
        'sales.reports.view',
        'sales.reports.export',
        'inventory.alerts.view',
        'inventory.alerts.configure',
        'inventory.alerts.dispatch',
        'inventory.alerts.acknowledge',
        'accounting.accounts.view',
        'accounting.accounts.create',
        'accounting.cash_flow.classify',
        'accounting.ledger.view',
        'accounting.journals.review',
        'accounting.journals.create_draft',
        'accounting.journals.submit',
        'accounting.journals.approve',
        'accounting.journals.return',
        'accounting.journals.post',
        'accounting.journals.reverse',
        'accounting.payables.view',
        'accounting.receivables.view',
        'accounting.reports.view',
        'accounting.reports.export',
        'accounting.reports.export-audit.view',
        'purchase.bills.post',
        'inventory.valuation.view',
        'inventory.valuation.manage',
        'purchase.bills.determine_charges',
        'purchase.bills.post_itemized',
        'sales.invoices.determine_charges',
        'sales.invoices.post_itemized',
        'sales.deliveries.eligibility.view',
        'sales.advances.record',
        'sales.deliveries.eligibility.manage',
        'sales.deliveries.eligibility.override',
    ];

    private const WORKFLOW_GROUPS = [
        'purchase.orders' => ['view', 'create', 'edit', 'submit', 'approve', 'return'],
        'sales.orders' => ['view', 'create', 'edit', 'submit', 'approve', 'return'],
        'purchase.fulfilments' => [
            'view',
            'create',
            'edit',
            'submit',
            'approve',
            'return',
            'post',
            'allocate_bill',
            'submit_bill',
            'approve_bill',
            'return_bill',
            'determine_bill_payable',
        ],
        'sales.fulfilments' => ['view', 'create', 'edit', 'submit', 'approve', 'return', 'post'],
        'purchase.returns' => ['view', 'create', 'edit', 'submit', 'approve', 'return', 'post'],
        'sales.returns' => ['view', 'create', 'edit', 'submit', 'approve', 'return', 'post'],
        'inventory.transfers' => ['view', 'create', 'edit', 'submit', 'approve', 'return', 'dispatch_post'],
        'inventory.transfers.receipts' => ['create', 'edit', 'submit', 'approve', 'return', 'post'],
        'inventory.adjustments' => ['view', 'create', 'edit', 'submit', 'approve', 'return', 'post'],
        'accounting.vouchers' => ['view', 'create', 'edit', 'submit', 'approve', 'return', 'post'],
        'accounting.contra' => ['view', 'create', 'edit', 'submit', 'approve', 'return', 'post'],
        'accounting.opening-balances' => ['view', 'create', 'edit', 'submit', 'approve', 'return', 'post'],
        'accounting.period-locks' => ['view', 'create', 'edit', 'submit', 'approve', 'return', 'execute'],
        'purchase.debit-notes' => ['apply'],
        'purchase.refunds' => ['post'],
        'purchase.payments' => ['create', 'edit', 'submit', 'approve', 'return', 'post'],
        'sales.invoices' => ['create', 'edit', 'submit', 'approve', 'return', 'determine_receivable', 'post'],
        'sales.credit-notes' => ['apply'],
        'sales.refunds' => ['post'],
        'sales.receipts' => ['create', 'edit', 'submit', 'approve', 'return', 'post'],
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $abilities = [...AdministratorPermissions::all(), ...self::EXTRA_ABILITIES];
        foreach (self::WORKFLOW_GROUPS as $prefix => $actions) {
            foreach ($actions as $action) {
                $abilities[] = $prefix.'.'.$action;
            }
        }
        $abilities = array_values(array_unique($abilities));
        sort($abilities, SORT_STRING);

        return $abilities;
    }

    public static function isKnown(string $ability): bool
    {
        return in_array($ability, self::all(), true);
    }

    /**
     * @return list<string>
     */
    public static function baselineForRole(ErpRole $role): array
    {
        $all = self::all();
        if ($role === ErpRole::SystemAdministrator) {
            return $all;
        }

        if ($role === ErpRole::Auditor) {
            $readOnly = [];
            foreach ($all as $ability) {
                if (str_ends_with($ability, '.view')
                    || $ability === 'accounting.journals.review'
                    || str_ends_with($ability, '.export')) {
                    $readOnly[] = $ability;
                }
            }

            return $readOnly;
        }

        if ($role === ErpRole::ExecutiveViewer) {
            return self::filterKnown([
                'dashboard.view',
                'audit.history.view',
                'company.settings.view',
                'catalog.products.view',
                'catalog.warehouses.view',
                'catalog.customers.view',
                'catalog.suppliers.view',
                'catalog.categories.view',
                'catalog.brands.view',
                'stock.openings.view',
                'stock.openings.post',
                'stock.balances.view',
                'inventory.stock_ledger.view',
                'inventory.transfers.view',
                'inventory.adjustments.view',
                'inventory.alerts.view',
                'purchase.orders.view',
                'purchase.fulfilments.view',
                'purchase.returns.view',
                'purchase.reports.view',
                'purchase.reports.export',
                'sales.orders.view',
                'sales.fulfilments.view',
                'sales.returns.view',
                'sales.reports.view',
                'sales.reports.export',
                'accounting.accounts.view',
                'accounting.ledger.view',
                'accounting.vouchers.view',
                'accounting.contra.view',
                'accounting.opening-balances.view',
                'accounting.period-locks.view',
                'accounting.payables.view',
                'accounting.receivables.view',
                'accounting.reports.view',
                'accounting.reports.export',
                'accounting.reports.export-audit.view',
                'inventory.valuation.view',
                'sales.deliveries.eligibility.view',
            ]);
        }

        if ($role === ErpRole::OperationsManager) {
            return self::filterKnown([
                'dashboard.view',
                'company.settings.view',
                'audit.history.view',
                'catalog.products.view', 'catalog.products.create', 'catalog.products.edit', 'catalog.products.deactivate',
                'catalog.warehouses.view', 'catalog.warehouses.create', 'catalog.warehouses.edit',
                'catalog.customers.view', 'catalog.customers.create', 'catalog.customers.edit',
                'catalog.suppliers.view', 'catalog.suppliers.create', 'catalog.suppliers.edit',
                'catalog.categories.view', 'catalog.categories.create', 'catalog.categories.edit',
                'catalog.brands.view', 'catalog.brands.create', 'catalog.brands.edit',
                'stock.openings.view', 'stock.openings.submit', 'stock.openings.approve', 'stock.openings.return', 'stock.openings.post',
                'stock.openings.post',
                'stock.balances.view',
                'inventory.stock_ledger.view',
                'inventory.transfers.view', 'inventory.transfers.approve', 'inventory.transfers.return',
                'inventory.transfers.receipts.approve', 'inventory.transfers.receipts.return',
                'inventory.adjustments.view', 'inventory.adjustments.approve', 'inventory.adjustments.return',
                'inventory.alerts.view', 'inventory.alerts.configure', 'inventory.alerts.dispatch', 'inventory.alerts.acknowledge',
                'purchase.orders.view', 'purchase.orders.approve', 'purchase.orders.return',
                'purchase.fulfilments.view', 'purchase.fulfilments.approve', 'purchase.fulfilments.return',
                'purchase.fulfilments.approve_bill', 'purchase.fulfilments.return_bill', 'purchase.fulfilments.determine_bill_payable',
                'purchase.returns.view', 'purchase.returns.approve', 'purchase.returns.return',
                'purchase.reports.view', 'purchase.reports.export',
                'sales.orders.view', 'sales.orders.approve', 'sales.orders.return',
                'sales.fulfilments.view', 'sales.fulfilments.approve', 'sales.fulfilments.return',
                'sales.returns.view', 'sales.returns.approve', 'sales.returns.return',
                'sales.reports.view', 'sales.reports.export',
                'inventory.valuation.view', 'inventory.valuation.manage',
                'purchase.bills.determine_charges',
                'sales.invoices.determine_charges',
                'sales.deliveries.eligibility.view', 'sales.deliveries.eligibility.manage', 'sales.deliveries.eligibility.override',
                'accounting.journals.review', 'accounting.journals.approve', 'accounting.journals.return',
            ]);
        }

        if ($role === ErpRole::Accountant) {
            return self::filterKnown([
                'dashboard.view',
                'company.settings.view',
                'catalog.customers.view',
                'catalog.suppliers.view',
                'catalog.products.view',
                'catalog.warehouses.view',
                'purchase.orders.view',
                'purchase.fulfilments.view',
                'purchase.fulfilments.allocate_bill', 'purchase.fulfilments.submit_bill', 'purchase.fulfilments.approve_bill',
                'purchase.fulfilments.return_bill', 'purchase.fulfilments.determine_bill_payable',
                'purchase.bills.post',
                'purchase.debit-notes.apply', 'purchase.refunds.post', 'purchase.payments.create', 'purchase.payments.edit', 'purchase.payments.submit', 'purchase.payments.approve', 'purchase.payments.return', 'purchase.payments.post',
                'purchase.reports.view', 'purchase.reports.export',
                'sales.orders.view',
                'sales.fulfilments.view',
                'sales.invoices.create', 'sales.invoices.edit', 'sales.invoices.submit', 'sales.invoices.approve', 'sales.invoices.return',
                'sales.invoices.determine_receivable', 'sales.invoices.post',
                'sales.credit-notes.apply', 'sales.refunds.post',
                'sales.receipts.create', 'sales.receipts.edit', 'sales.receipts.submit', 'sales.receipts.approve', 'sales.receipts.return', 'sales.receipts.post',
                'sales.reports.view', 'sales.reports.export',
                'accounting.accounts.view', 'accounting.accounts.create',
                'accounting.cash_flow.classify',
                'accounting.ledger.view',
                'accounting.journals.review', 'accounting.journals.create_draft', 'accounting.journals.submit', 'accounting.journals.approve', 'accounting.journals.return', 'accounting.journals.post', 'accounting.journals.reverse',
                'accounting.vouchers.view', 'accounting.vouchers.create', 'accounting.vouchers.edit', 'accounting.vouchers.submit', 'accounting.vouchers.approve', 'accounting.vouchers.return', 'accounting.vouchers.post',
                'accounting.contra.view', 'accounting.contra.create', 'accounting.contra.edit', 'accounting.contra.submit', 'accounting.contra.approve', 'accounting.contra.return', 'accounting.contra.post',
                'accounting.opening-balances.view', 'accounting.opening-balances.create', 'accounting.opening-balances.edit', 'accounting.opening-balances.submit', 'accounting.opening-balances.approve', 'accounting.opening-balances.return', 'accounting.opening-balances.post',
                'accounting.period-locks.view', 'accounting.period-locks.create', 'accounting.period-locks.edit', 'accounting.period-locks.submit', 'accounting.period-locks.approve', 'accounting.period-locks.return', 'accounting.period-locks.execute',
                'accounting.payables.view',
                'accounting.receivables.view',
                'accounting.reports.view', 'accounting.reports.export', 'accounting.reports.export-audit.view',
                'inventory.valuation.view', 'inventory.valuation.manage',
                'purchase.bills.determine_charges', 'purchase.bills.post_itemized',
                'sales.invoices.determine_charges', 'sales.invoices.post_itemized',
                'sales.deliveries.eligibility.view', 'sales.deliveries.eligibility.manage',
            ]);
        }

        if ($role === ErpRole::PurchaseOfficer) {
            return self::filterKnown([
                'dashboard.view',
                'catalog.products.view',
                'catalog.warehouses.view',
                'catalog.suppliers.view', 'catalog.suppliers.create', 'catalog.suppliers.edit',
                'catalog.categories.view',
                'catalog.brands.view',
                'stock.openings.post',
                'stock.balances.view',
                'purchase.orders.view', 'purchase.orders.create', 'purchase.orders.edit', 'purchase.orders.submit',
                'purchase.fulfilments.view', 'purchase.fulfilments.allocate_bill', 'purchase.fulfilments.submit_bill',
                'purchase.returns.view', 'purchase.returns.create', 'purchase.returns.edit', 'purchase.returns.submit',
                'purchase.reports.view',
                'accounting.payables.view',
            ]);
        }

        if ($role === ErpRole::SalesOfficer) {
            return self::filterKnown([
                'dashboard.view',
                'catalog.products.view',
                'catalog.warehouses.view',
                'catalog.customers.view', 'catalog.customers.create', 'catalog.customers.edit',
                'catalog.categories.view',
                'catalog.brands.view',
                'stock.openings.post',
                'stock.balances.view',
                'sales.orders.view', 'sales.orders.create', 'sales.orders.edit', 'sales.orders.submit',
                'sales.fulfilments.view',
                'sales.invoices.create', 'sales.invoices.edit', 'sales.invoices.submit',
                'sales.returns.view', 'sales.returns.create', 'sales.returns.edit', 'sales.returns.submit',
                'sales.reports.view',
                'accounting.receivables.view',
                'sales.deliveries.eligibility.view',
            ]);
        }

        return self::filterKnown([
            'dashboard.view',
            'catalog.products.view',
            'catalog.warehouses.view',
            'catalog.categories.view',
            'catalog.brands.view',
            'stock.openings.view', 'stock.openings.create', 'stock.openings.edit', 'stock.openings.submit', 'stock.openings.post',
            'stock.openings.post',
            'stock.balances.view',
            'inventory.stock_ledger.view',
            'purchase.orders.view',
            'purchase.fulfilments.view', 'purchase.fulfilments.create', 'purchase.fulfilments.edit', 'purchase.fulfilments.submit', 'purchase.fulfilments.post',
            'sales.orders.view',
            'sales.fulfilments.view', 'sales.fulfilments.create', 'sales.fulfilments.edit', 'sales.fulfilments.submit', 'sales.fulfilments.post',
            'purchase.returns.view', 'purchase.returns.post',
            'sales.returns.view', 'sales.returns.post',
            'inventory.transfers.view', 'inventory.transfers.create', 'inventory.transfers.edit', 'inventory.transfers.submit', 'inventory.transfers.dispatch_post',
            'inventory.transfers.receipts.create', 'inventory.transfers.receipts.edit', 'inventory.transfers.receipts.submit', 'inventory.transfers.receipts.post',
            'inventory.adjustments.view', 'inventory.adjustments.create', 'inventory.adjustments.edit', 'inventory.adjustments.submit', 'inventory.adjustments.post',
            'inventory.alerts.view', 'inventory.alerts.acknowledge',
            'inventory.valuation.view',
            'sales.deliveries.eligibility.view',
        ]);
    }

    /**
     * @param  list<ErpRole|string>  $roles
     * @param  list<string>  $grantedOverrides
     * @param  list<string>  $revokedOverrides
     * @return list<string>
     */
    public static function resolveEffective(
        array $roles,
        array $grantedOverrides = [],
        array $revokedOverrides = [],
    ): array {
        $effective = [];
        foreach ($roles as $role) {
            $enumRole = $role instanceof ErpRole ? $role : ErpRole::tryFrom((string) $role);
            if ($enumRole === null) {
                throw new DomainException('Unknown ERP role in permission resolution.');
            }
            foreach (self::baselineForRole($enumRole) as $ability) {
                $effective[$ability] = true;
            }
        }

        $grantedSet = [];
        foreach ($grantedOverrides as $ability) {
            if (! is_string($ability) || ! self::isKnown($ability)) {
                throw new DomainException('Unknown permission ability in grant overrides.');
            }
            $grantedSet[$ability] = true;
            $effective[$ability] = true;
        }

        foreach ($revokedOverrides as $ability) {
            if (! is_string($ability) || ! self::isKnown($ability)) {
                throw new DomainException('Unknown permission ability in revoke overrides.');
            }
            if (isset($grantedSet[$ability])) {
                throw new DomainException('An ability cannot be both granted and revoked for the same user.');
            }
            unset($effective[$ability]);
        }

        $result = array_keys($effective);
        sort($result, SORT_STRING);

        return $result;
    }

    /**
     * @param  list<string>  $abilities
     * @return list<string>
     */
    private static function filterKnown(array $abilities): array
    {
        $known = array_flip(self::all());
        $filtered = [];
        foreach ($abilities as $ability) {
            if (isset($known[$ability])) {
                $filtered[$ability] = true;
            }
        }
        $list = array_keys($filtered);
        sort($list, SORT_STRING);

        return $list;
    }
}
