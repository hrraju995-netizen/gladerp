@extends('layouts.preview')
@section('title', 'User administration')
@section('description', 'Pending accounts, controlled access changes and private invitations')
@section('workspace-mode', 'Protected user administration')
@section('workspace-footer', 'User administration source · activation and verification pending')
@section('workspace-notice')
<div class="preview-notice"><p>This protected route is not activated. Once separately approved and activated, explicit actions can change real accounts. Invitation delivery remains disabled. No role, permission or warehouse assignment is granted by this screen.</p></div>
@endsection
@section('content')
<section class="panel product-catalog master-catalog" data-user-administration data-endpoint="{{ $endpoint }}" data-actor-id="{{ $actorId }}" data-csrf="{{ csrf_token() }}"
    data-invitation-enabled="{{ ($invitationAvailable ?? false) ? 'true' : 'false' }}"
    @foreach($permissions as $action => $allowed) data-can-{{ $action }}="{{ $allowed ? 'true' : 'false' }}" @endforeach aria-label="Account administration">
    <h2>Accounts</h2>
    <p data-user-status role="status" aria-live="polite">JavaScript required. No account list loaded.</p>
    <p data-user-error role="alert" hidden></p>
    <fieldset data-user-list-controls disabled>
        <legend>Read current accounts</legend>
        <label>Name or email<input type="search" data-user-search maxlength="255" autocomplete="off" spellcheck="false"></label>
        <label>Account state<select data-user-state><option value="all">All states</option><option value="pending">Pending</option><option value="active">Active</option><option value="disabled">Disabled</option></select></label>
        <button type="button" data-user-list-load>Reload account list</button>
        <button type="button" data-user-list-reset>Clear filters</button>
        <button type="button" data-user-list-previous disabled>Previous page</button>
        <button type="button" data-user-list-next disabled>Next page</button>
    </fieldset>
    <p data-user-list-status role="status" aria-live="polite">No search performed.</p>
    <div class="catalog-table-scroll" role="region" aria-label="Account list" tabindex="0">
        <table><caption>At most 25 accounts per page · private administration data</caption>
            <thead><tr><th scope="col">ID</th><th scope="col">Name</th><th scope="col">Email</th><th scope="col">State</th><th scope="col">Access version</th><th scope="col">Action</th></tr></thead>
            <tbody data-user-rows></tbody>
        </table>
    </div>
    <section data-user-pending hidden aria-label="Unconfirmed account operation">
        <h3>Outcome needs reconciliation</h3><p data-user-pending-text></p>
        <p>Reload the list and select the corresponding account to inspect its current state. Do not repeat creation or send another state change while the result is unknown. A current account read does not prove which earlier request completed. Refreshing this tab loses in-memory reconciliation details.</p>
    </section>
    <fieldset data-user-selected-controls disabled>
        <legend>Selected account</legend>
        <p data-user-selected>No account selected.</p>
        <button type="button" data-user-review>Review state action</button>
        <pre data-user-review-text hidden tabindex="-1" aria-label="Account action review"></pre>
        <label><input type="checkbox" data-user-confirm disabled> I reviewed this account and the displayed state action.</label>
        @if($permissions['disable'] ?? false)<button type="button" data-user-disable disabled>Disable selected Active account</button>@endif
        @if($permissions['reactivate'] ?? false)<button type="button" data-user-reactivate disabled>Reactivate selected Disabled account</button>@endif
        @if($permissions['invite'] ?? false)<button type="button" data-user-invite disabled>{{ ($invitationAvailable ?? false) ? 'Issue 24-hour activation link' : 'Send invitation — delivery unavailable' }}</button>@endif
        <p data-user-activation-notice hidden>One-time 24h setup link: <a data-user-activation-link href="#">Open password setup page</a> (<code data-user-activation-path></code>)</p>
        <p>Self-disable and disabling the last Active administrator are forbidden. The server checks these rules again. Reactivation requires a new login/MFA and grants no new permissions. Pending accounts become Active only through the approved private invitation flow.</p>
    </fieldset>
    @if($permissions['create'] ?? false)
        <fieldset data-user-create-controls disabled>
            <legend>Create a Pending account</legend>
            <label>Name<input data-user-name maxlength="255" autocomplete="off"></label>
            <label>Email<input data-user-email type="email" maxlength="255" autocomplete="off" spellcheck="false"></label>
            <p>No password or activation token is entered or displayed here. Creation does not send an invitation or grant access.</p>
            <button type="button" data-user-create-review>Review Pending account</button>
            <pre data-user-create-review-text hidden tabindex="-1" aria-label="New account review"></pre>
            <label><input type="checkbox" data-user-create-confirm disabled> I reviewed these details for a new Pending account.</label>
            <button type="button" data-user-create disabled>Create Pending account</button>
        </fieldset>
    @endif
</section>
@endsection
