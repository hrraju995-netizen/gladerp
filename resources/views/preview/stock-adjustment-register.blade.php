@extends('layouts.preview')
@section('title', 'Stock Adjustment & Damage Register')
@section('workspace-mode', 'Inventory')
@section('workspace-footer', 'Warehouse Stock Adjustments & Damages')
@section('content')
<section class="panel product-catalog">
    <h2>Stock Adjustment &amp; Damage Register · {{ $warehouse->code }} — {{ $warehouse->name }}</h2>
    <p>
        Total posted entries: <strong>{{ $total_entries }}</strong> ·
        Damages: <strong>{{ $damage_entries_count }}</strong> ·
        Outbound adjustments: <strong>{{ $outbound_adjustment_count }}</strong> ·
        Inbound adjustments: <strong>{{ $inbound_adjustment_count }}</strong>
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Per-product adjustment and damage totals" tabindex="0">
        <table>
            <caption>Per-product cumulative damage and adjustment impact</caption>
            <thead>
                <tr>
                    <th scope="col">Product</th>
                    <th scope="col">Unit</th>
                    <th scope="col">Damage Out</th>
                    <th scope="col">Other Out</th>
                    <th scope="col">Surplus / Count In</th>
                    <th scope="col">Net Impact</th>
                </tr>
            </thead>
            <tbody>
                @forelse($products as $product)
                    <tr>
                        <th scope="row">{{ $product['product_code'] }} — {{ $product['product_name'] }}</th>
                        <td>{{ $product['unit'] }}</td>
                        <td>{{ $product['total_damage_out'] }}</td>
                        <td>{{ $product['total_other_out'] }}</td>
                        <td>{{ $product['total_in'] }}</td>
                        <td>
                            <strong>
                                @if($product['net_direction'] === 'flat')
                                    0.000000 (flat)
                                @else
                                    {{ strtoupper($product['net_direction']) }} {{ $product['net_quantity'] }}
                                @endif
                            </strong>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6">No posted stock adjustments or damages recorded for this warehouse.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Posted adjustment ledger entries" tabindex="0">
        <table>
            <caption>Posted stock adjustment &amp; damage movements</caption>
            <thead>
                <tr>
                    <th scope="col">Entry #</th>
                    <th scope="col">Adjustment Date</th>
                    <th scope="col">Kind</th>
                    <th scope="col">Document</th>
                    <th scope="col">Evidence Ref</th>
                    <th scope="col">Reason</th>
                    <th scope="col">Product</th>
                    <th scope="col">Direction</th>
                    <th scope="col">Quantity</th>
                    <th scope="col">Before</th>
                    <th scope="col">After</th>
                </tr>
            </thead>
            <tbody>
                @forelse($entries as $entry)
                    <tr>
                        <th scope="row">#{{ $entry['entry_id'] }}</th>
                        <td>{{ \Illuminate\Support\Carbon::parse($entry['adjustment_date'])->format('d-m-Y') }}</td>
                        <td>{{ $entry['adjustment_kind'] }}</td>
                        <td><code>{{ $entry['adjustment_key'] }}</code></td>
                        <td>{{ $entry['evidence_reference'] }}</td>
                        <td>{{ $entry['reason'] }}</td>
                        <td>{{ $entry['product_code'] }} — {{ $entry['product_name'] }} ({{ $entry['unit'] }})</td>
                        <td>{{ strtoupper($entry['direction']) }}</td>
                        <td>{{ $entry['quantity'] }}</td>
                        <td>{{ $entry['on_hand_before'] }}</td>
                        <td>{{ $entry['on_hand_after'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="11">No posted stock adjustment or damage entries for this warehouse.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="section-note">Financial write-off, valuation and GL expense postings for damages or stock variances require separate Q19/Q20/Q28 accounting policy approval.</p>
</section>
@endsection
