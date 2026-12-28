@extends('layouts.preview')
@section('title', 'My Supplier Bills')
@section('workspace-mode', 'Purchase')
@section('content')
<section class="panel product-catalog">
    @php($scope = ['kind' => 'purchase', 'order' => $order->orderKey])
    @php($pageScope = [...$scope, 'invoice_number' => $invoice_number])
    <h2>Purchase Order <code>{{ $order->orderKey }}</code></h2>
    <p>Supplier {{ $order->partyId }} · Warehouse {{ $order->warehouseId }}</p>
    <form method="get" action="{{ route('trade.fulfilment-drafts.bill-draft-list', $scope, false) }}">
        <label for="bill-invoice-number">Exact supplier invoice number</label>
        <input id="bill-invoice-number" type="text" name="invoice_number" maxlength="255" value="{{ $invoice_number }}">
        <button type="submit">Find bills</button>
        @if($invoice_number !== null && $invoice_number !== '')
            <a href="{{ route('trade.fulfilment-drafts.bill-draft-list', $scope, false) }}">Clear search</a>
        @endif
    </form>
    @if($rows->isEmpty())
        @if($page === 1 && $invoice_number !== null && $invoice_number !== '')
            <p>No saved bill matches this invoice number for this Order.</p>
        @else
            <p>{{ $page === 1 ? 'You have no saved bills for this Order.' : 'No bills on this page.' }}</p>
        @endif
    @else
        <div class="catalog-table-scroll" role="region" aria-label="Saved Supplier Bills" tabindex="0">
            <table>
                <thead><tr><th scope="col">Supplier invoice</th><th scope="col">Invoice date</th><th scope="col">Saved at</th><th scope="col">Internal bill key</th><th scope="col">Review status</th></tr></thead>
                <tbody>
                    @foreach($rows as $row)
                        <tr>
                            <th scope="row"><a href="{{ route('trade.fulfilment-drafts.bill-draft-saved', [...$pageScope, 'page' => $page, 'bill_key' => $row->bill_key], false) }}">{{ $row->invoice_number ?? $row->bill_key }}</a>
                                @if($row->invoice_number === null)<span>Awaiting invoice reference</span>@endif
                            </th>
                            <td>{{ $row->invoice_date ? \Illuminate\Support\Carbon::parse($row->invoice_date)->format('d-m-Y') : '—' }}</td>
                            <td>{{ $row->recorded_at }}</td>
                            <td>{{ $row->bill_key }}</td>
                            <td>{{ ucfirst($row->state) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <nav aria-label="Supplier Bill pages">
        @if($page > 1)<a href="{{ route('trade.fulfilment-drafts.bill-draft-list', [...$pageScope, 'page' => $page - 1], false) }}">Previous page</a>@endif
        <span>Page {{ $page }}</span>
        @if($has_more)<a href="{{ route('trade.fulfilment-drafts.bill-draft-list', [...$pageScope, 'page' => $page + 1], false) }}">Next page</a>@endif
    </nav>
    <p><a href="{{ route('trade.fulfilment-drafts.bill-selection', $scope, false) }}">Return to receipt selection</a></p>
</section>
@endsection
