<!doctype html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f4f6f8;font-family:Arial,sans-serif;color:#142033;">
    <div style="max-width:600px;margin:0 auto;padding:24px;background:#ffffff;border:1px solid #e4e9ef;border-radius:12px;">
        <div style="margin:-24px -24px 24px;padding:20px 24px;background:#07111F;border-radius:12px 12px 0 0;">
            <x-brand-logo variant="email" style="display:block;width:180px;max-width:100%;height:auto;" />
        </div>

        <h1 style="font-size:20px;margin:0 0 12px;">Thanks{{ $order->guest_name ? ', ' . e($order->guest_name) : '' }} — your order is in</h1>
        <p style="font-size:15px;line-height:1.6;margin:0 0 16px;">
            We received order <strong>{{ $order->order_number }}</strong>{{ $order->event ? ' for ' . e($order->event->title) : '' }}.
            No account needed: use your private order link to track status, pay, and show your ticket QR code at the gate.
        </p>

        @if($trackingUrl)
            <p style="margin:0 0 20px;">
                <a href="{{ $trackingUrl }}" style="display:inline-block;padding:12px 22px;background:#07111F;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;">Track your order &amp; ticket</a>
            </p>
            <p style="font-size:13px;color:#5b6b7f;margin:0 0 20px;word-break:break-all;">Or copy this link: {{ $trackingUrl }}</p>
        @endif

        <p style="font-size:13px;color:#5b6b7f;margin:0 0 20px;">
            Keep this email — the link is your only way to see the order as a guest. It is private to you;
            anyone with it can view the order, so don't forward it.
        </p>

        @if(!empty($receipt))
            @include('emails.partials.receipt', ['r' => $receipt])
        @endif
    </div>
</body>
</html>
