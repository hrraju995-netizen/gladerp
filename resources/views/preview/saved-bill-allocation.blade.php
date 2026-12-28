@extends('layouts.preview')
@section('title', 'Saved supplier bill quantities')
@section('description', 'Quantities recorded for this allocation.')
@section('workspace-mode', 'Purchase')
@section('workspace-footer', 'Supplier bill quantity allocation')
@section('content')
<section class="panel product-catalog">
    <h2>Allocation <code>{{ $allocation['allocation_key'] }}</code></h2>
    <p>Allocation saved at {{ $allocation['recorded_at'] }}</p>
    <p>Supplier {{ $allocation['supplier_id'] }} · Warehouse {{ $allocation['warehouse_id'] }}</p>
    <p>Goods Receipt <code>{{ $allocation['receipt_key'] }}</code> · Purchase Order <code>{{ $allocation['order_key'] }}</code></p>
    <div class="catalog-table-scroll" role="region" aria-label="Saved allocation lines" tabindex="0">
        <table>
            <caption>Line amounts show quantity × unit price before rounding, discounts and tax.</caption>
            <thead><tr><th scope="col">Product ID</th><th scope="col">Order line</th><th scope="col">Allocated quantity</th><th scope="col">Unit price (BDT)</th><th scope="col">Unrounded amount (BDT)</th></tr></thead>
            <tbody>
                @foreach($allocation['lines'] as $line)
                    <tr>
                        <th scope="row">{{ $line['product_id'] }}</th>
                        <td><code>{{ $line['order_line_key'] }}</code></td>
                        <td>{{ $line['quantity'] }}</td>
                        <td>{{ $line['unit_price_bdt'] ?? 'Not recorded' }}</td>
                        <td>{{ $line['unrounded_amount_bdt'] ?? 'Price unavailable' }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" colspan="4">Unrounded subtotal (BDT)</th>
                    <td>{{ $allocation['unrounded_subtotal_bdt'] ?? 'Incomplete — unit price missing on one or more lines' }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
    <a href="{{ route('trade.fulfilment-drafts.bill-workspace', ['kind' => 'purchase', 'order' => $allocation['order_key'], 'draft' => $allocation['receipt_key']], false) }}">Return to receipt quantities</a>
</section>
@endsection
