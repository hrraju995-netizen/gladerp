<?php

namespace Tests\Unit;

use App\AdministratorAccess;
use App\AdministratorPermissions;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AdministratorAccessTest extends TestCase
{
    public function test_only_the_thirty_seven_approved_abilities_are_included(): void
    {
        $abilities = AdministratorPermissions::all();
        $this->assertCount(37, $abilities);
        $this->assertSame($abilities, array_values(array_unique($abilities)));
        foreach (['products', 'warehouses', 'customers', 'suppliers', 'categories', 'brands'] as $module) {
            foreach (['view', 'create', 'edit', 'deactivate'] as $action) {
                $this->assertContains('catalog.'.$module.'.'.$action, $abilities);
            }
        }
        $this->assertContains('security.warehouse-assignments.view', $abilities);
        $this->assertContains('security.warehouse-assignments.manage', $abilities);
        foreach (['view', 'create', 'invite', 'disable', 'reactivate'] as $action) {
            $this->assertContains('security.users.'.$action, $abilities);
        }
        foreach (['security.users.delete', 'security.users.*', 'security.users.permissions.manage'] as $ability) {
            $this->assertFalse(AdministratorPermissions::contains($ability));
        }
        foreach (['view', 'create', 'edit', 'submit', 'approve', 'return'] as $action) {
            $this->assertContains('stock.openings.'.$action, $abilities);
        }
        foreach (['stock.openings.post', 'stock.openings.delete', 'stock.openings.*'] as $ability) {
            $this->assertFalse(AdministratorPermissions::contains($ability));
        }
        foreach (['*', 'catalog.products.*', 'stock.post', 'accounting.post', 'sales.approve', 'purchase.approve', 'audit.view', 'reports.export', 'security.permissions.manage', 'create'] as $ability) {
            $this->assertFalse(AdministratorPermissions::contains($ability));
        }
    }

    public function test_unknown_abilities_invalid_identities_and_connection_mismatch_never_query(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getName')->willReturn('approved');
        $connection->expects($this->never())->method('table');
        $access = new AdministratorAccess($connection);
        $user = new User;
        $user->setRawAttributes(['id' => 7, 'is_admin' => true]);
        $this->assertFalse($access->allows($user, 'stock.post'));
        $user->setConnection('unexpected');
        $this->assertFalse($access->allows($user, 'catalog.products.view'));
        $user->setConnection(null);
        foreach ([null, 0, -1, 'not-an-id'] as $id) {
            $user->setRawAttributes(['id' => $id]);
            $this->assertFalse($access->allows($user, 'catalog.products.view'));
        }
    }

    public function test_checks_use_primary_storage_and_do_not_cache_a_previous_allow(): void
    {
        $connection = $this->createMock(Connection::class);
        $query = $this->createMock(Builder::class);
        $connection->expects($this->exactly(2))->method('table')->with('users')->willReturn($query);
        $query->expects($this->exactly(2))->method('useWritePdo')->willReturnSelf();
        $query->expects($this->exactly(2))->method('join')
            ->with('administrator_access', 'administrator_access.user_id', '=', 'users.id')->willReturnSelf();
        $conditions = [];
        $query->expects($this->exactly(6))->method('where')->willReturnCallback(function ($column, $value) use ($query, &$conditions): Builder {
            $conditions[] = [$column, $value];

            return $query;
        });
        $query->expects($this->exactly(2))->method('exists')->willReturn(true, false);
        $user = new User;
        $user->setRawAttributes(['id' => 7, 'account_state' => 'active', 'is_admin' => true]);
        $access = new AdministratorAccess($connection);
        $this->assertTrue($access->allows($user, 'catalog.products.view'));
        $this->assertFalse($access->allows($user, 'catalog.products.view'));
        $required = [['users.id', 7], ['users.account_state', 'active'], ['administrator_access.is_enabled', true]];
        $this->assertSame([...$required, ...$required], $conditions);
    }

    public function test_database_failure_denies_without_exposing_error_details(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('table')->willThrowException(new RuntimeException('Synthetic internal error.'));
        $user = new User;
        $user->setRawAttributes(['id' => 7]);
        $this->assertFalse((new AdministratorAccess($connection))->allows($user, 'catalog.products.view'));
    }
}
