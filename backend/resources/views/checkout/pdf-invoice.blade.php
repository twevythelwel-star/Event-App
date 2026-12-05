@php
    $currency = $order->currency ?: 'USD';
    $money = fn (int $minor) => \App\Support\Money::formatMinor($minor, $currency);
    $tz = $event?->timezone ?: 'America/New_York';
    $settled = in_array($order->status, ['paid', 'partially_refunded', 'confirmed'], true);
    $sellerName = $organizer?->name ?? ($event?->organizer_name ?: 'EventBite Organizer');
    $visibleLines = $order->items->reject(fn ($i) => $i->line_type === \App\Models\OrderItem::COMPONENT)->values();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $invoiceNumber }}</title>
    <style>
        @page { margin: 48px 52px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #07111F; }
        h1 { font-size: 20px; margin: 2px 0 0; }
        .label { font-size: 9px; letter-spacing: 0.08em; text-transform: uppercase; color: #5B6472; }
        .muted { color: #5B6472; }
        table { width: 100%; border-collapse: collapse; }
        .header td { vertical-align: top; }
        .lines { margin-top: 22px; }
        .lines th { text-align: left; font-size: 9px; text-transform: uppercase; letter-spacing: 0.06em; color: #5B6472; border-bottom: 1px solid #07111F; padding: 6px 4px; }
        .lines td { border-bottom: 1px solid #D9DEE5; padding: 8px 4px; vertical-align: top; }
        .num, .lines th.num { text-align: right; white-space: nowrap; }
        .totals { width: 46%; margin-left: 54%; margin-top: 14px; }
        .totals td { padding: 4px; }
        .grand td { border-top: 1px solid #07111F; font-weight: bold; font-size: 13px; padding-top: 8px; }
        .stamp { display: inline-block; border: 1px solid #07111F; padding: 3px 8px; font-weight: bold; font-size: 10px; }
        footer { margin-top: 30px; border-top: 1px solid #D9DEE5; padding-top: 10px; font-size: 9px; color: #5B6472; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td>
                <div class="label">{{ $settled ? 'Tax invoice & official receipt' : 'Order summary (not yet paid)' }}</div>
                <h1>{{ $invoiceNumber }}</h1>
                <div class="muted">Order {{ $order->order_number }}</div>
                <div class="muted">Issued {{ ($order->verified_at ?? $order->created_at)?->copy()->setTimezone($tz)->format('F j, Y g:i A T') }}</div>
            </td>
            <td style="text-align: right;">
                <strong>{{ $sellerName }}</strong>
                @if($organizer?->business_location)<div class="muted">{{ $organizer->business_location }}</div>@endif
                @if($event?->organizer_email)<div class="muted">{{ $event->organizer_email }}</div>@endif
                <div style="margin-top: 8px;"><span class="stamp">{{ strtoupper(\App\Support\PaymentStatusPresenter::label($order->status)) }}</span></div>
            </td>
        </tr>
    </table>

    <table class="header" style="margin-top: 22px;">
        <tr>
            <td style="width: 50%;">
                <div class="label">Billed to</div>
                <strong>{{ $order->customer_name }}</strong>
                @if($order->email)<div class="muted">{{ $order->email }}</div>@endif
                @if($order->customer_phone)<div class="muted">{{ $order->customer_phone }}</div>@endif
            </td>
            <td>
                <div class="label">Event</div>
                <strong>{{ $event?->title ?? 'Event' }}</strong>
                @if($event)
                    <div class="muted">{{ collect([\App\Services\ReceiptService::eventDate($event), \App\Services\ReceiptService::eventTime($event)])->filter()->implode(' · ') }}</div>
                    <div class="muted">{{ \App\Services\ReceiptService::venue($event) }}</div>
                @endif
            </td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th>Description</th>
                <th class="num">Qty</th>
                <th class="num">Unit price</th>
                <th class="num">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach($visibleLines as $line)
                <tr>
                    <td>
                        <strong>{{ $line->name }}</strong>
                        @if($line->special_instructions)<div class="muted">{{ $line->special_instructions }}</div>@endif
                    </td>
                    <td class="num">{{ (int) $line->quantity }}</td>
                    <td class="num">{{ $money((int) $line->unit_price_minor) }}</td>
                    <td class="num">{{ $money((int) $line->unit_price_minor * (int) $line->quantity) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td class="muted">Subtotal</td><td class="num">{{ $money((int) $order->subtotal_minor) }}</td></tr>
        @foreach($order->charges as $charge)
            <tr>
                <td class="muted">{{ $charge->label }}@if($charge->kind === 'tax' && $charge->rate_bp) ({{ rtrim(rtrim(number_format($charge->rate_bp / 100, 3), '0'), '.') }}%)@endif</td>
                <td class="num">{{ $charge->kind === 'discount' ? '−'.$money(abs((int) $charge->amount_minor)) : $money((int) $charge->amount_minor) }}</td>
            </tr>
        @endforeach
        <tr class="grand"><td>Total ({{ $currency }})</td><td class="num">{{ $money((int) $order->total_minor) }}</td></tr>
        <tr><td class="muted">Paid ({{ \App\Support\PaymentStatusPresenter::methodLabel($order->method) }})</td><td class="num">{{ $money((int) $order->amount_paid_minor) }}</td></tr>
        @if((int) $order->refunded_minor > 0)
            <tr><td class="muted">Refunded</td><td class="num">−{{ $money((int) $order->refunded_minor) }}</td></tr>
        @endif
        <tr><td><strong>Balance due</strong></td><td class="num"><strong>{{ $money(max(0, (int) $order->total_minor - (int) $order->amount_paid_minor)) }}</strong></td></tr>
    </table>

    <footer>
        @if($order->payment_reference)Payment reference: {{ $order->payment_reference }} · @endif
        Sold by {{ $sellerName }} and facilitated on EventBite. Keep this document for your records.
    </footer>
</body>
</html>
