<?php

namespace Tests\Unit;

use App\Http\WarehouseAssignmentController;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class WarehouseAssignmentDirectoryTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_directories_select_and_return_only_purpose_limited_identity_fields(): void
    {
        foreach (['users' => 'view', 'warehouses' => 'manage'] as $method => $permission) {
            $container = new Container;
            Facade::setFacadeApplication($container);
            Facade::clearResolvedInstances();
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->once())->method('authorize')->with('security.warehouse-assignments.'.$permission)
                ->willReturn(Response::allow());
            $container->instance(Gate::class, $gate);
            $manager = $this->createMock(DatabaseManager::class);
            $connection = $this->createMock(Connection::class);
            $query = $this->createMock(Builder::class);
            $container->instance('db', $manager);
            $manager->expects($this->once())->method('connection')->willReturn($connection);
            $connection->expects($this->once())->method('table')->with($method)->willReturn($query);
            $query->expects($this->once())->method('useWritePdo')->willReturnSelf();
            $query->expects($this->once())->method('orderBy')->with('id')->willReturnSelf();
            if ($method === 'warehouses') {
                $query->expects($this->once())->method('where')->with('is_active', true)->willReturnSelf();
            } else {
                $query->expects($this->never())->method('where');
            }
            $fields = $method === 'users' ? ['id', 'name'] : ['id', 'code', 'name'];
            $row = (object) ['id' => '9007199254740993', 'name' => 'Synthetic identity', 'code' => 'DEMO', 'internal_test_field' => 'not-for-response'];
            $query->expects($this->once())->method('simplePaginate')->with(25, $fields)
                ->willReturn(new Paginator([$row], 25, 1));
            $actor = new User;
            $actor->setRawAttributes(['id' => 9]);
            $request = new class extends Request
            {
                /** @return array<string, mixed> */
                public function validate(array $rules): array
                {
                    return [];
                }
            };
            $request->setUserResolver(static fn () => $actor);
            $response = (new WarehouseAssignmentController)->{$method}($request);
            $result = $response->getData(true);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(1, $result['current_page']);
            $this->assertCount(1, $result['data']);
            $expected = ['id' => '9007199254740993', 'name' => 'Synthetic identity'];
            if ($method === 'warehouses') {
                $expected['code'] = 'DEMO';
            }
            $this->assertSame($expected, $result['data'][0]);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }
}
