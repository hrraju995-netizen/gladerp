@extends('layouts.preview')
@section('title', 'Financial Statements')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'General Ledger Financial Statements')
@section('content')
<section class="panel product-catalog">
    <h2>Balance Sheet, Profit &amp; Loss and Movement Trial Balance</h2>

    <div class="kpi-grid" aria-label="Financial statements summary KPIs">
        <article class="kpi-card">
            <span class="kpi-label">Total Assets (BDT)</span>
            <strong class="kpi-value">{{ $balance_sheet['assets_bdt'] }}</strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Liabilities &amp; Equity (BDT)</span>
            <strong class="kpi-value">{{ $balance_sheet['financing_total_bdt'] }}</strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Net Earnings (BDT)</span>
            <strong class="kpi-value">{{ $profit_and_loss['net_earnings_bdt'] }}</strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Balance Sheet Difference</span>
            <strong class="kpi-value">{{ $balance_sheet['difference_bdt'] }}</strong>
        </article>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Balance Sheet" tabindex="0">
        <table>
            <caption>Balance Sheet (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Section</th>
                    <th scope="col">Amount (BDT)</th>
                </tr>
            </thead>
            <tbody>
                <tr><th scope="row">Assets</th><td>{{ $balance_sheet['assets_bdt'] }}</td></tr>
                <tr><th scope="row">Liabilities</th><td>{{ $balance_sheet['liabilities_bdt'] }}</td></tr>
                <tr><th scope="row">Equity accounts</th><td>{{ $balance_sheet['equity_accounts_bdt'] }}</td></tr>
                <tr><th scope="row">Current earnings</th><td>{{ $balance_sheet['current_earnings_bdt'] }}</td></tr>
                <tr><th scope="row">Total equity</th><td>{{ $balance_sheet['total_equity_bdt'] }}</td></tr>
                <tr><th scope="row">Liabilities &amp; Equity</th><td>{{ $balance_sheet['financing_total_bdt'] }}</td></tr>
            </tbody>
            <tfoot>
                <tr><th scope="row">Difference (Assets − Financing)</th><td><strong>{{ $balance_sheet['difference_bdt'] }}</strong></td></tr>
            </tfoot>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Profit and Loss" tabindex="0">
        <table>
            <caption>Profit &amp; Loss (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Account</th>
                    <th scope="col">Income (BDT)</th>
                    <th scope="col">Expense (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($profit_and_loss['rows'] as $row)
                    <tr>
                        <th scope="row">
                            @if(\Illuminate\Support\Facades\Route::has('accounting.accounts.statement'))
                                <a href="{{ route('accounting.accounts.statement', ['account' => $row['account_id']], false) }}">{{ $row['code'] }} — {{ $row['name'] }}</a>
                            @else
                                {{ $row['code'] }} — {{ $row['name'] }}
                            @endif
                        </th>
                        <td>{{ $row['income_bdt'] }}</td>
                        <td>{{ $row['expense_bdt'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3">No posted income or expense accounts.</td></tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row">Totals</th>
                    <td>{{ $profit_and_loss['total_income_bdt'] }}</td>
                    <td>{{ $profit_and_loss['total_expense_bdt'] }}</td>
                </tr>
                <tr>
                    <th scope="row" colspan="2">Net earnings (BDT)</th>
                    <td><strong>{{ $profit_and_loss['net_earnings_bdt'] }}</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Movement Trial Balance" tabindex="0">
        <table>
            <caption>Movement Trial Balance (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Account</th>
                    <th scope="col">Classification</th>
                    <th scope="col">Debit movement (BDT)</th>
                    <th scope="col">Credit movement (BDT)</th>
                    <th scope="col">Debit balance (BDT)</th>
                    <th scope="col">Credit balance (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($trial_balance['rows'] as $row)
                    <tr>
                        <th scope="row">
                            @if(\Illuminate\Support\Facades\Route::has('accounting.accounts.statement'))
                                <a href="{{ route('accounting.accounts.statement', ['account' => $row['account_id']], false) }}">{{ $row['code'] }} — {{ $row['name'] }}</a>
                            @else
                                {{ $row['code'] }} — {{ $row['name'] }}
                            @endif
                        </th>
                        <td>{{ ucfirst($row['classification']) }}</td>
                        <td>{{ $row['debit_movement_bdt'] }}</td>
                        <td>{{ $row['credit_movement_bdt'] }}</td>
                        <td>{{ $row['debit_balance_bdt'] }}</td>
                        <td>{{ $row['credit_balance_bdt'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6">No posted General Ledger accounts.</td></tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" colspan="2">Totals</th>
                    <td><strong>{{ $trial_balance['movement_debit_bdt'] }}</strong></td>
                    <td><strong>{{ $trial_balance['movement_credit_bdt'] }}</strong></td>
                    <td><strong>{{ $trial_balance['closing_debit_bdt'] }}</strong></td>
                    <td><strong>{{ $trial_balance['closing_credit_bdt'] }}</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>
@endsection
