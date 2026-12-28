@extends('layouts.preview')
@section('title', 'Customer Receivable Aging')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'Accounts Receivable Aging')
@section('content')
<section class="panel product-catalog">
    <h2>Customer Receivable Aging · As of {{ \Illuminate\Support\Carbon::parse($as_of_date)->format('d-m-Y') }}</h2>
    <p>Fiscal year: <strong>{{ $fiscal_period->fiscalYearCode }}</strong> ({{ \Illuminate\Support\Carbon::parse($fiscal_period->startDate)->format('d-m-Y') }} – {{ \Illuminate\Support\Carbon::parse($fiscal_period->endDate)->format('d-m-Y') }})</p>
    <p>Total open receivables: <strong>{{ $receivable_aging['total_outstanding_bdt'] }} BDT</strong></p>

    <div class="catalog-table-scroll" role="region" aria-label="Customer receivable aging" tabindex="0">
        <table>
            <caption>Customer Receivable Aging as of {{ \Illuminate\Support\Carbon::parse($receivable_aging['as_of_date'])->format('d-m-Y') }} (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Customer</th>
                    <th scope="col">0–30 days (BDT)</th>
                    <th scope="col">31–60 days (BDT)</th>
                    <th scope="col">61–90 days (BDT)</th>
                    <th scope="col">91+ days (BDT)</th>
                    <th scope="col">Total outstanding (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($receivable_aging['customers'] as $customerRow)
                    <tr>
                        <th scope="row">
                            @if(\Illuminate\Support\Facades\Route::has('accounting.customers.statement'))
                                <a href="{{ route('accounting.customers.statement', ['customer' => $customerRow['customer_id']], false) }}">Customer #{{ $customerRow['customer_id'] }}</a>
                            @else
                                Customer #{{ $customerRow['customer_id'] }}
                            @endif
                        </th>
                        <td>{{ $customerRow['0_30_bdt'] }}</td>
                        <td>{{ $customerRow['31_60_bdt'] }}</td>
                        <td>{{ $customerRow['61_90_bdt'] }}</td>
                        <td>{{ $customerRow['91_plus_bdt'] }}</td>
                        <td>{{ $customerRow['total_outstanding_bdt'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6">No open customer receivables as of {{ \Illuminate\Support\Carbon::parse($receivable_aging['as_of_date'])->format('d-m-Y') }}.</td></tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row">Totals</th>
                    <td><strong>{{ $receivable_aging['buckets']['0_30_bdt'] }}</strong></td>
                    <td><strong>{{ $receivable_aging['buckets']['31_60_bdt'] }}</strong></td>
                    <td><strong>{{ $receivable_aging['buckets']['61_90_bdt'] }}</strong></td>
                    <td><strong>{{ $receivable_aging['buckets']['91_plus_bdt'] }}</strong></td>
                    <td><strong>{{ $receivable_aging['total_outstanding_bdt'] }}</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>
@endsection
