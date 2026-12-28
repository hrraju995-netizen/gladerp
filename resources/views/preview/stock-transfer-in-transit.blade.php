@extends('layouts.preview')
@section('title', 'In-Transit Stock Transfers')
@section('workspace-mode', 'Inventory')
@section('workspace-footer', 'Two-Stage Warehouse Transfers')
@section('content')
<section class="panel product-catalog">
    <h2>In-Transit Stock Transfers · {{ $warehouse->code }} — {{ $warehouse->name }}</h2>
    <p>
        Total dispatches: <strong>{{ $total_dispatches }}</strong> ·
        In-transit: <strong>{{ $open_in_transit_count }}</strong> ·
        Partially received: <strong>{{ $partially_received_count }}</strong> ·
        Fully received: <strong>{{ $fully_received_count }}</strong>
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Two-stage transfer conservation report" tabindex="0">
        <table>
            <caption>Dispatched, received and remaining in-transit quantities per transfer line</caption>
            <thead>
                <tr>
                    <th scope="col">Dispatch Entry</th>
                    <th scope="col">Transfer Document</th>
                    <th scope="col">Source → Destination</th>
                    <th scope="col">Product</th>
                    <th scope="col">Dispatched</th>
                    <th scope="col">Received</th>
                    <th scope="col">In-Transit</th>
                    <th scope="col">Status</th>
                    <th scope="col">Receipt References</th>
                </tr>
            </thead>
            <tbody>
                @forelse($transfers as $transfer)
                    <tr>
                        <th scope="row">#{{ $transfer['dispatch_entry_id'] }}</th>
                        <td><code>{{ $transfer['transfer_key'] }}</code></td>
                        <td>{{ $transfer['source_warehouse_code'] }} → {{ $transfer['destination_warehouse_code'] }}</td>
                        <td>{{ $transfer['product_code'] }} — {{ $transfer['product_name'] }} ({{ $transfer['unit'] }})</td>
                        <td>{{ $transfer['dispatched_quantity'] }}</td>
                        <td>{{ $transfer['received_quantity'] }}</td>
                        <td><strong>{{ $transfer['in_transit_quantity'] }}</strong></td>
                        <td>{{ $transfer['status'] }}</td>
                        <td>
                            @forelse($transfer['receipt_entries'] as $receiptEntry)
                                <div>#{{ $receiptEntry['entry_id'] }} · <code>{{ $receiptEntry['receipt_key'] }}</code> ({{ $receiptEntry['quantity'] }})</div>
                            @empty
                                <span>None</span>
                            @endforelse
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9">No two-stage stock transfers recorded for this warehouse.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="section-note">Any transit loss or discrepancy adjustment requires separate Q23 accounting/operations approval and is never automatically written off.</p>
</section>
@endsection
