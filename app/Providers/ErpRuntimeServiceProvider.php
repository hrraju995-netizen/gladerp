<?php

declare(strict_types=1);

namespace App\Providers;

use App\AdministratorAccess;
use App\CashVoucherPostingAuthorization;
use App\CommercialChargePostingAuthorization;
use App\ContraTransferPostingAuthorization;
use App\DatabaseCashVoucherPostingPolicy;
use App\DatabaseCommercialChargePostingPolicy;
use App\DatabaseContraTransferPostingPolicy;
use App\DatabaseFinancialPostingPolicy;
use App\DatabaseFinancialReportExportPolicy;
use App\DatabaseFiscalPeriodControlPolicy;
use App\DatabaseOpeningBalancePostingPolicy;
use App\DatabaseStockPostingPolicy;
use App\ErpPermissionCatalog;
use App\FinancialPostingAuthorization;
use App\FinancialReportExportAuthorization;
use App\FiscalPeriodControlAuthorization;
use App\Http\AuthenticationJsonResponse;
use App\InAppInvitationDelivery;
use App\InAppLowStockAlertDelivery;
use App\InvitationDelivery;
use App\LowStockAlertDelivery;
use App\Models\User;
use App\OpeningBalancePostingAuthorization;
use App\StockPostingAuthorization;
use App\UserAdministrationPolicy;
use App\UserInvitationWorkflow;
use App\UserPermissionAccess;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as TwoFactorProviderContract;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Responses\FailedTwoFactorLoginResponse as FailedChallengeResponse;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Throwable;

/**
 * Runtime activation provider for concrete posting policies, authentication/MFA routes,
 * ERP permission catalog gate evaluation, and protected module routes.
 * Remains inactive when config('business.runtime_enabled') is false (default test lane).
 */
final class ErpRuntimeServiceProvider extends ServiceProvider
{
    /** @var list<string> */
    private const MODULE_ROUTE_FILES = [
        'accounting-books.php',
        'audit-history.php',
        'cash-vouchers.php',
        'catalog.php',
        'commercial-settlements.php',
        'company-settings.php',
        'contra-transfers.php',
        'customer-settlements.php',
        'financial-report-exports.php',
        'fiscal-period-locks.php',
        'ledger-accounts.php',
        'low-stock-alerts.php',
        'management-dashboard.php',
        'opening-balances.php',
        'opening-stock.php',
        'opening-stock-postings.php',
        'stock-adjustments.php',
        'stock-transfers.php',
        'stock-valuation.php',
        'supplier-settlements.php',
        'trade-fulfilment-drafts.php',
        'trade-orders.php',
        'trade-reports.php',
        'trade-returns.php',
        'user-administration.php',
        'user-permissions.php',
    ];

    public function register(): void
    {
        $this->app->bind(AdministratorAccess::class, fn (Application $app): AdministratorAccess => new AdministratorAccess(
            $app->make(Connection::class),
        ));
        $this->app->bind(UserPermissionAccess::class, fn (Application $app): UserPermissionAccess => new UserPermissionAccess(
            $app->make(Connection::class),
            $app->make(AdministratorAccess::class),
        ));
    }

    public function boot(Gate $gate): void
    {
        if ((bool) config('business.runtime_enabled', false) === true) {
            self::activateRuntime($this->app, $gate);
        }
    }

    public static function activateRuntime(Application $app, ?Gate $gate = null): void
    {
        if (! $app->bound('shade.erp.runtime_activated')) {
            $app->instance('shade.erp.runtime_activated', true);

            $app->bind(AdministratorAccess::class, fn (Application $container): AdministratorAccess => new AdministratorAccess(
                $container->make(Connection::class),
            ));
            $app->bind(UserPermissionAccess::class, fn (Application $container): UserPermissionAccess => new UserPermissionAccess(
                $container->make(Connection::class),
                $container->make(AdministratorAccess::class),
            ));

            $app->singleton(TwoFactorProviderContract::class, fn (Application $container): TwoFactorAuthenticationProvider => new TwoFactorAuthenticationProvider(
                $container->make(Google2FA::class),
                $container->make(Repository::class),
            ));
            $app->bind(FailedTwoFactorLoginResponse::class, FailedChallengeResponse::class);
            $app->when(TwoFactorAuthenticatedSessionController::class)
                ->needs(StatefulGuard::class)
                ->give(fn () => $app->make('auth')->guard('web'));

            $app->bind(StockPostingAuthorization::class, DatabaseStockPostingPolicy::class);
            $app->bind(FinancialPostingAuthorization::class, fn (): DatabaseFinancialPostingPolicy => new DatabaseFinancialPostingPolicy(
                (array) config('business.coa', []),
            ));
            $app->bind(CommercialChargePostingAuthorization::class, fn (): DatabaseCommercialChargePostingPolicy => new DatabaseCommercialChargePostingPolicy(
                (array) config('business.coa', []),
            ));
            $app->bind(CashVoucherPostingAuthorization::class, DatabaseCashVoucherPostingPolicy::class);
            $app->bind(ContraTransferPostingAuthorization::class, DatabaseContraTransferPostingPolicy::class);
            $app->bind(OpeningBalancePostingAuthorization::class, DatabaseOpeningBalancePostingPolicy::class);
            $app->bind(FiscalPeriodControlAuthorization::class, DatabaseFiscalPeriodControlPolicy::class);
            $app->bind(FinancialReportExportAuthorization::class, DatabaseFinancialReportExportPolicy::class);
            $app->bind(LowStockAlertDelivery::class, InAppLowStockAlertDelivery::class);
            $app->singleton(InAppInvitationDelivery::class, static fn (): InAppInvitationDelivery => new InAppInvitationDelivery);
            $app->bind(InvitationDelivery::class, static fn (Application $container): InvitationDelivery => $container->make(InAppInvitationDelivery::class));
            $app->bind(UserInvitationWorkflow::class, static fn (Application $container): UserInvitationWorkflow => new UserInvitationWorkflow(
                $container->make(Connection::class),
                $container->make(Gate::class),
                $container->make(HashManager::class),
                $container->make(InvitationDelivery::class),
            ));
        }

        $gate ??= $app->make(Gate::class);
        $gate->policy(User::class, UserAdministrationPolicy::class);
        foreach (ErpPermissionCatalog::all() as $ability) {
            $gate->define($ability, static function (User $user) use ($app, $ability): bool {
                try {
                    return $app->make(UserPermissionAccess::class)->allows($user, $ability);
                } catch (Throwable) {
                    return false;
                }
            });
        }

        if (! $app->routesAreCached()) {
            $router = $app->make('router');
            if ($router->getRoutes()->getByName('auth.sign-in') === null) {
                Route::middleware([AuthenticationJsonResponse::class, 'web'])
                    ->prefix('auth')
                    ->name('auth.')
                    ->group($app->basePath('routes/authentication.php'));
            }
            if ($router->getRoutes()->getByName('erp.hub') === null) {
                require $app->basePath('routes/erp-portal.php');
            }
            foreach (self::MODULE_ROUTE_FILES as $file) {
                require $app->basePath('routes/'.$file);
            }
            $router->getRoutes()->refreshNameLookups();
        }
    }
}
