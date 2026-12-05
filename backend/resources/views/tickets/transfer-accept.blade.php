@extends('layouts.app')

@section('title', 'Accept tickets — EventBite')
@section('page-title', 'Accept tickets')

@section('content')
<div class="eb-checkout">
    @if(session('ticket_qr'))
        {{-- A single ticket was just transferred: its fresh QR is shown once here. --}}
        <section class="eb-card eb-checkout-body" aria-labelledby="accepted-heading">
            <h1 id="accepted-heading" class="eb-text-page-title" style="margin: 0 0 var(--space-2);">Your ticket is ready</h1>
            <p class="eb-text-supporting" style="margin: 0 0 var(--space-3);">
                Ticket #{{ session('ticket_serial') }} is yours. Screenshot or print this QR code — it is the only copy and it works once at the gate.
            </p>
            <div class="eb-ticket-qr-frame" style="max-width: 280px; margin: 0 auto;">
                <div class="eb-ticket-qr-well">
                    {!! \App\Support\QrCode::svg(session('ticket_qr'), 220, 'QR code for transferred ticket ' . session('ticket_serial')) !!}
                </div>
            </div>
        </section>
    @elseif(!$transfer || !$transfer->isOpen())
        <x-alert type="error" title="This transfer link can't be used">It has expired, was cancelled, or the tickets were already accepted. Ask the sender for a new link.</x-alert>
    @elseif(!$emailMatches)
        <x-alert type="warning" title="Sign in with the right account">These tickets were sent to {{ $transfer->to_email }}. You are signed in as {{ auth()->user()->email }}. Sign out and sign in with that email to accept them.</x-alert>
    @else
        <section class="eb-card eb-checkout-body" aria-labelledby="accept-heading">
            <h1 id="accept-heading" class="eb-text-page-title" style="margin: 0 0 var(--space-2);">Tickets for you</h1>
            <p class="eb-text-supporting" style="margin: 0 0 var(--space-3);">
                {{ $transfer->isTicketScoped() ? '1 ticket' : ($order?->items->whereNotNull('ticket_tier_id')->sum('quantity') . ' ' . \Illuminate\Support\Str::plural('ticket', $order?->items->whereNotNull('ticket_tier_id')->sum('quantity'))) }}
                for <strong>{{ \App\Models\Event::withoutGlobalScopes()->find($order?->event_id)?->title }}</strong>. Once you accept, they are yours, with a new QR code.</p>
            @if($transfer->message)
                <blockquote style="border-left: 3px solid var(--color-accent); margin: 0 0 var(--space-3); padding: var(--space-2) var(--space-3); font-style: italic;">“{{ $transfer->message }}”</blockquote>
            @endif
            <form method="POST" action="{{ route('tickets.transfer.confirm', $token) }}">
                @csrf
                <button type="submit" class="eb-btn eb-btn-primary" data-prevent-double-submit="true">Accept the tickets</button>
            </form>
        </section>
    @endif
</div>
@endsection
