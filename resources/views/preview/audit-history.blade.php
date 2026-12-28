@extends('layouts.preview')
@section('title', 'Audit History')
@section('workspace-mode', 'Governance')
@section('workspace-footer', 'Immutable Audit History (Redacted)')
@section('content')
<section class="panel product-catalog">
    @if(\Illuminate\Support\Facades\Route::has('audit.history.stream'))
        <nav class="master-draft-tabs" aria-label="Audit history streams">
            @foreach(\App\AuditEventStream::cases() as $streamCase)
                <a href="{{ route('audit.history.stream', ['stream' => $streamCase->value]) }}"
                   @if($stream === $streamCase->value) aria-current="page" @endif>
                    {{ $streamCase->label() }}
                </a>
            @endforeach
        </nav>
    @endif
    <h2>Audit History · {{ $stream_label }}</h2>
    <p>
        Stream: <code>{{ $stream }}</code> ·
        Page: <strong>{{ $page }}</strong> ·
        More pages: <strong>{{ $has_more ? 'Yes' : 'No' }}</strong>
        @if($filters['entity_key'] !== null)
            · Entity: <code>{{ $filters['entity_key'] }}</code>
        @endif
        @if($filters['actor_id'] !== null)
            · Actor: <strong>#{{ $filters['actor_id'] }}</strong>
        @endif
        @if($filters['from_date'] !== null || $filters['to_date'] !== null)
            · Window:
            {{ $filters['from_date'] !== null ? \Illuminate\Support\Carbon::parse($filters['from_date'])->format('d-m-Y') : 'Start' }}
            to
            {{ $filters['to_date'] !== null ? \Illuminate\Support\Carbon::parse($filters['to_date'])->format('d-m-Y') : 'Latest' }}
        @endif
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Immutable audit events" tabindex="0">
        <table>
            <caption>Redacted audit events (Asia/Dhaka)</caption>
            <thead>
                <tr>
                    <th scope="col">Event #</th>
                    <th scope="col">Recorded At (Asia/Dhaka)</th>
                    <th scope="col">Entity</th>
                    <th scope="col">Version</th>
                    <th scope="col">Action</th>
                    <th scope="col">Actor</th>
                    <th scope="col">Reason</th>
                    <th scope="col">Changed Fields</th>
                </tr>
            </thead>
            <tbody>
                @forelse($events as $event)
                    <tr>
                        <th scope="row">#{{ $event['event_id'] }}</th>
                        <td>{{ \Illuminate\Support\Carbon::parse($event['recorded_at'])->timezone('Asia/Dhaka')->format('d-m-Y H:i') }}</td>
                        <td><code>{{ $event['entity_key'] }}</code></td>
                        <td>v{{ $event['after_version'] }}</td>
                        <td>{{ ucfirst($event['action']) }}</td>
                        <td>{{ $event['actor_name'] }} (#{{ $event['actor_id'] }})</td>
                        <td>{{ $event['reason'] ?? '—' }}</td>
                        <td>
                            @forelse($event['changed_fields'] as $field)
                                <code>{{ $field }}</code>@if(! $loop->last), @endif
                            @empty
                                <span>None</span>
                            @endforelse
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8">No audit events recorded for this stream and filter set.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="section-note">Audit records are strictly read-only and immutable; credentials, tokens, secrets, recovery codes, and internal hashes are automatically redacted (Q30).</p>
</section>
@endsection
