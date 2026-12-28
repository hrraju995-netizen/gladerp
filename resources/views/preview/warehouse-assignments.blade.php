@extends('layouts.preview')
@section('title', 'Warehouse assignments')
@section('description', 'Administrator assignment review and controlled replacement')
@section('workspace-mode', 'Protected administration')
@section('workspace-footer', 'Assignment integration source · runtime verification pending')
@section('workspace-notice')
    <div class="preview-notice"><p>Activation is pending approval and verification. Once enabled, Save changes real assignments. Assignment does not grant action permissions, activate accounts or change stock. Directory results are limited to identities for assignment administration.</p></div>
@endsection
@section('content')
<section class="panel product-catalog master-catalog" data-assignment-workspace data-endpoint="{{ route('catalog.warehouse-assignments.show', ['user' => '__USER__'], false) }}" data-csrf="{{ csrf_token() }}" aria-label="Warehouse assignments">
    <p data-status role="status" aria-live="polite">JavaScript asset required. No data loaded.</p>
    <fieldset data-controls disabled>
        <legend>Load current assignments</legend>
        <section data-directory="users" data-directory-endpoint="{{ route('catalog.warehouse-assignments.users', [], false) }}" aria-label="Find user">
            <label>Find user by name <input data-directory-search type="search" maxlength="255" autocomplete="off"></label>
            <button type="button" data-directory-load>Search users</button>
            <ul data-directory-results></ul>
            <p data-directory-page>No search performed.</p>
            <button type="button" data-directory-previous disabled>Previous</button><button type="button" data-directory-next disabled>Next</button>
        </section>
        <label>User ID <input data-user-id inputmode="numeric" maxlength="19" autocomplete="off" aria-describedby="assignment-user-hint"></label>
        <p id="assignment-user-hint">Choose a search result or enter a known ID, then load current assignments. Verify both name and ID; duplicate names are possible.</p>
        <button type="button" data-load>Load user assignments</button>
        <section data-current hidden>
            <h2>Current user and assignments</h2>
            <p data-user-summary></p>
            <p data-current-list></p>
            @can('security.warehouse-assignments.manage')
                <section data-directory="warehouses" data-directory-endpoint="{{ route('catalog.warehouse-assignments.warehouses', [], false) }}" aria-label="Find active warehouse">
                    <label>Find active warehouse by code or name <input data-directory-search type="search" maxlength="255" autocomplete="off"></label>
                    <button type="button" data-directory-load>Search warehouses</button>
                    <ul data-directory-results></ul>
                    <p data-directory-page>No search performed.</p>
                    <button type="button" data-directory-previous disabled>Previous</button><button type="button" data-directory-next disabled>Next</button>
                </section>
                <label>Desired warehouse IDs — one per line<textarea data-warehouse-ids rows="7" maxlength="21000" autocomplete="off" aria-describedby="assignment-selection-hint"></textarea></label>
                <p id="assignment-selection-hint">This replaces the complete assignment set. Keep IDs that should remain. An empty selection removes every assignment. New assignments require active warehouses.</p>
                <button type="button" data-review>Review changes</button>
                <div data-review-panel hidden tabindex="-1">
                    <h3>Review before saving</h3>
                    <p data-added></p><p data-removed></p>
                    <p data-removal-warning hidden><strong>All warehouse assignments will be removed.</strong></p>
                    <label class="master-confirm"><input type="checkbox" data-confirm> I verified the user and the complete warehouse selection.</label>
                    <button type="button" data-save disabled>Save assignments</button>
                </div>
            @endcan
        </section>
    </fieldset>
</section>
@endsection
