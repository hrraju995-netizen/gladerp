@extends('layouts.preview')
@section('title', 'Cash & Bank Voucher Register')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'Cash & Bank Debit / Credit Vouchers')
@section('content')
<section class="panel product-catalog">
    <h2>Cash &amp; Bank Voucher Register · {{ \Illuminate\Support\Carbon::parse($from_date)->format('d-m-Y') }} to {{ \Illuminate\Support\Carbon::parse($to_date)->format('d-m-Y') }}@if($kind_filter !== null) · {{ $kind_filter === 'debit_voucher' ? 'Debit Vouchers' : 'Credit Vouchers' }}@endif</h2>
    <div class="kpi-grid" aria-label="Cash and bank voucher summary KPIs">
        <article class="kpi-card">
            <span class="kpi-label">Vouchers</span>
            <strong class="kpi-value">{{ $total_vouchers }}</strong>
            <small>{{ $active_vouchers }} posted · {{ $reversed_vouchers }} reversed</small>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Active Receipts (Credit)</span>
            <strong class="kpi-value">{{ $total_receipts_bdt }} BDT</strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Active Payments (Debit)</span>
            <strong class="kpi-value">{{ $total_payments_bdt }} BDT</strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Net Cash/Bank Impact</span>
            <strong class="kpi-value">{{ $net_cash_flow_bdt }} BDT</strong>
        </article>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Posted cash and bank vouchers" tabindex="0">
        <table>
            <caption>Cash &amp; Bank Debit and Credit Vouchers (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Posting Date</th>
                    <th scope="col">Voucher Type</th>
                    <th scope="col">Voucher Key</th>
                    <th scope="col">Journal Entry</th>
                    <th scope="col">Cash / Bank Account</th>
                    <th scope="col">Payee / Payer</th>
                    <th scope="col">Reference &amp; Narration</th>
                    <th scope="col">Lines</th>
                    <th scope="col">Amount (BDT)</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($vouchers as $voucher)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($voucher['posting_date'])->format('d-m-Y') }}</td>
                        <td>{{ $voucher['kind_label'] }}</td>
                        <th scope="row"><code>{{ $voucher['voucher_key'] }}</code></th>
                        <td>#{{ $voucher['journal_entry_id'] }}</td>
                        <td>{{ $voucher['cash_bank_account_code'] }} — {{ $voucher['cash_bank_account_name'] }}</td>
                        <td>{{ $voucher['payee_or_payer'] }}</td>
                        <td>
                            @if($voucher['reference'] !== null)
                                <code>{{ $voucher['reference'] }}</code> ·
                            @endif
                            {{ $voucher['narration'] }}
                        </td>
                        <td>{{ $voucher['line_count'] }}</td>
                        <td><strong>{{ $voucher['total_amount_bdt'] }}</strong></td>
                        <td>{{ $voucher['status'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="10">No posted cash or bank vouchers recorded in this period.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @unless(\Illuminate\Support\Facades\Route::has('accounting.vouchers.store'))
        <p class="section-note">Cash &amp; Bank Debit/Credit vouchers never attach AP/AR subledger balances (bills or invoices). Live General Ledger posting remains disabled until Q12/Q28/Q34 policy rules and an explicit CashVoucherPostingAuthorization binding are approved.</p>
    @endunless

    @if(\Illuminate\Support\Facades\Route::has('accounting.vouchers.store'))
        <section class="panel product-catalog" data-cash-voucher-workbench
            data-endpoint-register="{{ route('accounting.vouchers.register', [], false) }}"
            data-endpoint-store="{{ route('accounting.vouchers.store', [], false) }}"
            data-csrf="{{ csrf_token() }}"
            aria-label="Cash & Bank Voucher Interactive Workbench">
            <h3>Cash &amp; Bank Voucher Workbench (Debit / Credit Voucher)</h3>
            @if(request()->has('advance_order'))
                <p class="section-note">Use the customer advances liability ledger ({{ config('business.coa.customer_advances') }}) for the full credit. After posting, record the voucher UUID in Delivery Eligibility.</p>
            @endif
            <p class="control-note">তারিখ ও ভাউচারের ধরন দিয়ে ফিল্টার করুন অথবা নতুন Debit / Credit ভাউচার তৈরি, অনুমোদন ও লেজারে পোস্ট করুন।</p>

            <form method="get" action="{{ route('accounting.vouchers.register', [], false) }}" class="toolbar">
                <div class="field">
                    <label for="voucher-filter-from">From Date</label>
                    <input id="voucher-filter-from" type="date" name="from_date" value="{{ $from_date }}" required>
                </div>
                <div class="field">
                    <label for="voucher-filter-to">To Date</label>
                    <input id="voucher-filter-to" type="date" name="to_date" value="{{ $to_date }}" required>
                </div>
                <div class="field">
                    <label for="voucher-filter-kind">Voucher Kind</label>
                    <select id="voucher-filter-kind" name="kind">
                        <option value="" @selected($kind_filter === null)>All Vouchers</option>
                        <option value="debit_voucher" @selected($kind_filter === 'debit_voucher')>Debit Voucher (Payment)</option>
                        <option value="credit_voucher" @selected($kind_filter === 'credit_voucher')>Credit Voucher (Receipt)</option>
                    </select>
                </div>
                <button type="submit">Apply Filter</button>
            </form>

            <p data-voucher-status role="status" aria-live="polite">নতুন ভাউচার খসড়া তৈরি করতে নিচের তথ্য পূরণ করুন।</p>
            <p data-voucher-error role="alert" style="color:#913729;font-weight:600;" hidden></p>

            <fieldset class="master-draft-fields">
                <legend>Create or Revise Voucher Draft</legend>
                <label>Voucher Key (UUID)
                    <input type="text" data-voucher-key maxlength="36" aria-describedby="voucher-key-help">
                    <small id="voucher-key-help">For review or posting, enter the existing voucher UUID and expected version.</small>
                </label>
                <label>Expected Version (for revise/review/post)
                    <input type="number" min="1" step="1" value="1" data-voucher-version>
                </label>
                <label>Voucher Type
                    <select data-voucher-kind>
                        <option value="debit_voucher">Debit Voucher (Cash/Bank Payment)</option>
                        <option value="credit_voucher">Credit Voucher (Cash/Bank Receipt)</option>
                    </select>
                </label>
                <label>Voucher Date
                    <input type="date" value="{{ $to_date }}" data-voucher-date>
                </label>
                <label>Cash / Bank Account ID
                    <input type="number" min="1" step="1" data-voucher-cash-account placeholder="e.g. 1">
                </label>
                <label>Payee / Payer
                    <input type="text" maxlength="160" data-voucher-party placeholder="e.g. Dhaka Power / Sundry Payer">
                </label>
                <label>Reference (Optional)
                    <input type="text" maxlength="80" data-voucher-reference placeholder="e.g. DV-2026-001">
                </label>
                <label>Narration
                    <input type="text" maxlength="250" data-voucher-narration placeholder="Purpose of receipt or payment">
                </label>
            </fieldset>

            <div style="margin-top:16px;">
                <h4>Counter-Account Lines (BDT)</h4>
                <div data-voucher-lines>
                    <fieldset class="master-draft-fields" data-voucher-line-row>
                        <legend>Line 1</legend>
                        <label>Line Key (UUID)<input type="text" data-line-key readonly></label>
                        <label>Ledger Account ID<input type="number" min="1" step="1" data-line-account placeholder="e.g. 12"></label>
                        <label>Amount (BDT)<input type="text" inputmode="decimal" data-line-amount placeholder="500.00"></label>
                        <label>Line Memo<input type="text" maxlength="250" data-line-memo placeholder="Optional note"></label>
                    </fieldset>
                </div>
                <div class="workbench-actions">
                    <button type="button" data-voucher-add-line>Add Voucher Line</button>
                    <button type="button" data-voucher-create>Create Draft</button>
                    <button type="button" data-voucher-update>Save Draft Revision</button>
                </div>
            </div>

            <div style="margin-top:16px;">
                <h4>Approval &amp; General Ledger Posting</h4>
                <fieldset class="master-draft-fields">
                    <legend>Workflow Actions</legend>
                    <label>Posting Date<input type="date" value="{{ $to_date }}" data-voucher-posting-date></label>
                    <label>Return Reason (if returning to draft)<input type="text" maxlength="1000" data-voucher-return-reason></label>
                </fieldset>
                <div class="workbench-actions">
                    <button type="button" data-voucher-action="submit">Submit Draft</button>
                    <button type="button" data-voucher-action="approve">Approve Draft</button>
                    <button type="button" data-voucher-action="return">Return to Draft</button>
                    <button type="button" data-voucher-post>Post to General Ledger</button>
                </div>
            </div>
        </section>
    @endif
</section>
@endsection
