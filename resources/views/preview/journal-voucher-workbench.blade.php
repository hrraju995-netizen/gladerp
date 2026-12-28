@extends('layouts.preview')
@section('title', 'Manual Journal Workbench')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'General Ledger · Manual Journal Approval & Posting')
@section('workspace-notice')
    <div class="preview-notice"><span class="notice-icon" aria-hidden="true">✓</span><p>Review, submit, independently approve (Maker-Checker), return, or post manual journal vouchers to the General Ledger.</p></div>
@endsection
@section('content')
<section class="panel product-catalog" data-journal-workbench data-csrf="{{ csrf_token() }}" data-actor-id="{{ $actorId }}" aria-label="Manual Journal Approval and Posting Workbench">
    <div class="hub-toolbar" style="padding:0 0 12px 0;">
        <a class="btn-secondary-link" href="{{ route('accounting.journals.workspace') }}">← Journal Entry (New Draft)</a>
        <a class="btn-secondary-link" href="{{ route('accounting.statements') }}">Financial Statements →</a>
    </div>
    <p data-jw-status role="status" aria-live="polite">Showing latest {{ count($drafts) }} manual journal draft(s).</p>
    <p data-jw-error role="alert" style="color:#913729;font-weight:600;" hidden></p>

    @forelse($drafts as $draft)
        <article class="panel" data-jw-card data-draft-id="{{ $draft['id'] }}" data-review-hash="{{ $draft['review_hash'] }}" style="margin-bottom:16px;padding:16px;">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                <div>
                    <h3 style="margin:0;">Journal Draft #{{ $draft['id'] }} · <code>{{ $draft['draft_key'] }}</code></h3>
                    <p style="margin:4px 0 0 0;">
                        Status: <strong>{{ strtoupper($draft['state']) }}</strong>
                        @if($draft['journal_entry_id'] !== null)
                            · Posted GL Entry: <strong>#{{ $draft['journal_entry_id'] }}</strong> ({{ $draft['posting_date'] }})
                        @endif
                        · Total: <strong>{{ $draft['balanced_total'] }} BDT</strong>
                    </p>
                    <p style="margin:2px 0 0 0;font-size:0.9rem;">
                        Creator #{{ $draft['created_by'] }}
                        · Submitted by: {{ $draft['submitted_by'] !== null ? '#'.$draft['submitted_by'] : '—' }}
                        · Approved by: {{ $draft['approved_by'] !== null ? '#'.$draft['approved_by'] : '—' }}
                        @if($draft['return_reason'] !== null)
                            · Last return reason: <em>{{ $draft['return_reason'] }}</em>
                        @endif
                    </p>
                </div>
            </div>

            <div class="catalog-table-scroll" style="margin-top:10px;">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Account</th>
                            <th scope="col">Debit (BDT)</th>
                            <th scope="col">Credit (BDT)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($draft['lines'] as $line)
                            <tr>
                                <th scope="row">{{ $line['code'] ?? '' }} — {{ $line['name'] ?? '' }}</th>
                                <td>{{ ($line['side'] ?? '') === 'debit' ? ($line['amount'] ?? '0.00') : '—' }}</td>
                                <td>{{ ($line['side'] ?? '') === 'credit' ? ($line['amount'] ?? '0.00') : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if($draft['state'] !== 'posted')
                <div class="workbench-actions" style="margin-top:12px;display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
                    @if($draft['state'] === 'draft' && ($permissions['submit'] ?? false))
                        <button type="button" data-jw-action="submit">Submit for Approval</button>
                    @endif
                    @if($draft['state'] === 'submitted')
                        @if($permissions['approve'] ?? false)
                            @php($canSelfApprove = ! in_array($actorId, [$draft['created_by'], (string) $draft['submitted_by']], true))
                            <button type="button" data-jw-action="approve" @disabled(! $canSelfApprove)>
                                {{ $canSelfApprove ? 'Approve Journal' : 'Approve (Requires Different Reviewer)' }}
                            </button>
                        @endif
                        @if($permissions['return'] ?? false)
                            <input type="text" maxlength="1000" placeholder="Return reason (required)" data-jw-reason style="min-width:220px;">
                            <button type="button" data-jw-action="return">Return to Draft</button>
                        @endif
                    @endif
                    @if($draft['state'] === 'approved' && ($permissions['post'] ?? false))
                        <label style="display:inline-flex;align-items:center;gap:6px;">
                            Posting Date
                            <input type="date" value="{{ $today }}" data-jw-posting-date>
                        </label>
                        <button type="button" data-jw-action="post">Post to General Ledger</button>
                    @endif
                </div>
            @endif
        </article>
    @empty
        <p>No manual journal drafts have been saved yet. Create one in <a href="{{ route('accounting.journals.workspace') }}">Journal Entry</a>.</p>
    @endforelse
</section>
@endsection
