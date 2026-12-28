@extends('layouts.preview')
@section('title', $title)
@section('description', 'Find, prepare and independently approve single-warehouse quantity orders.')
@section('workspace-mode', 'Protected Order workspace')
@section('workspace-footer', 'Order workflow source · activation and runtime verification pending')
@section('workspace-notice')
<div class="preview-notice"><p>This protected route is not activated. Once approved and activated, Save writes real documents. Approval does not post stock or accounts. Pricing, tax, receipt/delivery and financial posting are separate workflows.</p></div>
@endsection
@section('content')
<div data-trade-order-workspace data-kind="{{ $kind }}" data-endpoint="{{ $endpoint }}" data-csrf="{{ csrf_token() }}"
    @foreach($permissions as $action => $allowed) data-can-{{ $action }}="{{ $allowed ? 'true' : 'false' }}" @endforeach>
    <x-trade-order-list :kind="$kind" :endpoint="$endpoint" :openable="true" />
    <section class="panel product-catalog master-catalog" aria-label="Order editor">
        <h2>Order document</h2>
        <p data-work-status role="status" aria-live="polite">JavaScript required. No Order loaded.</p>
        <p data-work-error role="alert" hidden></p>
        @can($kind.'.fulfilments.view')
            @if(\Illuminate\Support\Facades\Route::has('trade.fulfilment-drafts.workspace'))
                <p><a data-work-fulfilment-link hidden
                    data-work-fulfilment-template="{{ route('trade.fulfilment-drafts.workspace', ['kind' => $kind, 'order' => '00000000-0000-4000-8000-000000000000'], false) }}">{{ $kind === 'purchase' ? 'Open Goods Receipt drafts' : 'Open Delivery drafts' }}</a></p>
            @endif
        @endcan
        <fieldset data-work-controls disabled>
            <legend>Find or prepare an Order</legend>
            <label>Exact internal Order key<input data-work-key maxlength="36" autocomplete="off" spellcheck="false"></label>
            <button type="button" data-work-load>Load / reload Order</button>
            @if($permissions['create'])<button type="button" data-work-new>New draft</button>@endif
            <p data-work-current>No document selected.</p>
            <fieldset data-work-details disabled>
                <legend>Draft contents</legend>
                <div class="master-draft-fields">
                    <label>{{ $kind === 'purchase' ? 'Supplier' : 'Customer' }} ID<input data-work-party inputmode="numeric" maxlength="19" autocomplete="off"></label>
                    <label>Warehouse ID<input data-work-warehouse inputmode="numeric" maxlength="19" autocomplete="off"></label>
                </div>
                <p>Search the directories below when your permissions allow it, or use existing directory IDs. Warehouse results follow the server's assignment scope. The server checks active references and assignment again on Save. Quantity has at most 18 integer and 6 decimal digits; different product units are not totalled.</p>
                @foreach(['party' => [$kind === 'purchase' ? 'suppliers' : 'customers', $kind === 'purchase' ? 'Supplier' : 'Customer'], 'warehouse' => ['warehouses', 'Warehouse'], 'product' => ['products', 'Product']] as $target => [$module, $directoryTitle])
                    @can('catalog.'.$module.'.view')
                        @if(\Illuminate\Support\Facades\Route::has('catalog.'.$module.'.index'))
                            <details data-order-directory data-directory-target="{{ $target }}" data-directory-module="{{ $module }}"
                                data-directory-endpoint="{{ route('catalog.'.$module.'.index', [], false) }}">
                                <summary>Find {{ $directoryTitle }}</summary>
                                <label>{{ $directoryTitle }} code or name<input data-directory-search maxlength="255" autocomplete="off"></label>
                                <button type="button" data-directory-find disabled>Search {{ $directoryTitle }}</button>
                                <p data-directory-status role="status" aria-live="polite">No search performed. Selecting a record changes this unsaved draft only.</p>
                                <div class="catalog-table-scroll" role="region" aria-label="{{ $directoryTitle }} search results" tabindex="0">
                                    <table><caption>Active {{ $module }} · at most 25 results per page</caption>
                                        <thead><tr><th scope="col">ID</th><th scope="col">Code</th><th scope="col">Name</th>@if($target === 'product')<th scope="col">Stockkeeping unit</th>@endif<th scope="col">Action</th></tr></thead>
                                        <tbody data-directory-rows></tbody>
                                    </table>
                                </div>
                                <button type="button" data-directory-previous disabled>Previous page</button>
                                <button type="button" data-directory-next disabled>Next page</button>
                            </details>
                        @endif
                    @endcan
                @endforeach
                <div class="catalog-table-scroll" role="region" aria-label="Order line editor" tabindex="0">
                    <table><caption>Quantity lines — no price or tax calculation</caption><thead><tr><th scope="col">Product ID</th><th scope="col">Quantity</th><th scope="col">Action</th></tr></thead><tbody data-work-lines></tbody></table>
                </div>
                <button type="button" data-work-add>Add line</button>
            </fieldset>
            <button type="button" data-work-review>Review contents</button>
            <section data-work-review-panel hidden tabindex="-1" aria-label="Review before action">
                <h3>Review Order quantities</h3>
                <p>Review reflects the editor contents. IDs are internal references; names and current availability are not verified here. No stock or financial posting occurs by reviewing.</p>
                <div class="quantity-document-review" data-work-review-text></div>
            </section>
            <label class="master-confirm"><input type="checkbox" data-work-confirm disabled> I reviewed these contents and confirm the selected action.</label>
            @foreach(['create' => 'Save new draft', 'edit' => 'Save draft changes', 'submit' => 'Submit for review', 'approve' => 'Approve — no stock posting', 'return' => 'Return submitted Order to draft'] as $action => $label)
                @if($permissions[$action] ?? false)<button type="button" data-work-action="{{ $action }}" disabled>{{ $label }}</button>@endif
            @endforeach
        </fieldset>
        <section data-work-pending hidden aria-label="Unconfirmed request">
            <h3>Outcome needs reconciliation</h3>
            <p data-work-pending-text></p>
            <button type="button" data-work-retry hidden>Retry identical create request</button>
            <button type="button" data-work-reconcile>Reload the affected Order</button>
            <p>Do not create a replacement Order while the result is unknown. Keep the displayed internal key for reconciliation. Refreshing this tab loses unsaved contents and the in-memory retry request.</p>
        </section>
        <p>Submit locks direct editing. An explicitly authorized user can return a submitted Order to draft for correction; it must be submitted and independently approved again. Creator, latest editor and submitter cannot approve their own Order. All permissions and current-version checks are enforced again by the server. Approved Orders cannot be reopened here. Cancellation and posting are unavailable.</p>
        <p>Receipt / Delivery drafts are available only from a loaded approved Order with no unsaved or unconfirmed changes. The destination checks its own permissions and warehouse access again.</p>
    </section>
</div>
@endsection
