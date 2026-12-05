@php
    $tz = $event?->timezone ?: 'America/New_York';
    $when = $event ? collect([\App\Services\ReceiptService::eventDate($event), \App\Services\ReceiptService::eventTime($event)])->filter()->implode(' · ') : '';
    $where = $event ? \App\Services\ReceiptService::venue($event) : '';
    // Same event theme as the digital pass; the QR itself stays plain black on white so it scans.
    $theme = \App\Support\TicketTheme::for($event);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Tickets {{ $order->ticket_code }}</title>
    <style>
        @page { margin: 48px 52px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #07111F; }
        .pass { border: 1px solid #07111F; page-break-inside: avoid; }
        .band { background: #07111F; color: #F8FAFC; padding: 18px 26px 16px; border-bottom: 4px solid {{ $theme->accent2 }}; }
        .band .label { color: {{ $theme->accent }}; }
        .band .code { color: #F8FAFC; }
        .body { padding: 18px 26px 22px; }
        .next { page-break-before: always; }
        .label { font-size: 9px; letter-spacing: 0.08em; text-transform: uppercase; color: #5B6472; }
        .muted { color: #5B6472; }
        h1 { font-size: 20px; margin: 3px 0 0; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; padding: 0; }
        .qr { text-align: center; margin: 24px 0 10px; }
        .code { font-family: DejaVu Sans Mono, monospace; font-size: 12px; letter-spacing: 0.08em; }
        .note { text-align: center; font-size: 9px; color: #5B6472; margin-top: 6px; }
    </style>
</head>
<body>
    @forelse($tickets as $index => $ticket)
        @php
            $slot = collect((array) $ticket->restrictions)->first(fn ($r) => is_array($r) && ($r['type'] ?? null) === 'time_window');
            $slotLabel = $slot ? \App\Services\Checkout\TicketTierCatalog::entryWindowLabel($slot['value']['start'] ?? null, $slot['value']['end'] ?? null, $tz) : null;
        @endphp
        <div class="pass {{ $index > 0 ? 'next' : '' }}" data-theme="{{ $theme->key }}">
            <div class="band">
                <table>
                    <tr>
                        <td>
                            <div class="label">{{ $theme->label }} · Admission pass · Ticket {{ $ticket->serial }} of {{ $order->tickets->count() }}</div>
                            <h1>{{ $event?->title ?? 'Event pass' }}</h1>
                        </td>
                        <td style="text-align: right;"><span class="code">{{ $order->ticket_code }}-{{ $ticket->serial }}</span></td>
                    </tr>
                </table>
            </div>
            <div class="body">
            <table>
                <tr>
                    <td style="width: 50%;">
                        <div class="label">When &amp; where</div>
                        <div>{{ $when }}</div>
                        <div class="muted">{{ $where }}</div>
                        @if($slotLabel)<div style="margin-top: 4px;"><strong>Entry slot:</strong> {{ $slotLabel }}</div>@endif
                    </td>
                    <td>
                        <div class="label">Ticket holder &amp; type</div>
                        <div><strong>{{ $ticket->holder_name ?: $order->customer_name }}</strong></div>
                        <div class="muted">{{ $ticket->orderItem?->name ?? 'General Admission' }}@if($ticket->venueSeat) · Seat {{ $ticket->venueSeat->spokenName() }}@endif</div>
                    </td>
                </tr>
            </table>
            <div class="qr">
                <img src="{{ \App\Support\OrderDocuments::qrDataUri((string) $ticket->token_encrypted, 220) }}" alt="QR code for ticket {{ $ticket->serial }}">
            </div>
            <div class="note">Order {{ $order->order_number }} · Admits one guest. This code is unique to this ticket; don't share it.</div>
            </div>
        </div>
    @empty
        {{-- Order-level code only for older orders issued before per-ticket credentials; never as a stand-in for someone else's tickets. --}}
        @if($order->tickets->isEmpty())
        <div class="pass" data-theme="{{ $theme->key }}">
            <div class="band">
                <div class="label">{{ $theme->label }} · Admission pass</div>
                <h1>{{ $event?->title ?? 'Event pass' }}</h1>
            </div>
            <div class="body">
            <div>{{ $when }}</div>
            <div class="muted">{{ $where }}</div>
            <div class="muted" style="margin-top: 4px;">{{ $order->customer_name }} · Order {{ $order->order_number }}</div>
            <div class="qr">
                <img src="{{ \App\Support\OrderDocuments::qrDataUri((string) $order->secure_ticket_token, 220) }}" alt="QR code for order {{ $order->order_number }}">
            </div>
            <div class="note">Show this code at the entrance.</div>
            </div>
        </div>
        @else
            <p>No tickets on this order are yours to print.</p>
        @endif
    @endforelse
</body>
</html>
