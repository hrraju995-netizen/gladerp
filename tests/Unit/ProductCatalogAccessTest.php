<?php

namespace Tests\Unit;

use App\Http\ProductCatalogController;
use App\Models\Product;
use App\Models\User;
use App\ProductIdentityRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class ProductCatalogAccessTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_classification_permission_denial_precedes_database_resolution_even_with_product_permission(): void
    {
        $resolver = $this->createMock(ConnectionResolverInterface::class);
        $resolver->expects($this->never())->method('connection');
        Product::setConnectionResolver($resolver);
        $container = new Container;
        Facade::setFacadeApplication($container);
        foreach (['category_id' => 'categories', 'brand_id' => 'brands'] as $field => $module) {
            foreach (['create', 'edit'] as $action) {
                $calls = [];
                $gate = $this->createMock(Gate::class);
                $gate->expects($this->exactly(2))->method('authorize')->willReturnCallback(function (string $ability) use (&$calls, $module): void {
                    $calls[] = $ability;
                    if ($ability === 'catalog.'.$module.'.view') {
                        throw new AuthorizationException('Synthetic classification denial.');
                    }
                });
                $container->instance(Gate::class, $gate);
                Facade::clearResolvedInstance(Gate::class);
                $request = new class extends Request
                {
                    /** Synthetic validated input; production validation is tested separately. @return array<string, mixed> */
                    public function validate(array $rules): array
                    {
                        return $this->all();
                    }
                };
                $request->replace(['code' => 'DEMO', 'name' => 'Synthetic', 'unit' => 'piece', 'expected_version' => 1, $field => '42']);
                $actor = new User;
                $actor->setRawAttributes(['id' => 9]);
                $request->setUserResolver(static fn (?string $guard = null): User => $actor);
                try {
                    $controller = new ProductCatalogController;
                    if ($action === 'create') {
                        $controller->store($request, new ProductIdentityRules);
                    } else {
                        $controller->updateName($request, '7');
                    }
                    $this->fail('Denied classification was accepted.');
                } catch (AuthorizationException $exception) {
                    $this->assertSame('Synthetic classification denial.', $exception->getMessage());
                    $this->assertSame(['catalog.products.'.$action, 'catalog.'.$module.'.view'], $calls);
                }
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_each_operation_requires_its_explicit_permission_before_resolving_a_database(): void
    {
        $resolver = $this->createMock(ConnectionResolverInterface::class);
        $resolver->expects($this->never())->method('connection');
        Product::setConnectionResolver($resolver);
        $container = new Container;
        Facade::setFacadeApplication($container);

        foreach (['workspace' => 'view', 'index' => 'view', 'show' => 'view', 'store' => 'create', 'updateName' => 'edit', 'deactivate' => 'deactivate'] as $method => $action) {
            $gate = $this->createMock(Gate::class);
            $gate->expects($this->once())->method('authorize')->with('catalog.products.'.$action)
                ->willThrowException(new AuthorizationException('Denied synthetic permission.'));
            $container->instance(Gate::class, $gate);
            Facade::clearResolvedInstance(Gate::class);
            $controller = new ProductCatalogController;
            $request = new Request;
            try {
                match ($method) {
                    'workspace' => $controller->workspace(),
                    'index' => $controller->index($request),
                    'show' => $controller->show('1'),
                    'store' => $controller->store($request, new ProductIdentityRules),
                    'updateName' => $controller->updateName($request, '1'),
                    'deactivate' => $controller->deactivate($request, '1'),
                };
                $this->fail('Denied catalog action returned normally.');
            } catch (AuthorizationException $exception) {
                $this->assertSame('Denied synthetic permission.', $exception->getMessage());
            }
        }
    }
}
