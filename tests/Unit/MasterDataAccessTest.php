<?php

namespace Tests\Unit;

use App\Http\MasterDataController;
use App\MasterDataKind;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class MasterDataAccessTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_all_master_mutations_and_lists_authorize_before_database_access(): void
    {
        $container = new Container;
        Facade::setFacadeApplication($container);
        $database = $this->createMock(DatabaseManager::class);
        $database->expects($this->never())->method('connection');
        $container->instance('db', $database);
        Facade::clearResolvedInstance('db');
        foreach (MasterDataKind::cases() as $kind) {
            foreach (['workspace' => 'view', 'index' => 'view', 'store' => 'create', 'update' => 'edit', 'deactivate' => 'deactivate'] as $method => $action) {
                $gate = $this->createMock(Gate::class);
                $gate->expects($this->once())->method('authorize')->with($kind->permission($action))
                    ->willThrowException(new AuthorizationException('Synthetic denial.'));
                $container->instance(Gate::class, $gate);
                Facade::clearResolvedInstance(Gate::class);
                $request = $this->request($kind->value);
                try {
                    $controller = new MasterDataController;
                    match ($method) {
                        'workspace' => $controller->workspace($request),
                        'index' => $controller->index($request),
                        'store' => $controller->store($request),
                        'update' => $controller->update($request, '1'),
                        'deactivate' => $controller->deactivate($request, '1'),
                    };
                    $this->fail('Denied operation returned.');
                } catch (AuthorizationException $exception) {
                    $this->assertSame('Synthetic denial.', $exception->getMessage());
                }
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_unknown_master_type_cannot_select_an_arbitrary_table(): void
    {
        $container = new Container;
        Facade::setFacadeApplication($container);
        $database = $this->createMock(DatabaseManager::class);
        $database->expects($this->never())->method('connection');
        $container->instance('db', $database);
        Facade::clearResolvedInstance('db');
        try {
            (new MasterDataController)->index($this->request('users'));
            $this->fail('Arbitrary table accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    private function request(string $kind): Request
    {
        $request = Request::create('/catalog/master');
        $route = new Route('GET', 'catalog/master', static fn () => null);
        $route->defaults('masterKind', $kind);
        $route->bind($request);
        $request->setRouteResolver(static fn () => $route);

        return $request;
    }
}
