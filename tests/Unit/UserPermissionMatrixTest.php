<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\AdministratorPermissions;
use App\ErpPermissionCatalog;
use App\ErpRole;
use App\UserPermissionProfileDocument;
use DomainException;
use PHPUnit\Framework\TestCase;

class UserPermissionMatrixTest extends TestCase
{
    public function test_catalog_superset_contains_all_admin_and_operational_abilities(): void
    {
        $catalog = ErpPermissionCatalog::all();

        foreach (AdministratorPermissions::all() as $adminAbility) {
            $this->assertContains($adminAbility, $catalog);
        }

        foreach ([
            'security.permissions.view',
            'security.permissions.manage',
            'company.settings.view',
            'company.settings.manage',
            'audit.history.view',
            'dashboard.view',
            'purchase.orders.approve',
            'purchase.fulfilments.allocate_bill',
            'purchase.bills.post',
            'purchase.payments.post',
            'purchase.refunds.post',
            'purchase.debit-notes.apply',
            'sales.orders.approve',
            'sales.fulfilments.post',
            'sales.invoices.determine_receivable',
            'sales.invoices.post',
            'sales.receipts.post',
            'sales.credit-notes.apply',
            'sales.refunds.post',
            'inventory.transfers.dispatch_post',
            'inventory.transfers.receipts.post',
            'inventory.adjustments.post',
            'inventory.alerts.configure',
            'accounting.journals.post',
            'accounting.journals.reverse',
            'accounting.vouchers.post',
            'accounting.contra.post',
            'accounting.opening-balances.post',
            'accounting.period-locks.execute',
            'accounting.reports.export',
        ] as $expected) {
            $this->assertTrue(ErpPermissionCatalog::isKnown($expected), "Missing expected ability: {$expected}");
        }

        $this->assertContains('sales.credit-notes.apply', ErpPermissionCatalog::baselineForRole(ErpRole::Accountant));
        $this->assertNotContains('sales.credit-notes.apply', ErpPermissionCatalog::baselineForRole(ErpRole::Auditor));
        $this->assertContains('purchase.debit-notes.apply', ErpPermissionCatalog::baselineForRole(ErpRole::Accountant));
        $this->assertNotContains('purchase.debit-notes.apply', ErpPermissionCatalog::baselineForRole(ErpRole::Auditor));
        $this->assertContains('purchase.refunds.post', ErpPermissionCatalog::baselineForRole(ErpRole::Accountant));
        $this->assertNotContains('purchase.refunds.post', ErpPermissionCatalog::baselineForRole(ErpRole::Auditor));
        $this->assertContains('sales.refunds.post', ErpPermissionCatalog::baselineForRole(ErpRole::Accountant));
        $this->assertNotContains('sales.refunds.post', ErpPermissionCatalog::baselineForRole(ErpRole::Auditor));
        $this->assertFalse(ErpPermissionCatalog::isKnown('wildcard.*'));
    }

    public function test_role_baselines_and_effective_resolution_enforce_least_privilege_and_revokes(): void
    {
        $auditorAbilities = ErpPermissionCatalog::baselineForRole(ErpRole::Auditor);
        $this->assertContains('audit.history.view', $auditorAbilities);
        $this->assertContains('accounting.reports.export', $auditorAbilities);
        foreach ($auditorAbilities as $ability) {
            $this->assertDoesNotMatchRegularExpression(
                '/\.(create|edit|submit|approve|return|post|deactivate|disable|reactivate|manage|configure|dispatch|execute|reverse)\z/',
                $ability,
            );
        }

        $effective = ErpPermissionCatalog::resolveEffective(
            [ErpRole::PurchaseOfficer, ErpRole::SalesOfficer],
            ['accounting.reports.view'],
            ['purchase.orders.view'],
        );

        $this->assertContains('purchase.orders.create', $effective);
        $this->assertContains('sales.orders.create', $effective);
        $this->assertContains('accounting.reports.view', $effective);
        $this->assertNotContains('purchase.orders.view', $effective);
        $this->assertNotContains('security.permissions.manage', $effective);
    }

    public function test_effective_resolution_rejects_unknown_roles_or_conflicting_overrides(): void
    {
        try {
            ErpPermissionCatalog::resolveEffective(['nonexistent_role']);
            $this->fail('Unknown role accepted.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('Unknown ERP role', $error->getMessage());
        }

        try {
            ErpPermissionCatalog::resolveEffective(
                [ErpRole::Accountant],
                ['dashboard.view'],
                ['dashboard.view'],
            );
            $this->fail('Conflicting grant and revoke accepted.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('both granted and revoked', $error->getMessage());
        }
    }

    public function test_profile_document_enforces_versioning_self_edit_guard_and_snapshot_roundtrip(): void
    {
        $empty = UserPermissionProfileDocument::empty(14);
        $this->assertSame(0, $empty->version);
        $this->assertSame([], $empty->effectiveAbilities());

        try {
            $empty->assign(14, 0, [ErpRole::Accountant], [], [], 'Self escalation attempt');
            $this->fail('Self permission edit accepted.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('own ERP permissions', $error->getMessage());
        }

        $assigned = $empty->assign(
            actorId: 1,
            expectedVersion: 0,
            roles: [ErpRole::WarehouseKeeper->value],
            grantedOverrides: ['purchase.reports.view'],
            revokedOverrides: ['inventory.adjustments.post'],
            reason: 'Assign Dhaka Central keeper access with adjustment post withheld',
        );

        $this->assertSame(1, $assigned->version);
        $this->assertTrue($assigned->allows('inventory.transfers.dispatch_post'));
        $this->assertTrue($assigned->allows('purchase.reports.view'));
        $this->assertFalse($assigned->allows('inventory.adjustments.post'));

        $restored = UserPermissionProfileDocument::restore($assigned->snapshot());
        $this->assertSame($assigned->fingerprint(), $restored->fingerprint());
        $this->assertSame($assigned->effectiveAbilities(), $restored->effectiveAbilities());

        try {
            $assigned->assign(1, 0, [ErpRole::Auditor], [], [], 'Stale overwrite');
            $this->fail('Stale permission version accepted.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('Stale user permission profile version', $error->getMessage());
        }
    }
}
