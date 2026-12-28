<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ __('erp.brand_name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<a class="skip-link" href="#main-content">{{ __('erp.skip_to_content') }}</a>
<div class="app-shell">
    <aside class="sidebar" id="preview-navigation" aria-label="প্রধান navigation">
        <button class="menu-close" type="button" aria-label="Navigation বন্ধ করুন" hidden>×</button>
        <a class="brand" href="{{ \Illuminate\Support\Facades\Route::has('erp.hub') && auth('web')->check() ? route('erp.hub') : route('preview.dashboard') }}"><span class="brand-mark" aria-hidden="true">G<span>↗</span></span><span>{{ __('erp.brand_name') }}<small>{{ __('erp.brand_tagline') }}</small></span></a>
        <div class="sidebar-context"><span class="context-symbol" aria-hidden="true">◇</span><span>{{ __('erp.workspace_label') }}<small>@yield('workspace-mode', 'Interface preview')</small></span></div>
        @if(\Illuminate\Support\Facades\Route::has('erp.hub'))
            @php
                $navToday = now('Asia/Dhaka')->format('Y-m-d');
                $navFy = \App\FiscalPeriod::forDate($navToday);
                $isSignedIn = auth('web')->check();

                $overviewLinks = [
                    ['href' => route('erp.hub'), 'active' => request()->routeIs('erp.hub'), 'symbol' => '⌂', 'label' => __('erp.nav_erp_hub')],
                    ['href' => route('dashboard.warehouse', ['warehouse' => 1, 'as_of_date' => $navToday]), 'active' => request()->routeIs('dashboard.warehouse'), 'symbol' => '▦', 'label' => __('erp.nav_dashboard')],
                ];
                if (! $isSignedIn) {
                    $overviewLinks[] = ['href' => route('erp.login'), 'active' => request()->routeIs('erp.login'), 'symbol' => '◇', 'label' => __('erp.nav_sign_in')];
                }

                $navGroups = [
                    [
                        'title' => __('erp.group_master'),
                        'defaultOpen' => request()->routeIs('erp.hub'),
                        'items' => [
                            ['href' => route('catalog.products.workspace'), 'active' => request()->routeIs('catalog.products.*'), 'symbol' => '▧', 'label' => __('erp.nav_products')],
                            ['href' => route('catalog.warehouses.workspace'), 'active' => request()->routeIs('catalog.warehouses.*'), 'symbol' => '⌂', 'label' => __('erp.nav_warehouses')],
                            ['href' => route('catalog.customers.workspace'), 'active' => request()->routeIs('catalog.customers.workspace'), 'symbol' => '☺', 'label' => __('erp.nav_customers')],
                            ...(\Illuminate\Support\Facades\Route::has('catalog.customers.import.workspace') ? [['href' => route('catalog.customers.import.workspace'), 'active' => request()->routeIs('catalog.customers.import.*'), 'symbol' => '⇪', 'label' => __('erp.nav_customer_import')]] : []),
                            ['href' => route('catalog.suppliers.workspace'), 'active' => request()->routeIs('catalog.suppliers.*'), 'symbol' => '◈', 'label' => __('erp.nav_suppliers')],
                        ],
                    ],
                    [
                        'title' => __('erp.group_sales'),
                        'defaultOpen' => request()->routeIs('erp.hub'),
                        'items' => [
                            ['href' => route('trade.orders.workspace', ['kind' => 'sales']), 'active' => request()->fullUrlIs('*trade/sales/orders*'), 'symbol' => '↑', 'label' => __('erp.nav_sales_orders')],
                            ['href' => route('commercial.settlements.workspace'), 'active' => request()->routeIs('commercial.settlements.*'), 'symbol' => '%', 'label' => __('erp.nav_commercial_settlements')],
                            ['href' => route('sales.reports.register', ['warehouse' => 1, 'from_date' => $navFy->startDate, 'to_date' => $navFy->endDate]), 'active' => request()->routeIs('sales.reports.*'), 'symbol' => '▥', 'label' => __('erp.nav_sales_register')],
                            ['href' => route('accounting.receivable-aging', ['as_of_date' => $navToday]), 'active' => request()->routeIs('accounting.receivable-aging'), 'symbol' => '◔', 'label' => __('erp.nav_receivable_aging')],
                        ],
                    ],
                    [
                        'title' => __('erp.group_purchase'),
                        'defaultOpen' => false,
                        'items' => [
                            ['href' => route('trade.orders.workspace', ['kind' => 'purchase']), 'active' => request()->fullUrlIs('*trade/purchase/orders*'), 'symbol' => '↓', 'label' => __('erp.nav_purchase_orders')],
                            ['href' => route('purchase.reports.register', ['warehouse' => 1, 'from_date' => $navFy->startDate, 'to_date' => $navFy->endDate]), 'active' => request()->routeIs('purchase.reports.*'), 'symbol' => '▤', 'label' => __('erp.nav_purchase_register')],
                        ],
                    ],
                    [
                        'title' => __('erp.group_inventory'),
                        'defaultOpen' => false,
                        'items' => [
                            ['href' => route('stock.openings.workspace'), 'active' => request()->routeIs('stock.openings.*'), 'symbol' => '＋', 'label' => __('erp.nav_opening_stock')],
                            ['href' => route('inventory.stock-ledger.show', ['warehouse' => 1]), 'active' => request()->routeIs('inventory.stock-ledger.*'), 'symbol' => '↺', 'label' => __('erp.nav_stock_ledger')],
                            ['href' => route('inventory.transfers.in-transit', ['warehouse' => 1]), 'active' => request()->routeIs('inventory.transfers.*'), 'symbol' => '↷', 'label' => __('erp.nav_transfers')],
                            ['href' => route('inventory.adjustments.register', ['warehouse' => 1]), 'active' => request()->routeIs('inventory.adjustments.*'), 'symbol' => '±', 'label' => __('erp.nav_adjustments')],
                            ['href' => route('inventory.alerts.register', ['warehouse' => 1]), 'active' => request()->routeIs('inventory.alerts.*'), 'symbol' => '!', 'label' => __('erp.nav_low_stock')],
                            ['href' => route('inventory.valuation.workspace'), 'active' => request()->routeIs('inventory.valuation.*'), 'symbol' => '∑', 'label' => __('erp.nav_valuation')],
                        ],
                    ],
                    [
                        'title' => __('erp.group_accounting'),
                        'defaultOpen' => false,
                        'items' => [
                            ['href' => route('accounting.accounts.workspace'), 'active' => request()->routeIs('accounting.accounts.*'), 'symbol' => '≡', 'label' => __('erp.nav_coa')],
                            ['href' => route('accounting.opening-balances.reconciliation', ['fiscal_year_code' => $navFy->fiscalYearCode]), 'active' => request()->routeIs('accounting.opening-balances.*'), 'symbol' => '⚖', 'label' => __('erp.nav_opening_balances')],
                            ['href' => route('accounting.vouchers.register', ['from_date' => $navFy->startDate, 'to_date' => $navFy->endDate]), 'active' => request()->routeIs('accounting.vouchers.*'), 'symbol' => '৳', 'label' => __('erp.nav_vouchers')],
                            ['href' => route('accounting.contra.register', ['from_date' => $navFy->startDate, 'to_date' => $navFy->endDate]), 'active' => request()->routeIs('accounting.contra.*'), 'symbol' => '⇄', 'label' => __('erp.nav_contra')],
                            ['href' => route('accounting.journals.workspace'), 'active' => request()->routeIs('accounting.journals.*'), 'symbol' => '✎', 'label' => __('erp.nav_journals')],
                            ['href' => route('accounting.period-locks.register', ['fiscal_year_code' => $navFy->fiscalYearCode]), 'active' => request()->routeIs('accounting.period-locks.*'), 'symbol' => '⛓', 'label' => __('erp.nav_period_locks')],
                        ],
                    ],
                    [
                        'title' => __('erp.group_reports'),
                        'defaultOpen' => false,
                        'items' => [
                            ['href' => route('accounting.day-book', ['from_date' => $navFy->startDate, 'to_date' => $navFy->endDate]), 'active' => request()->routeIs('accounting.day-book'), 'symbol' => '☰', 'label' => __('erp.nav_day_book')],
                            ['href' => route('accounting.cash-book', ['from_date' => $navFy->startDate, 'to_date' => $navFy->endDate, 'cash_bank_accounts' => \App\Http\ErpPortalController::defaultCashBankAccountIds()]), 'active' => request()->routeIs('accounting.cash-book'), 'symbol' => '▤', 'label' => __('erp.nav_cash_book')],
                            ['href' => route('accounting.statements'), 'active' => request()->routeIs('accounting.statements'), 'symbol' => '◫', 'label' => __('erp.nav_statements')],
                        ],
                    ],
                    [
                        'title' => __('erp.group_admin'),
                        'defaultOpen' => false,
                        'items' => [
                            ['href' => route('settings.company.show'), 'active' => request()->routeIs('settings.company.*'), 'symbol' => '⚙', 'label' => __('erp.nav_company_settings')],
                            ['href' => route('security.users.workspace'), 'active' => request()->routeIs('security.users.*'), 'symbol' => '◎', 'label' => __('erp.nav_users')],
                            ['href' => route('security.permissions.workspace'), 'active' => request()->routeIs('security.permissions.*'), 'symbol' => '⊞', 'label' => __('erp.nav_permissions')],
                            ['href' => route('catalog.warehouse-assignments.workspace'), 'active' => request()->routeIs('catalog.warehouse-assignments.*'), 'symbol' => '⊡', 'label' => __('erp.nav_warehouse_assignments')],
                            ['href' => route('audit.history.stream', ['stream' => 'company_settings']), 'active' => request()->routeIs('audit.history.*'), 'symbol' => '⏱', 'label' => __('erp.nav_audit_history')],
                        ],
                    ],
                ];
            @endphp
            <nav class="live-erp-nav" aria-label="Live ERP Modules">
                <p class="nav-caption nav-group-title">{{ __('erp.group_overview') }}</p>
                <div class="live-nav-group">
                    @foreach($overviewLinks as $item)
                        <a href="{{ $item['href'] }}" @class(['nav-link', 'is-active' => $item['active']]) @if($item['active']) aria-current="page" @endif>
                            <span class="nav-symbol" aria-hidden="true">{{ $item['symbol'] }}</span>
                            <span>{{ $item['label'] }}</span>
                            <span class="nav-arrow" aria-hidden="true">›</span>
                        </a>
                    @endforeach
                </div>

                @foreach($navGroups as $group)
                    @php
                        $groupHasActive = collect($group['items'])->contains(fn (array $item): bool => (bool) $item['active']);
                        $shouldOpen = $groupHasActive || $group['defaultOpen'];
                    @endphp
                    <details class="sidebar-group" @if($shouldOpen) open @endif>
                        <summary class="sidebar-group-summary">
                            <span class="sidebar-group-chevron" aria-hidden="true">▸</span>
                            <span class="sidebar-group-title">{{ $group['title'] }}</span>
                            <span class="sidebar-group-count">{{ count($group['items']) }}</span>
                        </summary>
                        <div class="live-nav-group">
                            @foreach($group['items'] as $item)
                                <a href="{{ $item['href'] }}" @class(['nav-link', 'is-active' => $item['active']]) @if($item['active']) aria-current="page" @endif>
                                    <span class="nav-symbol" aria-hidden="true">{{ $item['symbol'] }}</span>
                                    <span>{{ $item['label'] }}</span>
                                    <span class="nav-arrow" aria-hidden="true">›</span>
                                </a>
                            @endforeach
                        </div>
                    </details>
                @endforeach
            </nav>
            @if(! $isSignedIn)
                <details class="sidebar-preview-group">
                    <summary>{{ __('erp.preview_group_summary') }}</summary>
                    <nav class="primary-nav" aria-label="Screens">
                        <x-preview.nav-link route="preview.dashboard" symbol="▦">Dashboard</x-preview.nav-link>
                        <x-preview.nav-link route="preview.products" symbol="▧">Products</x-preview.nav-link>
                        <x-preview.nav-link route="preview.warehouses" symbol="⌂">Warehouses</x-preview.nav-link>
                        <x-preview.nav-link route="preview.master.products" active-pattern="preview.master.*" symbol="＋">Master Data drafts</x-preview.nav-link>
                        <x-preview.nav-link route="preview.stock-history" symbol="↺">Stock History</x-preview.nav-link>
                        <x-preview.nav-link route="preview.orders.purchase" symbol="↓">Purchase Order draft</x-preview.nav-link>
                        <x-preview.nav-link route="preview.orders.sales" symbol="↑">Sales Order draft</x-preview.nav-link>
                        <x-preview.nav-link route="preview.auth.login" active-pattern="preview.auth.*" symbol="◇">Authentication</x-preview.nav-link>
                    </nav>
                </details>
            @endif
        @else
            <p class="nav-caption">WORKSPACE</p>
            <nav class="primary-nav" aria-label="Screens">
                <x-preview.nav-link route="preview.dashboard" symbol="▦">Dashboard</x-preview.nav-link>
                <x-preview.nav-link route="preview.products" symbol="▧">Products</x-preview.nav-link>
                <x-preview.nav-link route="preview.warehouses" symbol="⌂">Warehouses</x-preview.nav-link>
                <x-preview.nav-link route="preview.master.products" active-pattern="preview.master.*" symbol="＋">Master Data drafts</x-preview.nav-link>
                <x-preview.nav-link route="preview.stock-history" symbol="↺">Stock History</x-preview.nav-link>
                <x-preview.nav-link route="preview.orders.purchase" symbol="↓">Purchase Order draft</x-preview.nav-link>
                <x-preview.nav-link route="preview.orders.sales" symbol="↑">Sales Order draft</x-preview.nav-link>
                <x-preview.nav-link route="preview.auth.login" active-pattern="preview.auth.*" symbol="◇">Authentication</x-preview.nav-link>
            </nav>
        @endif
        @if(! auth('web')->check())
            <div class="sidebar-note"><span class="eyebrow">{{ __('erp.sidebar_note_eyebrow') }}</span><p>{{ __('erp.sidebar_note_text') }}</p><span class="sidebar-tag">@yield('workspace-mode', 'UI preview only')</span></div>
        @endif
        <div class="sidebar-footer">{{ __('erp.brand_name') }} <span>ERP</span></div>
    </aside>
    <button class="nav-backdrop" type="button" aria-label="Navigation বন্ধ করুন" tabindex="-1" hidden></button>
    <div class="workspace">
        <header class="topbar">
            <button class="menu-toggle" type="button" aria-controls="preview-navigation" aria-expanded="false" aria-label="Navigation খুলুন" hidden>☰</button>
            <nav class="breadcrumb" aria-label="Breadcrumb"><a href="{{ \Illuminate\Support\Facades\Route::has('erp.hub') && auth('web')->check() ? route('erp.hub') : route('preview.dashboard') }}">Workspace</a><span aria-hidden="true">/</span><span aria-current="page">@yield('title')</span></nav>
            <div class="topbar-actions">
                <div class="lang-switcher" role="group" aria-label="{{ __('erp.lang_label') }}">
                    <a href="{{ route('erp.locale.switch', ['locale' => 'en']) }}" @class(['lang-pill', 'is-active' => app()->getLocale() === 'en'])>{{ __('erp.lang_en') }}</a>
                    <a href="{{ route('erp.locale.switch', ['locale' => 'bn']) }}" @class(['lang-pill', 'is-active' => app()->getLocale() === 'bn'])>{{ __('erp.lang_bn') }}</a>
                </div>
                <span class="preview-badge"><span aria-hidden="true"></span> @yield('workspace-mode', 'UI Preview')</span>
                @if(\Illuminate\Support\Facades\Route::has('erp.hub'))
                    @if(auth('web')->check())
                        <span class="topbar-user-pill">{{ auth('web')->user()->name }}</span>
                        @if(\Illuminate\Support\Facades\Route::has('catalog.customers.import.workspace'))
                            <a class="preview-badge" href="{{ route('catalog.customers.import.workspace') }}">{{ __('erp.topbar_excel_import') }}</a>
                        @endif
                        <a class="preview-badge" href="{{ route('erp.hub') }}">{{ __('erp.topbar_erp_hub') }}</a>
                    @else
                        <a class="preview-badge" href="{{ route('erp.hub') }}">{{ __('erp.topbar_erp_hub') }}</a>
                        <a class="preview-badge" href="{{ route('erp.login') }}">{{ __('erp.topbar_sign_in') }}</a>
                    @endif
                @endif
            </div>
        </header>
        <main id="main-content" tabindex="-1">
            <div class="page-heading"><div><p class="eyebrow">{{ __('erp.workspace_eyebrow') }}</p><h1>@yield('title')</h1><p class="page-description">@yield('description')</p></div><span class="outline-label">@yield('workspace-mode', 'DESIGN PREVIEW')</span></div>
            @hasSection('workspace-notice')
                @yield('workspace-notice')
            @elseif(!auth('web')->check())
                <div class="preview-notice"><span class="notice-icon" aria-hidden="true">i</span><p><strong>এটি একটি UI preview।</strong> বাস্তব ডেটা সংযুক্ত নয়। Login, অনুমতি যাচাই ও stock operations এখানে কার্যকর নয়।</p></div>
            @endif
            @yield('content')
            <footer class="page-footer"><span>{{ __('erp.footer_text') }}</span><span>@yield('workspace-footer', 'Preview · কোনো তথ্য সংরক্ষণ করা হয় না')</span></footer>
        </main>
    </div>
</div>
</body>
</html>
