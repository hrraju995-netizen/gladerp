@extends('layouts.preview')
@section('title', 'Company Settings')
@section('workspace-mode', 'Administration')
@section('workspace-footer', 'Single-Company Profile & Locked Regional Defaults')
@section('content')
<section class="panel product-catalog">
    <h2>Company Profile &amp; Regional Settings</h2>

    @if($profile === null)
        <p class="section-note">No company profile has been initialized yet. An authorized administrator must initialize the single-company profile before editing.</p>
    @else
        <p>Version: <strong>v{{ $profile->version }}</strong> · Last updated by user #{{ $profile->updatedBy }}</p>

        <div class="catalog-table-scroll" role="region" aria-label="Company profile details" tabindex="0">
            <table>
                <caption>Company Identity &amp; Contact Profile</caption>
                <thead>
                    <tr>
                        <th scope="col">Setting</th>
                        <th scope="col">Value</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><th scope="row">Company name</th><td>{{ $profile->companyName }}</td></tr>
                    <tr><th scope="row">Legal name</th><td>{{ $profile->legalName ?? 'Not set' }}</td></tr>
                    <tr><th scope="row">Phone</th><td>{{ $profile->phone ?? 'Not set' }}</td></tr>
                    <tr><th scope="row">Email</th><td>{{ $profile->email ?? 'Not set' }}</td></tr>
                    <tr><th scope="row">Address</th><td>{{ $profile->address ?? 'Not set' }}</td></tr>
                    <tr><th scope="row">Tax / BIN registration</th><td>{{ $profile->taxRegistrationNumber ?? 'Not set' }}</td></tr>
                </tbody>
            </table>
        </div>
    @endif

    <div class="catalog-table-scroll" role="region" aria-label="Locked Bangladesh regional defaults" tabindex="0">
        <table>
            <caption>Locked Regional &amp; Fiscal Defaults</caption>
            <thead>
                <tr>
                    <th scope="col">Parameter</th>
                    <th scope="col">Enforced Value</th>
                </tr>
            </thead>
            <tbody>
                <tr><th scope="row">Currency</th><td><strong>{{ \App\CompanySettingsProfile::CURRENCY_CODE }}</strong></td></tr>
                <tr><th scope="row">Timezone</th><td><strong>{{ \App\CompanySettingsProfile::TIMEZONE }}</strong></td></tr>
                <tr><th scope="row">Display date format</th><td><strong>{{ \App\CompanySettingsProfile::DISPLAY_DATE_FORMAT }}</strong></td></tr>
                <tr><th scope="row">Fiscal year start</th><td><strong>July (Month {{ \App\CompanySettingsProfile::FISCAL_YEAR_START_MONTH }} · July–June)</strong></td></tr>
            </tbody>
        </table>
    </div>

    <div class="catalog-table-scroll" role="region" aria-label="Company settings audit history" tabindex="0">
        <table>
            <caption>Recent Settings Audit History</caption>
            <thead>
                <tr>
                    <th scope="col">Version</th>
                    <th scope="col">Action</th>
                    <th scope="col">Actor</th>
                    <th scope="col">Recorded At (Asia/Dhaka)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($events as $event)
                    <tr>
                        <th scope="row">v{{ $event['after_version'] }}</th>
                        <td>{{ ucfirst($event['action']) }}</td>
                        <td>User #{{ $event['actor_id'] }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($event['recorded_at'])->timezone('Asia/Dhaka')->format('d-m-Y H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4">No settings audit events recorded.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
