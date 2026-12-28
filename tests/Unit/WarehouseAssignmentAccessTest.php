<?php

namespace Tests\Unit;

use App\Http\WarehouseAssignmentController;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WarehouseAssignmentAccessTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_each_action_denies_before_any_database_connection(): void
    {
        $container = $this->containerWithoutDatabase();
        foreach (['workspace' => 'view', 'users' => 'view', 'warehouses' => 'manage', 'show' => 'view', 'replace' => 'manage'] as $method => $permission) {
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->once())->method('authorize')->with('security.warehouse-assignments.'.$permission)
                ->willThrowException(new AuthorizationException('Denied assignment permission.'));
            $container->instance(Gate::class, $gate);
            Facade::clearResolvedInstance(Gate::class);
            try {
                $controller = new WarehouseAssignmentController;
                if (in_array($method, ['workspace', 'users', 'warehouses'], true)) {
                    $controller->{$method}(new Request);
                } else {
                    $controller->{$method}(new Request, '7');
                }
                $this->fail('Unauthorized assignment action returned.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('Denied assignment permission.', $exception->getMessage());
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_submitted_actor_cannot_replace_an_authenticated_user(): void
    {
        $container = $this->containerWithoutDatabase();
        $gate = $this->createMock(Gate::class);
        $gate->expects($this->once())->method('authorize')->with('security.warehouse-assignments.manage')
            ->willReturn(Response::allow());
        $container->instance(Gate::class, $gate);
        Facade::clearResolvedInstance(Gate::class);
        $request = Request::create('/synthetic', 'PUT', ['actor_id' => 9, 'warehouse_ids' => [1], 'expected_version' => 1]);
        $request->setUserResolver(static fn () => null);
        try {
            (new WarehouseAssignmentController)->replace($request, '7');
            $this->fail('Submitted actor was trusted.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    private function containerWithoutDatabase(): Container
    {
        $container = new Container;
        Facade::setFacadeApplication($container);
        $database = $this->createMock(DatabaseManager::class);
        $database->expects($this->never())->method('connection');
        $container->instance('db', $database);
        Facade::clearResolvedInstance('db');

        return $container;
    }
}
