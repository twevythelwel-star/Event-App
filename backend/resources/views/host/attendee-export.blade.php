@extends('layouts.app')

@section('title', 'Attendee Data Export — EventBite')
@section('page-title', 'Attendee Data Export')

@section('content')
<div class="eb-dashboard-shell eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header
        title="Attendee Data Export"
        badge="GDPR data portability"
        description="Export attendee contact details, ticket types, attendance status and food preferences for {{ $event->title }}.">
        <x-slot:actions>
            <div class="eb-cluster" style="gap: var(--space-2); flex-wrap: wrap;">
                <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('host.dashboard') }}">Host dashboard</a>
                <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('host.live') }}">Live command center</a>
            </div>
        </x-slot:actions>
    </x-page-header>

    <div class="eb-grid-2">
        <section class="eb-panel card eb-m-0" aria-labelledby="export-options-heading">
            <h2 id="export-options-heading" style="margin-top: 0;">Export options</h2>
            <p class="eb-help-text">
                Exports are limited to events you manage and are recorded in the audit log below.
                Tick <strong>anonymize</strong> to pseudonymize names, emails and phone numbers (GDPR data minimization).
            </p>

            <form id="attendee-export-form" class="eb-stack" style="gap: var(--space-3);" novalidate>
                <div class="eb-grid-2">
                    <label class="eb-field">
                        <span>Format</span>
                        <select name="format" class="eb-input">
                            <option value="csv" selected>CSV (Excel-compatible)</option>
                            <option value="json">JSON (API integration)</option>
                            <option value="pdf">PDF report (printable)</option>
                        </select>
                    </label>
                    <label class="eb-field">
                        <span>Ticket type</span>
                        <select name="ticket_type" class="eb-input">
                            <option value="">All ticket types</option>
                            @foreach($ticketTypes as $type)
                                <option value="{{ $type }}">{{ $type }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="eb-field">
                        <span>Order status</span>
                        <select name="status" class="eb-input">
                            <option value="">All statuses</option>
                            @foreach(['pending','paid','confirmed','partially_refunded','refunded','rejected','cancelled','expired'] as $s)
                                <option value="{{ $s }}">{{ ucfirst(str_replace('_', ' ', $s)) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="eb-field">
                        <span>Attendance</span>
                        <select name="attendance" class="eb-input">
                            <option value="">All attendees</option>
                            <option value="attended">Attended (checked in)</option>
                            <option value="not_attended">Not yet attended</option>
                        </select>
                    </label>
                    <label class="eb-field">
                        <span>Orders from</span>
                        <input type="date" name="date_from" class="eb-input">
                    </label>
                    <label class="eb-field">
                        <span>Orders to</span>
                        <input type="date" name="date_to" class="eb-input">
                    </label>
                </div>

                <label class="eb-field">
                    <span>Search (name, email, phone, order or ticket code)</span>
                    <input type="search" name="search" class="eb-input" maxlength="120" placeholder="Optional">
                </label>

                <label class="eb-check" style="display:flex;gap:var(--space-2);align-items:center;">
                    <input type="checkbox" name="anonymize" value="1">
                    <span>Anonymize personal data (pseudonymized names, emails and phones)</span>
                </label>

                <div class="eb-cluster" style="gap: var(--space-2);">
                    <button type="submit" class="eb-btn eb-btn-primary" id="attendee-export-submit">Export attendees</button>
                    <span class="eb-help-text" id="attendee-export-status" role="status" aria-live="polite"></span>
                </div>

                <div id="attendee-export-progress" hidden>
                    <div class="eb-progress" style="height:8px;background:var(--color-background-secondary);border-radius:999px;overflow:hidden;">
                        <div id="attendee-export-progress-bar" style="height:100%;width:0%;background:var(--color-accent);transition:width .2s;"></div>
                    </div>
                    <div class="eb-help-text" id="attendee-export-progress-text">Preparing export…</div>
                </div>
            </form>
        </section>

        <section class="eb-panel card eb-m-0" aria-labelledby="export-history-heading">
            <h2 id="export-history-heading" style="margin-top: 0;">Recent exports</h2>
            @if($exportHistory->isEmpty())
                <p class="eb-muted">No exports recorded for this event yet.</p>
            @else
                <div class="eb-table-wrap">
                    <table class="eb-table">
                        <thead>
                            <tr>
                                <th>When</th>
                                <th>Format</th>
                                <th>Rows</th>
                                <th>Anonymized</th>
                                <th>Status</th>
                                <th>By</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($exportHistory as $log)
                                <tr>
                                    <td>{{ $log->created_at->format('M j, Y g:i A') }}</td>
                                    <td><span class="eb-badge">{{ strtoupper($log->format) }}</span></td>
                                    <td>{{ number_format($log->row_count) }}</td>
                                    <td>{{ $log->anonymized ? 'Yes' : 'No' }}</td>
                                    <td><x-status-indicator :status="$log->status" /></td>
                                    <td class="eb-help-text">{{ $log->user?->name ?? 'Unknown' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <p class="eb-help-text eb-mt-3">
                Every export is logged with the requesting user, filters, row count and IP address for GDPR accountability.
            </p>
        </section>
    </div>
</div>
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
(function () {
    'use strict';
    var form = document.getElementById('attendee-export-form');
    var statusEl = document.getElementById('attendee-export-status');
    var progressWrap = document.getElementById('attendee-export-progress');
    var progressBar = document.getElementById('attendee-export-progress-bar');
    var progressText = document.getElementById('attendee-export-progress-text');
    var submitBtn = document.getElementById('attendee-export-submit');
    var endpoint = @json(route('api.host.events.attendees.export', ['eventId' => $event->id]));

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var params = new URLSearchParams();
        new FormData(form).forEach(function (value, key) {
            if (value !== '' && value !== null) params.append(key, value);
        });
        var url = endpoint + '?' + params.toString();

        submitBtn.disabled = true;
        statusEl.textContent = '';
        progressWrap.hidden = false;
        progressBar.style.width = '0%';
        progressText.textContent = 'Preparing export…';

        fetch(url, { credentials: 'same-origin', headers: { 'Accept': '*/*' } })
            .then(function (response) {
                if (!response.ok) {
                    return response.text().then(function (t) {
                        throw new Error('Export failed (HTTP ' + response.status + ')');
                    });
                }
                var total = parseInt(response.headers.get('Content-Length') || '0', 10);
                var received = 0;
                var reader = response.body.getReader();
                var chunks = [];

                function pump() {
                    return reader.read().then(function (result) {
                        if (result.done) return;
                        chunks.push(result.value);
                        received += result.value.length;
                        if (total > 0) {
                            progressBar.style.width = Math.min(99, Math.round(received / total * 100)) + '%';
                            progressText.textContent = 'Downloading… ' + Math.round(received / total * 100) + '%';
                        } else {
                            progressText.textContent = 'Downloading…';
                        }
                        return pump();
                    });
                }

                return pump().then(function () {
                    var disposition = response.headers.get('Content-Disposition') || '';
                    var match = disposition.match(/filename="?([^";]+)"?/);
                    var filename = match ? match[1] : 'attendees-export';
                    var blob = new Blob(chunks, { type: response.headers.get('Content-Type') || 'application/octet-stream' });
                    var a = document.createElement('a');
                    a.href = URL.createObjectURL(blob);
                    a.download = filename;
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
                });
            })
            .then(function () {
                progressBar.style.width = '100%';
                progressText.textContent = 'Export complete.';
                statusEl.textContent = 'Your download has started. This export was recorded in the audit log.';
            })
            .catch(function (err) {
                progressText.textContent = 'Export failed.';
                statusEl.textContent = err.message || 'Export failed.';
            })
            .finally(function () {
                submitBtn.disabled = false;
            });
    });
})();
</script>
@endpush
