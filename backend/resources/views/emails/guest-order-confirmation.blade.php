<!doctype html>
<html lang="en">
<body class="iu-margin-0 iu-padding-24px iu-background-f4f6f8 iu-font-family-arial-sans-serif iu-color-142033">
    <div class="iu-max-width-600px iu-margin-0-auto iu-padding-24px iu-background-ffffff iu-border-1px-solid-e4e9ef iu-border-radius-12px">
        <div class="iu-margin-24px-24px-24px iu-padding-20px-24px iu-background-07111f iu-border-radius-12px-12px-0-0">
            <x-brand-logo class="iu-display-block iu-width-180px iu-max-width-100 iu-height-auto" variant="email" />
        </div>

        <h1 class="iu-font-size-20px iu-margin-0-0-12px">Thanks{{ $order->guest_name ? ', ' . e($order->guest_name) : '' }} — your order is in</h1>
        <p class="iu-font-size-15px iu-line-height-1-6 iu-margin-0-0-16px">
            We received order <strong>{{ $order->order_number }}</strong>{{ $order->event ? ' for ' . e($order->event->title) : '' }}.
            No account needed: use your private order link to track status, pay, and show your ticket QR code at the gate.
        </p>

        @if($trackingUrl)
            <p class="iu-margin-0-0-20px">
                <a class="iu-display-inline-block iu-padding-12px-22px iu-background-07111f iu-color-ffffff iu-text-decoration-none iu-border-radius-8px iu-font-weight-bold" href="{{ $trackingUrl }}">Track your order &amp; ticket</a>
            </p>
            <p class="iu-font-size-13px iu-color-5b6b7f iu-margin-0-0-20px iu-word-break-break-all">Or copy this link: {{ $trackingUrl }}</p>
        @endif

        <p class="iu-font-size-13px iu-color-5b6b7f iu-margin-0-0-20px">
            Keep this email — the link is your only way to see the order as a guest. It is private to you;
            anyone with it can view the order, so don't forward it.
        </p>

        @if(!empty($receipt))
            @include('emails.partials.receipt', ['r' => $receipt])
        @endif
    </div>
</body>
</html>
