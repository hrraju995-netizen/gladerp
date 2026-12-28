@extends('layouts.preview')
@section('title', $order_kind === 'purchase' ? 'Purchase Return Summary' : 'Sales Return Summary')
@section('workspace-mode', $order_kind === 'purchase' ? 'Purchase' : 'Sales')
@section('workspace-footer', $order_kind === 'purchase' ? 'Purchase Returns Reconciliation' : 'Sales Returns Reconciliation')
@section('content')
<section class="panel product-catalog">
    <h2>{{ $order_kind === 'purchase' ? 'Purchase Return Summary' : 'Sales Return Summary' }} · {{ $warehouse->code }} — {{ $warehouse->name }}</h2>
    <p>
        {{ $order_kind === 'purchase' ? 'Supplier' : 'Customer' }}: <strong>{{ $party->code }} — {{ $party->name }}</strong> ·
        Order: <code>{{ $order_key }}</code> ·
        {{ $order_kind === 'purchase' ? 'Goods Receipt' : 'Sales Delivery' }}: <code>{{ $fulfilment_key }}</code>
    </p>
    <p>
        Fulfilled lines: <strong>{{ $total_lines }}</strong> ·
        Lines with returns: <strong>{{ $returned_lines_count }}</strong> ·
        Fully returned lines: <strong>{{ $fully_returned_lines_count }}</strong> ·
        Posted return entries: <strong>{{ $total_return_entries }}</strong>
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Fulfilment return reconciliation" tabindex="0">
        <table>
            <caption>Fulfilled, returned and net quantities per order line</caption>
            <thead>
                <tr>
                    <th scope="col">Product</th>
                    <th scope="col">Order Line</th>
                    <th scope="col">Fulfilled</th>
                    <th scope="col">Returned</th>
                    <th scope="col">Net</th>
                    <th scope="col">Status</th>
                    <th scope="col">Posted Return Ledger Entries</th>
                </tr>
            </thead>
            <tbody>
                @forelse($lines as $line)
                    <tr>
                        <th scope="row">{{ $line['product_code'] }} — {{ $line['product_name'] }} ({{ $line['unit'] }})</th>
                        <td><code>{{ $line['order_line_key'] }}</code></td>
                        <td>{{ $line['fulfilled_quantity'] }}</td>
                        <td>{{ $line['returned_quantity'] }}</td>
                        <td><strong>{{ $line['net_quantity'] }}</strong></td>
                        <td>{{ $line['status'] }}</td>
                        <td>
                            @forelse($line['return_entries'] as $entry)
                                <div>#{{ $entry['entry_id'] }} · <code>{{ $entry['return_key'] }}</code> ({{ $entry['quantity'] }})</div>
                            @empty
                                <span>None</span>
                            @endforelse
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7">No fulfilled lines found for this document.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="section-note">Financial debit/credit notes, price/tax reversals, and cash/bank refunds are deferred until Q21 accounting rules are explicitly approved.</p>
</section>
@endsection
