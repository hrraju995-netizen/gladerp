@extends('layouts.preview')
@section('title', 'Financial Export — '.$kind_label)
@section('workspace-mode', 'Accounting')
@section('workspace-footer', 'Audited Financial Report Export')
@section('content')
<section class="panel product-catalog">
    <h2>{{ $kind_label }} Export · @if($from_date !== null){{ \Illuminate\Support\Carbon::parse($from_date)->format('d-m-Y') }} to @endif{{ \Illuminate\Support\Carbon::parse($to_date)->format('d-m-Y') }}</h2>
    <p>
        Export Key: <code>{{ $export_key }}</code> ·
        Rows: <strong>{{ $row_count }}</strong> ·
        SHA-256 Digest: <code>{{ $payload_sha256 }}</code>
    </p>
    <p>
        @foreach($summary as $label => $value)
            {{ str_replace('_', ' ', ucfirst($label)) }}: <strong>{{ $value }}</strong>@if(! $loop->last) · @endif
        @endforeach
    </p>

    <div class="catalog-table-scroll" role="region" aria-label="Exported financial report rows" tabindex="0">
        <table>
            <caption>{{ $kind_label }} Printable &amp; Audited Export (BDT)</caption>
            <thead>
                <tr>
                    @foreach($headers as $header)
                        <th scope="col">{{ $header }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse($rows as $row)
                    <tr>
                        @foreach($row as $cell)
                            <td>{{ $cell }}</td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($headers) }}">No posted rows matched this financial export scope.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="section-note">CSV exports neutralize spreadsheet formula injection, and every export logs an immutable audit event with SHA-256 verification. Live export execution remains disabled until Q30/Q33 policy rules and an explicit FinancialReportExportAuthorization binding are approved.</p>
</section>
@endsection
