@extends('layouts.app')

@section('title', 'Live Command Center — EventBite')
@section('page-title', 'Live Command Center')

@section('content')
<div class="eb-dashboard-shell eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header
        title="Live Event Command Center"
        badge="Real-time"
        description="Live admissions, food status board, sales and capacity for your events. Updates every 5 seconds.">
        <x-slot:actions>
            <div class="eb-cluster" style="gap: var(--space-2); flex-wrap: wrap;">
                <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('host.dashboard') }}">Host dashboard</a>
                <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('host.live.staff') }}">Staff performance</a>
                <button class="eb-btn eb-btn-secondary eb-btn-sm" id="lcd-export-csv" type="button">Export CSV</button>
                <button class="eb-btn eb-btn-secondary eb-btn-sm" id="lcd-export-pdf" type="button">Print / PDF report</button>
            </div>
        </x-slot:actions>
    </x-page-header>

    <div id="lcd-root" class="eb-stack" style="gap: var(--layout-section-gap);">
        <p class="eb-muted">Loading live events…</p>
    </div>
</div>

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
(function () {
    'use strict';
    var root = document.getElementById('lcd-root');
    var POLL_MS = 5000;
    var state = { events: [], selected: null, snapshot: null, timer: null };

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function money(minor, currency) {
        var cur = currency || 'USD';
        try {
            return new Intl.NumberFormat('en-US', { style: 'currency', currency: cur }).format((minor || 0) / 100);
        } catch (e) {
            return (minor || 0) / 100 + ' ' + cur;
        }
    }
    function api(path) {
        return fetch(path, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); });
    }

    function card(title, inner) {
        return '<section class="eb-card eb-stack" style="gap: var(--space-3); padding: var(--space-4);">'
            + '<h3 style="margin:0; font-size: var(--text-lg, 1.125rem);">' + esc(title) + '</h3>' + inner + '</section>';
    }

    function renderPicker() {
        var opts = state.events.map(function (e) {
            var live = e.live || {};
            var alerts = live.open_alerts ? ' ⚠' + live.open_alerts : '';
            return '<option value="' + esc(e.id) + '"' + (state.selected === e.id ? ' selected' : '') + '>'
                + esc(e.title) + ' — ' + esc(e.status) + ' (' + (live.admitted || 0) + ' admitted' + alerts + ')</option>';
        }).join('');
        return '<div class="eb-card" style="padding: var(--space-4); display:flex; gap: var(--space-3); align-items:center; flex-wrap:wrap;">'
            + '<label class="eb-fw-6" for="lcd-event">Event</label>'
            + '<select id="lcd-event" class="eb-input" style="min-width: 280px;">' + opts + '</select>'
            + '<span id="lcd-live-dot" class="eb-badge">connecting…</span>'
            + '<span id="lcd-generated" class="eb-muted"></span></div>';
    }

    function renderAdmission(a) {
        var pct = state.snapshot && state.snapshot.capacity ? state.snapshot.capacity.percent : null;
        var cap = state.snapshot && state.snapshot.capacity ? state.snapshot.capacity : {};
        var bar = '';
        if (cap.capacity) {
            var width = Math.min(100, Math.max(0, pct || 0));
            var color = cap.level === 'full' ? '#dc2626' : (cap.level === 'critical' ? '#ea580c' : (cap.level === 'warning' ? '#d97706' : '#16a34a'));
            bar = '<div style="background:#e5e7eb;border-radius:999px;height:10px;overflow:hidden;margin-top:8px;">'
                + '<div style="width:' + width + '%;background:' + color + ';height:100%;"></div></div>'
                + '<div class="eb-muted" style="font-size:.85rem;margin-top:4px;">'
                + esc(cap.admitted) + ' / ' + esc(cap.capacity) + ' guests (' + (pct == null ? '—' : pct + '%') + ') — ' + esc(cap.level) + '</div>';
        }
        var recent = (a.recent || []).slice(0, 8).map(function (r) {
            return '<li>' + esc(r.checked_in_at ? new Date(r.checked_in_at).toLocaleTimeString() : '')
                + ' — ' + esc(r.customer_name || r.order_number) + ' <span class="eb-muted">(' + esc(r.order_number) + ')</span></li>';
        }).join('');
        return '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:var(--space-3);">'
            + '<div><div style="font-size:2rem;font-weight:800;">' + esc(a.guests_admitted || 0) + '</div><div class="eb-muted">Guests admitted</div></div>'
            + '<div><div style="font-size:2rem;font-weight:800;">' + esc(a.orders_scanned || 0) + '</div><div class="eb-muted">Orders scanned</div></div>'
            + '<div><div style="font-size:2rem;font-weight:800;">' + esc(a.scans_last_hour || 0) + '</div><div class="eb-muted">Scans last hour</div></div>'
            + '</div>' + bar
            + (recent ? '<ul style="margin:var(--space-3) 0 0;padding-left:1.2rem;font-size:.9rem;">' + recent + '</ul>' : '');
    }

    function renderFood(f) {
        var buckets = f.status_counts || {};
        var bucketHtml = Object.keys(buckets).map(function (k) {
            return '<span class="eb-badge" style="margin-right:6px;">' + esc(k) + ': ' + esc(buckets[k]) + '</span>';
        }).join('');
        var rows = (f.items || []).slice(0, 12).map(function (i) {
            return '<tr><td>' + esc(i.name) + '</td><td>' + esc(i.vendor || '—') + '</td><td>' + esc(i.ordered) + '</td>'
                + '<td>' + esc(i.collected) + '</td><td><strong>' + esc(i.remaining) + '</strong></td>'
                + '<td>' + esc(i.fulfillment_rate) + '%</td></tr>';
        }).join('');
        return '<div class="eb-muted" style="margin-bottom:8px;">Portions: ' + esc(f.collected_portions) + ' / ' + esc(f.total_portions)
            + ' collected — ' + esc(f.remaining_portions) + ' remaining</div>' + bucketHtml
            + (rows ? '<div class="eb-table-wrap"><table class="eb-table" style="width:100%;font-size:.9rem;"><thead><tr><th>Item</th><th>Vendor</th><th>Ordered</th><th>Collected</th><th>Remaining</th><th>Rate</th></tr></thead><tbody>' + rows + '</tbody></table></div>' : '<p class="eb-muted">No food orders yet.</p>');
    }

    function renderSales(s) {
        var rev = (s.revenue_by_currency || []).map(function (r) {
            return '<div><div style="font-size:1.4rem;font-weight:700;">' + esc(money(r.collected_minor, r.currency)) + '</div>'
                + '<div class="eb-muted">' + esc(r.currency) + ' collected · ' + esc(r.orders) + ' orders</div></div>';
        }).join('');
        var status = Object.keys(s.by_status || {}).map(function (k) {
            return '<span class="eb-badge" style="margin-right:6px;">' + esc(k) + ': ' + esc(s.by_status[k]) + '</span>';
        }).join('');
        return '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:var(--space-3);">' + rev + '</div>'
            + '<div style="margin-top:8px;">' + status + '</div>'
            + '<div class="eb-muted" style="margin-top:8px;">Orders today: ' + esc(s.orders_today || 0)
            + ' · Pending payments: ' + esc(s.pending_payment_orders || 0) + '</div>';
    }

    function renderAlerts(alerts) {
        if (!alerts || !alerts.length) return '<p class="eb-muted">No open alerts.</p>';
        var colors = { critical: 'var(--color-error)', warning: 'var(--color-warning)', info: 'var(--color-info)' };
        return '<ul style="list-style:none;margin:0;padding:0;">' + alerts.map(function (a) {
            return '<li style="border-left:4px solid ' + (colors[a.severity] || 'var(--color-border-strong)') + ';padding:6px 10px;margin-bottom:6px;background:var(--color-surface-recessed);border-radius:var(--radius-sm);">'
                + '<strong>' + esc(a.severity.toUpperCase()) + '</strong> — ' + esc(a.message)
                + ' <span class="eb-muted" style="font-size:.8rem;">' + esc(a.type) + '</span></li>';
        }).join('') + '</ul>';
    }

    function renderStaff(s) {
        if (!s) return '';
        return '<div class="eb-muted">Staff: ' + esc(s.active) + ' active / ' + esc(s.assigned) + ' assigned · '
            + esc(s.active_scanners) + ' scanners · ' + esc(s.active_food_staff) + ' food staff</div>';
    }

    function render() {
        var s = state.snapshot;
        if (!s) { root.innerHTML = '<p class="eb-muted">Select an event.</p>'; return; }
        var html = renderPicker();
        html += '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:var(--layout-section-gap);">';
        html += card('Admissions', renderAdmission(s.admission || {}));
        html += card('Capacity', '<div style="font-size:1.6rem;font-weight:700;">' + esc((s.capacity || {}).admitted || 0)
            + ' / ' + esc((s.capacity || {}).capacity || '∞') + '</div>' + renderStaff(s.staff) + '</div>');
        html += card('Food status board', renderFood(s.food_board || {}));
        html += card('Sales', renderSales(s.sales || {}));
        html += card('Alerts', renderAlerts(s.alerts || []));
        html += '</div>';
        root.innerHTML = html;

        var sel = document.getElementById('lcd-event');
        if (sel) sel.addEventListener('change', function () { state.selected = sel.value; loadSnapshot(); });
        var dot = document.getElementById('lcd-live-dot');
        if (dot) dot.textContent = 'live · ' + (s.generated_at ? new Date(s.generated_at).toLocaleTimeString() : '');
        var gen = document.getElementById('lcd-generated');
        if (gen) gen.textContent = s.event ? s.event.title : '';
    }

    function loadSnapshot() {
        if (!state.selected) return;
        api('/api/v1/host/live/events/' + encodeURIComponent(state.selected))
            .then(function (data) { state.snapshot = data; render(); })
            .catch(function () { var d = document.getElementById('lcd-live-dot'); if (d) d.textContent = 'connection error — retrying'; });
    }

    function tick() { loadSnapshot(); state.timer = setTimeout(tick, POLL_MS); }

    api('/api/v1/host/live/overview')
        .then(function (data) {
            state.events = data.events || [];
            if (!state.events.length) {
                root.innerHTML = '<div class="eb-card" style="padding:var(--space-5);"><p class="eb-muted">No manageable events yet. <a href="{{ route('events.create') }}">Create an event</a> to see it here.</p></div>';
                return;
            }
            state.selected = state.events[0].id;
            loadSnapshot();
            state.timer = setTimeout(tick, POLL_MS);
        })
        .catch(function () {
            root.innerHTML = '<div class="eb-card" style="padding:var(--space-5);"><p class="eb-muted">Unable to load live events. Check your host permissions.</p></div>';
        });

    document.addEventListener('click', function (e) {
        if (e.target && e.target.id === 'lcd-export-csv' && state.selected) {
            window.location.href = '/api/v1/host/live/events/' + encodeURIComponent(state.selected) + '/export?format=csv';
        }
        if (e.target && e.target.id === 'lcd-export-pdf' && state.selected) {
            window.open('/api/v1/host/live/events/' + encodeURIComponent(state.selected) + '/export?format=pdf', '_blank');
        }
    });
})();
</script>
@endpush
@endsection
