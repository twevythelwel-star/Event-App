@extends('layouts.app')

@section('title', 'Tax Invoice — ' . $order->order_number)
@section('page-title', 'Tax Invoice & Receipt')

@section('content')
@php
    $currency = $order->currency ?: 'USD';
    $money = fn (int $minor) => \App\Support\Money::formatMinor($minor, $currency);
    $tz = $event?->timezone ?: 'America/New_York';
    $organizer = $event?->organizer_id ? \App\Models\Organizer::withoutGlobalScopes()->find($event->organizer_id) : null;
    $settled = in_array($order->status, ['paid', 'partially_refunded', 'confirmed'], true);
    $invoiceNumber = 'INV-' . preg_replace('/^ORD-/', '', (string) $order->order_number);
    $visibleLines = $order->items->reject(fn ($i) => $i->line_type === \App\Models\OrderItem::COMPONENT)->values();
@endphp
<div class="eb-checkout iu-max-width-780px">
    <div class="eb-cluster iu-justify-content-space-between iu-margin-bottom-var-space-3 iu-flex-wrap-wrap" data-no-print>
        <a href="{{ $backUrl }}" class="eb-help-text iu-text-decoration-none">← Back to your ticket</a>
        <div class="eb-cluster iu-gap-var-space-2">
            <a href="{{ request()->fullUrlWithQuery(['format' => 'pdf']) }}" class="eb-btn eb-btn-primary eb-btn-sm" download>Download PDF invoice</a>
            <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-csp-click="print">Print</button>
        </div>
    </div>

    <article class="eb-card eb-checkout-body" aria-labelledby="invoice-heading">
        <header class="iu-display-flex iu-justify-content-space-between iu-gap-var-space-4 iu-flex-wrap-wrap iu-border-bottom-1px-solid-var-color-border iu-padding-bottom-var-space-4 iu-margin-bottom-var-space-4">
            <div>
                <span class="eb-text-label">{{ $settled ? 'Tax Invoice & Official Receipt' : 'Order Summary (Unsettled)' }}</span>
                <h1 id="invoice-heading" class="eb-text-page-title iu-margin-4px-0-0">{{ $invoiceNumber }}</h1>
                <p class="eb-help-text iu-margin-4px-0-0">
                    Order {{ $order->order_number }} · Issued {{ ($order->verified_at ?? $order->created_at)?->copy()->setTimezone($tz)->format('F j, Y g:i A T') }}
                </p>
            </div>
            <div class="iu-text-align-right">
                <strong>{{ $organizer?->name ?? ($event?->organizer_name ?: 'EventBite Organizer') }}</strong>
                @if($organizer?->business_location)
                    <div class="eb-help-text">{{ $organizer->business_location }}</div>
                @endif
                @if($event?->organizer_email)
                    <div class="eb-help-text">{{ $event->organizer_email }}</div>
                @endif
            </div>
        </header>

        <div class="eb-grid-2 iu-margin-bottom-var-space-4">
            <div>
                <span class="eb-text-label">Billed to</span>
                <div><strong>{{ $order->customer_name }}</strong></div>
                @if($order->email)<div class="eb-help-text">{{ $order->email }}</div>@endif
                @if($order->customer_phone)<div class="eb-help-text">{{ $order->customer_phone }}</div>@endif
            </div>
            <div>
                <span class="eb-text-label">Event</span>
                <div><strong>{{ $event?->title ?? 'Event' }}</strong></div>
                @if($event)
                    <div class="eb-help-text">{{ collect([\App\Services\ReceiptService::eventDate($event), \App\Services\ReceiptService::eventTime($event)])->filter()->implode(' · ') }}</div>
                    <div class="eb-help-text">{{ \App\Services\ReceiptService::venue($event) }}</div>
                @endif
            </div>
        </div>

        <table class="eb-table iu-width-100 iu-border-collapse-collapse iu-margin-bottom-var-space-4">
            <thead>
                <tr class="iu-border-bottom-1px-solid-var-color-border iu-text-align-left">
                    <th class="iu-padding-8px-4px">Description</th>
                    <th class="iu-padding-8px-4px iu-text-align-right">Qty</th>
                    <th class="iu-padding-8px-4px iu-text-align-right">Unit</th>
                    <th class="iu-padding-8px-4px iu-text-align-right">Line Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach($visibleLines as $line)
                    <tr class="iu-border-bottom-1px-solid-var-color-border">
                        <td class="iu-padding-10px-4px">
                            <strong>{{ $line->name }}</strong>
                            @if($line->special_instructions)
                                <div class="eb-help-text">{{ $line->special_instructions }}</div>
                            @endif
                        </td>
                        <td class="iu-padding-10px-4px iu-text-align-right">{{ (int) $line->quantity }}</td>
                        <td class="iu-padding-10px-4px iu-text-align-right">{{ $money((int) $line->unit_price_minor) }}</td>
                        <td class="iu-padding-10px-4px iu-text-align-right">{{ $money((int) $line->unit_price_minor * (int) $line->quantity) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="eb-stack iu-gap-6px iu-max-width-340px iu-margin-left-auto">
            <div class="eb-cluster iu-justify-content-space-between">
                <span class="eb-help-text">Subtotal</span>
                <span>{{ $money((int) $order->subtotal_minor) }}</span>
            </div>
            @foreach($order->charges as $charge)
                <div class="eb-cluster iu-justify-content-space-between">
                    <span class="eb-help-text">{{ $charge->label }} ({{ ucfirst((string) $charge->kind) }})</span>
                    <span>{{ $charge->kind === 'discount' ? '−' . $money(abs((int) $charge->amount_minor)) : $money((int) $charge->amount_minor) }}</span>
                </div>
            @endforeach
            <div class="eb-cluster iu-justify-content-space-between iu-border-top-1px-solid-var-color-border iu-padding-top-8px iu-margin-top-4px">
                <strong>Total ({{ $currency }})</strong>
                <strong class="eb-text-price">{{ $money((int) $order->total_minor) }}</strong>
            </div>
            <div class="eb-cluster iu-justify-content-space-between">
                <span class="eb-help-text">Amount Paid ({{ \App\Support\PaymentStatusPresenter::methodLabel($order->method) }})</span>
                <span>{{ $money((int) $order->amount_paid_minor) }}</span>
            </div>
            @if((int) $order->refunded_minor > 0)
                <div class="eb-cluster iu-justify-content-space-between">
                    <span class="eb-help-text">Refunded</span>
                    <span>{{ $money((int) $order->refunded_minor) }}</span>
                </div>
            @endif
        </div>

        <footer class="eb-help-text iu-border-top-1px-solid-var-color-border iu-margin-top-var-space-5 iu-padding-top-var-space-3">
            Status: <strong>{{ \App\Support\PaymentStatusPresenter::label($order->status) }}</strong>
            @if($order->payment_reference) · Reference: {{ $order->payment_reference }} @endif
            · Facilitated on EventBite on behalf of {{ $organizer?->name ?? ($event?->organizer_name ?: 'the event organizer') }}.
        </footer>
    </article>
</div>
@endsection
