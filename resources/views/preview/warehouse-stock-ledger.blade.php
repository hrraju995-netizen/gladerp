@extends('layouts.preview')
@section('title', 'Warehouse Stock Ledger')
@section('workspace-mode', 'Inventory')
@section('workspace-footer', 'Warehouse Stock Ledger & On-Hand Summary')
@section('content')
<section class="panel product-catalog">
    <h2>Warehouse Stock Ledger · {{ $warehouse->code }} — {{ $warehouse->name }}</h2>
    <p>Total tracked products: <strong>{{ count($products) }}</strong> · Total ledger movements: <strong>{{ count($movements) }}</strong></p>

    <div class="catalog-table-scroll" role="region" aria-label="Warehouse on-hand stock summary" tabindex="0">
        <table>
            <caption>Per-product on-hand balance derived from posted stock ledger entries</caption>
            <thead>
                <tr>
                    <th scope="col">Product</th>
                    <th scope="col">Unit</th>
                    <th scope="col">Total In</th>
                    <th scope="col">Total Out</th>
                    <th scope="col">On-Hand</th>
                </tr>
            </thead>
            <tbody>
                @forelse($products as $product)
                    <tr>
                        <th scope="row">{{ $product['product_code'] }} — {{ $product['product_name'] }}</th>
                        <td>{{ $product['unit'] }}</td>
                        <td>{{ $product['total_in'] }}</td>
                        <td>{{ $product['total_out'] }}</td>
                        <td><strong>{{ $product['on_hand'] }}</strong></td>
                    </tr>
                @empty
                    <tr><td colspan="5">No posted stock movements recorded for this warehouse.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Posted stock ledger movements" tabindex="0">
        <table>
            <caption>Posted stock ledger movements (Asia/Dhaka)</caption>
            <thead>
                <tr>
                    <th scope="col">Entry #</th>
                    <th scope="col">Recorded at</th>
                    <th scope="col">Movement kind</th>
                    <th scope="col">Source document</th>
                    <th scope="col">Product</th>
                    <th scope="col">Direction</th>
                    <th scope="col">Quantity</th>
                    <th scope="col">Before</th>
                    <th scope="col">After</th>
                </tr>
            </thead>
            <tbody>
                @forelse($movements as $movement)
                    <tr>
                        <th scope="row">#{{ $movement['entry_id'] }}</th>
                        <td>{{ \Illuminate\Support\Carbon::parse($movement['recorded_at'])->timezone('Asia/Dhaka')->format('d-m-Y H:i') }}</td>
                        <td>{{ $movement['kind'] }}</td>
                        <td>{{ $movement['source_type'] }} · <code>{{ $movement['source_id'] }}</code></td>
                        <td>{{ $movement['product_code'] }} — {{ $movement['product_name'] }} ({{ $movement['unit'] }})</td>
                        <td>{{ strtoupper($movement['direction']) }}</td>
                        <td>{{ $movement['quantity'] }}</td>
                        <td>{{ $movement['on_hand_before'] }}</td>
                        <td>{{ $movement['on_hand_after'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9">No posted stock ledger movements for this warehouse.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
