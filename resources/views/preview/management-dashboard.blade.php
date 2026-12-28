@extends('layouts.preview')
@section('title', __('erp.dash_title'))
@section('workspace-mode', __('erp.dash_mode'))
@section('workspace-footer', __('erp.dash_footer'))
@section('content')
<section class="panel product-catalog">
    <h2>{{ __('erp.dash_title') }} · {{ $warehouse->code }} — {{ $warehouse->name }}</h2>
    <p>
        As of: <strong>{{ \Illuminate\Support\Carbon::parse($as_of_date)->format('d-m-Y') }}</strong> ·
        Fiscal Year: <strong>{{ $fiscal_year_code }}</strong>
        ({{ \Illuminate\Support\Carbon::parse($fiscal_year_start)->format('d-m-Y') }}
        to {{ \Illuminate\Support\Carbon::parse($fiscal_year_end)->format('d-m-Y') }},
        Month {{ $fiscal_month }})
    </p>

    <div class="kpi-grid" aria-label="Executive summary KPIs">
        <article class="kpi-card">
            <span class="kpi-label">{{ __('erp.dash_kpi_tracked') }}</span>
            <strong class="kpi-value">{{ $inventory_snapshot['tracked_products_count'] }}</strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">{{ __('erp.dash_kpi_on_hand') }}</span>
            <strong class="kpi-value">{{ $inventory_snapshot['positive_on_hand_count'] }}</strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">{{ __('erp.dash_kpi_pending') }}</span>
            <strong class="kpi-value">{{ $total_pending_approvals }}</strong>
        </article>
        @if($financial_access_granted && $financial_snapshot !== null)
            <article class="kpi-card">
                <span class="kpi-label">{{ __('erp.dash_kpi_receivable') }}</span>
                <strong class="kpi-value">{{ $financial_snapshot['total_receivable_bdt'] }}</strong>
            </article>
            <article class="kpi-card">
                <span class="kpi-label">{{ __('erp.dash_kpi_payable') }}</span>
                <strong class="kpi-value">{{ $financial_snapshot['total_payable_bdt'] }}</strong>
            </article>
            <article class="kpi-card">
                <span class="kpi-label">{{ __('erp.dash_kpi_net_earnings') }}</span>
                <strong class="kpi-value">{{ $financial_snapshot['fy_net_earnings_bdt'] }}</strong>
            </article>
        @endif
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Warehouse inventory and transfer snapshot" tabindex="0">
        <table>
            <caption>{{ __('erp.dash_inventory_caption') }}</caption>
            <thead>
                <tr>
                    <th scope="col">{{ __('erp.dash_metric') }}</th>
                    <th scope="col">{{ __('erp.dash_count') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr><th scope="row">{{ __('erp.dash_tracked_products') }}</th><td>{{ $inventory_snapshot['tracked_products_count'] }}</td></tr>
                <tr><th scope="row">{{ __('erp.dash_positive_on_hand') }}</th><td>{{ $inventory_snapshot['positive_on_hand_count'] }}</td></tr>
                <tr><th scope="row">{{ __('erp.dash_zero_on_hand') }}</th><td>{{ $inventory_snapshot['zero_on_hand_count'] }}</td></tr>
                <tr><th scope="row">{{ __('erp.dash_total_movements') }}</th><td>{{ $inventory_snapshot['total_movements_count'] }}</td></tr>
                <tr><th scope="row">{{ __('erp.dash_open_in_transit') }}</th><td>{{ $inventory_snapshot['open_in_transit_count'] }}</td></tr>
                <tr><th scope="row">{{ __('erp.dash_partial_transfers') }}</th><td>{{ $inventory_snapshot['partially_received_transfers_count'] }}</td></tr>
                <tr><th scope="row">{{ __('erp.dash_active_in_transit') }}</th><td><strong>{{ $inventory_snapshot['active_in_transit_total'] }}</strong></td></tr>
            </tbody>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Pending approval queues" tabindex="0">
        <table>
            <caption>{{ __('erp.dash_pending_caption', ['total' => $total_pending_approvals]) }}</caption>
            <thead>
                <tr>
                    <th scope="col">{{ __('erp.dash_workflow_queue') }}</th>
                    <th scope="col">{{ __('erp.dash_submitted_count') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($pending_approvals as $queueKey => $count)
                    <tr>
                        <th scope="row">{{ ucwords(str_replace('_', ' ', $queueKey)) }}</th>
                        <td>{{ $count }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row">{{ __('erp.dash_total_pending') }}</th>
                    <td><strong>{{ $total_pending_approvals }}</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>

    @if($financial_access_granted && $financial_snapshot !== null)
        <div class="catalog-table-scroll" role="region" aria-label="Executive financial KPIs" tabindex="0">
            <table>
                <caption>{{ __('erp.dash_financial_kpis') }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('erp.dash_financial_metric') }}</th>
                        <th scope="col">{{ __('erp.dash_amount_bdt') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><th scope="row">{{ __('erp.dash_fy_income') }}</th><td>{{ $financial_snapshot['fy_income_bdt'] }}</td></tr>
                    <tr><th scope="row">{{ __('erp.dash_fy_expense') }}</th><td>{{ $financial_snapshot['fy_expense_bdt'] }}</td></tr>
                    <tr><th scope="row">{{ __('erp.dash_fy_net_earnings') }}</th><td><strong>{{ $financial_snapshot['fy_net_earnings_bdt'] }}</strong></td></tr>
                    <tr><th scope="row">{{ __('erp.dash_total_assets') }}</th><td>{{ $financial_snapshot['assets_bdt'] }}</td></tr>
                    <tr><th scope="row">{{ __('erp.dash_total_liabilities') }}</th><td>{{ $financial_snapshot['liabilities_bdt'] }}</td></tr>
                    <tr><th scope="row">{{ __('erp.dash_total_equity') }}</th><td>{{ $financial_snapshot['total_equity_bdt'] }}</td></tr>
                    <tr><th scope="row">{{ __('erp.dash_bs_diff') }}</th><td><strong>{{ $financial_snapshot['balance_sheet_difference_bdt'] }}</strong></td></tr>
                    <tr><th scope="row">{{ __('erp.dash_total_payable') }}</th><td>{{ $financial_snapshot['total_payable_bdt'] }}</td></tr>
                    <tr><th scope="row">{{ __('erp.dash_payable_over_30') }}</th><td>{{ $financial_snapshot['payable_overdue_over_30_bdt'] }}</td></tr>
                    <tr><th scope="row">{{ __('erp.dash_total_receivable') }}</th><td>{{ $financial_snapshot['total_receivable_bdt'] }}</td></tr>
                    <tr><th scope="row">{{ __('erp.dash_receivable_over_30') }}</th><td>{{ $financial_snapshot['receivable_overdue_over_30_bdt'] }}</td></tr>
                    @if($financial_snapshot['cash_bank_closing_bdt'] !== null)
                        <tr><th scope="row">{{ __('erp.dash_cash_bank') }}</th><td><strong>{{ $financial_snapshot['cash_bank_closing_bdt'] }}</strong></td></tr>
                    @endif
                </tbody>
            </table>
        </div>
    @else
        <p class="section-note">{{ __('erp.dash_financial_withheld') }}</p>
    @endif
</section>
@endsection
