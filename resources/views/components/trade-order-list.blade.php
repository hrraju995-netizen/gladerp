@props(['kind', 'endpoint' => null, 'openable' => false])

<section class="panel product-catalog" data-trade-order-list data-kind="{{ $kind }}"
    @if($endpoint) data-order-list-url="{{ $endpoint }}" @endif @if($openable) data-list-openable @endif aria-label="Order list and search">
    <div class="panel-heading"><h2>{{ $kind === 'purchase' ? 'Purchase' : 'Sales' }} Order list</h2><span class="outline-label">READ ONLY</span></div>
    <p>Order key একটি internal identity; এটি business document number নয়। State, warehouse ও party দিয়ে filter করুন। বাস্তব access server-এর permission ও warehouse assignment অনুযায়ী সীমাবদ্ধ হবে।</p>
    <p data-list-status role="status" aria-live="polite">{{ $endpoint ? 'JavaScript প্রস্তুত হলে Search ব্যবহার করুন।' : 'Preview only — database সংযুক্ত নয়; কোনো saved Order load করা হয়নি। Search নিষ্ক্রিয়।' }}</p>
    <p data-list-error role="alert" hidden></p>
    <fieldset data-list-controls disabled>
        <legend>Order filters</legend>
        <div class="master-draft-fields">
            <label>State<select data-list-state><option value="all">All states</option><option value="draft">Draft</option><option value="submitted">Submitted</option><option value="approved">Approved</option></select></label>
            <label>Warehouse ID<input data-list-warehouse inputmode="numeric" maxlength="19" autocomplete="off"></label>
            <label>{{ $kind === 'purchase' ? 'Supplier' : 'Customer' }} ID<input data-list-party inputmode="numeric" maxlength="19" autocomplete="off"></label>
            <label>Exact Order key<input data-list-key maxlength="36" autocomplete="off" spellcheck="false"></label>
        </div>
        <button type="button" data-list-search>Search orders</button>
        <button type="button" data-list-reset>Reset filters</button>
    </fieldset>
    <div class="catalog-table-scroll" role="region" aria-label="Order search results" tabindex="0" data-list-results aria-busy="false">
        <table><caption>সর্বোচ্চ ২৫টি Order প্রতি page; নতুন পরিবর্তনে page-এর ফল সরে যেতে পারে।</caption>
            <thead><tr><th scope="col">Order key</th><th scope="col">Warehouse ID</th><th scope="col">{{ $kind === 'purchase' ? 'Supplier' : 'Customer' }} ID</th><th scope="col">State</th><th scope="col">Version</th>@if($openable)<th scope="col">Action</th>@endif</tr></thead>
            <tbody data-list-rows></tbody>
        </table>
    </div>
    <p data-list-empty hidden>এই filter অনুযায়ী কোনো accessible Order পাওয়া যায়নি। অন্য warehouse-এর Order-এর অস্তিত্ব এই ফল জানায় না।</p>
    <nav aria-label="Order result pages">
        <button type="button" data-list-previous disabled>Previous page</button>
        <span data-list-page>No search performed</span>
        <button type="button" data-list-next disabled>Next page</button>
    </nav>
    <p>এখান থেকে save, submit, approve বা posting করা যায় না। কোনো action-এর আগে server থেকে Order আবার load ও authorize করতে হবে।</p>
</section>
