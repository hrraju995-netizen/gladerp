<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\CashVoucherPostingAuthorization;
use App\CommercialChargePostingAuthorization;
use App\ContraTransferPostingAuthorization;
use App\FinancialPostingAuthorization;
use App\FinancialReportExportAuthorization;
use App\FiscalPeriodControlAuthorization;
use App\Http\ErpPortalController;
use App\InvitationDelivery;
use App\LowStockAlertDelivery;
use App\OpeningBalancePostingAuthorization;
use App\Providers\AuthenticationServiceProvider;
use App\Providers\ErpRuntimeServiceProvider;
use App\StockPostingAuthorization;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Tests\TestCase;

class ErpRuntimeActivationTest extends TestCase
{
    public function test_default_testing_lane_keeps_runtime_disabled_until_explicit_activation(): void
    {
        $this->assertFalse((bool) config('business.runtime_enabled'));
        $providers = require base_path('bootstrap/providers.php');
        $this->assertContains(ErpRuntimeServiceProvider::class, $providers);
        $this->assertNotContains(AuthenticationServiceProvider::class, $providers);
    }

    public function test_runtime_activation_binds_all_policies_and_exposes_auth_and_hub_routes(): void
    {
        $this->withoutVite();
        config(['database.default' => 'preview_database_forbidden']);

        ErpRuntimeServiceProvider::activateRuntime($this->app);

        foreach ([
            StockPostingAuthorization::class,
            FinancialPostingAuthorization::class,
            CommercialChargePostingAuthorization::class,
            CashVoucherPostingAuthorization::class,
            ContraTransferPostingAuthorization::class,
            OpeningBalancePostingAuthorization::class,
            FiscalPeriodControlAuthorization::class,
            FinancialReportExportAuthorization::class,
            LowStockAlertDelivery::class,
            InvitationDelivery::class,
        ] as $interface) {
            $this->assertTrue($this->app->bound($interface), "Missing runtime binding for {$interface}");
        }

        $routes = app('router')->getRoutes();
        foreach ([
            'erp.login',
            'erp.mfa',
            'erp.hub',
            'auth.sign-in',
            'auth.mfa.challenge',
            'auth.sign-out',
            'security.users.workspace',
            'security.permissions.workspace',
            'inventory.valuation.workspace',
            'commercial.settlements.workspace',
            'accounting.statements',
            'trade.orders.workspace',
            'dashboard.warehouse',
        ] as $routeName) {
            $this->assertNotNull($routes->getByName($routeName), "Expected route {$routeName} to be active.");
        }

        $this->get('/')
            ->assertOk()
            ->assertSee('Live ERP Modules', false)
            ->assertSee('Cash &amp; Bank Vouchers', false)
            ->assertSee('Contra Transfers', false)
            ->assertSee('Chart of Accounts', false)
            ->assertSee('Journal Entry', false)
            ->assertSee('Financial Statements', false)
            ->assertSee('Day Book', false)
            ->assertSee('Cash Book', false)
            ->assertSee('Stock Valuation', false)
            ->assertSee('Commercial Charges &amp; Q35', false);

        $this->get('/login')
            ->assertOk()
            ->assertSee('Sign In to Glad ERP')
            ->assertSee('data-erp-login', false)
            ->assertDontSee('live-erp-nav', false)
            ->assertDontSee('Cash &amp; Bank Vouchers', false)
            ->assertDontSee('<form', false);

        $this->get('/locale/bn')->assertRedirect();
        $this->get('/login')
            ->assertOk()
            ->assertSee('Glad ERP-এ সাইন ইন করুন')
            ->assertDontSee('live-erp-nav', false);
        $this->get('/locale/en')->assertRedirect();
        $this->get('/login')->assertOk()->assertSee('Sign In to Glad ERP');

        // Verify ErpPortalController::hub() builds every module route cleanly without UrlGenerationException
        $hubResponse = (new ErpPortalController)->hub(Request::create('/app', 'GET'));
        $this->assertSame(200, $hubResponse->getStatusCode());
        $hubContent = (string) $hubResponse->getContent();
        $this->assertStringContainsString('Cash &amp; Bank Vouchers', $hubContent);
        $this->assertStringContainsString('Cash Book', $hubContent);
        $this->assertStringContainsString('Day Book', $hubContent);
        $this->assertStringContainsString('/audit/history/company_settings', $hubContent);
        $this->assertStringNotContainsString('/audit/history/users', $hubContent);

        // Unauthenticated requests to /app and /mfa never touch PDO and are blocked cleanly
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $this->app->instance(Connection::class, $connection);
        $this->get('/app')->assertStatus(302);
        $this->get('/mfa')->assertStatus(302);
    }

    public function test_coa_bootstrap_artisan_command_is_registered(): void
    {
        $this->assertSame('argon2id', config('hashing.driver'));
        $this->assertSame('argon2id', app('hash')->getDefaultDriver());

        $commands = app(Kernel::class)->all();
        $this->assertArrayHasKey('shade:user:bootstrap', $commands);
        $this->assertArrayHasKey('shade:admin:provision', $commands);
        $this->assertArrayHasKey('shade:coa:bootstrap', $commands);
    }
}
