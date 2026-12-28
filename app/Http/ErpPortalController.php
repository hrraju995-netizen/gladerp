<?php

declare(strict_types=1);

namespace App\Http;

use App\FiscalPeriod;
use App\Models\User;
use App\UserInvitationWorkflow;
use App\VerifiedMfaSession;
use Illuminate\Database\Connection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Throwable;

/**
 * Live ERP entry portal controller: authentication entry (/login), verified MFA check
 * (/mfa), and permission-filtered module hub (/app).
 */
final class ErpPortalController
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function login(Request $request): Response|RedirectResponse
    {
        $mfaRequired = (bool) config('business.mfa_required', true);

        if ($request->user('web') instanceof User) {
            if (! $mfaRequired) {
                return redirect()->route('erp.hub');
            }
            try {
                if ((new VerifiedMfaSession(app(Connection::class)))->allows($request)) {
                    return redirect()->route('erp.hub');
                }
            } catch (Throwable) {
                // Fall through to MFA notice when session state cannot be confirmed.
            }

            return redirect()->route('erp.mfa');
        }

        $databaseReady = true;
        if (app()->environment('local')) {
            try {
                app(Connection::class)->getPdo();
            } catch (Throwable) {
                $databaseReady = false;
            }
        }

        return response()->view('portal.login', [
            'databaseReady' => $databaseReady,
            'mfaRequired' => $mfaRequired,
            'endpoints' => [
                'signIn' => route('auth.sign-in', [], false),
                'enrollBegin' => route('auth.mfa.enrollment', [], false),
                'enrollDetails' => route('auth.mfa.enrollment.details', [], false),
                'enrollConfirm' => route('auth.mfa.enrollment.confirm', [], false),
                'challenge' => route('auth.mfa.challenge', [], false),
                'hub' => route('erp.hub', [], false),
            ],
        ], 200, self::HEADERS);
    }

    public function mfa(Request $request): Response|RedirectResponse
    {
        if ((bool) config('business.mfa_required', true) === false && $request->user('web') instanceof User) {
            return redirect()->route('erp.hub');
        }

        try {
            if ((new VerifiedMfaSession(app(Connection::class)))->allows($request)) {
                return redirect()->route('erp.hub');
            }
        } catch (Throwable) {
            // Render prompt if session cannot verify MFA.
        }

        return response()->view('portal.mfa', [
            'userEmail' => (string) ($request->user('web')?->email ?? ''),
            'signOutUrl' => route('auth.sign-out', [], false),
            'loginUrl' => route('erp.login', [], false),
        ], 200, self::HEADERS);
    }

    public function showInvitation(Request $request, string $user): Response
    {
        return response()->view('portal.invitation', [
            'userId' => $user,
            'token' => (string) $request->query('token', ''),
            'loginUrl' => route('erp.login', [], false),
        ], 200, self::HEADERS);
    }

    public function activateInvitation(Request $request, string $user): RedirectResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'password' => ['required', 'string', 'min:15', 'max:128'],
            'password_confirmation' => ['required', 'string', 'same:password'],
        ]);

        try {
            app(UserInvitationWorkflow::class)->activate(
                (int) $user,
                $validated['token'],
                $validated['password'],
                $validated['password_confirmation'],
            );
        } catch (RuntimeException) {
            return redirect()
                ->route('erp.invitation.show', ['user' => $user, 'token' => $validated['token']])
                ->withErrors(['token' => 'This invitation link is invalid, expired, or has already been used.']);
        }

        if ($request->user('web') !== null) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('erp.login', ['activated' => '1']);
    }

    public function hub(Request $request): Response
    {
        $user = $request->user('web');
        $today = now('Asia/Dhaka')->format('Y-m-d');
        $fiscalPeriod = FiscalPeriod::forDate($today);

        $sections = [
            [
                'heading' => __('erp.sec_overview'),
                'tone' => 'tone-emerald',
                'modules' => [
                    [
                        'title' => __('erp.mod_dashboard_title'),
                        'ability' => 'dashboard.view',
                        'symbol' => '▦',
                        'href' => route('dashboard.warehouse', ['warehouse' => 1, 'as_of_date' => $today], false),
                        'description' => __('erp.mod_dashboard_desc'),
                    ],
                ],
            ],
            [
                'heading' => __('erp.sec_master'),
                'tone' => 'tone-teal',
                'modules' => [
                    [
                        'title' => __('erp.mod_products_title'),
                        'ability' => 'catalog.products.view',
                        'symbol' => '▧',
                        'href' => route('catalog.products.workspace', [], false),
                        'description' => __('erp.mod_products_desc'),
                    ],
                    [
                        'title' => __('erp.mod_warehouses_title'),
                        'ability' => 'catalog.warehouses.view',
                        'symbol' => '⌂',
                        'href' => route('catalog.warehouses.workspace', [], false),
                        'description' => __('erp.mod_warehouses_desc'),
                    ],
                    [
                        'title' => __('erp.mod_customers_title'),
                        'ability' => 'catalog.customers.view',
                        'symbol' => '☺',
                        'href' => route('catalog.customers.workspace', [], false),
                        'description' => __('erp.mod_customers_desc'),
                    ],
                    [
                        'title' => __('erp.mod_customer_import_title'),
                        'ability' => 'catalog.customers.create',
                        'symbol' => '⇪',
                        'href' => route('catalog.customers.import.workspace', [], false),
                        'description' => __('erp.mod_customer_import_desc'),
                    ],
                    [
                        'title' => __('erp.mod_suppliers_title'),
                        'ability' => 'catalog.suppliers.view',
                        'symbol' => '◈',
                        'href' => route('catalog.suppliers.workspace', [], false),
                        'description' => __('erp.mod_suppliers_desc'),
                    ],
                ],
            ],
            [
                'heading' => __('erp.sec_sales'),
                'tone' => 'tone-emerald',
                'modules' => [
                    [
                        'title' => __('erp.mod_so_title'),
                        'ability' => 'sales.orders.view',
                        'symbol' => '↑',
                        'href' => route('trade.orders.workspace', ['kind' => 'sales'], false),
                        'description' => __('erp.mod_so_desc'),
                    ],
                    [
                        'title' => __('erp.mod_commercial_title'),
                        'ability' => 'sales.deliveries.eligibility.view',
                        'symbol' => '%',
                        'href' => route('commercial.settlements.workspace', [], false),
                        'description' => __('erp.mod_commercial_desc'),
                    ],
                    [
                        'title' => __('erp.mod_sales_reg_title'),
                        'ability' => 'sales.reports.view',
                        'symbol' => '▥',
                        'href' => route('sales.reports.register', [
                            'warehouse' => 1,
                            'from_date' => $fiscalPeriod->startDate,
                            'to_date' => $fiscalPeriod->endDate,
                        ], false),
                        'description' => __('erp.mod_sales_reg_desc'),
                    ],
                    [
                        'title' => __('erp.mod_receivables_title'),
                        'ability' => 'accounting.receivables.view',
                        'symbol' => '◔',
                        'href' => route('accounting.receivable-aging', [
                            'as_of_date' => $today,
                        ], false),
                        'description' => __('erp.mod_receivables_desc'),
                    ],
                ],
            ],
            [
                'heading' => __('erp.sec_purchase'),
                'tone' => 'tone-amber',
                'modules' => [
                    [
                        'title' => __('erp.mod_po_title'),
                        'ability' => 'purchase.orders.view',
                        'symbol' => '↓',
                        'href' => route('trade.orders.workspace', ['kind' => 'purchase'], false),
                        'description' => __('erp.mod_po_desc'),
                    ],
                    [
                        'title' => __('erp.mod_purchase_reg_title'),
                        'ability' => 'purchase.reports.view',
                        'symbol' => '▤',
                        'href' => route('purchase.reports.register', [
                            'warehouse' => 1,
                            'from_date' => $fiscalPeriod->startDate,
                            'to_date' => $fiscalPeriod->endDate,
                        ], false),
                        'description' => __('erp.mod_purchase_reg_desc'),
                    ],
                ],
            ],
            [
                'heading' => __('erp.sec_inventory'),
                'tone' => 'tone-teal',
                'modules' => [
                    [
                        'title' => __('erp.mod_opening_stock_title'),
                        'ability' => 'stock.openings.view',
                        'symbol' => '＋',
                        'href' => route('stock.openings.workspace', [], false),
                        'description' => __('erp.mod_opening_stock_desc'),
                    ],
                    [
                        'title' => __('erp.mod_stock_ledger_title'),
                        'ability' => 'inventory.stock_ledger.view',
                        'symbol' => '↺',
                        'href' => route('inventory.stock-ledger.show', ['warehouse' => 1], false),
                        'description' => __('erp.mod_stock_ledger_desc'),
                    ],
                    [
                        'title' => __('erp.mod_transfers_title'),
                        'ability' => 'inventory.transfers.view',
                        'symbol' => '↷',
                        'href' => route('inventory.transfers.in-transit', ['warehouse' => 1], false),
                        'description' => __('erp.mod_transfers_desc'),
                    ],
                    [
                        'title' => __('erp.mod_adjustments_title'),
                        'ability' => 'inventory.adjustments.view',
                        'symbol' => '±',
                        'href' => route('inventory.adjustments.register', ['warehouse' => 1], false),
                        'description' => __('erp.mod_adjustments_desc'),
                    ],
                    [
                        'title' => __('erp.mod_low_stock_title'),
                        'ability' => 'inventory.alerts.view',
                        'symbol' => '!',
                        'href' => route('inventory.alerts.register', ['warehouse' => 1], false),
                        'description' => __('erp.mod_low_stock_desc'),
                    ],
                    [
                        'title' => __('erp.mod_valuation_title'),
                        'ability' => 'inventory.valuation.view',
                        'symbol' => '∑',
                        'href' => route('inventory.valuation.workspace', [], false),
                        'description' => __('erp.mod_valuation_desc'),
                    ],
                ],
            ],
            [
                'heading' => __('erp.sec_accounting'),
                'tone' => 'tone-indigo',
                'modules' => [
                    [
                        'title' => __('erp.mod_coa_title'),
                        'ability' => 'accounting.accounts.view',
                        'symbol' => '≡',
                        'href' => route('accounting.accounts.workspace', [], false),
                        'description' => __('erp.mod_coa_desc'),
                    ],
                    [
                        'title' => __('erp.mod_opening_bal_title'),
                        'ability' => 'accounting.opening-balances.view',
                        'symbol' => '⚖',
                        'href' => route('accounting.opening-balances.reconciliation', [
                            'fiscal_year_code' => $fiscalPeriod->fiscalYearCode,
                        ], false),
                        'description' => __('erp.mod_opening_bal_desc'),
                    ],
                    [
                        'title' => __('erp.mod_vouchers_title'),
                        'ability' => 'accounting.vouchers.view',
                        'symbol' => '৳',
                        'href' => route('accounting.vouchers.register', [
                            'from_date' => $fiscalPeriod->startDate,
                            'to_date' => $fiscalPeriod->endDate,
                        ], false),
                        'description' => __('erp.mod_vouchers_desc'),
                    ],
                    [
                        'title' => __('erp.mod_contra_title'),
                        'ability' => 'accounting.contra.view',
                        'symbol' => '⇄',
                        'href' => route('accounting.contra.register', [
                            'from_date' => $fiscalPeriod->startDate,
                            'to_date' => $fiscalPeriod->endDate,
                        ], false),
                        'description' => __('erp.mod_contra_desc'),
                    ],
                    [
                        'title' => __('erp.mod_journal_title'),
                        'ability' => 'accounting.journals.review',
                        'symbol' => '✎',
                        'href' => route('accounting.journals.workspace', [], false),
                        'description' => __('erp.mod_journal_desc'),
                    ],
                    [
                        'title' => __('erp.mod_period_locks_title'),
                        'ability' => 'accounting.period-locks.view',
                        'symbol' => '⛓',
                        'href' => route('accounting.period-locks.register', [
                            'fiscal_year_code' => $fiscalPeriod->fiscalYearCode,
                        ], false),
                        'description' => __('erp.mod_period_locks_desc'),
                    ],
                ],
            ],
            [
                'heading' => __('erp.sec_reports'),
                'tone' => 'tone-emerald',
                'modules' => [
                    [
                        'title' => __('erp.mod_day_book_title'),
                        'ability' => 'accounting.reports.view',
                        'symbol' => '☰',
                        'href' => route('accounting.day-book', [
                            'from_date' => $fiscalPeriod->startDate,
                            'to_date' => $fiscalPeriod->endDate,
                        ], false),
                        'description' => __('erp.mod_day_book_desc'),
                    ],
                    [
                        'title' => __('erp.mod_cash_book_title'),
                        'ability' => 'accounting.reports.view',
                        'symbol' => '▤',
                        'href' => route('accounting.cash-book', [
                            'from_date' => $fiscalPeriod->startDate,
                            'to_date' => $fiscalPeriod->endDate,
                            'cash_bank_accounts' => self::defaultCashBankAccountIds(),
                        ], false),
                        'description' => __('erp.mod_cash_book_desc'),
                    ],
                    [
                        'title' => __('erp.mod_statements_title'),
                        'ability' => 'accounting.reports.view',
                        'symbol' => '◫',
                        'href' => route('accounting.statements', [], false),
                        'description' => __('erp.mod_statements_desc'),
                    ],
                ],
            ],
            [
                'heading' => __('erp.sec_admin'),
                'tone' => 'tone-slate',
                'modules' => [
                    [
                        'title' => __('erp.mod_settings_title'),
                        'ability' => 'company.settings.view',
                        'symbol' => '⚙',
                        'href' => route('settings.company.show', [], false),
                        'description' => __('erp.mod_settings_desc'),
                    ],
                    [
                        'title' => __('erp.mod_users_title'),
                        'ability' => 'security.users.view',
                        'symbol' => '◎',
                        'href' => route('security.users.workspace', [], false),
                        'description' => __('erp.mod_users_desc'),
                    ],
                    [
                        'title' => __('erp.mod_permissions_title'),
                        'ability' => 'security.permissions.view',
                        'symbol' => '⊞',
                        'href' => route('security.permissions.workspace', [], false),
                        'description' => __('erp.mod_permissions_desc'),
                    ],
                    [
                        'title' => __('erp.mod_assignments_title'),
                        'ability' => 'security.warehouse-assignments.view',
                        'symbol' => '⊡',
                        'href' => route('catalog.warehouse-assignments.workspace', [], false),
                        'description' => __('erp.mod_assignments_desc'),
                    ],
                    [
                        'title' => __('erp.mod_audit_title'),
                        'ability' => 'audit.history.view',
                        'symbol' => '⏱',
                        'href' => route('audit.history.stream', ['stream' => 'company_settings'], false),
                        'description' => __('erp.mod_audit_desc'),
                    ],
                ],
            ],
        ];

        $visibleSections = [];
        foreach ($sections as $section) {
            $modules = [];
            foreach ($section['modules'] as $module) {
                $module['allowed'] = $user instanceof User && Gate::forUser($user)->allows($module['ability']);
                $modules[] = $module;
            }
            $visibleSections[] = [
                'heading' => $section['heading'],
                'tone' => $section['tone'],
                'modules' => $modules,
            ];
        }

        return response()->view('portal.hub', [
            'user' => [
                'id' => (string) ($user?->getKey() ?? ''),
                'name' => (string) ($user?->name ?? 'Operator'),
                'email' => (string) ($user?->email ?? ''),
            ],
            'fiscalPeriod' => [
                'code' => $fiscalPeriod->fiscalYearCode,
                'start' => $fiscalPeriod->startDate,
                'end' => $fiscalPeriod->endDate,
            ],
            'sections' => $visibleSections,
            'signOutUrl' => route('auth.sign-out', [], false),
            'loginUrl' => route('erp.login', [], false),
        ], 200, self::HEADERS);
    }

    /**
     * Resolve Cash in Hand (1110) and Cash at Bank (1120) ledger IDs for the live Cash Book link.
     *
     * @return list<int>
     */
    public static function defaultCashBankAccountIds(): array
    {
        if (! auth('web')->check()) {
            return [1];
        }

        try {
            $ids = app(Connection::class)
                ->table('ledger_accounts')
                ->where('kind', 'ledger')
                ->whereIn('code', ['1110', '1120'])
                ->orderBy('code')
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->filter(static fn (int $id): bool => $id > 0)
                ->values()
                ->all();

            return $ids !== [] ? $ids : [1];
        } catch (Throwable) {
            return [1];
        }
    }
}
