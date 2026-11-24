@extends('layouts.app')

@section('title', 'AI Event Co-pilot — EventBite')
@section('page-title', 'AI Event Co-pilot')

@section('content')
<div class="eb-stack" style="gap: var(--layout-section-gap);">
    <x-page-header
        title="AI Event Co-pilot"
        badge="Beta"
        :description="$ai['available']
            ? 'Your planning assistant: descriptions, schedules, sales forecasts, operations and post-event reports.'
            : 'Your planning assistant is running in offline mode — every feature still works with built-in smart defaults. Add an AI provider key to unlock richer suggestions.'" />

    <x-card title="Assistant status">
        <div class="eb-cluster" style="gap: var(--space-3); flex-wrap: wrap;">
            <span class="eb-badge">Provider: {{ $ai['provider'] }}</span>
            <span class="eb-badge">{{ $ai['available'] ? 'AI responses enabled' : 'Heuristic mode (no API key)' }}</span>
        </div>
    </x-card>

    <x-card title="1. Event creation assistant">
        <p class="eb-muted eb-mb-3">Describe your event in plain language and get a title, description, category, venue type, pricing and marketing copy.</p>
        <div class="eb-stack" style="gap: var(--space-3);">
            <textarea id="ai-prompt" class="eb-input" rows="3" placeholder="e.g. A family-friendly fish fry and live music night in Kingston with local vendors…"></textarea>
            <div class="eb-cluster" style="gap: var(--space-3); flex-wrap: wrap;">
                <input id="ai-city" class="eb-input" style="max-width: 180px;" placeholder="City">
                <input id="ai-attendance" class="eb-input" style="max-width: 160px;" type="number" min="1" placeholder="Expected guests">
                <button type="button" class="eb-button eb-button--primary" id="ai-assist-btn">Get suggestions</button>
            </div>
            <pre id="ai-assist-out" class="eb-code" style="display:none; white-space: pre-wrap;"></pre>
        </div>
    </x-card>

    <x-card title="2–5. Event tools (pick one of your events)">
        <div class="eb-cluster" style="gap: var(--space-3); flex-wrap: wrap; margin-bottom: var(--space-3);">
            <select id="ai-event" class="eb-input" style="max-width: 320px;"><option value="">Loading your events…</option></select>
        </div>
        <div class="eb-cluster" style="gap: var(--space-2); flex-wrap: wrap;">
            <button type="button" class="eb-button eb-button--secondary" data-tool="schedule">Optimize schedule</button>
            <button type="button" class="eb-button eb-button--secondary" data-tool="performer-order">Performer order</button>
            <button type="button" class="eb-button eb-button--secondary" data-tool="conflicts">Schedule conflicts</button>
            <button type="button" class="eb-button eb-button--secondary" data-tool="forecast">Sales forecast</button>
            <button type="button" class="eb-button eb-button--secondary" data-tool="operations">Operations</button>
            <button type="button" class="eb-button eb-button--secondary" data-tool="report">Post-event report</button>
            <button type="button" class="eb-button eb-button--secondary" data-tool="marketing">Marketing copy</button>
        </div>
        <pre id="ai-tool-out" class="eb-code" style="display:none; white-space: pre-wrap; margin-top: var(--space-3);"></pre>
    </x-card>
</div>
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
(function () {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const out = (id, obj) => {
        const el = document.getElementById(id);
        el.style.display = 'block';
        el.textContent = typeof obj === 'string' ? obj : JSON.stringify(obj, null, 2);
    };
    const api = async (url, options = {}) => {
        const res = await fetch(url, {
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            ...options,
        });
        const body = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(body.message || body.error || ('Request failed (' + res.status + ')'));
        return body;
    };

    document.getElementById('ai-assist-btn').addEventListener('click', async () => {
        const btn = document.getElementById('ai-assist-btn');
        btn.disabled = true;
        try {
            const body = {
                prompt: document.getElementById('ai-prompt').value,
                city: document.getElementById('ai-city').value || undefined,
                expected_attendance: document.getElementById('ai-attendance').value || undefined,
            };
            out('ai-assist-out', (await api('/api/v1/ai/event-assist', { method: 'POST', body: JSON.stringify(body) })).data);
        } catch (e) { out('ai-assist-out', 'Error: ' + e.message); }
        btn.disabled = false;
    });

    const loadEvents = async () => {
        try {
            const res = await api('/api/v1/host/events');
            const select = document.getElementById('ai-event');
            select.innerHTML = '';
            (res.data || []).forEach(ev => {
                const opt = document.createElement('option');
                opt.value = ev.id; opt.textContent = ev.title || ev.id;
                select.appendChild(opt);
            });
            if (!select.options.length) select.innerHTML = '<option value="">No events found</option>';
        } catch (e) {
            document.getElementById('ai-event').innerHTML = '<option value="">Could not load events</option>';
        }
    };

    const schedulePayload = () => ({
        activities: [
            { title: 'Doors open & welcome', kind: 'activity', duration_minutes: 30 },
            { title: 'Opening performance', kind: 'performance', duration_minutes: 45 },
            { title: 'Food service', kind: 'food_service', duration_minutes: 120 },
            { title: 'DJ set', kind: 'dj_set', duration_minutes: 60 },
            { title: 'Headline act', kind: 'performance', duration_minutes: 60 },
        ],
    });

    const endpoints = {
        'schedule': () => ({ method: 'POST', url: '/api/v1/ai/events/' + eventId() + '/schedule', body: schedulePayload() }),
        'performer-order': () => ({ method: 'GET', url: '/api/v1/ai/events/' + eventId() + '/performer-order' }),
        'conflicts': () => ({ method: 'GET', url: '/api/v1/ai/events/' + eventId() + '/schedule-conflicts' }),
        'forecast': () => ({ method: 'GET', url: '/api/v1/ai/events/' + eventId() + '/sales-forecast' }),
        'operations': () => ({ method: 'GET', url: '/api/v1/ai/events/' + eventId() + '/operations' }),
        'report': () => ({ method: 'GET', url: '/api/v1/ai/events/' + eventId() + '/report' }),
        'marketing': () => ({ method: 'POST', url: '/api/v1/ai/events/' + eventId() + '/marketing-copy', body: {} }),
    };
    const eventId = () => document.getElementById('ai-event').value;

    document.querySelectorAll('[data-tool]').forEach(btn => {
        btn.addEventListener('click', async () => {
            if (!eventId()) { out('ai-tool-out', 'Pick an event first.'); return; }
            btn.disabled = true;
            try {
                const spec = endpoints[btn.dataset.tool]();
                const body = spec.body ? JSON.stringify(spec.body) : undefined;
                out('ai-tool-out', (await api(spec.url, { method: spec.method, body })).data);
            } catch (e) { out('ai-tool-out', 'Error: ' + e.message); }
            btn.disabled = false;
        });
    });

    loadEvents();
})();
</script>
@endpush
