<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\AdministratorPermissions;
use App\ErpPermissionCatalog;
use App\ErpRole;
use App\Http\OpeningStockController;
use App\Http\TradeFulfilmentDraftController;
use App\InAppInvitationDelivery;
use App\OpeningStockService;
use App\TradeFulfilmentDraftService;
use App\TradeOrderKind;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CriticalBlockersRemediationTest extends TestCase
{
    public function test_erp_permission_catalog_includes_journal_review_and_opening_post_without_changing_admin_baseline(): void
    {
        $this->assertCount(37, AdministratorPermissions::all());
        $this->assertFalse(AdministratorPermissions::contains('stock.openings.post'));

        foreach ([
            'stock.openings.post',
            'accounting.journals.submit',
            'accounting.journals.approve',
            'accounting.journals.return',
            'accounting.journals.post',
        ] as $ability) {
            $this->assertTrue(ErpPermissionCatalog::isKnown($ability), "Missing ability: {$ability}");
        }

        $accountant = ErpPermissionCatalog::baselineForRole(ErpRole::Accountant);
        $this->assertContains('accounting.journals.submit', $accountant);
        $this->assertContains('accounting.journals.approve', $accountant);
        $this->assertContains('accounting.journals.return', $accountant);
        $this->assertContains('accounting.journals.post', $accountant);

        $opsManager = ErpPermissionCatalog::baselineForRole(ErpRole::OperationsManager);
        $this->assertContains('stock.openings.post', $opsManager);
        $this->assertContains('accounting.journals.approve', $opsManager);
        $this->assertContains('accounting.journals.return', $opsManager);

        $keeper = ErpPermissionCatalog::baselineForRole(ErpRole::WarehouseKeeper);
        $this->assertContains('stock.openings.post', $keeper);

        $auditor = ErpPermissionCatalog::baselineForRole(ErpRole::Auditor);
        $this->assertNotContains('stock.openings.post', $auditor);
        $this->assertNotContains('accounting.journals.submit', $auditor);
        $this->assertNotContains('accounting.journals.approve', $auditor);
        $this->assertNotContains('accounting.journals.return', $auditor);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_posting_endpoints_authorize_before_validation_or_service_resolution(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);

        $resolutions = 0;
        $container->bind(OpeningStockService::class, static function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('OpeningStockService must not resolve when unauthorized.');
        });
        $container->bind(TradeFulfilmentDraftService::class, static function () use (&$resolutions): never {
            $resolutions++;
            throw new RuntimeException('TradeFulfilmentDraftService must not resolve when unauthorized.');
        });

        $gateOpening = $this->createMock(Gate::class);
        $gateOpening->expects($this->once())->method('authorize')->with('stock.openings.post')
            ->willThrowException(new AuthorizationException('Denied opening post.'));
        $container->instance(Gate::class, $gateOpening);
        Facade::clearResolvedInstance(Gate::class);

        try {
            (new OpeningStockController)->post(new Request, 'invalid');
            $this->fail('Unauthorized Opening Stock post did not deny.');
        } catch (AuthorizationException $exception) {
            $this->assertSame('Denied opening post.', $exception->getMessage());
        }

        foreach (TradeOrderKind::cases() as $kind) {
            $gateFulfil = $this->createMock(Gate::class);
            $gateFulfil->expects($this->once())->method('authorize')->with($kind->value.'.fulfilments.post')
                ->willThrowException(new AuthorizationException('Denied fulfilment post.'));
            $container->instance(Gate::class, $gateFulfil);
            Facade::clearResolvedInstance(Gate::class);

            try {
                (new TradeFulfilmentDraftController)->post(new Request, $kind->value, 'invalid-order', 'invalid-draft');
                $this->fail("Unauthorized {$kind->value} post did not deny.");
            } catch (AuthorizationException $exception) {
                $this->assertSame('Denied fulfilment post.', $exception->getMessage());
            }
        }

        $this->assertSame(0, $resolutions);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_in_app_invitation_delivery_returns_and_clears_link_once(): void
    {
        $routes = new RouteCollection;
        $route = new Route(['GET'], 'invitation/{user}', static fn (): string => 'ok');
        $route->name('erp.invitation.show');
        $routes->add($route);
        $routes->refreshNameLookups();

        $urlGenerator = new UrlGenerator($routes, Request::create('http://127.0.0.1:8010'));
        $container = new Container;
        $container->instance('url', $urlGenerator);
        Container::setInstance($container);

        $delivery = new InAppInvitationDelivery;
        $this->assertTrue($delivery->isAvailable());

        $token = str_repeat('a', 64);
        $expiresAt = new DateTimeImmutable('2026-12-28 12:00:00+00:00');
        $delivery->send('staff@example.invalid', 42, $token, $expiresAt);

        $first = $delivery->consumeIssuedFor(42);
        $this->assertNotNull($first);
        $this->assertSame('staff@example.invalid', $first['email']);
        $this->assertSame('/invitation/42?token='.$token, $first['activation_path']);
        $this->assertNull($delivery->consumeIssuedFor(42));
    }

    public function test_trade_return_service_casts_uuid_return_key_to_text_for_stock_ledger_join(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/app/TradeReturnService.php');
        $this->assertIsString($source);
        $this->assertStringNotContainsString("->join('trade_return_postings as trp', 'trp.return_key', '=', 'sle.source_id')", $source);
        $this->assertSame(2, substr_count($source, '"trp"."return_key"::text = "sle"."source_id"'));
    }
}
