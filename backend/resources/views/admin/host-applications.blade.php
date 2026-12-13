@extends('layouts.admin')

@section('title', 'Host applications')
@section('breadcrumbs')<span aria-hidden="true">›</span><span aria-current="page">Host applications</span>@endsection
@section('heading', 'Host applications')
@section('subheading', 'Approving gives the applicant the host role and an organizer for their events. Every decision is recorded in the audit log.')

@section('content')
    @if($pendingApplications->isEmpty())
        <div class="ac-card">
            <p class="ac-empty">No applications waiting. New host applications appear here for review.</p>
        </div>
    @else
        @foreach($pendingApplications as $app)
            @php
                $site = (string) $app->website_or_social;
                // Only real web addresses become links; anything else (including javascript: URLs) is shown as text.
                $siteIsLink = preg_match('#^https?://#i', $site) === 1;
                $idVerification = $app->identityVerification;
                $idStatusLabel = $idVerification?->statusEnum()->label() ?? ucfirst(str_replace('_', ' ', $app->identity_verification_status ?? 'pending_verification'));
            @endphp
            <section class="ac-card" aria-labelledby="app-{{ $app->id }}">
                <div class="ac-card-head">
                    <h2 id="app-{{ $app->id }}">{{ $app->organization_name }}</h2>
                    <span class="ac-badge warning">{{ $pendingApplications->count() }} waiting</span>
                </div>
                <div class="ac-card-body">
                    <dl class="ac-dl">
                        <dt>Applicant</dt><dd>{{ $app->user?->name ?? 'Account removed' }}</dd>
                        <dt>Email</dt><dd>{{ $app->user?->email ?? '—' }}</dd>
                        <dt>Phone</dt><dd>{{ $app->contact_phone }}</dd>
                        <dt>Legal accountable name</dt><dd>{{ $app->legal_full_name ?: ($app->user?->name ?? '—') }} ({{ strtoupper($app->business_entity_type ?: 'individual') }})</dd>
                        <dt>Business type</dt><dd>{{ $app->businessType()?->label() ?? '—' }}{{ $app->businessType() ? ' — '.$app->businessType()->description() : '' }}</dd>
                        <dt>Identity &amp; compliance</dt><dd>{{ $idStatusLabel }}{{ $app->compliance_acknowledged_at ? ' · 6/6 policies accepted' : '' }}</dd>
                        <dt>Government ID</dt>
                        <dd>
                            @if($idVerification)
                                @can('viewAny', \App\Models\HostIdentityVerification::class)
                                    {{ $idVerification->documentTypeLabel() }}{{ $idVerification->document_last4 ? ' (••' . $idVerification->document_last4 . ')' : '' }} · Scan: {{ strtoupper($idVerification->malware_scan_status) }}
                                @else
                                    Submitted. Details are visible only to administrators granted identity document access.
                                @endcan
                            @else
                                {{ $app->government_id_type ? ucfirst(str_replace('_', ' ', $app->government_id_type)) : 'Not uploaded yet' }}
                            @endif
                        </dd>
                        <dt>Permits disclosed</dt><dd>Food: {{ $app->food_handler_permit_number ?: 'None listed' }} · Alcohol: {{ $app->alcohol_license_number ?: 'None listed' }}</dd>
                        @if($site !== '')
                            <dt>Website or social</dt>
                            <dd class="iu-overflow-wrap-anywhere">
                                @if($siteIsLink)<a class="ac-link" href="{{ $site }}" target="_blank" rel="noopener noreferrer nofollow">{{ $site }}</a>@else{{ $site }}@endif
                            </dd>
                        @endif
                        <dt>Submitted</dt><dd>{{ $app->created_at->format('F j, Y g:i A T') }} · {{ $app->country === 'US' ? 'United States' : $app->country }}</dd>
                    </dl>
                    @if($app->description)
                        <p class="iu-margin-0-0-12px">{{ $app->description }}</p>
                    @endif
                    <div class="ac-form-actions iu-justify-content-flex-end">
                        <form action="{{ route('admin.host-applications.reject', $app->id) }}" method="POST" class="ac-form-actions" data-reject-form>
                            @csrf
                            <label class="ac-label" for="reason-{{ $app->id }}">Reason for rejecting</label>
                            <input id="reason-{{ $app->id }}" name="reason" class="ac-input" required minlength="5" maxlength="1000"
                                   placeholder="Shown to the applicant">
                            <button type="submit" class="ac-btn ac-btn-danger ac-btn-sm">Reject</button>
                        </form>
                        <form action="{{ route('admin.host-applications.approve', $app->id) }}" method="POST"
                              data-confirm="Approve this applicant as an event host?">
                            @csrf
                            <button type="submit" class="ac-btn ac-btn-primary ac-btn-sm">Approve</button>
                        </form>
                    </div>
                </div>
            </section>
        @endforeach

        @if(isset($identityVerifications) && $identityVerifications->isNotEmpty())
            <section class="ac-card ac-section" aria-labelledby="id-verification-heading">
                <div class="ac-card-head">
                    <h2 id="id-verification-heading">Host Government-Issued ID Verification Desk</h2>
                </div>
                <div class="ac-card-body">
                    <p class="ac-hint iu-margin-top-0">Private encrypted identity submissions. Every document view or status transition is recorded in the PII security audit log.</p>
                    @foreach($identityVerifications as $verification)
                        <div class="iu-padding-12px-0 iu-border-top-1px-solid-var-ac-line">
                            <dl class="ac-dl">
                                <dt>Host / Applicant</dt><dd>{{ $verification->legal_full_name }} ({{ $verification->user?->email ?? '—' }})</dd>
                                <dt>Status</dt><dd><span class="ac-badge {{ $verification->status === \App\Enums\HostVerificationStatus::APPROVED->value ? 'success' : 'warning' }}">{{ $verification->statusEnum()->label() }}</span></dd>
                                <dt>Document</dt><dd>{{ $verification->documentTypeLabel() }}{{ $verification->document_last4 ? ' · Ending ' . $verification->document_last4 : '' }}{{ $verification->document_expires_at ? ' · Exp ' . $verification->document_expires_at->format('Y-m-d') : '' }}</dd>
                                <dt>Security &amp; Storage</dt><dd>{{ $verification->hasStoredDocument() ? 'Encrypted at rest (private disk)' : 'Purged per retention policy' }} · Scan: {{ strtoupper($verification->malware_scan_status) }}</dd>
                                <dt>Submitted (UTC)</dt><dd>{{ $verification->submitted_at_utc?->format('Y-m-d H:i') ?? '—' }}</dd>
                                <dt>Retention until (UTC)</dt><dd>{{ $verification->retention_expires_at_utc?->format('Y-m-d') ?? '—' }}</dd>
                            </dl>

                            <div class="ac-form-actions iu-justify-content-space-between iu-align-items-center iu-flex-wrap-wrap">
                                @if($verification->hasStoredDocument())
                                    @php
                                        $signedDocUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
                                            'admin.host-verification.document',
                                            now()->addMinutes(10),
                                            ['verification' => $verification->id, 'admin' => Auth::id()]
                                        );
                                    @endphp
                                    <a class="ac-btn ac-btn-sm" href="{{ $signedDocUrl }}" target="_blank" rel="noopener noreferrer">
                                        Open temporary signed ID link (10m TTL · PII logged)
                                    </a>
                                @else
                                    <span class="ac-hint">Raw ID file purged ({{ $verification->purge_reason ?? 'retention schedule' }}); verification evidence retained.</span>
                                @endif

                                <form action="{{ route('admin.host-verification.status', $verification->id) }}" method="POST" class="ac-form-actions">
                                    @csrf
                                    <select name="status" class="ac-select" required aria-label="Verification status">
                                        @foreach(\App\Enums\HostVerificationStatus::cases() as $case)
                                            @if($case !== \App\Enums\HostVerificationStatus::NOT_SUBMITTED)
                                                <option value="{{ $case->value }}" @selected($verification->status === $case->value)>{{ $case->label() }}</option>
                                            @endif
                                        @endforeach
                                    </select>
                                    <input type="text" name="reason" class="ac-input" placeholder="Reason / compliance notes">
                                    <button type="submit" class="ac-btn ac-btn-sm">Update ID Status</button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
    @endif
@endsection
