@extends('layouts.preview')
@section('title', 'Fiscal Period Locks')
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'Fiscal Period Close & Reopen Controls')
@section('content')
<section class="panel product-catalog">
    <h2>Fiscal Period Locks · {{ $fiscal_year_code }}</h2>
    <p>
        Active Locked Windows: <strong>{{ $active_lock_count }}</strong> ·
        Governance Executions: <strong>{{ $total_executions }}</strong> ({{ $lock_executions }} locks, {{ $reopen_executions }} reopens)
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Active locked fiscal windows" tabindex="0">
        <table>
            <caption>Currently Enforced Period Locks (fiscal_period_locks)</caption>
            <thead>
                <tr>
                    <th scope="col">Lock ID</th>
                    <th scope="col">Window</th>
                    <th scope="col">Reason</th>
                    <th scope="col">Locked By</th>
                    <th scope="col">Locked At (UTC)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($active_locks as $lock)
                    <tr>
                        <th scope="row">#{{ $lock['id'] }}</th>
                        <td>{{ \Illuminate\Support\Carbon::parse($lock['start_date'])->format('d-m-Y') }} to {{ \Illuminate\Support\Carbon::parse($lock['end_date'])->format('d-m-Y') }}</td>
                        <td>{{ $lock['reason'] }}</td>
                        <td>User #{{ $lock['locked_by'] }}</td>
                        <td>{{ $lock['locked_at'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5">No active fiscal period locks enforced for {{ $fiscal_year_code }}.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Fiscal period lock and reopen history" tabindex="0">
        <table>
            <caption>Immutable Close &amp; Reopen Execution History</caption>
            <thead>
                <tr>
                    <th scope="col">Executed At (UTC)</th>
                    <th scope="col">Action</th>
                    <th scope="col">Window</th>
                    <th scope="col">Lock ID</th>
                    <th scope="col">Request Key</th>
                    <th scope="col">Reason</th>
                    <th scope="col">Executed By</th>
                </tr>
            </thead>
            <tbody>
                @forelse($history as $event)
                    <tr>
                        <td>{{ $event['executed_at'] }}</td>
                        <td>{{ $event['action_label'] }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($event['start_date'])->format('d-m-Y') }} to {{ \Illuminate\Support\Carbon::parse($event['end_date'])->format('d-m-Y') }}</td>
                        <td>#{{ $event['lock_id'] }}</td>
                        <th scope="row"><code>{{ $event['request_key'] }}</code></th>
                        <td>{{ $event['reason'] }}</td>
                        <td>User #{{ $event['executed_by'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7">No fiscal period close or reopen executions recorded for {{ $fiscal_year_code }}.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="section-note">Closing or reopening a fiscal period requires independent approval and preserves an immutable audit record even after a lock row is reopened. Live execution remains disabled until Q11/Q29 rules and an explicit FiscalPeriodControlAuthorization binding are approved.</p>
</section>
@endsection
