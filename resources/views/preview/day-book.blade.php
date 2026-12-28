@extends('layouts.preview')
@section('title', 'Day Book')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'General Ledger Day Book')
@section('content')
<section class="panel product-catalog">
    <h2>General Ledger Day Book · {{ \Illuminate\Support\Carbon::parse($from_date)->format('d-m-Y') }} to {{ \Illuminate\Support\Carbon::parse($to_date)->format('d-m-Y') }}</h2>
    <p>
        Posted entries: <strong>{{ $entry_count }}</strong> ·
        Reversals: <strong>{{ $reversal_count }}</strong> ·
        Total Debit: <strong>{{ $total_debit_bdt }} BDT</strong> ·
        Total Credit: <strong>{{ $total_credit_bdt }} BDT</strong> ·
        Difference: <strong>{{ $difference_bdt }} BDT</strong>
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Chronological journal entries" tabindex="0">
        <table>
            <caption>Posted General Ledger entries in chronological order (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Date</th>
                    <th scope="col">Journal Entry</th>
                    <th scope="col">Type</th>
                    <th scope="col">Source Document</th>
                    <th scope="col">Line</th>
                    <th scope="col">Account</th>
                    <th scope="col">Debit (BDT)</th>
                    <th scope="col">Credit (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($entries as $entry)
                    @foreach($entry['lines'] as $line)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($entry['posting_date'])->format('d-m-Y') }}</td>
                            <th scope="row">#{{ $entry['entry_id'] }} · <code>{{ $entry['entry_key'] }}</code></th>
                            <td>
                                {{ ucfirst($entry['kind']) }}
                                @if($entry['reverses_entry_id'] !== null)
                                    (reverses #{{ $entry['reverses_entry_id'] }})
                                @endif
                            </td>
                            <td>{{ $entry['source_type'] }} · <code>{{ $entry['source_id'] }}</code></td>
                            <td>#{{ $line['line_number'] }}</td>
                            <td>{{ $line['account_code'] }} — {{ $line['account_name'] }}</td>
                            <td>{{ $line['debit_bdt'] }}</td>
                            <td>{{ $line['credit_bdt'] }}</td>
                        </tr>
                    @endforeach
                @empty
                    <tr><td colspan="8">No posted General Ledger entries in this date range.</td></tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" colspan="6">Day Book Totals</th>
                    <td><strong>{{ $total_debit_bdt }}</strong></td>
                    <td><strong>{{ $total_credit_bdt }}</strong></td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>
@endsection
