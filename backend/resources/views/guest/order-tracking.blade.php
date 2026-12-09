@extends('layouts.app')

@section('title', 'Order ' . $order->order_number)
@section('page-title', 'Your order')

@section('content')
@php
    $currency = $order->currency;
    $status = $order->status;
    $void = in_array($status, ['refunded', 'cancelled', 'rejected', 'expired'], true);
    $settled = in_array($status, ['paid', 'partially_refunded'], true);
    $awaitingDetails = !$void && !$settled && $order->method !== 'cash';
    $checkedIn = !empty($order->checked_in_at);
    $items = $order->items;
@endphp
<div class="eb-checkout">
    <x-alert :type="$void ? 'error' : ($settled ? 'success' : 'info')" :title="\App\Support\PaymentStatusPresenter::label($status)">
        {{ $void ? 'This order is closed and its ticket is no longer valid.' : ($settled ? 'Payment confirmed — your ticket is ready below.' : 'Your order is placed. It shows as pending until the organizer confirms your payment.') }}
    </x-alert>

    @if(session('success'))<x-alert type="success">{{ session('success') }}</x-alert>@endif
    @if(session('error'))<x-alert type="error">{{ session('error') }}</x-alert>@endif
    @if($errors->any())<x-alert type="error">{{ $errors->first() }}</x-alert>@endif

    <section class="eb-card eb-checkout-body" aria-labelledby="track-heading">
        <h2 id="track-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-1);">
            {{ $event?->title ?? 'Your order' }}
        </h2>
        <p class="eb-help-text" style="margin: 0 0 var(--space-4);">
            Order <strong>{{ $order->order_number }}</strong> · Ticket code <strong>{{ $order->ticket_code }}</strong>
            @if($order->created_at) · Placed {{ $order->created_at->copy()->setTimezone($event?->timezone ?: config('app.timezone'))->format('M j, Y g:i A') }} @endif
        </p>

        @php
            $trackFlyerThumb = ($event && $event->hasFlyer()) ? $event->coverImage() : null;
            $trackLines = $items->reject(fn ($item) => $item->line_type === \App\Models\OrderItem::COMPONENT);
        @endphp
        <ul class="eb-stack" style="gap: var(--space-2); margin: 0 0 var(--space-4); padding: 0; list-style: none;">
            @foreach($trackLines as $item)
                @php
                    $isTrackTicket = $item->line_type === \App\Models\OrderItem::TICKET || $item->category === 'Tickets' || (!$item->menu_item_id && $item->ticket_tier_id);
                    $trackImg = $isTrackTicket ? $trackFlyerThumb : $item->menuItem?->responsiveImage();
                    $trackIcon = $isTrackTicket ? 'ticket' : ($item->menuItem ? \App\Support\ImageSubjects::menuFallback($item->menuItem)['icon'] : 'utensils');
                @endphp
                <li class="eb-cluster" style="justify-content: space-between; align-items: center; gap: var(--space-3);">
                    <span class="eb-cluster" style="gap: 10px; align-items: center; min-width: 0;">
                        @if($trackImg)
                            <span class="eb-checkout-item-media eb-checkout-item-media--sm" aria-hidden="true">
                                <x-responsive-image :image="$trackImg" sizes="36px" alt="" class="eb-checkout-item-thumb" />
                            </span>
                        @else
                            <span class="eb-option-thumb-icon eb-checkout-item-icon eb-checkout-item-icon--sm" aria-hidden="true">
                                <x-icon :name="$trackIcon" :size="15" />
                            </span>
                        @endif
                        <span>{{ $item->quantity }} × {{ $item->name }}</span>
                    </span>
                    <span class="eb-text-price" style="font-size: 0.95rem;">{{ \App\Support\Money::formatMinor((int) $item->unit_price_minor * (int) $item->quantity, $item->currency ?: $currency) }}</span>
                </li>
            @endforeach
        </ul>

        <div class="eb-cluster" style="justify-content: space-between;">
            <strong>Total</strong>
            <span class="eb-text-price">{{ \App\Support\Money::formatMinor((int) $order->total_minor, $currency) }}</span>
        </div>
        @if((int) $order->amount_paid_minor > 0)
            <div class="eb-cluster" style="justify-content: space-between;">
                <span class="eb-help-text">Paid so far</span>
                <span>{{ \App\Support\Money::formatMinor((int) $order->amount_paid_minor, $currency) }}</span>
            </div>
        @endif

        @if($awaitingDetails && (($paymentHandle ?? null) || $instructions))
            <x-alert type="info" :title="'How to pay (' . \App\Support\PaymentStatusPresenter::methodLabel($order->method) . ')'">
                @if($paymentHandle ?? null)
                    <div class="eb-cluster" style="justify-content: space-between; gap: var(--space-2); flex-wrap: wrap; margin-bottom: var(--space-2);">
                        <span>Send to: <strong class="eb-text-ticket-code">{{ $paymentHandle }}</strong> (Memo: <strong>{{ $order->ticket_code }}</strong>)</span>
                        <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-csp-click="copy" data-csp-copy="{{ $paymentHandle }}" data-csp-copied="Copied ✓">Copy</button>
                    </div>
                @endif
                @if($instructions)
                    <div>{!! nl2br(e($instructions)) !!}</div>
                @endif
            </x-alert>
        @endif

        @if($awaitingDetails)
            @php
                $guestTrackRefLabel = match ((string) $order->method) {
                    'zelle' => 'Zelle confirmation number',
                    'cashapp' => 'Cash App confirmation or transaction ID',
                    default => 'Transfer reference',
                };
                $guestTrackRefPlaceholder = match ((string) $order->method) {
                    'zelle' => 'e.g. Zelle confirmation #',
                    'cashapp' => 'e.g. Cash App transaction ID',
                    default => 'e.g. NCB-109284',
                };
                $guestTrackSenderLabel = $order->method === 'cashapp'
                    ? 'Sender name or $Cashtag on the payment (optional)'
                    : 'Name on the paying account (optional)';
            @endphp
            <form method="POST" action="{{ route('guest.orders.payment-reference', ['order' => $order->id, 'token' => request()->route('token')]) }}" class="eb-stack" style="gap: var(--space-3); margin-top: var(--space-4);">
                @csrf
                <x-form-field name="payment_reference" :label="$guestTrackRefLabel" :value="old('payment_reference', $order->payment_reference)"
                    :placeholder="$guestTrackRefPlaceholder" :required="true" :error="$errors->first('payment_reference')" />
                <x-form-field name="sender_name" :label="$guestTrackSenderLabel" :value="old('sender_name', $order->sender_name)"
                    :error="$errors->first('sender_name')" />
                <div><button type="submit" class="eb-btn eb-btn-secondary">{{ $status === 'payment_submitted' ? 'Update reference' : "I've sent the payment" }}</button></div>
            </form>
        @endif

        @if(!$void && $settled && $event && in_array($event->event_format, ['virtual', 'hybrid'], true) && filled($event->virtual_url))
            <div class="eb-card eb-mt-4" style="padding: var(--space-3); border: 1px solid var(--color-accent-border);" data-online-access>
                <div class="eb-cluster" style="justify-content: space-between; gap: var(--space-3); flex-wrap: wrap;">
                    <div>
                        <strong class="eb-text-label" style="display: block;">{{ $event->event_format === 'hybrid' ? 'Hybrid Livestream Access' : 'Online Event Access' }}</strong>
                        <span class="eb-help-text">Unlocked for your confirmed ticket.</span>
                    </div>
                    <a href="{{ $joinUrl }}" target="_blank" rel="noopener noreferrer" class="eb-btn eb-btn-primary eb-btn-sm">Join online event</a>
                </div>
                @if(filled($event->virtual_access_instructions))
                    <p class="eb-help-text" style="margin: var(--space-2) 0 0; white-space: pre-line;">{{ $event->virtual_access_instructions }}</p>
                @endif
            </div>
        @endif

        <div class="eb-cluster" style="gap: var(--space-3); margin-top: var(--space-5); flex-wrap: wrap;">
            <a href="{{ route('guest.orders.ticket', ['order' => $order->id, 'token' => request()->route('token')]) }}" class="eb-btn eb-btn-primary">
                {{ $settled && !$checkedIn ? 'View your ticket' : 'Order & ticket details' }}
            </a>
            @if($settled && !$checkedIn && \App\Support\OrderDocuments::passesArePrintable($order, $event))
                <a href="{{ route('guest.orders.print-passes', ['order' => $order->id, 'token' => request()->route('token'), 'format' => 'pdf']) }}" class="eb-btn eb-btn-secondary" download>
                    Download PDF passes
                </a>
            @endif
            <a href="{{ route('guest.orders.invoice', ['order' => $order->id, 'token' => request()->route('token')]) }}" class="eb-btn eb-btn-ghost">
                Tax invoice
            </a>
            <a href="{{ route('guest.orders.invoice', ['order' => $order->id, 'token' => request()->route('token'), 'format' => 'pdf']) }}" class="eb-btn eb-btn-ghost" download>
                Invoice PDF
            </a>
            @if($canCancel)
                <form method="POST" action="{{ route('guest.orders.cancel', ['order' => $order->id, 'token' => request()->route('token')]) }}"
                      data-confirm="Cancel this order? Reserved tickets and food go back on sale." data-confirm-destructive>
                    @csrf
                    <button type="submit" class="eb-btn eb-btn-ghost">Cancel order</button>
                </form>
            @endif
        </div>

        <p class="eb-help-text eb-mt-4">
            Bookmark this page or keep the email — this private link is the only way to see your order as a guest.
            <a href="{{ route('register') }}">Create a free account</a> with the same email to keep your orders in one place.
        </p>
    </section>
</div>
@endsection
