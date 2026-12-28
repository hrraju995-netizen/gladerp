@props(['title', 'description', 'compact' => false])
<div @class(['empty-state', 'empty-compact' => $compact])>
    <div class="empty-illustration" aria-hidden="true"><svg viewBox="0 0 80 72" fill="none"><rect x="12" y="17" width="56" height="43" rx="7"/><path d="M12 29h56M28 17v12M52 17v12M27 43h26M32 50h16"/><path d="m29 17 5-8h12l5 8"/></svg></div>
    <h3>{{ $title }}</h3><p>{{ $description }}</p><span class="empty-label">ডেটা সংযুক্তির অপেক্ষায়</span>
</div>
