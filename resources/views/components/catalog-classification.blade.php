@props(['prefix', 'field', 'module', 'label'])
<div data-classification data-prefix="{{ $prefix }}" data-field="{{ $field }}">
    <label>{{ $label }} (optional)
        <select data-classification-select><option value="">None</option></select>
    </label>
    @can('catalog.'.$module.'.view')
        <label>Find {{ strtolower($label) }} by code or name
            <input data-classification-search type="search" maxlength="255" autocomplete="off">
        </label>
        <button type="button" data-classification-load data-endpoint="{{ route('catalog.'.$module.'.index', [], false) }}">Find active {{ strtolower($label) }}</button>
        <p>Up to 25 matches. Narrow your search if necessary; loading choices does not change your selection.</p>
    @else
        <p>Viewing available choices requires separate permission. An existing selection can be retained or cleared.</p>
    @endcan
</div>
