@extends('layouts.app')

@section('title', 'Staff Performance — EventBite')
@section('page-title', 'Staff Performance')

@section('content')
<div class="eb-dashboard-shell eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header
        title="Staff Performance"
        badge="Live Event Command Center"
        description="Scan throughput, accuracy, handovers and coverage for event staff. Updates every 10 seconds.">
        <x-slot:actions>
            <div class="eb-cluster" style="gap: var(--space-2); flex-wrap: wrap;">
                <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('host.live') }}">Live dashboard</a>
                <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('host.dashboard') }}">Host dashboard</a>
            </div>
        </x-slot:actions>
    </x-page-header>

    <div id="sp-root" class="eb-stack" style="gap: var(--layout-section-gap);">
        <p class="eb-muted">Loading…</p>
    </div>
</div>

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
(function () {
    'use strict';
    var root = document.getElementById('sp-root');
    var POLL_MS = 10000;
    var state = { events: [], selected: null, data: null };

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function api(path) {
        return fetch(path, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); });
    }

    function render() {
        var picker = '<div class="eb-card" style="padding: var(--space-4); display:flex; gap: var(--space-3); align-items:center; flex-wrap:wrap;">'
            + '<label class="eb-fw-6" for="sp-event">Event</label>'
            + '<select id="sp-event" class="eb-input" style="min-width: 280px;">'
            + state.events.map(function (e) {
                return '<option value="' + esc(e.id) + '"' + (state.selected === e.id ? ' selected' : '') + '>' + esc(e.title) + '</option>';
            }).join('') + '</select>'
            + '<span class="eb-muted" id="sp-generated"></span></div>';

        var body;
        if (!state.data || !state.data.staff || !state.data.staff.length) {
            body = '<div class="eb-card" style="padding:var(--space-5);"><p class="eb-muted">No staff assigned to this event yet.</p></div>';
        } else {
            var rows = state.data.staff.map(function (s) {
                var statusBadge = s.is_active
                    ? '<span class="eb-badge" style="background:#dcfce7;color:#166534;">active</span>'
                    : '<span class="eb-badge">' + esc(s.status) + '</span>';
                return '<tr>'
                    + '<td><strong>#' + esc(s.rank) + '</strong></td>'
                    + '<td>' + esc(s.name) + '<div class="eb-muted" style="font-size:.8rem;">' + esc(s.email || '') + '</div></td>'
                    + '<td>' + esc(s.role) + '</td>'
                    + '<td>' + esc(s.station || '—') + '</td>'
                    + '<td>' + statusBadge + '</td>'
                    + '<td>' + esc(s.scans) + '</td>'
                    + '<td>' + (s.accuracy_rate == null ? '—' : esc(s.accuracy_rate) + '%') + '</td>'
                    + '<td>' + esc(s.scans_per_hour) + '/hr</td>'
                    + '<td>' + esc(s.handovers) + '</td>'
                    + '<td>' + esc(s.portions_handed_over) + '</td>'
                    + '<td class="eb-muted">' + esc(s.rejected_attempts) + ' rejected</td>'
                    + '</tr>';
            }).join('');
            body = '<div class="eb-card" style="padding:0;overflow:auto;"><table class="eb-table" style="width:100%;font-size:.9rem;">'
                + '<thead><tr><th>#</th><th>Staff</th><th>Role</th><th>Station</th><th>Status</th><th>Scans</th><th>Accuracy</th><th>Rate</th><th>Handovers</th><th>Portions</th><th>Rejected</th></tr></thead>'
                + '<tbody>' + rows + '</tbody></table></div>';
        }
        root.innerHTML = picker + body;
        var sel = document.getElementById('sp-event');
        if (sel) sel.addEventListener('change', function () { state.selected = sel.value; load(); });
        var gen = document.getElementById('sp-generated');
        if (gen && state.data) gen.textContent = 'Updated ' + new Date().toLocaleTimeString();
    }

    function load() {
        if (!state.selected) return;
        api('/api/v1/host/live/events/' + encodeURIComponent(state.selected) + '/staff')
            .then(function (data) { state.data = data; render(); })
            .catch(function () {});
    }

    api('/api/v1/host/live/overview')
        .then(function (data) {
            state.events = data.events || [];
            if (!state.events.length) {
                root.innerHTML = '<div class="eb-card" style="padding:var(--space-5);"><p class="eb-muted">No manageable events yet.</p></div>';
                return;
            }
            state.selected = state.events[0].id;
            load();
            setInterval(load, POLL_MS);
        })
        .catch(function () {
            root.innerHTML = '<div class="eb-card" style="padding:var(--space-5);"><p class="eb-muted">Unable to load staff data.</p></div>';
        });
})();
</script>
@endpush
@endsection
