@extends('layouts.preview')
@section('title', 'Cash & Bank Book')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'Cash & Bank Liquidity Ledger')
@section('content')
<section class="panel product-catalog">
    <h2>Cash &amp; Bank Book · {{ \Illuminate\Support\Carbon::parse($from_date)->format('d-m-Y') }} to {{ \Illuminate\Support\Carbon::parse($to_date)->format('d-m-Y') }}</h2>
    <p>
        Opening: <strong>{{ $opening_bdt }} BDT</strong> ·
        External inflow: <strong>{{ $external_inflow_bdt }} BDT</strong> ·
        External outflow: <strong>{{ $external_outflow_bdt }} BDT</strong> ·
        Internal transfers: <strong>{{ $internal_transfer_count }}</strong> ·
        Closing: <strong>{{ $closing_bdt }} BDT</strong>
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Per-account cash and bank balances" tabindex="0">
        <table>
            <caption>Per-account liquidity summary (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Account</th>
                    <th scope="col">Opening (BDT)</th>
                    <th scope="col">Receipts / Debit (BDT)</th>
                    <th scope="col">Payments / Credit (BDT)</th>
                    <th scope="col">Closing (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($accounts as $account)
                    <tr>
                        <th scope="row">{{ $account['code'] }} — {{ $account['name'] }}</th>
                        <td>{{ $account['opening_bdt'] }}</td>
                        <td>{{ $account['receipts_bdt'] }}</td>
                        <td>{{ $account['payments_bdt'] }}</td>
                        <td><strong>{{ $account['closing_bdt'] }}</strong></td>
                    </tr>
                @empty
                    <tr><td colspan="5">No designated cash or bank asset accounts.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Chronological cash and bank movements" tabindex="0">
        <table>
            <caption>Cash &amp; Bank movements with internal transfer reconciliation (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Date</th>
                    <th scope="col">Journal Entry</th>
                    <th scope="col">Source Document</th>
                    <th scope="col">Classification</th>
                    <th scope="col">Account Legs</th>
                    <th scope="col">Net Liquidity Change (BDT)</th>
                    <th scope="col">Running Combined (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($movements as $movement)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($movement['posting_date'])->format('d-m-Y') }}</td>
                        <th scope="row">#{{ $movement['entry_id'] }} · <code>{{ $movement['entry_key'] }}</code></th>
                        <td>{{ $movement['source_type'] }} · <code>{{ $movement['source_id'] }}</code></td>
                        <td>{{ $movement['is_internal_transfer'] ? 'Internal transfer' : ucfirst($movement['kind']) }}</td>
                        <td>
                            @foreach($movement['account_movements'] as $leg)
                                <div>{{ $leg['account_code'] }}: Dr {{ $leg['debit_bdt'] }} / Cr {{ $leg['credit_bdt'] }}</div>
                            @endforeach
                        </td>
                        <td>{{ $movement['net_combined_change_bdt'] }}</td>
                        <td><strong>{{ $movement['running_combined_bdt'] }}</strong></td>
                    </tr>
                @empty
                    <tr><td colspan="7">No cash or bank movements in this date range.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
