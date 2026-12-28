@extends('layouts.preview')
@section('title', 'Supplier bill quantities')
@section('description', 'Select the quantities to allocate from this posted Goods Receipt.')
@section('workspace-mode', 'Purchase')
@section('workspace-footer', 'Supplier bill quantity allocation')
@section('content')
<section class="panel product-catalog" data-bill-allocation
    data-endpoint="{{ route('trade.fulfilment-drafts.bill-store', ['kind' => 'purchase', 'order' => $receipt['order_key'], 'draft' => $receipt['receipt_key']], false) }}"
    data-version="{{ $receipt['receipt_version'] }}" data-csrf="{{ csrf_token() }}">
    <h2>Goods Receipt <code>{{ $receipt['receipt_key'] }}</code></h2>
    <p>Supplier {{ $receipt['supplier_id'] }} · Warehouse {{ $receipt['warehouse_id'] }} · Receipt version {{ $receipt['receipt_version'] }}</p>
    <p><a href="{{ route('trade.fulfilment-drafts.bill-list', ['kind' => 'purchase', 'order' => $receipt['order_key'], 'draft' => $receipt['receipt_key']], false) }}">Browse my saved allocations</a></p>
    <form method="get" action="{{ route('trade.fulfilment-drafts.bill-saved', ['kind' => 'purchase', 'order' => $receipt['order_key'], 'draft' => $receipt['receipt_key']], false) }}">
        <label>Your saved allocation key
            <input name="allocation_key" data-bill-lookup-key required maxlength="36" autocomplete="off" spellcheck="false">
        </label>
        <button type="submit">Open saved quantities</button>
    </form>
    <p>For each selected line, enter the quantity and the supplier invoice price in BDT per stock unit. Leave unused lines blank.</p>
    <fieldset data-bill-inputs disabled>
        <legend>Quantities for this bill</legend>
        <div class="catalog-table-scroll" role="region" aria-label="Receipt lines" tabindex="0">
            <table>
                <thead><tr><th scope="col">Product / Order line</th><th scope="col">Received</th><th scope="col">Allocated at load</th><th scope="col">Available at load</th><th scope="col">This bill</th><th scope="col">Unit price (BDT)</th><th scope="col">Unrounded line amount (BDT)</th><th scope="col" data-bill-remaining-heading hidden>Available at confirmation</th></tr></thead>
                <tbody>
                    @foreach($receipt['lines'] as $line)
                        <tr><th scope="row">{{ $line['product_id'] }} · <code>{{ $line['order_line_key'] }}</code></th>
                            <td>{{ $line['received'] }}</td><td>{{ $line['allocated'] }}</td><td>{{ $line['available'] }}</td>
                            <td>@if($line['available'] === '0.000000')
                                Fully allocated
                            @else
                                <input data-bill-line="{{ $line['order_line_key'] }}" data-available="{{ $line['available'] }}"
                                    aria-label="Bill quantity for product {{ $line['product_id'] }}, line {{ $line['order_line_key'] }}"
                                    inputmode="decimal" maxlength="25" autocomplete="off">
                            @endif</td>
                            <td>@if($line['available'] !== '0.000000')
                                <input data-bill-price aria-label="BDT unit price for product {{ $line['product_id'] }}, line {{ $line['order_line_key'] }}"
                                    inputmode="decimal" maxlength="19" autocomplete="off">
                            @endif</td>
                            <td data-bill-line-amount>—</td>
                            <td data-bill-remaining="{{ $line['order_line_key'] }}" data-received="{{ $line['received'] }}" hidden></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </fieldset>
    <p><strong>Draft subtotal before rounding, discounts and tax:</strong>
        <output data-bill-subtotal aria-live="polite">Enter a quantity and unit price to see the subtotal.</output>
    </p>
    <button type="button" data-bill-save disabled>Save quantities and prices</button>
    <p data-bill-status role="status" aria-live="polite"></p>
    <a data-bill-result-link target="_blank" rel="noopener" hidden>Check saved allocation (opens in a new tab)</a>
    <noscript>Enable JavaScript to save a quantity allocation.</noscript>
</section>
@endsection
