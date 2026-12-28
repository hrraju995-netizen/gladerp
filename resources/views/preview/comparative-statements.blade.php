@extends('layouts.preview')
@section('title', 'Comparative Financial Statements')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'Comparative Profit & Loss and Balance Sheet')
@section('content')
<section class="panel product-catalog">
    <h2>Comparative Financial Statements</h2>

    <div class="catalog-table-scroll" role="region" aria-label="Comparative Profit and Loss" tabindex="0">
        <table>
            <caption>
                Comparative Profit &amp; Loss ·
                Current ({{ \Illuminate\Support\Carbon::parse($comparative_profit_and_loss['current_period']['from_date'])->format('d-m-Y') }}
                to {{ \Illuminate\Support\Carbon::parse($comparative_profit_and_loss['current_period']['to_date'])->format('d-m-Y') }})
                vs Prior ({{ \Illuminate\Support\Carbon::parse($comparative_profit_and_loss['prior_period']['from_date'])->format('d-m-Y') }}
                to {{ \Illuminate\Support\Carbon::parse($comparative_profit_and_loss['prior_period']['to_date'])->format('d-m-Y') }})
            </caption>
            <thead>
                <tr>
                    <th scope="col">Account</th>
                    <th scope="col">Classification</th>
                    <th scope="col">Current (BDT)</th>
                    <th scope="col">Prior (BDT)</th>
                    <th scope="col">Variance (BDT)</th>
                    <th scope="col">Variance (%)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($comparative_profit_and_loss['rows'] as $row)
                    <tr>
                        <th scope="row">{{ $row['code'] }} — {{ $row['name'] }}</th>
                        <td>{{ ucfirst($row['classification']) }}</td>
                        <td>{{ $row['current_bdt'] }}</td>
                        <td>{{ $row['prior_bdt'] }}</td>
                        <td>{{ $row['variance_bdt'] }}</td>
                        <td>{{ $row['variance_percent'] === null ? 'N/A' : $row['variance_percent'].'%' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6">No posted income or expense accounts in either period.</td></tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" colspan="2">Total Income</th>
                    <td>{{ $comparative_profit_and_loss['total_income']['current_bdt'] }}</td>
                    <td>{{ $comparative_profit_and_loss['total_income']['prior_bdt'] }}</td>
                    <td>{{ $comparative_profit_and_loss['total_income']['variance_bdt'] }}</td>
                    <td>{{ $comparative_profit_and_loss['total_income']['variance_percent'] === null ? 'N/A' : $comparative_profit_and_loss['total_income']['variance_percent'].'%' }}</td>
                </tr>
                <tr>
                    <th scope="row" colspan="2">Total Expense</th>
                    <td>{{ $comparative_profit_and_loss['total_expense']['current_bdt'] }}</td>
                    <td>{{ $comparative_profit_and_loss['total_expense']['prior_bdt'] }}</td>
                    <td>{{ $comparative_profit_and_loss['total_expense']['variance_bdt'] }}</td>
                    <td>{{ $comparative_profit_and_loss['total_expense']['variance_percent'] === null ? 'N/A' : $comparative_profit_and_loss['total_expense']['variance_percent'].'%' }}</td>
                </tr>
                <tr>
                    <th scope="row" colspan="2">Net Earnings</th>
                    <td><strong>{{ $comparative_profit_and_loss['net_earnings']['current_bdt'] }}</strong></td>
                    <td><strong>{{ $comparative_profit_and_loss['net_earnings']['prior_bdt'] }}</strong></td>
                    <td><strong>{{ $comparative_profit_and_loss['net_earnings']['variance_bdt'] }}</strong></td>
                    <td><strong>{{ $comparative_profit_and_loss['net_earnings']['variance_percent'] === null ? 'N/A' : $comparative_profit_and_loss['net_earnings']['variance_percent'].'%' }}</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Comparative Balance Sheet" tabindex="0">
        <table>
            <caption>
                Comparative Balance Sheet ·
                As of {{ \Illuminate\Support\Carbon::parse($comparative_balance_sheet['current_as_of'])->format('d-m-Y') }}
                vs {{ \Illuminate\Support\Carbon::parse($comparative_balance_sheet['prior_as_of'])->format('d-m-Y') }}
            </caption>
            <thead>
                <tr>
                    <th scope="col">Section</th>
                    <th scope="col">Current (BDT)</th>
                    <th scope="col">Prior (BDT)</th>
                    <th scope="col">Variance (BDT)</th>
                    <th scope="col">Variance (%)</th>
                </tr>
            </thead>
            <tbody>
                @foreach([
                    'Assets' => $comparative_balance_sheet['assets'],
                    'Liabilities' => $comparative_balance_sheet['liabilities'],
                    'Equity accounts' => $comparative_balance_sheet['equity_accounts'],
                    'Current earnings' => $comparative_balance_sheet['current_earnings'],
                    'Total equity' => $comparative_balance_sheet['total_equity'],
                    'Liabilities & Equity' => $comparative_balance_sheet['financing_total'],
                ] as $label => $metric)
                    <tr>
                        <th scope="row">{{ $label }}</th>
                        <td>{{ $metric['current_bdt'] }}</td>
                        <td>{{ $metric['prior_bdt'] }}</td>
                        <td>{{ $metric['variance_bdt'] }}</td>
                        <td>{{ $metric['variance_percent'] === null ? 'N/A' : $metric['variance_percent'].'%' }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row">Difference (Assets − Financing)</th>
                    <td><strong>{{ $comparative_balance_sheet['current_difference_bdt'] }}</strong></td>
                    <td><strong>{{ $comparative_balance_sheet['prior_difference_bdt'] }}</strong></td>
                    <td colspan="2">Balanced at both reporting dates</td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>
@endsection
