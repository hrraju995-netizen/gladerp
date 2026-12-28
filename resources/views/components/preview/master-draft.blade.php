@props(['kind', 'heading', 'description', 'fields', 'notes'])
<section class="panel master-draft" data-master-draft="{{ $kind }}" aria-labelledby="{{ $kind }}-draft-title">
    <div class="panel-heading"><div><p class="eyebrow">MASTER DATA / DRAFT REVIEW</p><h2 id="{{ $kind }}-draft-title">{{ $heading }}</h2></div><span class="subtle-tag">Not saved</span></div>
    <div class="master-draft-body">
        <p>{{ $description }}</p>
        <p class="master-draft-note">এটি browser-memory draft। কোনো request পাঠানো বা database-এ সংরক্ষণ করা হয় না। Reload করলে মুছে যাবে। বাস্তব ব্যক্তিগত তথ্য লিখবেন না।</p>
        <div class="master-draft-fields">
            @foreach ($fields as $field)
                <div class="master-draft-field">
                    <label for="{{ $kind }}-{{ $field['key'] }}">{{ $field['label'] }} @if($field['required'] ?? false)<span>(required for draft)</span>@endif</label>
                    <input id="{{ $kind }}-{{ $field['key'] }}" data-draft-field="{{ $field['key'] }}" data-label="{{ $field['label'] }}" data-required="{{ ($field['required'] ?? false) ? 'true' : 'false' }}" @if($field['required'] ?? false) aria-required="true" @endif type="{{ $field['type'] ?? 'text' }}" autocomplete="off" disabled aria-describedby="{{ $kind }}-{{ $field['key'] }}-hint {{ $kind }}-{{ $field['key'] }}-error">
                    <p id="{{ $kind }}-{{ $field['key'] }}-hint" class="master-draft-hint">{{ $field['hint'] }}</p>
                    <p id="{{ $kind }}-{{ $field['key'] }}-error" class="master-draft-error" data-field-error="{{ $field['key'] }}" hidden></p>
                </div>
            @endforeach
        </div>
        <div class="master-draft-actions"><button type="button" data-draft-review disabled>Review draft</button><button type="button" data-draft-clear disabled>Clear draft</button><button type="button" disabled>Save — database integration pending</button></div>
        <p data-draft-status role="status" aria-live="polite">Draft controls require the updated JavaScript asset.</p>
        <div data-draft-result hidden tabindex="-1"><h3>Draft review — not a saved record</h3><dl data-draft-summary></dl><p>Uniqueness, permissions ও database constraints যাচাই হয়নি।</p></div>
        <ul class="master-draft-notes">@foreach($notes as $note)<li>{{ $note }}</li>@endforeach</ul>
    </div>
</section>
