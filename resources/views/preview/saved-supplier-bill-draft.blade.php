@extends('layouts.preview')
@section('title', 'Saved Supplier Bill')
@section('workspace-mode', 'Purchase')
@section('content')
<section class="panel product-catalog">
    <h2>Supplier Bill <code>{{ $header->bill_key }}</code></h2>
    <p>Document status: {{ ucfirst($header->state) }}</p>
    @if($header->submitted_by !== null)
        <p>Submitted by user #{{ $header->submitted_by }} · {{ $header->submitted_at }}</p>
    @endif
    @if($header->approved_by !== null)
        <p>Approved by user #{{ $header->approved_by }} · {{ $header->approved_at }}</p>
    @endif
    <p>Saved at {{ $header->recorded_at }} · Supplier {{ $order->partyId }} · Warehouse {{ $order->warehouseId }}</p>
    @if($invoice)
        <p>Supplier invoice <strong>{{ $invoice->invoice_number }}</strong> · Invoice date {{ $invoice->invoice_date }}</p>
    @else
        <form method="post" action="{{ route('trade.fulfilment-drafts.bill-invoice-reference', ['kind' => 'purchase', 'order' => $order->orderKey, 'bill' => $header->bill_key], false) }}">
            @csrf
            <fieldset>
                <legend>Supplier invoice reference</legend>
                <label>Invoice number as printed <input type="text" name="invoice_number" maxlength="255" required></label>
                <label>Invoice date <input type="date" name="invoice_date" required></label>
                <p>Check both fields before saving. The recorded reference is fixed for this draft.</p>
                <button type="submit">Record invoice reference</button>
            </fieldset>
        </form>
    @endif
    <div class="catalog-table-scroll" role="region" aria-label="Included receipt allocations" tabindex="0">
        <table>
            <caption>Receipt allocations included: {{ $rows->count() }}</caption>
            <thead><tr><th scope="col">Goods Receipt</th><th scope="col">Purchase Order</th><th scope="col">Saved allocation</th><th scope="col">Unrounded goods amount (BDT)</th></tr></thead>
            <tbody>
                @foreach($rows as $row)
                    <tr><th scope="row">{{ $row->receipt_key }}</th><td>{{ $row->order_key }}</td>
                        @if(isset($receiptCorrections[$row->receipt_key]))
                            <td>Receipt reversed on {{ $receiptCorrections[$row->receipt_key] }}</td>
                        @else
                            <td><a href="{{ route('trade.fulfilment-drafts.bill-saved', ['kind' => 'purchase', 'order' => $row->order_key, 'draft' => $row->receipt_key, 'allocation_key' => $row->allocation_key], false) }}">{{ $row->allocation_key }}</a></td>
                        @endif
                        <td>{{ $row->unrounded_amount_bdt ?? 'Incomplete pricing' }}</td></tr>
                @endforeach
            </tbody>
            <tfoot><tr><th scope="row" colspan="3">Goods subtotal before rounding, discounts and tax (BDT)</th>
                <td>{{ $unrounded_subtotal_bdt ?? 'Incomplete pricing' }}</td></tr>
            </tfoot>
        </table>
    </div>
    <div class="catalog-table-scroll" role="region" aria-label="Goods subtotal and payable status" tabindex="0">
        <table>
            <caption>Goods subtotal and payable determination (BDT)</caption>
            <thead><tr><th scope="col">Goods subtotal (half-up once after adding all lines)</th><th scope="col">Payable determination</th></tr></thead>
            <tbody>
                <tr>
                    <td>{{ $goods_subtotal_bdt ?? 'Incomplete pricing' }}</td>
                    <td>
                        @if(!empty($receiptCorrections))
                            Original bill amounts are shown above. See the Supplier Statement for receipt adjustments and current outstanding amounts.
                        @elseif(isset($postingReversal))
                            Posting reversed by journal #{{ $postingReversal->id }} on {{ $postingReversal->posting_date }}. Original payable {{ $correction->netSettlementBdt }} BDT.
                        @elseif(isset($correction))
                            <strong>{{ $payable ? 'Active payable' : 'Proposed payable' }} · {{ $correction->netSettlementBdt }} BDT</strong>
                        @elseif(($payable ?? null) !== null)
                            Payable determined: <strong>{{ $payable->payable_bdt }} BDT</strong> (matches printed invoice total {{ $payable->printed_total_bdt }} BDT; no discount, VAT/tax, AIT, freight or other charges confirmed). Ledger posting is pending chart-of-accounts mapping and posting authorization.
                        @else
                            Payable not yet determined.
                        @endif
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
    @isset($correction)
        <h3>Corrected bill charges (BDT)</h3>
        @if($header->state === 'approved' && empty($receiptCorrections) && Route::has('commercial.settlements.bills.corrected'))
            @can('purchase.bills.post_itemized')
                <a href="{{ route('commercial.settlements.bills.corrected', ['bill' => $header->bill_key], false) }}">Review AP and General Ledger posting</a>
            @endcan
        @endif
        <dl>
            <dt>Discount</dt><dd>{{ $correction->discountBdt }}</dd>
            <dt>VAT / Tax</dt><dd>{{ $correction->vatTaxBdt }}</dd>
            <dt>AIT</dt><dd>{{ $correction->aitSign }} · {{ $correction->aitBdt }}</dd>
            <dt>Freight</dt><dd>{{ $correction->freightBdt }} · {{ $correction->freightTreatment }}</dd>
            <dt>Other charges</dt><dd>{{ $correction->otherChargesBdt }}</dd>
            <dt>Corrected printed total</dt><dd>{{ $correction->printedTotalBdt }} · {{ $correction->printedTotalBasis }}</dd>
        </dl>
    @endisset
    @isset($payableEvaluation)
        @if(! $payableEvaluation->isFinalized())
            <section role="alert" aria-label="Payable determination blocked">
                <p><strong>Payable is not finalized.</strong> No automatic adjustment was applied.</p>
                @if($payableEvaluation->status === \App\SupplierBillPayableStatus::TotalMismatch)
                    <p>Printed supplier invoice total ({{ $payableEvaluation->printedTotalBdt }} BDT) differs from the rounded goods subtotal ({{ $payableEvaluation->goodsSubtotalBdt }} BDT) by <strong>{{ $payableEvaluation->differenceBdt }} BDT</strong>.</p>
                @elseif($payableEvaluation->status === \App\SupplierBillPayableStatus::ChargesUnknown)
                    <p>Unconfirmed charge categories cannot be assumed zero: {{ implode(', ', $payableEvaluation->unknownCharges) }}.</p>
                @elseif($payableEvaluation->status === \App\SupplierBillPayableStatus::ChargesDeferred)
                    <p>Bills with discount, VAT/tax, AIT, freight or other charges are deferred in this stage: {{ implode(', ', $payableEvaluation->presentCharges) }}.</p>
                @elseif($payableEvaluation->status === \App\SupplierBillPayableStatus::PrintedTotalUnknown)
                    <p>Enter the supplier's printed invoice total in BDT before determining payable.</p>
                @elseif($payableEvaluation->status === \App\SupplierBillPayableStatus::LinePricingDeferred)
                    <p>Free items, zero-priced lines and incomplete unit prices are deferred in this stage.</p>
                @endif
            </section>
        @endif
    @endisset
    @if($header->state === 'approved' && ($payable ?? null) === null && $invoice && $goods_subtotal_bdt !== null)
        @can('purchase.fulfilments.determine_bill_payable')
            <form method="post" action="{{ route('trade.fulfilment-drafts.bill-payable', ['kind' => 'purchase', 'order' => $order->orderKey, 'bill' => $header->bill_key], false) }}">
                @csrf
                <fieldset>
                    <legend>Determine payable amount (first-stage bill without charges)</legend>
                    <label>Printed invoice total (BDT) <input type="text" name="printed_total_bdt" inputmode="decimal" maxlength="37" required value="{{ $payableEvaluation->printedTotalBdt ?? '' }}"></label>
                    @foreach(['discount' => 'Discount', 'vat_tax' => 'VAT / tax', 'ait' => 'AIT', 'freight' => 'Freight / rent', 'other_charges' => 'Other charges'] as $chargeKey => $chargeLabel)
                        <label>{{ $chargeLabel }}
                            <select name="charges[{{ $chargeKey }}]" required>
                                <option value="unknown">Unknown — select to confirm</option>
                                <option value="none">Confirmed none on this bill</option>
                                <option value="present">Present on this bill (deferred)</option>
                            </select>
                        </label>
                    @endforeach
                    <p>Payable determination does not post to the General Ledger.</p>
                    <button type="submit">Determine payable</button>
                </fieldset>
            </form>
        @endcan
    @endif
    <div class="catalog-table-scroll" role="region" aria-label="Billed items" tabindex="0">
        <table>
            <caption>Billed items by Goods Receipt</caption>
            <thead><tr><th scope="col">Product ID</th><th scope="col">Goods Receipt</th><th scope="col">Order line</th>
                <th scope="col">Billed quantity</th><th scope="col">Unit price (BDT)</th>
                <th scope="col">Unrounded line amount (BDT)</th></tr></thead>
            <tbody>
                @foreach($items as $item)
                    <tr><th scope="row">{{ $item->product_id }}</th><td>{{ $item->receipt_key }}</td><td>{{ $item->order_line_key }}</td>
                        <td>{{ $item->quantity }}</td><td>{{ $item->unit_price_bdt ?? 'Price missing' }}</td>
                        <td>@if($item->unit_price_bdt === null)
                                Incomplete pricing
                            @else
                                {{ \Brick\Math\BigDecimal::of($item->quantity)->multipliedBy($item->unit_price_bdt)->strippedOfTrailingZeros() }}
                            @endif</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @isset($reviewAction)
        <form method="post" action="{{ route('trade.fulfilment-drafts.bill-review', ['kind' => 'purchase', 'order' => $order->orderKey, 'bill' => $header->bill_key, 'action' => $reviewAction], false) }}">
            @csrf
            <input type="hidden" name="review_hash" value="{{ $reviewHash }}">
            @isset($correction)
                <p>Review the corrected charges and printed total. Independent approval activates the proposed payable. Ledger posting is separate.</p>
            @else
                <p>This review covers the supplier invoice reference, receipt quantities and unit prices. The final amount payable is pending determination.</p>
            @endisset
            <button type="submit">{{ $reviewAction === 'submit' ? 'Submit reviewed bill' : 'Approve reviewed bill' }}</button>
        </form>
    @else
        @if($header->state === 'draft' && $invoice && $goods_subtotal_bdt !== null)
            @can('purchase.fulfilments.submit_bill')
                <p><a href="{{ route('trade.fulfilment-drafts.bill-review', ['kind' => 'purchase', 'order' => $order->orderKey, 'bill' => $header->bill_key, 'action' => 'submit'], false) }}">Review for submission</a></p>
            @endcan
        @endif
    @endisset
    <p><a href="{{ route('trade.fulfilment-drafts.bill-draft-list', ['kind' => 'purchase', 'order' => $order->orderKey, ...($listFilters ?? [])], false) }}">Back to my Supplier Bills</a></p>
    <p><a href="{{ route('trade.fulfilment-drafts.bill-selection', ['kind' => 'purchase', 'order' => $order->orderKey], false) }}">Return to receipt selection</a></p>
</section>
@endsection
