EventBite — order received{{ $order->guest_name ? ', ' . $order->guest_name : '' }}

We received order {{ $order->order_number }}{{ $order->event ? ' for ' . $order->event->title : '' }}.
No account needed: track your order and view your ticket here:
{{ $trackingUrl ?? '' }}

Keep this email — the link is private to you and is the only way to see the order as a guest.

{{ $receiptText ?? '' }}
