@extends('layouts.preview')
@section('title', $register_kind === 'purchase' ? 'Purchase Register' : 'Sales Register')
@section('workspace-mode', $register_kind === 'purchase' ? 'Purchase' : 'Sales')
@section('workspace-footer', $register_kind === 'purchase' ? 'Warehouse Purchase Register' : 'Warehouse Sales Register')
@section('content')
<section class="panel product-catalog">
    <h2>{{ $register_kind === 'purchase' ? 'Purchase Register' : 'Sales Register' }} · {{ $warehouse->code }} — {{ $warehouse->name }}</h2>
    <p>
        Period: <strong>{{ \Illuminate\Support\Carbon::parse($from_date)->format('d-m-Y') }} to {{ \Illuminate\Support\Carbon::parse($to_date)->format('d-m-Y') }}</strong> ·
        Documents: <strong>{{ $total_documents }}</strong> ({{ $active_documents }} active, {{ $reversed_documents }} reversed) ·
        Total effective: <strong>{{ $total_amount_bdt }} BDT</strong> ·
        Settled: <strong>{{ $total_settled_bdt }} BDT</strong> ·
        Outstanding: <strong>{{ $total_outstanding_bdt }} BDT</strong>
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Party-wise register summary" tabindex="0">
        <table>
            <caption>{{ $register_kind === 'purchase' ? 'Supplier' : 'Customer' }} summary (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">{{ $register_kind === 'purchase' ? 'Supplier' : 'Customer' }}</th>
                    <th scope="col">Documents</th>
                    <th scope="col">Reversed</th>
                    <th scope="col">Effective Total (BDT)</th>
                    <th scope="col">Settled (BDT)</th>
                    <th scope="col">Outstanding (BDT)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($by_party as $party)
                    <tr>
                        <th scope="row">{{ $party['party_code'] }} — {{ $party['party_name'] }}</th>
                        <td>{{ $party['document_count'] }}</td>
                        <td>{{ $party['reversed_count'] }}</td>
                        <td>{{ $party['total_amount_bdt'] }}</td>
                        <td>{{ $party['total_settled_bdt'] }}</td>
                        <td><strong>{{ $party['total_outstanding_bdt'] }}</strong></td>
                    </tr>
                @empty
                    <tr><td colspan="6">No posted {{ $register_kind === 'purchase' ? 'supplier bills' : 'sales invoices' }} in this period.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Posted register documents" tabindex="0">
        <table>
            <caption>Posted {{ $register_kind === 'purchase' ? 'Supplier Bills' : 'Sales Invoices' }} (BDT)</caption>
            <thead>
                <tr>
                    <th scope="col">Posting Date</th>
                    <th scope="col">Document</th>
                    <th scope="col">Journal Entry</th>
                    <th scope="col">{{ $register_kind === 'purchase' ? 'Supplier' : 'Customer' }}</th>
                    <th scope="col">Posted (BDT)</th>
                    @if($register_kind === 'sales')<th scope="col">Credit notes (BDT)</th><th scope="col">Refunds (BDT)</th><th scope="col">Credit transfer (out + / in − BDT)</th>@else<th scope="col">Debit notes (BDT)</th><th scope="col">Refunds received (BDT)</th><th scope="col">Credit transfer (out + / in − BDT)</th>@endif
                    <th scope="col">Effective (BDT)</th>
                    <th scope="col">Settled (BDT)</th>
                    <th scope="col">Outstanding (BDT)</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($documents as $document)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($document['posting_date'])->format('d-m-Y') }}</td>
                        <th scope="row"><code>{{ $document['document_key'] }}</code></th>
                        <td>#{{ $document['journal_entry_id'] }}</td>
                        <td>{{ $document['party_code'] }} — {{ $document['party_name'] }}</td>
                        <td>{{ $document['posted_amount_bdt'] }}</td>
                        @if($register_kind === 'sales')<td>{{ $document['credited_bdt'] ?? '0.00' }}</td><td>{{ $document['refunded_bdt'] ?? '0.00' }}</td><td>{{ $document['credit_movement_bdt'] ?? '0.00' }}</td>@else<td>{{ $document['debited_bdt'] ?? '0.00' }}</td><td>{{ $document['refunded_bdt'] ?? '0.00' }}</td><td>{{ $document['credit_movement_bdt'] ?? '0.00' }}</td>@endif
                        <td>{{ $document['effective_amount_bdt'] }}</td>
                        <td>{{ $document['settled_bdt'] }}</td>
                        <td><strong>{{ $document['outstanding_bdt'] }}</strong></td>
                        <td>{{ $document['status'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="12">No posted documents recorded for this warehouse and period.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
