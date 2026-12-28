@extends('layouts.preview')
@section('title', 'Financial Opening Balances')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'COA Cutover & Opening Trial Balance')
@section('content')
<section class="panel product-catalog">
    <h2>Financial Opening Balances · {{ $fiscal_year_code }}</h2>
    <p>
        Cutover Batches: <strong>{{ $total_batches }}</strong> ({{ $active_batches }} posted, {{ $reversed_batches }} reversed) ·
        Active Debit Total: <strong>{{ $total_debit_bdt }} BDT</strong> ·
        Active Credit Total: <strong>{{ $total_credit_bdt }} BDT</strong> ·
        Trial Balance Status: <strong>{{ $is_balanced ? 'Balanced' : 'Unbalanced' }}</strong>
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Account class opening totals" tabindex="0">
        <table>
            <caption>COA Classification Summary ({{ $fiscal_year_code }})</caption>
            <thead>
                <tr>
                    <th scope="col">Classification</th>
                    <th scope="col">Active Debit (BDT)</th>
                    <th scope="col">Active Credit (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @foreach($class_totals as $classification => $totals)
                    <tr>
                        <th scope="row">{{ ucfirst($classification) }}</th>
                        <td>{{ $totals['debit_bdt'] }}</td>
                        <td>{{ $totals['credit_bdt'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Posted financial opening balance lines" tabindex="0">
        <table>
            <caption>Posted COA Cutover Ledger Lines (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Effective Date</th>
                    <th scope="col">Opening Batch</th>
                    <th scope="col">Journal Entry</th>
                    <th scope="col">Ledger Account</th>
                    <th scope="col">Class</th>
                    <th scope="col">Side</th>
                    <th scope="col">Amount (BDT)</th>
                    <th scope="col">Cutover Note</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($lines as $line)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($line['effective_date'])->format('d-m-Y') }}</td>
                        <th scope="row"><code>{{ $line['opening_key'] }}</code></th>
                        <td>#{{ $line['journal_entry_id'] }}</td>
                        <td>{{ $line['account_code'] }} — {{ $line['account_name'] }}</td>
                        <td>{{ ucfirst($line['classification']) }}</td>
                        <td>{{ ucfirst($line['side']) }}</td>
                        <td><strong>{{ $line['amount_bdt'] }}</strong></td>
                        <td>{{ $line['note'] ?? '—' }}</td>
                        <td>{{ $line['status'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9">No posted financial opening balance lines recorded for {{ $fiscal_year_code }}.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="section-note">Financial Opening Balances require explicit balanced debit/credit totals: no balancing/suspense account or AP/AR subledger balance is silently generated (Q10/Q17/Q39). Live General Ledger posting remains disabled until OpeningBalancePostingAuthorization is explicitly bound.</p>
</section>
@endsection
