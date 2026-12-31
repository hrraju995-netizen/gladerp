@extends('layouts.preview')
@section('title', 'Sales Order delivery balances')
@section('description', 'Ordered quantities less final Delivery stock issues.')
@section('workspace-mode', 'Sales')
@section('workspace-footer', 'Sales Order delivery history')
@section('content')
<section class="panel product-catalog">
    <h2>Order <code>{{ $order->orderKey }}</code></h2>
    <p>Warehouse {{ $order->warehouseId }} · Order version {{ $order->workflow->version }}</p>
    @if(session('delivery_status'))
        <p role="status">{{ session('delivery_status') }}</p>
    @endif
    @if(isset($errors) && $errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    @foreach($deliveries ?? [] as $key => $correction)
        @if($correction)
            <p>Delivery <code>{{ $key }}</code> reversed in journal #{{ $correction }}</p>
        @elseif(\Illuminate\Support\Facades\Route::has('sales.deliveries.reverse'))
            @can('sales.fulfilments.post')
                @can('accounting.journals.reverse')
                    <details>
                        <summary>Reverse delivery <code>{{ $key }}</code></summary>
                        <p>Restore all issued stock and reverse the original cost of goods sold. Resolve linked invoices and returns first.</p>
                        <form method="post" action="{{ route('sales.deliveries.reverse', [$order->orderKey, $key]) }}">
                            @csrf
                            <input type="hidden" name="reversal_key" value="{{ session('delivery_retry.delivery') === $key ? session('delivery_retry.key') : \Illuminate\Support\Str::uuid() }}">
                            <label>Reason <input name="reason" required maxlength="1000"></label>
                            <button type="submit">Confirm full reversal</button>
                        </form>
                    </details>
                @endcan
            @endcan
        @endif
    @endforeach
    @if($comparison)
        <p>Saved Delivery draft <code>{{ $comparison['key'] }}</code> · Version {{ $comparison['version'] }}</p>
        @php($excessLines = array_filter($comparison['lines'], static fn (array $line): bool => $line['exceeds']))
        <h3>Draft quantity review</h3>
        @if($excessLines)
            <p>Order lines above the remaining quantity ({{ count($excessLines) }})</p>
            <ul>
                @foreach($excessLines as $lineKey => $line)
                    <li><a href="#order-line-{{ $lineKey }}">{{ $lineKey }}</a> · Excess {{ $line['difference'] }}</li>
                @endforeach
            </ul>
        @else
            <p>Every draft line is within its remaining Order quantity.</p>
        @endif
        @isset($stock)
            @php($shortages = array_filter($stock, static fn (array $product): bool => $product['shortage'] !== '0.000000'))
            @if($shortages)
                <p>Products with a warehouse shortage ({{ count($shortages) }})</p>
                <ul>
                    @foreach($shortages as $product)
                        <li><a href="#stock-product-{{ $product['product_id'] }}">Product {{ $product['product_id'] }}</a> · Short by {{ $product['shortage'] }}</li>
                    @endforeach
                </ul>
            @else
                <p>The current ledger balance covers each product quantity in this draft.</p>
            @endif
        @endisset
    @endif
    <div class="catalog-table-scroll" role="region" aria-label="Delivery balances" tabindex="0">
        <table>
            <caption>Order quantities by line. Stock availability and release approval are checked separately.</caption>
            <thead><tr><th scope="col">Product ID</th><th scope="col">Order line</th><th scope="col">Ordered</th><th scope="col">Delivered</th><th scope="col">Remaining</th>
                @if(session('delivery_status'))
        <p role="status">{{ session('delivery_status') }}</p>
    @endif
    @if(isset($errors) && $errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    @foreach($deliveries ?? [] as $key => $correction)
        @if($correction)
            <p>Delivery <code>{{ $key }}</code> reversed in journal #{{ $correction }}</p>
        @elseif(\Illuminate\Support\Facades\Route::has('sales.deliveries.reverse'))
            @can('sales.fulfilments.post')
                @can('accounting.journals.reverse')
                    <details>
                        <summary>Reverse delivery <code>{{ $key }}</code></summary>
                        <p>Restore all issued stock and reverse the original cost of goods sold. Resolve linked invoices and returns first.</p>
                        <form method="post" action="{{ route('sales.deliveries.reverse', [$order->orderKey, $key]) }}">
                            @csrf
                            <input type="hidden" name="reversal_key" value="{{ session('delivery_retry.delivery') === $key ? session('delivery_retry.key') : \Illuminate\Support\Str::uuid() }}">
                            <label>Reason <input name="reason" required maxlength="1000"></label>
                            <button type="submit">Confirm full reversal</button>
                        </form>
                    </details>
                @endcan
            @endcan
        @endif
    @endforeach
    @if($comparison)<th scope="col">Draft quantity</th><th scope="col">Quantity check</th>@endif
            </tr></thead>
            <tbody>
                @foreach($order->lines as $line)
                    <tr id="order-line-{{ $line['line_key'] }}"><th scope="row">{{ $line['product_id'] }}</th><td>{{ $line['line_key'] }}</td>
                        <td>{{ $balances[$line['line_key']]['ordered'] }}</td>
                        <td>{{ $balances[$line['line_key']]['delivered'] }}</td>
                        <td>{{ $balances[$line['line_key']]['remaining'] }}</td>
                        @if(session('delivery_status'))
        <p role="status">{{ session('delivery_status') }}</p>
    @endif
    @if(isset($errors) && $errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    @foreach($deliveries ?? [] as $key => $correction)
        @if($correction)
            <p>Delivery <code>{{ $key }}</code> reversed in journal #{{ $correction }}</p>
        @elseif(\Illuminate\Support\Facades\Route::has('sales.deliveries.reverse'))
            @can('sales.fulfilments.post')
                @can('accounting.journals.reverse')
                    <details>
                        <summary>Reverse delivery <code>{{ $key }}</code></summary>
                        <p>Restore all issued stock and reverse the original cost of goods sold. Resolve linked invoices and returns first.</p>
                        <form method="post" action="{{ route('sales.deliveries.reverse', [$order->orderKey, $key]) }}">
                            @csrf
                            <input type="hidden" name="reversal_key" value="{{ session('delivery_retry.delivery') === $key ? session('delivery_retry.key') : \Illuminate\Support\Str::uuid() }}">
                            <label>Reason <input name="reason" required maxlength="1000"></label>
                            <button type="submit">Confirm full reversal</button>
                        </form>
                    </details>
                @endcan
            @endcan
        @endif
    @endforeach
    @if($comparison)
                            @isset($comparison['lines'][$line['line_key']])
                                @php($check = $comparison['lines'][$line['line_key']])
                                <td>{{ $check['requested'] }}</td>
                                <td>{{ $check['exceeds'] ? 'Exceeds remaining by' : 'Would leave' }} {{ $check['difference'] }}</td>
                            @else
                                <td>—</td><td>Outside this draft</td>
                            @endisset
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if(isset($stock))
        <h3>Warehouse stock for this draft</h3>
        <div class="catalog-table-scroll" role="region" aria-label="Draft stock comparison" tabindex="0">
            <table>
                <caption>Current ledger balance compared with all draft lines for each product. Stock may change before release.</caption>
                <thead><tr><th scope="col">Product ID</th><th scope="col">Requested</th><th scope="col">On hand</th><th scope="col">Shortage</th></tr></thead>
                <tbody>
                    @foreach($stock as $product)
                        <tr id="stock-product-{{ $product['product_id'] }}"><th scope="row">{{ $product['product_id'] }}</th><td>{{ $product['requested'] }}</td>
                            <td>{{ $product['on_hand'] }}</td><td>{{ $product['shortage'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <a href="{{ route('trade.fulfilment-drafts.workspace', ['kind' => 'sales', 'order' => $order->orderKey], false) }}">Return to Delivery drafts</a>
</section>
@endsection
