@extends('layouts.app')

@section('title', 'Printable Passes — ' . $order->ticket_code)
@section('page-title', 'Printable Ticket Pack')

@section('content')
@php
    $tz = $event?->timezone ?: 'America/New_York';
    $revoked = $order->token_revoked_at !== null;
    $void = $revoked || in_array($order->status, ['refunded', 'cancelled', 'rejected', 'expired'], true);
    $settled = !$revoked && in_array($order->status, ['paid', 'partially_refunded', 'confirmed'], true);
    $keepsake = !$void && $event && \App\Support\TicketLifecycle::eventIsOver($event);
    $recipientOnly = (bool) ($isTicketRecipientOnly ?? false);
    $viewerId = auth()->id() !== null ? (int) auth()->id() : null;
    $printableTickets = \App\Support\OrderDocuments::printableTickets($order, $recipientOnly, $viewerId);
@endphp
<div class="eb-checkout" style="max-width: 720px;">
    <div class="eb-cluster" style="justify-content: space-between; margin-bottom: var(--space-3); flex-wrap: wrap;" data-no-print>
        <a href="{{ $backUrl }}" class="eb-help-text" style="text-decoration: none;">← Back to your ticket</a>
        @if($settled && !$keepsake && !$void)
            <div class="eb-cluster" style="gap: var(--space-2);">
                <a href="{{ request()->fullUrlWithQuery(['format' => 'pdf']) }}" class="eb-btn eb-btn-primary eb-btn-sm" download>Download PDF tickets</a>
                <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-csp-click="print">Print</button>
            </div>
        @endif
    </div>

    @if(!$settled || $void || $keepsake)
        <x-alert type="warning" title="Passes are not active for printing">
            Printable QR passes are available only while an order is settled and the event is still upcoming.
        </x-alert>
    @elseif($printableTickets->isNotEmpty())
        <div class="eb-stack" style="gap: var(--space-4);">
            @foreach($printableTickets as $idx => $qt)
                <article class="eb-card eb-checkout-body" style="{{ $idx < $printableTickets->count() - 1 ? 'break-after: page; page-break-after: always;' : '' }}" aria-label="Pass {{ $qt->serial }}">
                    <div class="eb-cluster" style="justify-content: space-between; flex-wrap: wrap; border-bottom: 1px solid var(--color-border); padding-bottom: var(--space-3); margin-bottom: var(--space-3);">
                        <div>
                            <span class="eb-text-label">Official Admission Pass · Ticket #{{ $qt->serial }} of {{ $order->tickets->count() }}</span>
                            <h2 class="eb-text-section-title" style="margin: 2px 0 0;">{{ $event?->title ?? 'Event Pass' }}</h2>
                        </div>
                        <span class="eb-text-ticket-code">{{ $order->ticket_code }}-{{ $qt->serial }}</span>
                    </div>
                    <div class="eb-grid-2" style="margin-bottom: var(--space-3);">
                        <div>
                            <span class="eb-text-label">When &amp; Where</span>
                            <div>{{ $event ? collect([\App\Services\ReceiptService::eventDate($event), \App\Services\ReceiptService::eventTime($event)])->filter()->implode(' · ') : '' }}</div>
                            <div class="eb-help-text">{{ $event ? \App\Services\ReceiptService::venue($event) : '' }}</div>
                        </div>
                        <div>
                            <span class="eb-text-label">Ticket Holder &amp; Type</span>
                            <div><strong>{{ $qt->holder_name ?: $order->customer_name }}</strong></div>
                            <div class="eb-help-text">{{ $qt->orderItem?->name ?? 'General Admission' }}@if($qt->venueSeat) · Seat {{ $qt->venueSeat->spokenName() }}@endif</div>
                        </div>
                    </div>
                    <div class="eb-ticket-qr-frame" style="margin: var(--space-3) auto; text-align: center;">
                        <div class="eb-ticket-qr-well" data-qr-type="admission" style="display: inline-block;">
                            {!! \App\Support\QrCode::svg((string) $qt->token_encrypted, 200, 'QR pass ' . $order->ticket_code . ' seat ' . $qt->serial) !!}
                        </div>
                    </div>
                    <p class="eb-help-text" style="text-align: center; margin: 0;">Order {{ $order->order_number }} · Admits 1 guest at the gate.</p>
                </article>
            @endforeach
        </div>
    @else
        <article class="eb-card eb-checkout-body">
            <h2 class="eb-text-section-title" style="margin: 0 0 var(--space-2);">{{ $event?->title ?? 'Event Pass' }}</h2>
            <p class="eb-help-text">{{ $order->customer_name }} · Order {{ $order->order_number }} · Code {{ $order->ticket_code }}</p>
            <div class="eb-ticket-qr-frame" style="margin: var(--space-3) auto; text-align: center;">
                <div class="eb-ticket-qr-well" data-qr-type="admission" style="display: inline-block;">
                    {!! \App\Support\QrCode::svg($order->secure_ticket_token, 220, 'QR pass ' . $order->ticket_code) !!}
                </div>
            </div>
        </article>
    @endif
</div>
@endsection
