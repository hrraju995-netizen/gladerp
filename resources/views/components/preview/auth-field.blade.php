@props(['id', 'label', 'type' => 'text', 'hint', 'error' => null, 'inputmode' => null, 'maxlength' => null])
<div class="auth-field">
    <label for="{{ $id }}">{{ $label }} <span class="auth-required">(required)</span></label>
    <input
        id="{{ $id }}"
        type="{{ $type }}"
        disabled
        autocomplete="off"
        @if($inputmode) inputmode="{{ $inputmode }}" @endif
        @if($maxlength) maxlength="{{ $maxlength }}" @endif
        aria-required="true"
        aria-describedby="{{ $id }}-hint{{ $error ? ' '.$id.'-error' : '' }}"
        @if($error) aria-invalid="true" @endif
    >
    <p id="{{ $id }}-hint" class="auth-hint">{{ $hint }}</p>
    @if($error)
        <p id="{{ $id }}-error" class="auth-field-error">{{ $error }}</p>
    @endif
</div>
