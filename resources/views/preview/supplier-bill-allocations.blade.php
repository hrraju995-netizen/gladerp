@extends('layouts.preview')
@section('title', 'My saved allocations')
@section('description', 'Open the quantities you saved against this Goods Receipt.')
@section('workspace-mode', 'Purchase')
@section('workspace-footer', 'Supplier bill quantity allocation')
@section('content')
<section class="panel product-catalog">
    <h2>Goods Receipt <code>{{ $scope['draft'] }}</code></h2>
    <p><a href="{{ route('trade.fulfilment-drafts.bill-selection', ['kind' => 'purchase', 'order' => $scope['order']], false) }}">Select allocations for a Supplier Bill</a></p>
    <form method="get" action="{{ route('trade.fulfilment-drafts.bill-list', $scope, false) }}">
        <label><input type="checkbox" name="missing_price" value="1" @checked($priceFilter)> Only allocations missing a unit price</label>
        <button type="submit">Apply filter</button>
    </form>
    @if($listing['data'])
        <div class="catalog-table-scroll" role="region" aria-label="Saved allocations" tabindex="0">
            <table>
                <thead><tr><th scope="col">Saved at</th><th scope="col">Allocation key</th><th scope="col">Lines</th><th scope="col">Lines missing a unit price</th></tr></thead>
                <tbody>
                    @foreach($listing['data'] as $allocation)
                        <tr>
                            <td>{{ $allocation->recorded_at }}</td>
                            <td><a href="{{ route('trade.fulfilment-drafts.bill-saved', [...$scope, 'allocation_key' => $allocation->allocation_key], false) }}">{{ $allocation->allocation_key }}</a></td>
                            <td>{{ $allocation->line_count }}</td>
                            <td>{{ $allocation->unpriced_count }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p>{{ $listing['page'] > 1 ? 'No allocations on this page.' : ($priceFilter ? 'No saved allocations match this filter.' : 'You have no saved allocations for this receipt.') }}</p>
    @endif
    <nav aria-label="Allocation pages">
        @if($listing['page'] > 1)
            <a href="{{ route('trade.fulfilment-drafts.bill-list', [...$scope, ...$priceFilter, 'page' => $listing['page'] - 1], false) }}">Previous page</a>
        @endif
        <span>Page {{ $listing['page'] }}</span>
        @if($listing['has_more'])
            <a href="{{ route('trade.fulfilment-drafts.bill-list', [...$scope, ...$priceFilter, 'page' => $listing['page'] + 1], false) }}">Next page</a>
        @endif
    </nav>
    <p><a href="{{ route('trade.fulfilment-drafts.bill-workspace', $scope, false) }}">Return to receipt quantities</a></p>
</section>
@endsection
