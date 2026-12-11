@extends('layouts.app')

@section('title', $workerRole->label() . ' Terminal — ' . ($event->title ?? 'Event Operations'))
@section('page-title', 'Staff terminal')

@php
    $may = fn (string $permission) => ($runsEvent ?? false) || $assignment->canPerform($permission);
    $supervises = ($runsEvent ?? false) || $workerRole->value === 'event_supervisor';
    $canScan = $may('scan_qr_tickets');
    $canCash = $may('record_cash_received');
    $canFood = $may('mark_quantities_collected');
    $canVerifyPayments = $may('verify_payments');
    $canPaymentDesk = $canVerifyPayments || $canCash;
    $shiftStatusLabel = $assignment->isCurrentlyActive() ? 'Active Shift' : ($assignment->isScheduled() ? 'Scheduled Shift' : 'Assigned');
@endphp

@section('content')
<div class="eb-dashboard-shell eb-stack worker-terminal">
    {{-- Unified Dashboard Header --}}
    <x-page-header
        :title="$workerRole->label() . ' Terminal'"
        badge="Staff operations"
        :description="'On-site operations desk for ' . ($event->title ?? 'Assigned Event') . ' · Station: ' . strtoupper($station)">
        <x-slot:actions>
            <div class="eb-cluster iu-gap-0-5rem">
                <span class="eb-badge {{ auth()->check() ? 'eb-badge-success' : 'eb-badge-neutral' }}" id="conn_badge">Online</span>
                <span class="eb-badge eb-badge-success">{{ $shiftStatusLabel }}</span>
                <span class="eb-badge eb-badge-neutral">Worker: {{ auth()->user()?->name ?? 'Staff Member' }}</span>
            </div>
        </x-slot:actions>
    </x-page-header>

    {{-- Unified Quick-Jump Section Pill Navigation --}}
    <nav class="eb-dashboard-nav-pills" aria-label="Staff terminal sections">
        <a href="#assigned-event" class="eb-dashboard-nav-pill">
            <x-icon name="events" size="sm" />
            <span>Assigned Event Info</span>
        </a>
        @if($canScan)
            <a href="#ticket-scanning" class="eb-dashboard-nav-pill">
                <x-icon name="qr" size="sm" />
                <span>Ticket Scanning</span>
            </a>
            <a href="{{ route('worker.kiosk', $event) }}" class="eb-dashboard-nav-pill">
                <x-icon name="qr" size="sm" />
                <span>Self check-in kiosk</span>
            </a>
        @endif
        <a href="#operational-status" class="eb-dashboard-nav-pill">
            <x-icon name="shield" size="sm" />
            <span>Operational Status</span>
        </a>
        @if($canCash)
            <a href="#payment-verification" class="eb-dashboard-nav-pill">
                <x-icon name="payment" size="sm" />
                <span>Payment Verification</span>
            </a>
        @endif
        @if($canCash)
            <a href="#walk-up-pos" class="eb-dashboard-nav-pill">
                <x-icon name="ticket" size="sm" />
                <span>Walk-up POS</span>
            </a>
        @endif
        @if($canFood)
            <a href="#food-fulfillment" class="eb-dashboard-nav-pill">
                <x-icon name="utensils" size="sm" />
                <span>Food Fulfillment</span>
            </a>
        @endif
    </nav>

    {{-- 1. Assigned Event Information --}}
    <section id="assigned-event" class="eb-assigned-event-banner" aria-labelledby="assigned-event-heading">
        <div class="eb-assigned-event-thumb">
            <x-responsive-image class="iu-width-100 iu-height-100 iu-object-fit-cover" :image="$event->coverImage()" alt="" sizes="72px" width="72" height="72" :eager="true"
                />
        </div>
        <div class="iu-min-width-0">
            <div class="eb-cluster iu-gap-0-45rem iu-margin-bottom-0-3rem">
                <span class="eb-badge eb-badge-purple">{{ $workerRole->label() }}</span>
                <span class="eb-badge eb-badge-success">Station: {{ strtoupper($station) }}</span>
                @if($event->currency)<span class="eb-badge eb-badge-neutral">{{ $event->currency }}</span>@endif
            </div>
            <h2 id="assigned-event-heading" class="eb-text-section-title iu-margin-0-0-0-2rem">{{ $event->title }}</h2>
            <p class="eb-text-supporting eb-m-0">
                Venue: {{ $event->venue_name ?? 'On-Site' }}{{ $event->city ? ', ' . $event->city : '' }}
                @if($event->date_str) &bull; {{ $event->date_str }}{{ $event->time_str ? ' · ' . $event->time_str : '' }} @endif
            </p>
        </div>
        <div class="iu-text-align-right">
            <span class="eb-text-label iu-display-block">Session Worker</span>
            <strong class="iu-font-size-0-95rem iu-color-var-color-text-primary">{{ auth()->user()?->name ?? 'Staff Member' }}</strong>
            <div class="eb-help-text iu-margin-top-0-15rem">
                Shift: {{ $assignment->starts_at ? $assignment->starts_at->format('M j, g:i A') : 'Immediate' }}
                &mdash; {{ $assignment->expires_at ? $assignment->expires_at->format('M j, g:i A') : 'Open' }}
            </div>
        </div>
    </section>
    @include('emergency._banner', ['event' => $event, 'audience' => 'staff'])
    @include('event-feed._posts', ['event' => $event])

    {{-- 2. Ticket Scanning — the primary gate action stays above status metrics and dashboards --}}
    @if ($canScan)
        @include('dashboards.partials.ticket-check-in')
    @endif

    {{-- 3. Operational Status --}}
    <section id="operational-status" class="eb-stack" aria-labelledby="operational-status-heading">
        <div class="eb-section-header">
            <div>
                <h2 id="operational-status-heading" class="eb-text-section-title eb-m-0">Operational status</h2>
                <p class="eb-text-supporting eb-m-0">Active terminal permissions, station assignment, and live event supervision metrics.</p>
            </div>
        </div>

        <div class="eb-grid-4">
            <x-metric-card
                label="Assigned station"
                :value="strtoupper($station)"
                :note="$workerRole->label()" />
            <x-metric-card
                label="Gate scanning"
                :value="$canScan ? 'Enabled' : 'Restricted'"
                :note="$canScan ? 'Authorized to scan admission QR passes' : 'Not assigned to this role'" />
            <x-metric-card
                label="Cash &amp; payment desk"
                :value="$canCash ? 'Enabled' : 'Restricted'"
                :note="$canCash ? 'Authorized to record cash receipts' : 'Not assigned to this role'" />
            <x-metric-card
                label="Food handover desk"
                :value="$canFood ? 'Enabled' : 'Restricted'"
                :note="$canFood ? 'Authorized for station ' . strtoupper($station) : 'Not assigned to this role'" />
        </div>

        @if ($supervises)
            <!-- EVENT SUPERVISOR: live figures for this event -->
            <div class="eb-panel card eb-m-0">
                <div class="eb-card-header card-header">
                    <div>
                        <h3 class="eb-card-title card-title">Event Operations &amp; Supervision Desk</h3>
                        <p class="eb-card-subtitle card-subtitle">Live figures for this event. Reload the page to refresh.</p>
                    </div>
                    <span class="eb-badge eb-badge-info">Supervisor View</span>
                </div>

                @php
                    $admittedPct = ($stats['tickets_valid'] ?? 0) > 0 ? (int) round($stats['tickets_admitted'] / $stats['tickets_valid'] * 100) : 0;
                    $portionsLeft = max(0, ($stats['portions_ordered'] ?? 0) - ($stats['portions_collected'] ?? 0));
                @endphp
                <div class="eb-grid-3">
                    <x-metric-card
                        label="GATE ADMISSIONS"
                        :value="($stats['tickets_admitted'] ?? 0) . ' / ' . ($stats['tickets_valid'] ?? 0)"
                        :note="$admittedPct . '% of paid tickets admitted'" />
                    <x-metric-card
                        label="FOOD HANDED OVER"
                        :value="($stats['portions_collected'] ?? 0) . ' / ' . ($stats['portions_ordered'] ?? 0)"
                        :note="$portionsLeft . ' paid portions still to hand over'" />
                    <x-metric-card
                        label="STAFF ON SHIFT"
                        :value="$stats['staff_on_shift'] ?? 0"
                        note="Assignments active right now" />
                </div>
                <div id="live_stats_strip" class="eb-cluster iu-gap-0-25rem-1-25rem iu-flex-wrap-wrap iu-margin-top-0-9rem iu-padding-top-0-9rem iu-border-top-1px-solid-var-color-border">
                    <span class="eb-help-text">Live:</span>
                    <span class="eb-help-text"><strong class="iu-color-var-color-text-primary iu-font-size-1rem" id="ls_admitted">—</strong> admitted</span>
                    <span class="eb-help-text"><strong class="iu-color-var-color-text-primary iu-font-size-1rem" id="ls_food">—</strong> portions handed over</span>
                    <span class="eb-help-text"><strong class="iu-color-var-color-text-primary iu-font-size-1rem" id="ls_staff">—</strong> staff on shift</span>
                    <span class="eb-help-text" id="ls_updated"></span>
                </div>
            </div>
        @endif
    </section>

    {{-- 4. Payment Verification --}}
    @if ($canCash)
        <section id="payment-verification" class="eb-panel card" aria-labelledby="payment-verification-heading">
            <div class="eb-card-header card-header">
                <div>
                    <h2 id="payment-verification-heading" class="eb-card-title card-title">Cash Collection &amp; Transfer Verification</h2>
                    <p class="eb-card-subtitle card-subtitle">Record physical cash receipts with mandatory immutable audit trail.</p>
                </div>
                <span class="eb-badge eb-badge-warning">Payment Desk</span>
            </div>

            <form id="cash_form" data-csp-submit="recordPayment" data-url="{{ route('worker.cash', $event->id) }}" class="eb-grid-2 iu-gap-1rem">
                <div class="eb-form-group eb-m-0">
                    <label class="eb-label" for="cash_order_num">Order Number</label>
                    <input type="text" id="cash_order_num" class="eb-input" placeholder="ORD-2026-XXXX" required>
                </div>

                <div class="eb-form-group eb-m-0">
                    <label class="eb-label" for="cash_amount">Cash Received ({{ $event->currency ?: 'USD' }})</label>
                    <input type="number" step="0.01" min="0.01" id="cash_amount" class="eb-input" placeholder="0.00" required>
                </div>

                <div class="eb-form-group iu-grid-column-1-1 iu-margin-0">
                    <label class="eb-label" for="cash_notes">Receipt Notes (Optional)</label>
                    <input type="text" id="cash_notes" class="eb-input" placeholder="e.g. Paid in cash at Gate B register">
                </div>

                <div class="iu-grid-column-1-1 iu-display-flex iu-justify-content-flex-end">
                    <button type="submit" id="cash_submit" class="eb-btn eb-btn-primary">
                        <x-icon name="payment" size="sm" />
                        <span>Submit Cash Receipt (Record Audit Trail)</span>
                    </button>
                </div>
            </form>
            <p id="cash_result" role="status" aria-live="polite" class="eb-help-text iu-margin-top-1rem iu-font-size-0-9rem"></p>
        </section>

        {{-- Walk-up Box Office & Kitchen POS: a buyer at the desk, paying cash now --}}
        @php
            $posTickets = $posCatalog['tickets'] ?? collect();
            $posFood = $posCatalog['food'] ?? collect();
            $posCurrency = (string) ($event->currency ?: 'USD');
            $posRequiredQuestions = collect(is_array($event->registration_questions) ? $event->registration_questions : [])
                ->filter(fn ($q) => is_array($q) && filled($q['id'] ?? null) && filled($q['label'] ?? null) && ($q['required'] ?? false));
            $posQty = fn (string $id) => (int) data_get(collect(old('items', []))->firstWhere('id', $id), 'quantity', 0);
        @endphp
        <section id="walk-up-pos" class="eb-panel card" aria-labelledby="walk-up-pos-heading">
            <div class="eb-card-header card-header">
                <div>
                    <h2 id="walk-up-pos-heading" class="eb-card-title card-title">Walk-up Box Office &amp; Kitchen POS</h2>
                    <p class="eb-card-subtitle card-subtitle">Sell tickets and food to someone at the desk. The sale is paid in cash on the spot, receipted to you, and the buyer's tickets and pickup alerts go to their phone.</p>
                </div>
            </div>

            @if(session('pos_sale'))
                @php $posSale = session('pos_sale'); @endphp
                <div class="eb-alert eb-alert-success iu-margin-bottom-1rem" role="status">
                    <strong>Sale complete — {{ $posSale['order_number'] }}</strong>
                    <div>{{ $posSale['customer_name'] }} · Total {{ $posSale['total'] }} · <strong>Change due {{ $posSale['change'] }}</strong></div>
                    <div class="eb-help-text">
                        Ticket code <span class="iu-font-family-var-font-mono">{{ $posSale['ticket_code'] }}</span>
                        @if($posSale['tickets'] > 0) · {{ $posSale['tickets'] }} {{ \Illuminate\Support\Str::plural('ticket', $posSale['tickets']) }} issued @endif
                        @if($posSale['receipt_number']) · Cash receipt {{ $posSale['receipt_number'] }} @endif
                    </div>
                </div>
            @endif
            @if(session('pos_error'))
                <div class="eb-alert eb-alert-error iu-margin-bottom-1rem" role="alert">{{ session('pos_error') }}</div>
            @endif

            @if($posTickets->isEmpty() && $posFood->isEmpty())
                <p class="eb-help-text">Nothing is on sale for this event right now.</p>
            @else
                <form method="POST" action="{{ route('worker.walk-up', $event->id) }}" class="eb-stack iu-gap-1rem">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="pos-{{ \Illuminate\Support\Str::uuid() }}">

                    <div class="eb-grid-2 iu-gap-1rem">
                        @if($posTickets->isNotEmpty())
                            <fieldset class="eb-stack iu-gap-0-5rem iu-border-0 iu-padding-0 iu-margin-0">
                                <legend class="eb-text-label">Box office — tickets</legend>
                                @foreach($posTickets as $i => $line)
                                    <label class="eb-cluster iu-justify-content-space-between iu-gap-0-75rem">
                                        <span>{{ $line['name'] }} <span class="eb-help-text">{{ \App\Support\Money::formatMinor($line['price_minor'], $posCurrency) }}</span></span>
                                        <input type="hidden" name="items[t{{ $i }}][id]" value="{{ $line['id'] }}">
                                        <input type="number" name="items[t{{ $i }}][quantity]" class="eb-input iu-width-5-5rem" min="0" max="50" value="{{ $posQty($line['id']) }}" aria-label="Quantity of {{ $line['name'] }}">
                                    </label>
                                @endforeach
                            </fieldset>
                        @endif
                        @if($posFood->isNotEmpty())
                            <fieldset class="eb-stack iu-gap-0-5rem iu-border-0 iu-padding-0 iu-margin-0">
                                <legend class="eb-text-label">Kitchen — food &amp; drinks</legend>
                                @foreach($posFood as $i => $line)
                                    <label class="eb-cluster iu-justify-content-space-between iu-gap-0-75rem">
                                        <span>{{ $line['name'] }} <span class="eb-help-text">{{ \App\Support\Money::formatMinor($line['price_minor'], $posCurrency) }}</span></span>
                                        <input type="hidden" name="items[f{{ $i }}][id]" value="{{ $line['id'] }}">
                                        <input type="number" name="items[f{{ $i }}][quantity]" class="eb-input iu-width-5-5rem" min="0" max="50" value="{{ $posQty($line['id']) }}" aria-label="Quantity of {{ $line['name'] }}">
                                    </label>
                                @endforeach
                            </fieldset>
                        @endif
                    </div>

                    <div class="eb-grid-2 iu-gap-1rem">
                        <x-form-field name="customer_name" label="Buyer's name" :required="true" :value="old('customer_name')" />
                        <x-form-field name="customer_phone" type="tel" label="Buyer's phone (tickets & pickup alerts)" :required="true" :value="old('customer_phone')" />
                        <x-form-field name="email" type="email" label="Email for receipt (optional)" :value="old('email')" />
                        <x-form-field name="amount_tendered" type="number" label="Cash handed over ({{ $posCurrency }})" :value="old('amount_tendered')" step="0.01" min="0" placeholder="Leave blank for exact change" />
                    </div>

                    @foreach($posRequiredQuestions as $question)
                        <x-form-field :name="'registration_answers['.$question['id'].']'" :label="$question['label']" :required="true" :value="old('registration_answers.'.$question['id'])" />
                    @endforeach
                    @if(filled($event->waiver_text))
                        <label class="eb-cluster iu-gap-0-5rem">
                            <input type="checkbox" name="waiver_accepted" value="1" @checked(old('waiver_accepted'))>
                            <span>The buyer has read and accepted the event waiver.</span>
                        </label>
                    @endif

                    <div>
                        <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">
                            <x-icon name="cash" size="sm" />
                            <span>Take cash &amp; complete sale</span>
                        </button>
                    </div>
                </form>
            @endif
        </section>
    @endif

    {{-- Transfer / wallet payments customers say they sent, waiting for a decision --}}
    @if ($canPaymentDesk)
        <section id="pending-payments" class="eb-panel card" aria-labelledby="pending-payments-heading">
                <div class="eb-card-header card-header">
                    <div>
                        <h2 id="pending-payments-heading" class="eb-card-title card-title">Payments awaiting review</h2>
                        <p class="eb-card-subtitle card-subtitle">Check each reference against your account before verifying. Tickets are issued only once a payment is verified.</p>
                    </div>
                    <div class="eb-cluster iu-gap-0-5rem">
                        <button type="button" id="payments_refresh" class="eb-btn eb-btn-ghost eb-btn-sm">
                            <x-icon name="refresh" size="sm" />
                            <span>Refresh</span>
                        </button>
                        <span class="eb-badge eb-badge-warning">Payment Desk</span>
                    </div>
                </div>
                <p id="payments_message" role="status" aria-live="polite" class="eb-help-text iu-margin-0-0-0-75rem"></p>
                <div class="iu-overflow-x-auto">
                    <table class="eb-table" id="pending_payments_table" hidden>
                        <thead>
                            <tr>
                                <th scope="col">Order</th>
                                <th scope="col">Customer</th>
                                <th scope="col">Method &amp; reference</th>
                                <th scope="col" class="eb-table-num">Amount</th>
                                <th scope="col" class="eb-table-num">Decision</th>
                            </tr>
                        </thead>
                        <tbody id="pending_payments_rows"></tbody>
                    </table>
                </div>
                <p id="payments_empty" class="eb-help-text" hidden>Nothing waiting for review right now.</p>
            </section>
    @endif

    {{-- 5. Food Fulfillment --}}
    @if ($canFood)
        <section id="food-fulfillment" class="eb-panel card" aria-labelledby="food-fulfillment-heading">
            <div class="eb-card-header card-header">
                <div>
                    <h2 id="food-fulfillment-heading" class="eb-card-title card-title">Food Handover</h2>
                    <p class="eb-card-subtitle card-subtitle">Scan the guest's ticket QR or type their ticket or order number to see what they are owed.</p>
                </div>
                <span class="eb-badge eb-badge-success">Station: {{ strtoupper($station) }}</span>
            </div>

            <div class="iu-margin-bottom-1rem" aria-live="polite">
                <div class="eb-cluster iu-justify-content-space-between iu-align-items-center">
                    <strong>Kitchen queue</strong>
                    <span id="food_queue_updated" class="eb-help-text">Refreshing…</span>
                </div>
                <ul id="food_queue" data-url="{{ route('worker.food-queue', $event->id) }}"
                    class="iu-list-style-none iu-margin-0 iu-margin-top-0-5rem iu-padding-0 iu-display-grid iu-gap-0-5rem"></ul>
            </div>

            <form id="lookup_form" data-url="{{ route('worker.lookup', $event->id) }}" data-collect-url="{{ route('worker.collect', $event->id) }}"
                data-csp-submit="lookupOrder" class="eb-cluster iu-gap-0-75rem iu-align-items-flex-end">
                <div class="eb-form-group iu-flex-1-1-16rem iu-margin-0">
                    <label class="eb-label" for="lookup_code">Ticket QR, ticket code or order number</label>
                    <input type="text" id="lookup_code" class="eb-input iu-font-family-var-font-mono iu-font-size-1rem" autocomplete="off" spellcheck="false" required>
                </div>
                <button type="submit" id="lookup_submit" class="eb-btn eb-btn-primary">
                    <x-icon name="search" size="sm" />
                    <span>Find order</span>
                </button>
            </form>

            <p id="food_message" role="status" aria-live="polite" class="eb-help-text iu-margin-top-1rem iu-font-size-0-9rem"></p>
            <div class="iu-margin-top-0-75rem iu-border-1px-solid-var-color-border iu-border-radius-var-radius-md iu-padding-1rem iu-background-rgba-7-15-28-0-72" id="food_order" hidden>
                <div class="eb-cluster iu-justify-content-space-between iu-align-items-center iu-gap-0-75rem iu-margin-bottom-0-75rem">
                    <strong class="iu-font-size-1rem iu-color-var-color-text-primary" id="food_order_title"></strong>
                    <span id="food_order_badge" class="eb-badge"></span>
                </div>
                <ul class="iu-list-style-none iu-margin-0 iu-padding-0 iu-display-grid iu-gap-0-5rem" id="food_items"></ul>
            </div>
        </section>
    @endif
</div>

<script nonce="{{ $cspNonce ?? '' }}">
// One scanner-session id per device/browser session: sent on every terminal call so audit
// records can be correlated to a device without storing anything reusable or permanent.
const SCANNER_SESSION_KEY = 'eventbite:scanner_session';
function scannerSessionId() {
    try {
        let id = sessionStorage.getItem(SCANNER_SESSION_KEY);
        if (!id) {
            id = crypto.randomUUID();
            sessionStorage.setItem(SCANNER_SESSION_KEY, id);
        }
        return id;
    } catch (_) { return null; }
}

function csrfHeaders() {
    const headers = {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
    };
    const sid = scannerSessionId();
    if (sid) headers['X-EventBite-Scanner-Session'] = sid;
    return headers;
}

async function postJson(url, body) {
    const response = await fetch(url, { method: 'POST', headers: csrfHeaders(), body: JSON.stringify(body) });
    const data = await response.json().catch(() => ({}));
    return { ok: response.ok, status: response.status, data };
}

// ── Offline admission: signed manifest + provisional queue ──────────────────
// The server issues an HMAC-signed manifest of token hashes (raw tokens never leave
// the server). Offline scans are PROVISIONAL: they admit locally, queue for sync,
// and reconcile against authoritative server state on reconnect. Conflicts and
// rejections are kept flagged for supervisor review — never silently resolved.
const EVENT_ID = @json((string) $event->id);
const OFFLINE_DATA_URL = @json(route('api.offline.data', $event->id));
const OFFLINE_SYNC_URL = @json(route('api.offline.sync'));
const OFFLINE_DB_NAME = 'eventbite-offline';
const OFFLINE_KV = 'kv';
const OFFLINE_QUEUE = 'queue';
const MANIFEST_KEY = 'manifest:' + EVENT_ID;
const LOCAL_ADMITS_KEY = 'localadmits:' + EVENT_ID;
const SECURE_CONTEXT = !!(window.crypto && window.crypto.subtle);
let manifestCache = null;

function offlineDb() {
    return new Promise((resolve, reject) => {
        const req = indexedDB.open(OFFLINE_DB_NAME, 1);
        req.onupgradeneeded = () => {
            const db = req.result;
            if (!db.objectStoreNames.contains(OFFLINE_KV)) db.createObjectStore(OFFLINE_KV);
            if (!db.objectStoreNames.contains(OFFLINE_QUEUE)) db.createObjectStore(OFFLINE_QUEUE, { keyPath: 'client_scan_id' });
        };
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
    });
}
function idbRun(storeName, mode, fn) {
    return offlineDb().then((db) => new Promise((resolve, reject) => {
        const tx = db.transaction(storeName, mode);
        const store = tx.objectStore(storeName);
        const req = fn(store);
        tx.oncomplete = () => resolve(req ? req.result : undefined);
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(tx.error);
    })).finally(() => {});
}
function idbGet(storeName, key) { return idbRun(storeName, 'readonly', (s) => s.get(key)); }
function idbPut(storeName, value, key) { return idbRun(storeName, 'readwrite', (s) => key === undefined ? s.put(value) : s.put(value, key)); }
function idbDelete(storeName, key) { return idbRun(storeName, 'readwrite', (s) => s.delete(key)); }
function idbAll(storeName) { return idbRun(storeName, 'readonly', (s) => s.getAll()); }

async function sha256Hex(text) {
    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text));
    return Array.from(new Uint8Array(digest), (b) => b.toString(16).padStart(2, '0')).join('');
}

function deviceId() {
    try {
        let id = localStorage.getItem('eventbite:device_id');
        if (!id) { id = crypto.randomUUID(); localStorage.setItem('eventbite:device_id', id); }
        return id;
    } catch (_) { return null; }
}

async function loadManifest() {
    if (manifestCache) return manifestCache;
    if (!window.indexedDB) return null;
    try {
        const raw = await idbGet(OFFLINE_KV, MANIFEST_KEY);
        if (!raw || !raw.manifest) return null;
        const parsed = JSON.parse(raw.manifest);
        if (parsed.expires_at && new Date(parsed.expires_at).getTime() < Date.now()) return null;
        manifestCache = {
            version: raw.version,
            expiresAt: parsed.expires_at,
            ticketCount: parsed.tickets ? parsed.tickets.length : 0,
            tickets: new Map((parsed.tickets || []).map((t) => [t.token_sha256, t])),
        };
        return manifestCache;
    } catch (_) { return null; }
}

async function localAdmits() {
    try {
        const raw = await idbGet(OFFLINE_KV, LOCAL_ADMITS_KEY);
        return new Set(Array.isArray(raw) ? raw : []);
    } catch (_) { return new Set(); }
}
async function markLocalAdmit(hash) {
    try {
        const set = await localAdmits();
        set.add(hash);
        await idbPut(OFFLINE_KV, Array.from(set), LOCAL_ADMITS_KEY);
    } catch (_) {}
}

// Mirrors OfflineTicketValidator::evaluateEntry — keep the two in step.
function offlineVerdict(entry) {
    if (entry.revoked) return { result: 'reject', reason: 'Ticket has been revoked.' };
    if (!entry.eligible) return { result: 'reject', reason: 'Ticket is not in an admittable state.' };
    if (entry.admitted) {
        return { result: 'duplicate', reason: 'Ticket was already admitted' + (entry.admitted_at ? ' at ' + entry.admitted_at : '') + '.' };
    }
    return { result: 'admit', reason: null };
}

async function enqueueOfflineScan(tokenHash) {
    await idbPut(OFFLINE_QUEUE, {
        client_scan_id: crypto.randomUUID(),
        event_id: EVENT_ID,
        token_hash: tokenHash,
        scanned_at: new Date().toISOString(),
        status: 'pending',
    });
}

async function downloadOfflineManifest() {
    const btn = document.getElementById('offline_download');
    const info = document.getElementById('offline_manifest_info');
    if (!window.indexedDB) { info.textContent = 'This browser cannot store the offline pass list.'; return; }
    btn.disabled = true;
    info.textContent = 'Downloading the event pass list…';
    try {
        let knownVersion = null;
        try { knownVersion = (await idbGet(OFFLINE_KV, MANIFEST_KEY))?.version || null; } catch (_) {}
        const url = OFFLINE_DATA_URL + (knownVersion ? '?known_version=' + encodeURIComponent(knownVersion) : '');
        const res = await fetch(url, { headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken() } });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(data.error || data.message || 'Download failed');
        if (data.unchanged) {
            info.textContent = 'Pass list is already up to date.';
        } else {
            await idbPut(OFFLINE_KV, {
                version: data.version, manifest: data.manifest, signature: data.signature,
                expires_at: data.expires_at, ticket_count: data.ticket_count, saved_at: Date.now(),
            }, MANIFEST_KEY);
            manifestCache = null;
            info.textContent = data.disclaimer || 'Pass list saved on this device.';
        }
    } catch (e) {
        info.textContent = 'Could not download the pass list: ' + (e.message || 'check your connection') + '.';
    } finally {
        btn.disabled = false;
        updateOfflineUI();
    }
}

async function flushOfflineQueue() {
    if (!navigator.onLine || !window.indexedDB || !SECURE_CONTEXT) { updateOfflineUI(); return; }
    let pending;
    try { pending = (await idbAll(OFFLINE_QUEUE)).filter((s) => s.status === 'pending' || s.status === 'error'); }
    catch (_) { updateOfflineUI(); return; }
    if (!pending.length) { updateOfflineUI(); return; }

    const manifest = await loadManifest();
    for (let i = 0; i < pending.length; i += 500) {
        const batch = pending.slice(i, i + 500);
        try {
            const { ok, status, data } = await postJson(OFFLINE_SYNC_URL, {
                event_id: EVENT_ID,
                device_id: deviceId(),
                manifest_version: manifest ? manifest.version : null,
                scans: batch.map((s) => ({ client_scan_id: s.client_scan_id, token_hash: s.token_hash, scanned_at: s.scanned_at })),
            });
            if (!ok && status >= 500) break; // server trouble: keep everything queued for the next attempt
            if (!ok && status >= 400) {
                // Permanent rejection (permission revoked, bad payload): stop retrying this batch
                // and flag it so a supervisor sees the scans need attention.
                for (const scan of batch) {
                    scan.status = 'error';
                    scan.resolution = 'sync_rejected_' + status;
                    await idbPut(OFFLINE_QUEUE, scan);
                }
                break;
            }
            const results = Array.isArray(data.results) ? data.results : [];
            for (const r of results) {
                const scan = batch.find((b) => b.client_scan_id === r.client_scan_id);
                if (!scan) continue;
                if (r.status === 'applied' || r.status === 'replayed') {
                    await idbDelete(OFFLINE_QUEUE, scan.client_scan_id);
                } else {
                    scan.status = r.status === 'conflict' ? 'conflict' : (r.status === 'rejected' ? 'rejected' : 'error');
                    scan.resolution = r.resolution || r.error || null;
                    await idbPut(OFFLINE_QUEUE, scan);
                }
            }
            if (data.recommend_manifest_refresh) { manifestCache = null; await downloadOfflineManifest(); }
        } catch (_) { break; } // offline again mid-flush: stop, retry on next trigger
    }
    updateOfflineUI();
}

async function updateOfflineUI() {
    const badge = document.getElementById('offline_manifest_badge');
    const info = document.getElementById('offline_manifest_info');
    const pendingInfo = document.getElementById('offline_pending_info');
    const syncBtn = document.getElementById('offline_sync_now');
    if (!badge) return;
    try {
        const manifest = await loadManifest();
        const queue = await idbAll(OFFLINE_QUEUE);
        const waiting = queue.filter((s) => s.status === 'pending' || s.status === 'error');
        const flagged = queue.filter((s) => s.status === 'conflict' || s.status === 'rejected');
        badge.textContent = manifest
            ? `Offline: ${manifest.ticketCount} passes · v${String(manifest.version).slice(-6)}`
            : 'Offline: not loaded';
        badge.className = 'eb-badge ' + (manifest ? 'eb-badge-info' : 'eb-badge-neutral');
        if (manifest && info && !info.dataset.userEdited) {
            const exp = manifest.expiresAt ? new Date(manifest.expiresAt).toLocaleString() : '';
            info.textContent = `Pass list saved on this device (${manifest.ticketCount} tickets). Valid until ${exp}. Re-download before the event if sales change.`;
        }
        if (pendingInfo) {
            pendingInfo.hidden = waiting.length === 0 && flagged.length === 0;
            const parts = [];
            if (waiting.length) parts.push(`${waiting.length} scan${waiting.length === 1 ? '' : 's'} waiting to sync`);
            if (flagged.length) parts.push(`${flagged.length} need${flagged.length === 1 ? 's' : ''} supervisor review (conflict/rejected)`);
            pendingInfo.textContent = parts.join(' · ') + (navigator.onLine ? '' : ' — you are offline; they will send automatically on reconnect.');
        }
        if (syncBtn) syncBtn.hidden = waiting.length === 0 || !navigator.onLine;
    } catch (_) {}
}

function offlineUnavailable(box, verdict, details) {
    box.dataset.scanState = 'offline';
    box.style.borderColor = 'var(--color-warning-border, var(--color-warning-text))';
    verdict.style.color = 'var(--color-warning-text, var(--color-legacy-warning))';
    verdict.textContent = 'OFFLINE — CANNOT VERIFY';
    details.textContent = 'This device cannot check tickets offline (secure hashing unavailable or no pass list downloaded). Do not admit; reconnect or escalate to a supervisor.';
}

async function validateTicketOffline(code, box, verdict, details, input) {
    if (!SECURE_CONTEXT) { offlineUnavailable(box, verdict, details); return; }
    const manifest = await loadManifest();
    if (!manifest) {
        box.dataset.scanState = 'offline';
        box.style.borderColor = 'var(--color-warning-border, var(--color-warning-text))';
        verdict.style.color = 'var(--color-warning-text, var(--color-legacy-warning))';
        verdict.textContent = 'OFFLINE — NO PASS LIST';
        details.textContent = 'Download the event pass list while you still have signal (button above). Until then the gate cannot verify tickets.';
        return;
    }

    const hash = await sha256Hex(code);
    const admittedHere = await localAdmits();
    const entry = manifest.tickets.get(hash);

    if (!entry) {
        box.dataset.scanState = 'rejected';
        box.style.borderColor = 'var(--color-error-border, var(--color-error-text))';
        verdict.style.color = 'var(--color-error-text, var(--color-legacy-danger))';
        verdict.textContent = '✕ DO NOT ADMIT (offline list)';
        details.textContent = 'This code is not on the downloaded pass list — it may be fake, belong to another event, or the list is stale. Do not admit; reconnect to re-check or escalate to a supervisor.';
        addScanLog('reject', 'Unknown code (offline)');
        return;
    }
    if (admittedHere.has(hash)) {
        box.dataset.scanState = 'rejected';
        box.style.borderColor = 'var(--color-error-border, var(--color-error-text))';
        verdict.style.color = 'var(--color-error-text, var(--color-legacy-danger))';
        verdict.textContent = '✕ ALREADY USED ON THIS DEVICE';
        details.textContent = `${entry.customer_name} • ${entry.order_number} was provisionally admitted offline and is still waiting to sync. Do not admit again.`;
        addScanLog('reject', `${entry.customer_name} — duplicate (offline)`);
        return;
    }

    const v = offlineVerdict(entry);
    const party = `Party of ${entry.party_size || 1}` + (entry.ticket_summary ? ` • ${entry.ticket_summary}` : '');
    if (v.result === 'admit') {
        await enqueueOfflineScan(hash);
        await markLocalAdmit(hash);
        box.dataset.scanState = 'provisional';
        box.style.borderColor = 'var(--color-warning-border, var(--color-warning-text))';
        verdict.style.color = 'var(--color-warning-text, var(--color-legacy-warning))';
        verdict.textContent = '◐ PROVISIONAL ADMIT — SYNC PENDING';
        details.textContent = `${entry.customer_name} • ${entry.order_number} • ${party}. Admission is queued and will be confirmed by the server on reconnect; a conflict will be flagged for supervisor review.`;
        addScanLog('provisional', `${entry.customer_name} • ${entry.order_number} • ${party}`);
    } else if (v.result === 'duplicate') {
        box.dataset.scanState = 'rejected';
        box.style.borderColor = 'var(--color-error-border, var(--color-error-text))';
        verdict.style.color = 'var(--color-error-text, var(--color-legacy-danger))';
        verdict.textContent = '✕ ALREADY USED';
        details.textContent = `${entry.customer_name} • ${entry.order_number} — ${v.reason} (from the offline pass list; confirm with a supervisor if disputed.)`;
        addScanLog('reject', `${entry.customer_name} — already admitted`);
    } else {
        box.dataset.scanState = 'rejected';
        box.style.borderColor = 'var(--color-error-border, var(--color-error-text))';
        verdict.style.color = 'var(--color-error-text, var(--color-legacy-danger))';
        verdict.textContent = '✕ DO NOT ADMIT';
        details.textContent = `${entry.customer_name} • ${entry.order_number} — ${v.reason}`;
        addScanLog('reject', `${entry.customer_name} — ${v.reason}`);
    }
    updateOfflineUI();
}

function addScanLog(kind, text) {
    const wrap = document.getElementById('scan_log_wrap');
    const list = document.getElementById('scan_log');
    if (!wrap || !list) return;
    wrap.hidden = false;
    const li = document.createElement('li');
    li.style.cssText = 'display: flex; gap: 0.6rem; align-items: baseline; font-size: 0.85rem;';
    const icon = document.createElement('span');
    icon.textContent = kind === 'admit' ? '✓' : (kind === 'provisional' ? '◐' : '✕');
    icon.style.color = kind === 'admit' ? 'var(--color-success-text)' : (kind === 'provisional' ? 'var(--color-warning-text)' : 'var(--color-error-text)');
    icon.style.fontWeight = '700';
    const body = document.createElement('span');
    body.style.cssText = 'color: var(--color-text-primary); min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;';
    body.textContent = text;
    const time = document.createElement('span');
    time.className = 'eb-help-text';
    time.style.whiteSpace = 'nowrap';
    time.textContent = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    li.append(icon, body, time);
    list.prepend(li);
    while (list.children.length > 8) list.lastElementChild.remove();
}

function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.content : '';
}

// Ticket check-in: the verdict shown is the server's — unless clearly marked PROVISIONAL offline.
async function validateTicket() {
    const form = document.getElementById('scan_form');
    if (!form) return;
    const input = document.getElementById('ticket_input');
    const button = document.getElementById('scan_submit');
    const box = document.getElementById('scan_result');
    const verdict = document.getElementById('scan_verdict');
    const details = document.getElementById('scan_details');
    const code = input.value.trim();
    if (!code) return;

    // Idempotent retry key: same code → same request id so a retried scan replays, not double-admits.
    // crypto.subtle needs a secure context; without it we simply omit the key (still safe server-side).
    let scanRequestId = null;
    if (SECURE_CONTEXT) {
        const requestKey = `eventbite:scan:${EVENT_ID}`;
        const codeHash = await sha256Hex(code);
        try {
            const saved = JSON.parse(sessionStorage.getItem(requestKey) || 'null');
            if (saved?.code_hash === codeHash && saved?.id) scanRequestId = saved.id;
        } catch (_) {}
        if (!scanRequestId) {
            scanRequestId = crypto.randomUUID();
            try { sessionStorage.setItem(requestKey, JSON.stringify({ code_hash: codeHash, id: scanRequestId })); } catch (_) {}
        }
    }

    // Offline path: no point attempting the network when the browser knows it's down.
    if (!navigator.onLine) {
        button.disabled = true;
        box.hidden = false;
        verdict.textContent = 'Checking offline list…';
        details.textContent = '';
        try { await validateTicketOffline(code, box, verdict, details, input); }
        finally { button.disabled = false; input.focus(); }
        return;
    }

    button.disabled = true;
    box.hidden = false;
    box.dataset.scanState = 'checking';
    box.style.borderColor = 'var(--color-border)';
    verdict.style.color = 'var(--color-text-primary)';
    verdict.textContent = 'Checking…';
    details.textContent = '';

    try {
        // Partial group check-in: only part of the party is at the gate; the rest stay valid.
        const admitInput = document.getElementById('admit_quantity_input');
        const admitQuantity = admitInput ? parseInt(admitInput.value, 10) : NaN;
        const payload = { ticket_code: code, scan_request_id: scanRequestId };
        if (Number.isInteger(admitQuantity) && admitQuantity > 0) payload.admit_quantity = admitQuantity;
        const { ok, status, data } = await postJson(form.dataset.url, payload);
        if (status < 500) { try { sessionStorage.removeItem(`eventbite:scan:${EVENT_ID}`); } catch (_) {} }
        const admitted = ok && data.success === true;
        box.dataset.scanState = admitted ? 'admitted' : 'rejected';
        box.style.borderColor = admitted ? 'var(--color-success-border, var(--color-success-text))' : 'var(--color-error-border, var(--color-error-text))';
        verdict.style.color = admitted ? 'var(--color-success-text, var(--color-success-text))' : 'var(--color-error-text, var(--color-legacy-danger))';
        if (admitted) {
            verdict.textContent = data.replayed ? '✓ ADMIT (confirmed retry)' : '✓ ADMIT';
            const t = data.ticket || {};
            const party = t.party_size ? `Party of ${t.party_size}` : '';
            const admittedNow = Number.isInteger(t.admitted_now) && t.admitted_now > 0 ? `${t.admitted_now} admitted now` : '';
            const remaining = Number.isInteger(t.tickets_remaining) && t.tickets_remaining > 0
                ? `${t.tickets_remaining} ${t.tickets_remaining === 1 ? 'ticket' : 'tickets'} still valid for later`
                : '';
            if (remaining) verdict.textContent += ` — ${admittedNow || 'partial'}`;
            details.textContent = [t.customer_name, t.order_number, party, remaining, t.ticket_summary].filter(Boolean).join(' • ');
            addScanLog('admit', [t.customer_name || code, t.order_number, admittedNow || party, remaining].filter(Boolean).join(' • '));
        } else if (data.promotional_qr_rejected) {
            verdict.textContent = '✕ PROMOTIONAL EVENT QR — DO NOT ADMIT';
            details.textContent = data.rejection_reason || 'Public event QR codes are for event discovery only and cannot admit guests.';
            addScanLog('reject', 'Promotional QR — do not admit');
        } else if (data.already_admitted) {
            verdict.textContent = '✕ ALREADY USED — DO NOT ADMIT';
            details.textContent = (data.rejection_reason || '') + ' (Screenshot/duplicate scan detected — escalate to Supervisor for purchaser identity verification if disputed.)';
            addScanLog('reject', 'Already admitted');
        } else {
            verdict.textContent = '✕ DO NOT ADMIT';
            details.textContent = data.rejection_reason || data.error || data.message || 'The ticket could not be verified.';
            addScanLog('reject', data.rejection_reason || data.error || 'Rejected');
        }
    } catch (e) {
        // Network failure mid-scan: fall back to the offline pass list when we have one.
        box.dataset.scanState = 'offline';
        box.style.borderColor = 'var(--color-warning-border, var(--color-warning-text))';
        verdict.style.color = 'var(--color-warning-text, var(--color-legacy-warning))';
        verdict.textContent = 'CONNECTION LOST — CHECKING OFFLINE LIST';
        details.textContent = '';
        try { await validateTicketOffline(code, box, verdict, details, input); }
        catch (_) {
            verdict.textContent = 'CONNECTION LOST — NOT ADMITTED';
            details.textContent = 'The scan is still in the input. Reconnect and retry this same code; do not admit based on an offline result.';
        }
    } finally {
        button.disabled = false;
        const admittedNow = verdict.textContent.startsWith('✓ ADMIT');
        if (navigator.onLine && admittedNow) {
            input.value = '';
            // Each scan defaults back to the whole party.
            const admitInput = document.getElementById('admit_quantity_input');
            if (admitInput) admitInput.value = '';
        }
        input.focus();
    }
}

function updateScannerConnection() {
    const status = document.getElementById('scanner_connection');
    const badge = document.getElementById('conn_badge');
    if (badge) {
        badge.textContent = navigator.onLine ? 'Online' : 'Offline';
        badge.className = 'eb-badge ' + (navigator.onLine ? 'eb-badge-success' : 'eb-badge-error');
    }
    if (!status) return;
    status.textContent = navigator.onLine
        ? 'Connected. Each admission is verified and recorded by the server.'
        : 'Offline. The downloaded pass list can admit provisionally; scans queue and sync on reconnect.';
}
window.addEventListener('online', () => { updateScannerConnection(); flushOfflineQueue(); });
window.addEventListener('offline', () => { updateScannerConnection(); updateOfflineUI(); });
updateScannerConnection();

// Keep the pending-sync badge honest and auto-flush shortly after load if anything queued.
setInterval(updateOfflineUI, 30000);
setTimeout(flushOfflineQueue, 5000);
const offlineDownloadBtn = document.getElementById('offline_download');
if (offlineDownloadBtn) offlineDownloadBtn.addEventListener('click', downloadOfflineManifest);
const offlineSyncBtn = document.getElementById('offline_sync_now');
if (offlineSyncBtn) offlineSyncBtn.addEventListener('click', flushOfflineQueue);
updateOfflineUI();

// ── Payment desk: orders awaiting verification ──────────────────────────────
const PAYMENTS_URL = @json($canPaymentDesk ? route('worker.payments', $event->id) : '');
const OPERATIONS_PAYMENTS_URL = @json(url('/api/v1/operations/orders'));
const CAN_VERIFY_PAYMENTS = @json($canVerifyPayments);

function paymentsMessage(text, isError) {
    const el = document.getElementById('payments_message');
    if (!el) return;
    el.style.color = isError ? 'var(--color-error-text, var(--color-legacy-danger))' : 'var(--color-text-secondary)';
    el.textContent = text;
}

async function loadPendingPayments() {
    const table = document.getElementById('pending_payments_table');
    const rows = document.getElementById('pending_payments_rows');
    const empty = document.getElementById('payments_empty');
    if (!table || !PAYMENTS_URL) return;
    paymentsMessage('Loading…', false);
    try {
        const res = await fetch(PAYMENTS_URL, { headers: { 'Accept': 'application/json' } });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || !data.success) {
            paymentsMessage(data.error || 'Could not load pending payments.', true);
            return;
        }
        const orders = data.orders || [];
        rows.replaceChildren();
        table.hidden = orders.length === 0;
        empty.hidden = orders.length !== 0;
        for (const o of orders) {
            const tr = document.createElement('tr');
            const method = (o.method || '').replace(/_/g, ' ');
            const ref = o.payment_reference ? `Ref. ${o.payment_reference}` : 'No reference given';
            const cells = [
                `<td class="iu-font-family-var-font-mono">${escapeHtml(o.order_number)}</td>`,
                `<td>${escapeHtml(o.customer_name)}</td>`,
                `<td><div class="iu-text-transform-capitalize">${escapeHtml(method)}</div><div class="eb-help-text">${escapeHtml(ref)}${o.sender_name ? ' · from ' + escapeHtml(o.sender_name) : ''}</div></td>`,
                `<td class="eb-table-num">${escapeHtml(o.total_formatted || '')}<div class="eb-help-text">balance ${escapeHtml(o.balance_formatted || '')}</div></td>`,
            ];
            const decision = document.createElement('td');
            decision.className = 'eb-table-num';
            decision.style.whiteSpace = 'nowrap';
            if (data.can_verify && CAN_VERIFY_PAYMENTS) {
                const verify = document.createElement('button');
                verify.type = 'button';
                verify.className = 'eb-btn eb-btn-primary eb-btn-sm';
                verify.textContent = 'Verify';
                verify.addEventListener('click', () => decidePayment(o, 'paid', verify));
                const reject = document.createElement('button');
                reject.type = 'button';
                reject.className = 'eb-btn eb-btn-destructive eb-btn-sm';
                reject.textContent = 'Reject';
                reject.addEventListener('click', () => decidePayment(o, 'rejected', reject));
                decision.append(verify, document.createTextNode(' '), reject);
            } else {
                decision.innerHTML = '<span class="eb-help-text">View only</span>';
            }
            tr.innerHTML = cells.join('');
            tr.appendChild(decision);
            rows.appendChild(tr);
        }
        paymentsMessage(orders.length ? '' : '', false);
    } catch (e) {
        paymentsMessage('Could not reach the server.', true);
    }
}

function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

async function decidePayment(order, status, button) {
    const body = { status };
    if (status === 'rejected') {
        const reason = await window.EventBiteConfirm.ask({
            title: 'Reject payment',
            message: 'Why is the payment for ' + order.order_number + ' being rejected? The customer sees this reason.',
            confirmText: 'Reject payment',
            destructive: true,
            input: { label: 'Reason for rejection', required: true, placeholder: 'e.g. Reference not found in our account' }
        });
        if (reason === null) return;
        if (!String(reason).trim()) { paymentsMessage('Please give a reason for the rejection.', true); return; }
        body.rejection_reason = String(reason).trim();
    } else {
        const ok = await window.EventBiteConfirm.ask({
            title: 'Verify payment',
            message: 'Verify payment for ' + order.order_number + '? Only do this once the money is in your account.',
            confirmText: 'Verify payment'
        });
        if (ok !== true) { return; }
    }
    button.disabled = true;
    paymentsMessage('Saving decision…', false);
    try {
        const res = await fetch(`${OPERATIONS_PAYMENTS_URL}/${encodeURIComponent(order.id)}/payment`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
            body: JSON.stringify(body),
        });
        const data = await res.json().catch(() => ({}));
        if (res.ok) {
            paymentsMessage(`Payment for ${order.order_number} marked ${status === 'paid' ? 'verified' : 'rejected'}.`, false);
            loadPendingPayments();
        } else {
            paymentsMessage(data.message || data.error || 'The decision was not saved.', true);
            button.disabled = false;
        }
    } catch (e) {
        paymentsMessage('Could not reach the server. The decision was not saved.', true);
        button.disabled = false;
    }
}
const paymentsRefreshBtn = document.getElementById('payments_refresh');
if (paymentsRefreshBtn) paymentsRefreshBtn.addEventListener('click', loadPendingPayments);
if (PAYMENTS_URL) loadPendingPayments();

// ── Supervisor live strip: poll lightweight stats, no page reload ───────────
const STATS_URL = @json($supervises ? route('worker.stats', $event->id) : '');
async function pollSupervisorStats() {
    if (!STATS_URL) return;
    try {
        const res = await fetch(STATS_URL, { headers: { 'Accept': 'application/json' } });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || !data.success) return;
        const s = data.stats || {};
        const set = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
        set('ls_admitted', `${s.tickets_admitted ?? 0} / ${s.tickets_valid ?? 0}`);
        set('ls_food', `${s.portions_collected ?? 0} / ${s.portions_ordered ?? 0}`);
        set('ls_staff', s.staff_on_shift ?? 0);
        const upd = document.getElementById('ls_updated');
        if (upd) upd.textContent = '· updated ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    } catch (_) {}
}
if (STATS_URL) { pollSupervisorStats(); setInterval(pollSupervisorStats, 15000); }

// Food station: look up an order, then hand over portions one line at a time.
let currentFoodOrder = null;

function foodMessage(text, isError) {
    const el = document.getElementById('food_message');
    el.style.color = isError ? 'var(--color-error-text, var(--color-legacy-danger))' : 'var(--color-success-text, var(--color-success-text))';
    el.textContent = text;
}

function renderFoodOrder(order) {
    currentFoodOrder = order;
    const panel = document.getElementById('food_order');
    const list = document.getElementById('food_items');
    const badge = document.getElementById('food_order_badge');
    panel.hidden = false;
    document.getElementById('food_order_title').textContent = `${order.order_number} • ${order.customer_first_name}`;
    badge.textContent = order.payment_verified ? 'Payment verified' : 'Payment not verified — do not hand over';
    badge.className = 'eb-badge ' + (order.payment_verified ? 'eb-badge-success' : 'eb-badge-error');

    list.replaceChildren();
    if (order.items.length === 0) {
        const li = document.createElement('li');
        li.textContent = 'This order has no food.';
        list.append(li);
        return;
    }

    for (const item of order.items) {
        const li = document.createElement('li');
        li.style.cssText = 'display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; flex-wrap: wrap; background: rgba(255,255,255,0.03); padding: 0.75rem; border-radius: var(--radius-sm); border: 1px solid var(--color-border);';

        const info = document.createElement('div');
        const name = document.createElement('strong');
        name.textContent = item.name;
        const meta = document.createElement('div');
        meta.style.cssText = 'font-size: 0.8rem; color: var(--color-text-secondary);';
        const optionsStr = Array.isArray(item.options) ? item.options.join(', ') : (item.options || '');
        meta.textContent = `Ordered ${item.quantity} • Handed over ${item.collected} • Remaining ${item.remaining}`
            + (optionsStr.trim() ? ` • ${optionsStr.trim()}` : '')
            + (item.at_this_station ? '' : ` • Served at the ${item.category} station`);
        info.append(name, meta);

        const controls = document.createElement('div');
        controls.style.cssText = 'display: flex; gap: 0.5rem; align-items: center;';
        const canHandOver = order.payment_verified && item.at_this_station && item.remaining > 0;
        const qty = document.createElement('input');
        qty.type = 'number';
        qty.min = '1';
        qty.max = String(Math.max(1, item.remaining));
        qty.value = '1';
        qty.disabled = !canHandOver;
        qty.setAttribute('aria-label', `Portions of ${item.name} to hand over`);
        qty.className = 'eb-input';
        qty.style.cssText = 'width: 72px; min-height: 44px; padding: 0.4rem; text-align: center; font-size: 1rem;';
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'eb-btn eb-btn-primary';
        button.style.minHeight = '44px';
        button.style.padding = '0 1.1rem';
        button.textContent = item.remaining > 0 ? 'Hand over' : 'All handed over';
        button.disabled = !canHandOver;
        button.addEventListener('click', () => handOver(item, qty, button));
        controls.append(qty, button);

        li.append(info, controls);
        list.append(li);
    }
}

async function refreshFoodQueue() {
    const list = document.getElementById('food_queue');
    if (!list) return;
    try {
        const response = await fetch(list.dataset.url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error('Queue unavailable');
        list.replaceChildren();
        if (data.orders.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'eb-help-text';
            empty.textContent = 'No paid orders waiting at this station.';
            list.append(empty);
        }
        for (const order of data.orders) {
            const row = document.createElement('li');
            row.className = 'iu-border-1px-solid-var-color-border iu-border-radius-var-radius-md iu-padding-0-75rem';
            const title = document.createElement('strong');
            title.textContent = `${order.order_number} • ${order.customer_first_name}`;
            const details = document.createElement('div');
            details.className = 'eb-help-text';
            details.textContent = order.items.map((item) => {
                const estimate = item.estimated_prep_minutes ? ` · ~${item.estimated_prep_minutes} min` : '';
                return `${item.name}: ${item.remaining} remaining · ${item.preparation_status.replaceAll('_', ' ')}${estimate}`;
            }).join(' | ');
            row.append(title, details);
            row.addEventListener('click', () => {
                document.getElementById('lookup_code').value = order.order_number;
                lookupOrder();
            });
            row.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    row.click();
                }
            });
            row.tabIndex = 0;
            row.setAttribute('role', 'button');
            list.append(row);
        }
        document.getElementById('food_queue_updated').textContent = `Updated ${new Date().toLocaleTimeString()}`;
    } catch (error) {
        document.getElementById('food_queue_updated').textContent = 'Queue refresh failed';
    }
}

refreshFoodQueue();
window.setInterval(refreshFoodQueue, 15000);

async function lookupOrder() {
    const form = document.getElementById('lookup_form');
    const input = document.getElementById('lookup_code');
    const button = document.getElementById('lookup_submit');
    const code = input.value.trim();
    if (!code) return;

    button.disabled = true;
    foodMessage('Looking up…', false);
    try {
        const { ok, data } = await postJson(form.dataset.url, { code });
        if (ok && data.success) {
            foodMessage('', false);
            renderFoodOrder(data.order);
        } else {
            document.getElementById('food_order').hidden = true;
            foodMessage(data.error || data.message || 'Order not found.', true);
        }
    } catch (e) {
        foodMessage('Could not reach the server.', true);
    } finally {
        button.disabled = false;
        input.value = '';
        input.focus();
    }
}

async function handOver(item, qtyInput, button) {
    const form = document.getElementById('lookup_form');
    button.disabled = true;
    try {
        const { ok, data } = await postJson(form.dataset.collectUrl, {
            order_id: currentFoodOrder.id,
            order_item_id: item.id,
            quantity: parseInt(qtyInput.value, 10) || 1,
        });
        if (ok && data.success) {
            const updated = data.order.items.find((i) => i.id === item.id);
            foodMessage(`Handed over ${item.name}. ${updated ? updated.remaining : 0} remaining.`, false);
            renderFoodOrder(data.order);
        } else {
            foodMessage(data.error || data.message || 'The handover was not recorded.', true);
            button.disabled = false;
        }
    } catch (e) {
        foodMessage('Could not reach the server. The handover was not recorded.', true);
        button.disabled = false;
    }
}

async function recordPayment() {
    const form = document.getElementById('cash_form');
    const button = document.getElementById('cash_submit');
    const result = document.getElementById('cash_result');
    button.disabled = true;
    result.textContent = 'Recording…';
    try {
        const response = await fetch(form.dataset.url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify({
                order_number: document.getElementById('cash_order_num').value.trim(),
                amount: document.getElementById('cash_amount').value,
                notes: document.getElementById('cash_notes').value,
            }),
        });
        const data = await response.json().catch(() => ({}));
        if (response.ok && data.success) {
            result.style.color = 'var(--color-success-text, var(--color-success-text))';
            result.textContent = `Receipt ${data.receipt_number} recorded for ${data.order_number}. `
                + `Paid ${data.currency} ${data.amount_paid.toFixed(2)}; balance ${data.currency} ${data.balance.toFixed(2)} (${data.status.replace('_', ' ')}).`;
            form.reset();
        } else {
            result.style.color = 'var(--color-error-text, var(--color-legacy-danger))';
            result.textContent = data.error || data.message || 'The cash receipt was not recorded.';
        }
    } catch (e) {
        result.style.color = 'var(--color-error-text, var(--color-legacy-danger))';
        result.textContent = 'Could not reach the server. The cash receipt was not recorded.';
    } finally {
        button.disabled = false;
    }
}
</script>
@endsection
