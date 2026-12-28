@extends('layouts.preview')
@section('title', 'Inventory valuation & costing')
@section('description', 'Weighted Average (WAC) and FIFO stock valuation, COGS, and cost baselines')
@section('workspace-mode', 'Protected inventory valuation')
@section('workspace-footer', 'Inventory valuation source · route activation pending')
@section('workspace-notice')
<div class="preview-notice"><p>This protected stock valuation route is not activated. Opening and adjustment cost baselines must be backed by physical or cutover evidence; transfer movements conserve BDT valuation across dispatches and partial receipts.</p></div>
@endsection
@section('content')
<section class="panel product-catalog master-catalog" data-stock-valuation data-report-endpoint="{{ $reportEndpoint }}" data-baseline-endpoint="{{ $baselineEndpoint }}" data-actor-id="{{ $actorId }}" data-csrf="{{ csrf_token() }}"
    data-can-manage="{{ ($permissions['manage'] ?? false) ? 'true' : 'false' }}" aria-label="Stock valuation report">
    <h2>Warehouse Stock Valuation (WAC / FIFO)</h2>
    <p data-valuation-status role="status" aria-live="polite">JavaScript required. No valuation snapshot loaded.</p>
    <fieldset data-valuation-controls disabled>
        <legend>Valuation parameters</legend>
        <label>Warehouse ID<input type="number" min="1" data-valuation-warehouse disabled></label>
        <label>Costing method
            <select data-valuation-method disabled>
                @foreach($methods as $method)
                    <option value="{{ $method['value'] }}">{{ $method['label'] }}</option>
                @endforeach
            </select>
        </label>
        <label>As of date<input type="date" data-valuation-date disabled></label>
        <button type="button" data-valuation-load disabled>Load valuation snapshot</button>
    </fieldset>
    @if($permissions['manage'] ?? false)
        <fieldset data-valuation-baseline-controls disabled>
            <legend>Record opening or adjustment unit cost baseline</legend>
            <label>Baseline kind<select data-valuation-baseline-kind disabled><option value="opening">Opening Stock</option><option value="adjustment_in">Stock Adjustment In</option></select></label>
            <label>Ledger entry ID<input type="number" min="1" data-valuation-entry-id disabled></label>
            <label>Unit cost (BDT)<input type="text" data-valuation-unit-cost maxlength="32" disabled></label>
            <label>Evidence reference<input type="text" data-valuation-evidence maxlength="120" disabled></label>
            <button type="button" data-valuation-baseline-save disabled>Record cost baseline</button>
        </fieldset>
    @endif
</section>
@endsection
