@extends('layouts.preview')
@section('title', 'Supplier Bill review')
@section('workspace-mode', 'Purchase')
@section('content')
<section class="panel product-catalog">
    <h2>Bill {{ $state }}</h2>
    <p>Internal bill key <code>{{ $billKey }}</code></p>
    @if($state === 'submitted')
        <p>Share this link with the assigned independent approver.</p>
        <a href="{{ route('trade.fulfilment-drafts.bill-review', ['kind' => 'purchase', 'order' => $orderKey, 'bill' => $billKey, 'action' => 'approve'], false) }}">Approval review</a>
    @elseif($state === 'approved')
        @isset($correctedPayable)
            <p>Corrected payable activated · {{ $correctedPayable }} BDT. Ledger posting is pending.</p>
        @else
            <p>Document review is complete. Supplier payable and ledger posting are pending.</p>
        @endisset
    @endif
</section>
@endsection
