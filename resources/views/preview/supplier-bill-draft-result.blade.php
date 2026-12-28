@extends('layouts.preview')
@section('title', 'Supplier Bill draft')
@section('workspace-mode', 'Purchase')
@section('content')
<section class="panel product-catalog">
    <h2>{{ $result === null ? 'Save unconfirmed' : ($result['replayed'] ? 'Previously saved draft confirmed' : 'Draft saved') }}</h2>
    <p>Internal bill key <code>{{ $billKey }}</code></p>
    <p><a href="{{ route('trade.fulfilment-drafts.bill-draft-saved', ['kind' => 'purchase', 'order' => $orderKey, 'bill_key' => $billKey], false) }}">Look up this saved draft</a></p>
    @if($result === null)
        <p>Keep this key. Retry the reviewed selection to confirm the original request.</p>
        <form method="post" action="{{ route('trade.fulfilment-drafts.bill-draft-store', ['kind' => 'purchase', 'order' => $orderKey], false) }}">
            @csrf
            <input type="hidden" name="review_token" value="{{ $reviewToken }}">
            <button type="submit">Retry original save</button>
        </form>
    @else
        <p>Receipt allocations included: {{ count($result['allocation_keys']) }}</p>
        <a href="{{ route('trade.fulfilment-drafts.bill-selection', ['kind' => 'purchase', 'order' => $orderKey], false) }}">Return to receipt selection</a>
    @endif
</section>
@endsection
