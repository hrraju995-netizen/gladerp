@extends('layouts.preview')
@section('title', 'Warehouse Low-Stock Alerts')
@section('workspace-mode', 'Inventory')
@section('workspace-footer', 'Warehouse Low-Stock Thresholds & Alerts')
@section('content')
<section class="panel product-catalog">
    <h2>Warehouse Low-Stock Alerts · {{ $warehouse_code }} — {{ $warehouse_name }}</h2>
    <p>
        Evaluation Basis: <strong>{{ $basis }}</strong> ·
        Configured Thresholds: <strong>{{ $configured_thresholds }}</strong> ·
        Triggered Alerts: <strong>{{ $triggered_alerts }}</strong>
        (Out of Stock: {{ $out_of_stock_count }}, Below Minimum: {{ $below_minimum_count }}, At Minimum: {{ $at_minimum_count }}) ·
        Acknowledged: <strong>{{ $acknowledged_alerts }}</strong> / Unacknowledged: <strong>{{ $unacknowledged_alerts }}</strong>
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Triggered warehouse low-stock alerts" tabindex="0">
        <table>
            <caption>Triggered Low-Stock Items Derived from Authoritative Ledger On-Hand Balances</caption>
            <thead>
                <tr>
                    <th scope="col">Product</th>
                    <th scope="col">Unit</th>
                    <th scope="col">Severity</th>
                    <th scope="col">On-Hand</th>
                    <th scope="col">Minimum</th>
                    <th scope="col">Shortfall</th>
                    <th scope="col">Reorder Target</th>
                    <th scope="col">Suggested Replenishment</th>
                    <th scope="col">Acknowledgment</th>
                </tr>
            </thead>
            <tbody>
                @forelse($alerts as $alert)
                    <tr>
                        <th scope="row">{{ $alert['product_code'] }} — {{ $alert['product_name'] }}</th>
                        <td>{{ $alert['unit'] }}</td>
                        <td>{{ $alert['severity'] }}</td>
                        <td>{{ $alert['on_hand_quantity'] }}</td>
                        <td>{{ $alert['minimum_quantity'] }}</td>
                        <td><strong>{{ $alert['shortfall_quantity'] }}</strong></td>
                        <td>{{ $alert['reorder_target_quantity'] ?? '—' }}</td>
                        <td>{{ $alert['suggested_replenishment_quantity'] }}</td>
                        <td>
                            @if($alert['is_acknowledged'])
                                Acknowledged ({{ $alert['acknowledged_at'] }}): {{ $alert['acknowledgment_note'] }}
                            @else
                                Unacknowledged
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9">No low-stock thresholds triggered for {{ $warehouse_code }}.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="section-note">On-hand balances are evaluated strictly from stock_ledger_entries (on_hand basis only); no silent default thresholds are invented. External notification channels, recipients, and deduplication (Q36) remain disabled until LowStockAlertDelivery is explicitly bound.</p>
</section>
@endsection
