@extends('layouts.preview')
@section('title', 'Customer Statement')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'Accounts Receivable Subledger')
@section('content')
@php
    $hasErpProfile = ($customer->company_name ?? null)
        || ($customer->contact_person ?? null)
        || ($customer->phone ?? null)
        || ($customer->alt_phone ?? null)
        || ($customer->email ?? null)
        || ($customer->customer_group ?? null)
        || ($customer->tax_id ?? null)
        || ($customer->district ?? null)
        || ($customer->area ?? null)
        || ($customer->address ?? null)
        || ($customer->shipping_address ?? null)
        || ($customer->credit_limit_bdt ?? null) !== null
        || ($customer->credit_days ?? null) !== null
        || ($customer->salesperson ?? null)
        || (((string) ($customer->opening_advance_bdt ?? '0.00')) !== '0.00')
        || ($customer->notes ?? null);
@endphp
<section class="panel product-catalog">
    <div class="catalog-header-actions">
        <div>
            <h2 style="margin:0 0 6px;">Customer Statement · {{ $customer->code }} — {{ $customer->name }}</h2>
            <p style="margin:0;">Total posted invoices: <strong>{{ $total_invoiced_bdt }} BDT</strong> · Credit notes <strong>{{ $total_credited_bdt ?? '0.00' }} BDT</strong> · Refunds <strong>{{ $total_refunded_bdt ?? '0.00' }} BDT</strong> · Total settled: <strong>{{ $total_settled_bdt }} BDT</strong> · Closing receivable: <strong>{{ $closing_receivable_bdt }} BDT</strong></p>
        </div>
        @if(\Illuminate\Support\Facades\Route::has('catalog.customers.workspace'))
            <a class="btn-secondary-link" href="{{ route('catalog.customers.workspace') }}">← Customers Directory</a>
        @endif
    </div>

    @if(isset($errors) && $errors->any())
        <p role="alert">{{ $errors->first() }}</p>
    @endif
    @if(session('application_status'))
        <p role="status">{{ session('application_status') }}</p>
    @endif
    @if(!empty($refund_options) && !empty($credit_targets) && \Illuminate\Support\Facades\Route::has('sales.credit-notes.apply'))
        @can('sales.credit-notes.apply')
            <section class="import-step-card">
                <h3>Apply credit to another invoice</h3>
                <p>Choose an outstanding invoice for this customer. The amount cannot exceed its balance or the available credit. No cash changes hands.</p>
                @foreach($refund_options as $option)
                    <form method="post" action="{{ route('sales.credit-notes.apply', ['invoice' => $option['invoice_key'], 'note' => $option['credit_note_key']]) }}">
                        @csrf
                        @php
                            $retry = session('application_retry');
                            $key = $retry && $retry['invoice'] === $option['invoice_key'] && $retry['note'] === $option['credit_note_key']
                                ? $retry['key'] : \Illuminate\Support\Str::uuid();
                        @endphp
                        <input type="hidden" name="application_key" value="{{ $key }}">
                        <input type="hidden" name="posting_date" value="{{ now('Asia/Dhaka')->format('Y-m-d') }}">
                        <p>Credit note <code>{{ $option['credit_note_key'] }}</code> · From invoice <code>{{ $option['invoice_key'] }}</code></p>
                        <label>Apply to
                            <select name="target_invoice_key" required>
                                <option value="">Select outstanding invoice</option>
                                @foreach($credit_targets as $target => $due)
                                    <option value="{{ $target }}">{{ $target }} · {{ $due }} BDT due</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Available credit {{ $option['available_bdt'] }} BDT
                            <input name="amount_bdt" type="number" step="0.01" min="0.01" max="{{ $option['available_bdt'] }}" required>
                        </label>
                        <button type="submit">Apply credit</button>
                    </form>
                @endforeach
            </section>
        @endcan
    @endif
    @if(session('refund_status'))
        <p role="status">{{ session('refund_status') }}</p>
    @endif
    @if(!empty($refund_options) && \Illuminate\Support\Facades\Route::has('sales.credit-notes.refund'))
        @can('sales.refunds.post')
            <section class="import-step-card">
                <h3>Record a customer refund</h3>
                <p>Record money already paid from cash or bank. This does not transfer funds. Refund limits on the same invoice share its available credit.</p>

                @foreach($refund_options as $option)
                    <form method="post" action="{{ route('sales.credit-notes.refund', ['invoice' => $option['invoice_key'], 'note' => $option['credit_note_key']]) }}">
                        @csrf
                        @php
                            $retry = session('refund_retry');
                            $refundKey = $retry && $retry['invoice'] === $option['invoice_key'] && $retry['note'] === $option['credit_note_key']
                                ? $retry['key'] : \Illuminate\Support\Str::uuid();
                        @endphp
                        <input type="hidden" name="refund_key" value="{{ $refundKey }}">
                        <input type="hidden" name="posting_date" value="{{ now('Asia/Dhaka')->format('Y-m-d') }}">
                        <p>Credit note <code>{{ $option['credit_note_key'] }}</code> · Invoice <code>{{ $option['invoice_key'] }}</code></p>
                        <label>Paid from <select name="method" required><option value="">Select account</option><option value="cash">Cash</option><option value="bank">Bank</option></select></label>
                        <label>Refund (up to {{ $option['available_bdt'] }} BDT)
                            <input name="amount_bdt" type="number" step="0.01" min="0.01" max="{{ $option['available_bdt'] }}" required>
                        </label>
                        <button type="submit">Record refund</button>
                    </form>
                @endforeach
            </section>
        @endcan
    @endif

    @if($hasErpProfile)
        <div class="import-step-card customer-statement-profile" role="region" aria-label="Customer ERP profile details">
            <div class="import-step-header">
                <h3>Customer ERP Profile</h3>
                <div class="catalog-action-group">
                    @if($customer->customer_group ?? null)
                        <span class="subtle-tag">{{ $customer->customer_group }}</span>
                    @endif
                    @if(property_exists($customer, 'is_active'))
                        <span class="status-pill {{ $customer->is_active ? 'status-pill-ok' : 'status-pill-warn' }}">{{ $customer->is_active ? 'Active' : 'Inactive' }}</span>
                    @endif
                </div>
            </div>
            <dl class="customer-detail-grid">
                @if($customer->company_name ?? null)
                    <div><dt>Company / Shop</dt><dd>{{ $customer->company_name }}</dd></div>
                @endif
                @if($customer->contact_person ?? null)
                    <div><dt>Contact Person</dt><dd>{{ $customer->contact_person }}</dd></div>
                @endif
                @if($customer->phone ?? null)
                    <div><dt>Phone / Mobile</dt><dd>{{ $customer->phone }}</dd></div>
                @endif
                @if($customer->alt_phone ?? null)
                    <div><dt>Alt Phone / WhatsApp</dt><dd>{{ $customer->alt_phone }}</dd></div>
                @endif
                @if($customer->email ?? null)
                    <div><dt>Email</dt><dd>{{ $customer->email }}</dd></div>
                @endif
                @if($customer->tax_id ?? null)
                    <div><dt>BIN / TIN / Tax ID</dt><dd>{{ $customer->tax_id }}</dd></div>
                @endif
                @if(($customer->district ?? null) || ($customer->area ?? null))
                    <div><dt>District / Area</dt><dd>{{ implode(' · ', array_filter([$customer->area ?? null, $customer->district ?? null])) }}</dd></div>
                @endif
                @if($customer->address ?? null)
                    <div><dt>Billing Address</dt><dd>{{ $customer->address }}</dd></div>
                @endif
                @if($customer->shipping_address ?? null)
                    <div><dt>Shipping Address</dt><dd>{{ $customer->shipping_address }}</dd></div>
                @endif
                @if(($customer->credit_limit_bdt ?? null) !== null)
                    <div><dt>Credit Limit (BDT)</dt><dd>{{ number_format((float) $customer->credit_limit_bdt, 2, '.', '') }}</dd></div>
                @endif
                @if(($customer->credit_days ?? null) !== null)
                    <div><dt>Credit Days</dt><dd>{{ $customer->credit_days }} days</dd></div>
                @endif
                @if($customer->salesperson ?? null)
                    <div><dt>Salesperson / SR</dt><dd>{{ $customer->salesperson }}</dd></div>
                @endif
                @if(((string) ($customer->opening_advance_bdt ?? '0.00')) !== '0.00')
                    <div><dt>Opening Advance (BDT)</dt><dd class="text-positive"><strong>{{ number_format((float) $customer->opening_advance_bdt, 2, '.', '') }} BDT</strong></dd></div>
                @endif
                @if($customer->notes ?? null)
                    <div><dt>Notes / Remarks</dt><dd>{{ $customer->notes }}</dd></div>
                @endif
            </dl>
        </div>
    @endif

    <div class="catalog-table-scroll" role="region" aria-label="Posted sales invoices and outstanding balances" tabindex="0">
        <table>
            <caption>Per-invoice receivable and current outstanding (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Sales Invoice</th>
                    <th scope="col">Posted receivable (BDT)</th>
                    <th scope="col">Credit notes (BDT)</th>
                    <th scope="col">Refunded (BDT)</th>
                    <th scope="col">Credit transfer (out + / in − BDT)</th>
                    <th scope="col">Settled (BDT)</th>
                    <th scope="col">Invoice outstanding (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($invoices as $invoiceKey => $invoiceSummary)
                    <tr>
                        <th scope="row"><code>{{ $invoiceKey }}</code></th>
                        <td>{{ $invoiceSummary['invoiced_bdt'] }}</td>
                        <td>{{ $invoiceSummary['credited_bdt'] ?? '0.00' }}</td>
                        <td>{{ $invoiceSummary['refunded_bdt'] ?? '0.00' }}</td>
                        <td>{{ $invoiceSummary['credit_movement_bdt'] ?? '0.00' }}</td>
                        <td>{{ $invoiceSummary['settled_bdt'] }}</td>
                        <td>{{ $invoiceSummary['outstanding_bdt'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7">No posted sales invoices or receipts recorded for this customer.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Customer ledger movements" tabindex="0">
        <table>
            <caption>Posted General Ledger lines for this customer (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Journal entry</th>
                    <th scope="col">Posting date</th>
                    <th scope="col">Type</th>
                    <th scope="col">Source document</th>
                    <th scope="col">Invoice reference</th>
                    <th scope="col">Control account</th>
                    <th scope="col">Debit (BDT)</th>
                    <th scope="col">Credit (BDT)</th>
                    <th scope="col">Running receivable (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($lines as $line)
                    <tr>
                        <th scope="row">#{{ $line['entry_id'] }} · <code>{{ $line['entry_key'] }}</code></th>
                        <td>{{ \Illuminate\Support\Carbon::parse($line['posting_date'])->format('d-m-Y') }}</td>
                        <td>
                            @if($line['source_type'] === 'customer_credit_application')
                                @if($line['kind'] === 'reversal')
                                    Credit application reversal
                                    <p>{{ $line['reversal_reason'] ?? '' }}</p>
                                @else
                                    {{ $line['debit_bdt'] === '0.00' ? 'Credit applied' : 'Credit transferred out' }}
                                    @if(!isset($active_applications[$line['entry_id']]))
                                        (reversed)
                                    @elseif($line['debit_bdt'] !== '0.00' && \Illuminate\Support\Facades\Route::has('sales.credit-notes.applications.reverse'))
                                        @can('accounting.journals.reverse')
                                            <details>
                                                <summary>Reverse credit application</summary>
                                                <form method="post" action="{{ route('sales.credit-notes.applications.reverse', ['entry' => $line['entry_id'], 'application' => $line['entry_key']]) }}">
                                                    @csrf
                                                    @php
                                                        $retry = session('reversal_retry');
                                                        $key = ($retry['application'] ?? null) === $line['entry_key'] ? $retry['key'] : \Illuminate\Support\Str::uuid();
                                                    @endphp
                                                    <input type="hidden" name="reversal_entry_key" value="{{ $key }}">
                                                    <input type="hidden" name="reversal_date" value="{{ now('Asia/Dhaka')->format('Y-m-d') }}">
                                                    <p>Restore {{ $line['debit_bdt'] }} BDT to the original credit note and increase the balance of invoice <code>{{ $active_applications[$line['entry_id']]['credit'] }}</code> by the same amount.</p>
                                                    <label>Reason for correction <input name="reason" required maxlength="1000"></label>
                                                    <button type="submit">Confirm reversal of #{{ $line['entry_id'] }}</button>
                                                </form>
                                            </details>
                                        @endcan
                                    @endif
                                @endif
                            @elseif($line['source_type'] === 'customer_credit_refund')
                                {{ $line['kind'] === 'reversal' ? 'Refund reversal' : 'Customer refund' }}
                                @if($line['kind'] === 'reversal')
                                    <p>{{ $line['reversal_reason'] ?? '' }}</p>
                                @elseif(isset($active_refunds[$line['entry_id']]) && \Illuminate\Support\Facades\Route::has('sales.credit-notes.refunds.reverse'))
                                    @can('accounting.journals.reverse')
                                        <details>
                                            <summary>Reverse refund</summary>
                                            <form method="post" action="{{ route('sales.credit-notes.refunds.reverse', ['entry' => $line['entry_id'], 'refund' => $line['entry_key']]) }}">
                                                @csrf
                                                @php
                                                    $retry = session('reversal_retry');
                                                    $key = $retry && $retry['refund'] === $line['entry_key'] ? $retry['key'] : \Illuminate\Support\Str::uuid();
                                                @endphp
                                                <input type="hidden" name="reversal_entry_key" value="{{ $key }}">
                                                <input type="hidden" name="reversal_date" value="{{ now('Asia/Dhaka')->format('Y-m-d') }}">
                                                <p>Restore {{ $line['debit_bdt'] }} BDT to customer credit. This only corrects the ledger and does not recover funds.</p>
                                                <label>Reason for correction <input name="reason" required maxlength="1000"></label>
                                                <button type="submit">Confirm reversal of #{{ $line['entry_id'] }}</button>
                                            </form>
                                        </details>
                                    @endcan
                                @elseif(isset($active_refunds) && !isset($active_refunds[$line['entry_id']]))
                                    (reversed)
                                @endif
                            @else
                                @if($line['source_type'] === 'customer_credit_note' && $line['kind'] === 'reversal')
                                    Credit note reversal
                                    <p>{{ $line['reversal_reason'] ?? '' }}</p>
                                @else
                                    {{ $line['source_type'] === 'customer_credit_note' ? 'Customer Credit Note' : ucfirst($line['kind']) }}
                                @endif
                            @endif
                            @if($line['reverses_entry_id'] !== null)
                                (reverses #{{ $line['reverses_entry_id'] }})
                            @endif
                        </td>
                        <td>{{ $line['source_type'] }} · <code>{{ $line['source_id'] }}</code></td>
                        <td>
                            @if($line['invoice_key'] !== null)
                                <code>{{ $line['invoice_key'] }}</code>
                            @else
                                <span class="subtle-tag">Opening Balance ({{ $line['source_id'] }})</span>
                            @endif
                        </td>
                        <td>
                            @if(\Illuminate\Support\Facades\Route::has('accounting.accounts.statement'))
                                <a href="{{ route('accounting.accounts.statement', ['account' => $line['account_id']], false) }}">{{ $line['account_code'] }}</a>
                            @else
                                {{ $line['account_code'] }}
                            @endif
                        </td>
                        <td>{{ $line['debit_bdt'] }}</td>
                        <td>{{ $line['credit_bdt'] }}</td>
                        <td>{{ $line['running_receivable_bdt'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9">No posted General Ledger entries for this customer.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
