@extends('layouts.preview')
@section('title', 'Supplier Bill receipt selection')
@section('description', 'Review saved receipt allocations for one Supplier Bill.')
@section('workspace-mode', 'Purchase')
@section('content')
<section class="panel product-catalog">
    <h2>{{ $review ? 'Review selected allocations' : 'Select receipt allocations' }}</h2>
    <p>Supplier {{ $order->partyId }} · Warehouse {{ $order->warehouseId }} · Starting Order <code>{{ $order->orderKey }}</code></p>
    @php($selectionUrl = route('trade.fulfilment-drafts.bill-selection', ['kind' => 'purchase', 'order' => $order->orderKey], false))
    @unless($review)
        <p><a href="{{ route('trade.fulfilment-drafts.bill-draft-list', ['kind' => 'purchase', 'order' => $order->orderKey], false) }}">Browse my Supplier Bills for this Order</a></p>
        <form method="get" action="{{ route('trade.fulfilment-drafts.bill-draft-saved', ['kind' => 'purchase', 'order' => $order->orderKey], false) }}">
            <label>Internal bill key <input name="bill_key" required maxlength="36" autocomplete="off" spellcheck="false"></label>
            <button type="submit">Open saved bill</button>
        </form>
    @endunless
    @if($review && ! $valid)
        <p role="alert">Selection unavailable. Choose one allocation per receipt and include the starting Order. A previously available allocation may already be in a bill.</p>
    @elseif($rows->isEmpty())
        <p>You have no available allocations for this supplier and warehouse.</p>
    @else
        @if($review)
            <p>{{ $rows->count() }} selected. No bill has been saved.</p>
        @else
            <p>Select one allocation per receipt, including at least one from the starting Order.</p>
            @error('filters.allocations')<p role="alert">Choose at least one receipt allocation to review.</p>@enderror
        @endif
        <form method="get" action="{{ $selectionUrl }}">
            <div class="catalog-table-scroll" role="region" aria-label="Receipt allocations" tabindex="0">
                <table>
                    <thead><tr><th scope="col">Allocation</th><th scope="col">Goods Receipt</th><th scope="col">Purchase Order</th><th scope="col">Saved at</th>
                        @if($review)<th scope="col">Unrounded goods amount (BDT)</th>@endif
                    </tr></thead>
                    <tbody>
                        @foreach($rows as $row)
                            <tr>
                                <th scope="row">
                                    @if($review)
                                        <a href="{{ route('trade.fulfilment-drafts.bill-saved', ['kind' => 'purchase', 'order' => $row->order_key, 'draft' => $row->receipt_key, 'allocation_key' => $row->allocation_key], false) }}">{{ $row->allocation_key }}</a>
                                    @else
                                        <label><input type="checkbox" name="allocations[]" value="{{ $row->allocation_key }}"> {{ $row->allocation_key }}</label>
                                    @endif
                                </th>
                                <td>{{ $row->receipt_key }}</td><td>{{ $row->order_key }}</td><td>{{ $row->recorded_at }}</td>
                                @if($review)<td>{{ $row->unrounded_amount_bdt ?? 'Incomplete pricing' }}</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                    @if($review)
                        <tfoot><tr><th scope="row" colspan="4">Goods subtotal before rounding, discounts and tax (BDT)</th>
                            <td>{{ $unrounded_subtotal_bdt ?? 'Incomplete pricing' }}</td></tr>
                            <tr><th scope="row" colspan="4">Rounding preview (BDT, half-up after adding all lines)</th><td>{{ $goods_subtotal_bdt ?? 'Incomplete pricing' }}</td></tr></tfoot>
                    @endif
                </table>
            </div>
            @unless($review)
                {{-- Keep this field after all checkboxes so truncated form data cannot enter review. --}}
                <input type="hidden" name="review" value="1">
                <button type="submit">Review selection</button>
            @endunless
        </form>
        @if($review && $valid)
            <form method="post" action="{{ route('trade.fulfilment-drafts.bill-draft-store', ['kind' => 'purchase', 'order' => $order->orderKey], false) }}">
                @csrf
                <input type="hidden" name="review_token" value="{{ $reviewToken }}">
                <button type="submit">Save Supplier Bill draft</button>
            </form>
        @endif
    @endif
    @if($review)<p><a href="{{ $selectionUrl }}">Choose allocations again</a></p>@endif
</section>
@endsection
