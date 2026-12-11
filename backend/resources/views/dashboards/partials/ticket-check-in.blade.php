{{-- Ticket check-in card, shared by the ticket checker and supervisor terminals. The verdict shown is the server's unless clearly marked PROVISIONAL (offline, pending sync). --}}
<!-- TICKET CHECKER: every code is checked by the server; the result shown is the server's verdict -->
<section id="ticket-scanning" class="eb-panel card" aria-labelledby="ticket-scanning-heading" data-offline-policy="offline-provisional">
    <div class="eb-card-header card-header">
        <div>
            <h2 id="ticket-scanning-heading" class="eb-card-title card-title">Ticket Check-in</h2>
            <p class="eb-card-subtitle card-subtitle">
                Scan the guest's ticket QR with a handheld scanner into the box below. Each ticket admits once.@if ($workerRole->value === 'event_supervisor') As a supervisor you may also type a ticket code or order number when a QR won't scan; that entry is logged as a manual check.@else A typed ticket code needs a supervisor.@endif
            </p>
        </div>
        <div class="eb-cluster iu-gap-0-5rem">
            <span class="eb-badge eb-badge-neutral" id="offline_manifest_badge" title="Offline admission list">Offline: not loaded</span>
            <span class="eb-badge eb-badge-success">Gate Desk</span>
        </div>
    </div>

    {{-- Offline readiness: download the signed pass list before losing signal --}}
    <div class="eb-cluster iu-gap-0-75rem iu-flex-wrap-wrap iu-align-items-center iu-margin-bottom-1rem iu-padding-0-75rem iu-border-1px-solid-var-color-border iu-border-radius-var-radius-md iu-background-rgba-255-255-255-0-02">
        <div class="iu-flex-1-1-14rem iu-min-width-0">
            <strong class="iu-font-size-0-9rem">Offline mode</strong>
            <div class="eb-help-text iu-margin-top-0-15rem" id="offline_manifest_info">
                Download the event's pass list now so the gate keeps working if the venue Wi-Fi drops. Offline admissions are provisional until they sync.
            </div>
            <div class="eb-help-text iu-margin-top-0-15rem iu-color-var-color-warning-text-inherit" id="offline_pending_info" hidden></div>
        </div>
        <button type="button" id="offline_download" class="eb-btn eb-btn-secondary eb-btn-sm">
            <x-icon name="download" size="sm" />
            <span>Download pass list</span>
        </button>
        <button type="button" id="offline_sync_now" class="eb-btn eb-btn-ghost eb-btn-sm" hidden>
            <x-icon name="refresh" size="sm" />
            <span>Sync now</span>
        </button>
    </div>

    <form id="scan_form" data-url="{{ route('worker.scan', $event->id) }}" data-offline-policy="offline-provisional" data-csp-submit="validateTicket" class="eb-stack iu-gap-1rem">
        <div class="eb-form-group eb-m-0">
            <label class="eb-label" for="ticket_input">{{ $workerRole->value === 'event_supervisor' ? 'Ticket QR, ticket code or order number' : 'Ticket QR' }}</label>
            <input type="text" id="ticket_input" class="eb-input iu-font-family-var-font-mono iu-font-size-1-25rem iu-min-height-60px" autocomplete="off" autocapitalize="off" spellcheck="false" autofocus required
               >
        </div>
        <div class="eb-form-group eb-m-0 iu-max-width-22rem">
            <label class="eb-label" for="admit_quantity_input">Guests entering now <span class="eb-help-text">(group QR only)</span></label>
            <input type="number" id="admit_quantity_input" class="eb-input" min="1" max="100" step="1" inputmode="numeric" placeholder="Whole party">
            <p class="eb-help-text eb-m-0 iu-margin-top-0-25rem">Leave blank to admit everyone on the order. The rest of the party's tickets stay valid for later.</p>
        </div>
        <div>
            <button type="submit" id="scan_submit" class="eb-btn eb-btn-primary iu-min-height-60px iu-padding-0-1-75rem iu-font-size-1-05rem">
                <x-icon name="qr" size="sm" />
                <span>Check ticket</span>
            </button>
        </div>
    </form>

    <div class="iu-margin-top-1rem iu-padding-1rem iu-border-radius-var-radius-md iu-border-2px-solid-var-color-border iu-background-rgba-7-15-28-0-72" id="scan_result" role="status" aria-live="assertive" hidden
       >
        <strong class="iu-font-size-1-25rem iu-display-block" id="scan_verdict"></strong>
        <div id="scan_details" class="eb-help-text iu-margin-top-0-35rem"></div>
    </div>

    {{-- Recent verdicts this session: the last thing a scanner needs at a glance --}}
    <div class="eb-mt-4" id="scan_log_wrap" hidden>
        <div class="eb-text-label iu-margin-bottom-0-4rem">This session</div>
        <ul class="iu-list-style-none iu-margin-0 iu-padding-0 iu-display-grid iu-gap-0-35rem" id="scan_log"></ul>
    </div>

    <p id="scanner_connection" role="status" aria-live="polite" class="eb-help-text eb-mt-3"></p>
    <p class="eb-help-text iu-margin-top-0-35rem iu-font-size-0-78rem">
        <strong>Security policy:</strong> Public event QR flyers cannot admit guests. Each attendee ticket QR is a one-time cryptographic token verified by SHA-256 hash on the server. Offline admissions are provisional and reconcile on reconnect — a ticket admitted on another device while you were offline will be flagged as a conflict for supervisor review, never silently double-admitted. If a duplicate screenshot scan occurs, escalate to the Event Supervisor for purchaser identity verification.
    </p>
</section>
