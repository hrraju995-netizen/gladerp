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

    @if($order_kind === 'purchase')
        <h3>Supplier debit notes</h3>
        @forelse($debit_notes ?? [] as $note)
            <p>Return <code>{{ $note->return_key }}</code> · Debit note <code>{{ $note->entry_key }}</code> · Journal #{{ $note->id }} · Bill <code>{{ $note->bill_key }}</code> · {{ $note->amount_bdt }} BDT</p>
        @empty
            <p>No supplier debit notes recorded for this receipt.</p>
        @endforelse
    @endif
    @php($purchase = $order_kind === 'purchase')
    @php($reverseRoute = $purchase ? 'purchase.returns.reverse' : 'sales.returns.reverse')
    @if(!empty($reversals))
        <h3>Reversed returns</h3>
        @foreach($reversals as $reversal)
            <p>{{ $reversal->posting_date }} · <code>{{ $reversal->return_key }}</code> · {{ $reversal->id ? ($purchase ? 'Debit note reversal journal #' : 'COGS journal #').$reversal->id : 'Stock restored without a debit note' }} · {{ $reversal->reversal_reason }}</p>
        @endforeach
    @endif
    @if(session('return_status'))
        <p role="status">{{ session('return_status') }}</p>
    @endif
    @if(isset($errors) && $errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    @if(\Illuminate\Support\Facades\Route::has($reverseRoute))
        @can($purchase ? 'purchase.returns.post' : 'sales.returns.post')
            @can('accounting.journals.reverse')
                @foreach(collect($lines)->pluck('return_entries')->flatten(1)->pluck('return_key')->unique() as $returnKey)
                    <details>
                        <summary>Reverse {{ $order_kind }} return <code>{{ $returnKey }}</code></summary>
                        @if($purchase)
                            <p>Restore all returned stock and reverse the supplier debit note, if posted. Reverse related refunds, credit applications and later debit notes first.</p>
                        @else
                            <p>This removes all returned quantities from stock, restores COGS and reverses any customer credit note. Reverse later returns and any related refunds or credit applications first.</p>
                        @endif
                        <form method="post" action="{{ route($reverseRoute, ['return' => $returnKey]) }}">
                            @csrf
                            <input type="hidden" name="reversal_key" value="{{ session('return_retry.return') === $returnKey ? session('return_retry.key') : \Illuminate\Support\Str::uuid() }}">
                            <label>Reason for correction <input name="reason" required maxlength="1000"></label>
                            <button type="submit">Confirm full reversal</button>
                        </form>
                    </details>
                @endforeach
            @endcan
        @endcan
    @endif
</section>
@endsection
