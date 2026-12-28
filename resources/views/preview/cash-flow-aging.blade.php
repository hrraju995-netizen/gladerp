@extends('layouts.preview')
@section('title', 'Cash Flow & Supplier Payable Aging')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'Cash Flow Classification & Accounts Payable Aging')
@section('content')
<section class="panel product-catalog">
    <h2>Cash Flow &amp; Supplier Payable Aging · As of {{ \Illuminate\Support\Carbon::parse($as_of_date)->format('d-m-Y') }}</h2>
    <p>Fiscal year: <strong>{{ $fiscal_period->fiscalYearCode }}</strong> ({{ \Illuminate\Support\Carbon::parse($fiscal_period->startDate)->format('d-m-Y') }} – {{ \Illuminate\Support\Carbon::parse($fiscal_period->endDate)->format('d-m-Y') }})</p>
    <p>Combined cash/bank inflow: <strong>{{ $cash_flow['inflow_bdt'] }} BDT</strong> · Outflow: <strong>{{ $cash_flow['outflow_bdt'] }} BDT</strong> · Net cash change: <strong>{{ $cash_flow['net_cash_change_bdt'] }} BDT</strong> · Internal cash/bank transfers excluded: {{ $cash_flow['internal_transfer_count'] }}</p>

    <div class="catalog-table-scroll" role="region" aria-label="Cash flow by category" tabindex="0">
        <table>
            <caption>Cash Flow by Category (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Category</th>
                    <th scope="col">Entries</th>
                    <th scope="col">Inflow (BDT)</th>
                    <th scope="col">Outflow (BDT)</th>
                    <th scope="col">Net flow (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @foreach(['operating' => 'Operating', 'investing' => 'Investing', 'financing' => 'Financing', 'pending' => 'Pending / Unclassified'] as $key => $label)
                    @php($row = $cash_flow['categories'][$key])
                    <tr>
                        <th scope="row">{{ $label }}</th>
                        <td>{{ $row['entry_count'] }}</td>
                        <td>{{ $row['inflow_bdt'] }}</td>
                        <td>{{ $row['outflow_bdt'] }}</td>
                        <td>{{ $row['net_bdt'] }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" colspan="2">Totals</th>
                    <td><strong>{{ $cash_flow['inflow_bdt'] }}</strong></td>
                    <td><strong>{{ $cash_flow['outflow_bdt'] }}</strong></td>
                    <td><strong>{{ $cash_flow['net_cash_change_bdt'] }}</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Supplier payable aging" tabindex="0">
        <table>
            <caption>Supplier Payable Aging as of {{ \Illuminate\Support\Carbon::parse($payable_aging['as_of_date'])->format('d-m-Y') }} (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Supplier</th>
                    <th scope="col">0–30 days (BDT)</th>
                    <th scope="col">31–60 days (BDT)</th>
                    <th scope="col">61–90 days (BDT)</th>
                    <th scope="col">91+ days (BDT)</th>
                    <th scope="col">Total outstanding (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($payable_aging['suppliers'] as $supplierRow)
                    <tr>
                        <th scope="row">
                            @if(\Illuminate\Support\Facades\Route::has('accounting.suppliers.statement'))
                                <a href="{{ route('accounting.suppliers.statement', ['supplier' => $supplierRow['supplier_id']], false) }}">Supplier #{{ $supplierRow['supplier_id'] }}</a>
                            @else
                                Supplier #{{ $supplierRow['supplier_id'] }}
                            @endif
                        </th>
                        <td>{{ $supplierRow['0_30_bdt'] }}</td>
                        <td>{{ $supplierRow['31_60_bdt'] }}</td>
                        <td>{{ $supplierRow['61_90_bdt'] }}</td>
                        <td>{{ $supplierRow['91_plus_bdt'] }}</td>
                        <td>{{ $supplierRow['total_outstanding_bdt'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6">No open supplier payables as of {{ \Illuminate\Support\Carbon::parse($payable_aging['as_of_date'])->format('d-m-Y') }}.</td></tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row">Totals</th>
                    <td><strong>{{ $payable_aging['buckets']['0_30_bdt'] }}</strong></td>
                    <td><strong>{{ $payable_aging['buckets']['31_60_bdt'] }}</strong></td>
                    <td><strong>{{ $payable_aging['buckets']['61_90_bdt'] }}</strong></td>
                    <td><strong>{{ $payable_aging['buckets']['91_plus_bdt'] }}</strong></td>
                    <td><strong>{{ $payable_aging['total_outstanding_bdt'] }}</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>
@endsection
