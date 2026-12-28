@extends('layouts.preview')
@section('title', 'Role & user permissions')
@section('description', 'ERP role assignment and user-wise permission overrides')
@section('workspace-mode', 'Protected role & user permission matrix')
@section('workspace-footer', 'Permission matrix source · route activation pending')
@section('workspace-notice')
<div class="preview-notice"><p>This protected permission matrix route is not activated. Built-in roles define baseline access and explicit user overrides allow fine-grained grant or revoke controls. Self-modification is always forbidden.</p></div>
@endsection
@section('content')
<section class="panel product-catalog master-catalog" data-user-permissions data-endpoint="{{ $endpoint }}" data-actor-id="{{ $actorId }}" data-csrf="{{ csrf_token() }}"
    data-can-manage="{{ ($permissions['manage'] ?? false) ? 'true' : 'false' }}" aria-label="Role and user permissions">
    <h2>User Permission Matrix</h2>
    <p data-permission-status role="status" aria-live="polite">JavaScript required. No permission profile loaded.</p>
    <p data-permission-error role="alert" hidden></p>
    <fieldset data-permission-list-controls disabled>
        <legend>Users and assigned roles</legend>
        <button type="button" data-permission-load>Reload permission list</button>
        <button type="button" data-permission-previous disabled>Previous page</button>
        <button type="button" data-permission-next disabled>Next page</button>
    </fieldset>
    <div class="catalog-table-scroll" role="region" aria-label="User permission directory" tabindex="0">
        <table><caption>At most 25 users per page · security matrix</caption>
            <thead><tr><th scope="col">ID</th><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Roles</th><th scope="col">Overrides</th><th scope="col">Version</th></tr></thead>
            <tbody data-permission-rows></tbody>
        </table>
    </div>
    <fieldset data-permission-editor disabled>
        <legend>Selected user permissions</legend>
        <p data-permission-selected>No user selected.</p>
        <div data-permission-roles>
            @foreach($roles as $role)
                <label><input type="checkbox" data-permission-role="{{ $role['value'] }}" disabled> {{ $role['label'] }}</label>
            @endforeach
        </div>
        <label>Grant override abilities<textarea data-permission-grants rows="3" maxlength="8000" disabled></textarea></label>
        <label>Revoke override abilities<textarea data-permission-revokes rows="3" maxlength="8000" disabled></textarea></label>
        <label>Audit reason<input type="text" data-permission-reason maxlength="255" autocomplete="off" disabled></label>
        @if($permissions['manage'] ?? false)
            <button type="button" data-permission-save disabled>Save permission profile</button>
        @endif
    </fieldset>
</section>
@endsection
