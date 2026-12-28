@extends('layouts.preview')
@section('title', 'Contra Transfer Register')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'Internal Cash & Bank Transfers (Contra)')
@section('content')
<section class="panel product-catalog">
    <h2>Contra Transfer Register · {{ \Illuminate\Support\Carbon::parse($from_date)->format('d-m-Y') }} to {{ \Illuminate\Support\Carbon::parse($to_date)->format('d-m-Y') }}</h2>
    <div class="kpi-grid" aria-label="Contra transfer summary KPIs">
        <article class="kpi-card">
            <span class="kpi-label">Transfers</span>
            <strong class="kpi-value">{{ $total_transfers }}</strong>
            <small>{{ $active_transfers }} posted · {{ $reversed_transfers }} reversed</small>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Active Transfer Volume</span>
            <strong class="kpi-value">{{ $total_transferred_bdt }} BDT</strong>
        </article>
        <article class="kpi-card">
            <span class="kpi-label">Combined Cash/Bank Liquidity Impact</span>
            <strong class="kpi-value">{{ $combined_liquidity_impact_bdt }} BDT</strong>
        </article>
    </div>
    <p>Combined Cash/Bank Liquidity Impact: <strong>{{ $combined_liquidity_impact_bdt }} BDT</strong> · Active transfer volume: <strong>{{ $total_transferred_bdt }} BDT</strong></p>

    <div class="catalog-table-scroll" role="region" aria-label="Posted contra transfers" tabindex="0">
        <table>
            <caption>Internal Cash &amp; Bank Account-to-Account Transfers (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Posting Date</th>
                    <th scope="col">Contra Document</th>
                    <th scope="col">Journal Entry</th>
                    <th scope="col">Source Account (Credit)</th>
                    <th scope="col">Destination Account (Debit)</th>
                    <th scope="col">Reference</th>
                    <th scope="col">Amount (BDT)</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($transfers as $transfer)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($transfer['posting_date'])->format('d-m-Y') }}</td>
                        <th scope="row"><code>{{ $transfer['transfer_key'] }}</code></th>
                        <td>#{{ $transfer['journal_entry_id'] }}</td>
                        <td>{{ $transfer['source_account_code'] }} — {{ $transfer['source_account_name'] }}</td>
                        <td>{{ $transfer['destination_account_code'] }} — {{ $transfer['destination_account_name'] }}</td>
                        <td>{{ $transfer['reference_note'] }}</td>
                        <td><strong>{{ $transfer['amount_bdt'] }}</strong></td>
                        <td>{{ $transfer['status'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8">No posted contra transfers recorded in this period.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @unless(\Illuminate\Support\Facades\Route::has('accounting.contra.store'))
        <p class="section-note">Any bank transfer fees or clearing charges require separate Q28 expense/charge policy approval and are never silently deducted from internal contra transfers.</p>
    @endunless

    @if(\Illuminate\Support\Facades\Route::has('accounting.contra.store'))
        <section class="panel product-catalog" data-contra-workbench
            data-endpoint-register="{{ route('accounting.contra.register', [], false) }}"
            data-endpoint-store="{{ route('accounting.contra.store', [], false) }}"
            data-csrf="{{ csrf_token() }}"
            aria-label="Contra Transfer Interactive Workbench">
            <h3>Contra Transfer Workbench (Cash ↔ Bank Internal Transfer)</h3>
            <p class="control-note">তারিখ দিয়ে ফিল্টার করুন অথবা নতুন Cash-to-Bank / Bank-to-Cash কন্ট্রা ট্রান্সফার তৈরি, অনুমোদন ও পোস্ট করুন।</p>

            <form method="get" action="{{ route('accounting.contra.register', [], false) }}" class="toolbar">
                <div class="field">
                    <label for="contra-filter-from">From Date</label>
                    <input id="contra-filter-from" type="date" name="from_date" value="{{ $from_date }}" required>
                </div>
                <div class="field">
                    <label for="contra-filter-to">To Date</label>
                    <input id="contra-filter-to" type="date" name="to_date" value="{{ $to_date }}" required>
                </div>
                <button type="submit">Apply Filter</button>
            </form>

            <p data-contra-status role="status" aria-live="polite">কন্ট্রা ট্রান্সফারের তথ্য দিন।</p>
            <p data-contra-error role="alert" style="color:#913729;font-weight:600;" hidden></p>

            <fieldset class="master-draft-fields">
                <legend>Create or Revise Contra Transfer</legend>
                <label>Transfer Key (UUID)
                    <input type="text" data-contra-key readonly>
                </label>
                <label>Expected Version
                    <input type="number" min="1" step="1" value="1" data-contra-version>
                </label>
                <label>Source Account ID (Credit)
                    <input type="number" min="1" step="1" data-contra-source placeholder="e.g. 1 (Cash)">
                </label>
                <label>Destination Account ID (Debit)
                    <input type="number" min="1" step="1" data-contra-destination placeholder="e.g. 2 (Bank)">
                </label>
                <label>Transfer Date
                    <input type="date" value="{{ $to_date }}" data-contra-date>
                </label>
                <label>Amount (BDT)
                    <input type="text" inputmode="decimal" data-contra-amount placeholder="1000.00">
                </label>
                <label>Reference Note
                    <input type="text" maxlength="250" data-contra-note placeholder="Cash deposit slip / bank transfer ref">
                </label>
            </fieldset>

            <div class="workbench-actions" style="margin-top:14px;">
                <button type="button" data-contra-create>Create Draft</button>
                <button type="button" data-contra-update>Save Draft Revision</button>
            </div>

            <div style="margin-top:16px;">
                <h4>Approval &amp; Posting</h4>
                <fieldset class="master-draft-fields">
                    <legend>Workflow Actions</legend>
                    <label>Posting Date<input type="date" value="{{ $to_date }}" data-contra-posting-date></label>
                    <label>Return Reason (if returning to draft)<input type="text" maxlength="1000" data-contra-return-reason></label>
                </fieldset>
                <div class="workbench-actions">
                    <button type="button" data-contra-action="submit">Submit Draft</button>
                    <button type="button" data-contra-action="approve">Approve Draft</button>
                    <button type="button" data-contra-action="return">Return to Draft</button>
                    <button type="button" data-contra-post>Post to General Ledger</button>
                </div>
            </div>
        </section>
    @endif
</section>
@endsection
