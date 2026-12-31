@extends('layouts.preview')
@section('title', 'Supplier Statement')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'Accounts Payable Subledger')
@section('content')
<section class="panel product-catalog">
    <h2>Supplier Statement · {{ $supplier->code }} — {{ $supplier->name }}</h2>
    <p>Current warehouse assignments only.</p>
    @isset($control_balance_bdt)
        <p>General Ledger · 2100 Supplier Payable for this supplier in assigned warehouses:
            debit {{ $control_debit_bdt }} BDT · credit {{ $control_credit_bdt }} BDT · closing payable {{ $control_balance_bdt }} BDT.
        </p>
    @endisset
    <p>Total posted bills: <strong>{{ $total_billed_bdt }} BDT</strong> · Debit notes and receipt adjustments <strong>{{ $total_debited_bdt ?? '0.00' }} BDT</strong> · Refunds received <strong>{{ $total_refunded_bdt ?? '0.00' }} BDT</strong> · Total settled: <strong>{{ $total_settled_bdt }} BDT</strong> · Closing payable: <strong>{{ $closing_payable_bdt }} BDT</strong></p>

    @if(session('supplier_credit_status'))
        <p role="status">{{ session('supplier_credit_status') }}</p>
    @endif
    @if(isset($errors) && $errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    @foreach($supplier_credit_options ?? [] as $option)
        @php
            $bill = $option['bill_key'];
            $note = $option['debit_note_key'];
            $available = $option['available_bdt'];
        @endphp
        @can('purchase.debit-notes.apply')
            @if(!empty($supplier_credit_targets) && \Illuminate\Support\Facades\Route::has('purchase.debit-notes.apply'))
                <details>
                    <summary>Apply credit to another bill · {{ $available }} BDT available</summary>
                    <p>From bill <code>{{ $bill }}</code> · Debit note <code>{{ $note }}</code></p>
                    <form method="post" action="{{ route('purchase.debit-notes.apply', [$bill, $note]) }}">
                        @csrf
                        @php($retry = session('supplier_application_retry'))
                        <input type="hidden" name="application_key" value="{{ ($retry['bill'] ?? null) === $bill && ($retry['note'] ?? null) === $note ? $retry['key'] : \Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="posting_date" value="{{ now('Asia/Dhaka')->format('Y-m-d') }}">
                        <label>Outstanding bill
                            <select name="target_bill_key" required>
                                <option value="">Choose a bill</option>
                                @foreach($supplier_credit_targets as $target => $due)
                                    <option value="{{ $target }}">{{ $target }} · {{ $due }} BDT due</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Amount to apply (BDT) <input type="number" name="amount_bdt" min="0.01" max="{{ $available }}" step="0.01" required></label>
                        <button type="submit">Apply supplier credit</button>
                    </form>
                </details>
            @endif
        @endcan
        @can('purchase.refunds.post')
            @if(\Illuminate\Support\Facades\Route::has('purchase.debit-notes.refund'))
                <details>
                    <summary>Record supplier refund · {{ $available }} BDT available</summary>
                    <p>Bill <code>{{ $bill }}</code> · Debit note <code>{{ $note }}</code></p>
                    <form method="post" action="{{ route('purchase.debit-notes.refund', [$bill, $note]) }}">
                        @csrf
                        @php($retry = session('supplier_refund_retry'))
                        <input type="hidden" name="refund_key" value="{{ ($retry['bill'] ?? null) === $bill && ($retry['note'] ?? null) === $note ? $retry['key'] : \Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="posting_date" value="{{ now('Asia/Dhaka')->format('Y-m-d') }}">
                        <label>Received into <select name="method" required><option value="cash">Cash</option><option value="bank">Bank</option></select></label>
                        <label>Amount received (BDT) <input type="number" name="amount_bdt" min="0.01" max="{{ $available }}" step="0.01" required></label>
                        <button type="submit">Record refund received</button>
                    </form>
                </details>
            @endif
        @endcan
    @endforeach
    @if(($total_debited_bdt ?? '0.00') !== '0.00')
        <p>Negative outstanding amounts represent credit due from the supplier.</p>
    @endif
    <div class="catalog-table-scroll" role="region" aria-label="Posted supplier bills and outstanding balances" tabindex="0">
        <table>
            <caption>Per-bill payable and current outstanding (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Supplier Bill</th>
                    <th scope="col">Posted payable (BDT)</th>
                    <th scope="col">Debit notes (BDT)</th>
                    <th scope="col">Refunds received (BDT)</th>
                    <th scope="col">Credit transfer (out + / in − BDT)</th>
                    <th scope="col">Settled (BDT)</th>
                    <th scope="col">Bill outstanding (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($bills as $billKey => $billSummary)
                    <tr>
                        <th scope="row"><code>{{ $billKey }}</code></th>
                        <td>{{ $billSummary['billed_bdt'] }}</td>
                        <td>{{ $billSummary['debited_bdt'] ?? '0.00' }}</td>
                        <td>{{ $billSummary['refunded_bdt'] ?? '0.00' }}</td>
                        <td>{{ $billSummary['credit_movement_bdt'] ?? '0.00' }}</td>
                        <td>{{ $billSummary['settled_bdt'] }}</td>
                        <td>{{ $billSummary['outstanding_bdt'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7">No posted bills or settlements recorded for this supplier.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Supplier ledger movements" tabindex="0">
        <table>
            <caption>Posted General Ledger lines for this supplier (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Journal entry</th>
                    <th scope="col">Posting date</th>
                    <th scope="col">Type</th>
                    <th scope="col">Source document</th>
                    <th scope="col">Bill reference</th>
                    <th scope="col">Control account</th>
                    <th scope="col">Debit (BDT)</th>
                    <th scope="col">Credit (BDT)</th>
                    <th scope="col">Running payable (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($lines as $line)
                    <tr>
                        <th scope="row">#{{ $line['entry_id'] }} · <code>{{ $line['entry_key'] }}</code></th>
                        <td>{{ \Illuminate\Support\Carbon::parse($line['posting_date'])->format('d-m-Y') }}</td>
                        <td>
                            {{ match ($line['source_type']) { 'supplier_receipt_adjustment' => 'Goods Receipt adjustment', 'supplier_debit_note' => 'Supplier Debit Note', 'supplier_credit_refund' => $line['kind'] === 'reversal' ? 'Supplier refund reversal' : 'Supplier refund received', 'supplier_credit_application' => $line['kind'] === 'reversal' ? 'Credit application reversal' : ($line['credit_bdt'] === '0.00' ? 'Credit applied' : 'Credit transferred out'), default => ucfirst($line['kind']) } }}
                            @if(in_array($line['source_type'], ['supplier_credit_refund', 'supplier_credit_application'], true))
                                @php($application = $line['source_type'] === 'supplier_credit_application')
                                @php($reverseRoute = $application ? 'purchase.debit-notes.applications.reverse' : 'purchase.debit-notes.refunds.reverse')
                                @if($line['kind'] === 'reversal')
                                    <p>{{ $line['reversal_reason'] ?? '' }}</p>
                                @elseif(!isset($active_supplier_credits[$line['entry_id']]))
                                    (reversed)
                                @elseif($line['credit_bdt'] !== '0.00' && \Illuminate\Support\Facades\Route::has($reverseRoute))
                                    @can('accounting.journals.reverse')
                                        <details>
                                            <summary>{{ $application ? 'Reverse supplier credit application' : 'Reverse supplier refund' }}</summary>
                                            <form method="post" action="{{ route($reverseRoute, [$line['entry_id'], $line['entry_key']]) }}">
                                                @csrf
                                                @php($retry = session('supplier_reversal_retry'))
                                                <input type="hidden" name="reversal_entry_key" value="{{ ($retry[$application ? 'application' : 'refund'] ?? null) === $line['entry_key'] ? $retry['key'] : \Illuminate\Support\Str::uuid() }}">
                                                <input type="hidden" name="reversal_date" value="{{ now('Asia/Dhaka')->format('Y-m-d') }}">
                                                <p>Restore {{ $line['credit_bdt'] }} BDT to the debit note @if($application) and reopen the same amount on bill {{ $active_supplier_credits[$line['entry_id']]['debit'] }}.@else and reverse the original cash or bank receipt.@endif</p>
                                                <label>Reason for correction <input name="reason" required maxlength="1000"></label>
                                                <button type="submit">Confirm reversal of #{{ $line['entry_id'] }}</button>
                                            </form>
                                        </details>
                                    @endcan
                                @endif
                            @endif
                            @if($line['reverses_entry_id'] !== null)
                                (reverses #{{ $line['reverses_entry_id'] }})
                            @endif
                        </td>
                        <td>{{ $line['source_type'] }} · <code>{{ $line['source_id'] }}</code></td>
                        <td><code>{{ $line['bill_key'] }}</code></td>
                        <td>
                            @if(\Illuminate\Support\Facades\Route::has('accounting.accounts.statement'))
                                <a href="{{ route('accounting.accounts.statement', ['account' => $line['account_id']], false) }}">{{ $line['account_code'] }}</a>
                            @else
                                {{ $line['account_code'] }}
                            @endif
                        </td>
                        <td>{{ $line['debit_bdt'] }}</td>
                        <td>{{ $line['credit_bdt'] }}</td>
                        <td>{{ $line['running_payable_bdt'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9">No posted General Ledger entries for this supplier.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
