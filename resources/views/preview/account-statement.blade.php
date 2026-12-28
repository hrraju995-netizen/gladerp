@extends('layouts.preview')
@section('title', 'Account Statement')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'General Ledger Account Statement')
@section('content')
<section class="panel product-catalog">
    <h2>Account Statement · {{ $code }} — {{ $name }}</h2>
    <p>Classification: {{ ucfirst($classification) }} · Debit movement: <strong>{{ $debit_movement_bdt }} BDT</strong> · Credit movement: <strong>{{ $credit_movement_bdt }} BDT</strong> · Closing balance ({{ $closing_side }}): <strong>{{ $closing_balance_bdt }} BDT</strong></p>
    @if(\Illuminate\Support\Facades\Route::has('accounting.statements'))
        <p><a href="{{ route('accounting.statements', [], false) }}">Back to Trial Balance &amp; Financial Statements</a></p>
    @endif

    <div class="catalog-table-scroll" role="region" aria-label="Account ledger movements" tabindex="0">
        <table>
            <caption>Posted General Ledger lines for {{ $code }} (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Journal entry</th>
                    <th scope="col">Posting date</th>
                    <th scope="col">Type</th>
                    <th scope="col">Source document</th>
                    <th scope="col">Bill / Invoice reference</th>
                    <th scope="col">Party</th>
                    <th scope="col">Debit (BDT)</th>
                    <th scope="col">Credit (BDT)</th>
                    <th scope="col">Running balance (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($lines as $line)
                    <tr>
                        <th scope="row">#{{ $line['entry_id'] }} · <code>{{ $line['entry_key'] }}</code></th>
                        <td>{{ \Illuminate\Support\Carbon::parse($line['posting_date'])->format('d-m-Y') }}</td>
                        <td>
                            {{ ucfirst($line['kind']) }}
                            @if($line['reverses_entry_id'] !== null)
                                (reverses #{{ $line['reverses_entry_id'] }})
                            @endif
                        </td>
                        <td>{{ $line['source_type'] }} · <code>{{ $line['source_id'] }}</code></td>
                        <td>
                            @if(($line['bill_key'] ?? null) !== null)
                                <code>{{ $line['bill_key'] }}</code>
                            @elseif(($line['invoice_key'] ?? null) !== null)
                                <code>{{ $line['invoice_key'] }}</code>
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            @if(($line['supplier_id'] ?? null) !== null && \Illuminate\Support\Facades\Route::has('accounting.suppliers.statement'))
                                <a href="{{ route('accounting.suppliers.statement', ['supplier' => $line['supplier_id']], false) }}">Supplier #{{ $line['supplier_id'] }}</a>
                            @elseif(($line['supplier_id'] ?? null) !== null)
                                Supplier #{{ $line['supplier_id'] }}
                            @elseif(($line['customer_id'] ?? null) !== null && \Illuminate\Support\Facades\Route::has('accounting.customers.statement'))
                                <a href="{{ route('accounting.customers.statement', ['customer' => $line['customer_id']], false) }}">Customer #{{ $line['customer_id'] }}</a>
                            @elseif(($line['customer_id'] ?? null) !== null)
                                Customer #{{ $line['customer_id'] }}
                            @else
                                —
                            @endif
                        </td>
                        <td>{{ $line['debit_bdt'] }}</td>
                        <td>{{ $line['credit_bdt'] }}</td>
                        <td>{{ $line['balance_bdt'] }} ({{ $line['balance_side'] }})</td>
                    </tr>
                @empty
                    <tr><td colspan="9">No posted General Ledger lines recorded for this account.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
