@extends('layouts.app')
@section('title', 'Request a refund — EventBite')
@section('page-title', 'Request a refund')

@section('content')
<div class="eb-checkout" style="max-width: 720px; margin: 0 auto;">
    <x-alert type="info" title="Refund requests">
        Refunds are reviewed by the event organizer. Once approved, the refund is returned through the
        same payment method where possible and you’ll get a confirmation.
    </x-alert>

    <section class="eb-card eb-checkout-body" aria-labelledby="refund-heading">
        <h2 id="refund-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-2);">
            Order {{ $order->order_number }} — {{ $event?->title ?? 'Event' }}
        </h2>
        <p class="eb-text-supporting" style="margin: 0 0 var(--space-4);">
            Paid: {{ \App\Support\Money::formatMinor((int) $order->amount_paid_minor, $order->currency) }}
            · Already refunded: {{ \App\Support\Money::formatMinor((int) ($order->refunded_minor ?? 0), $order->currency) }}
            · Refundable now: {{ \App\Support\Money::formatMinor($refundableMinor, $order->currency) }}
        </p>

        @if($ineligibility)
            <x-alert type="warning" title="Not eligible">{{ $ineligibility }}</x-alert>
        @else
            <form method="POST" action="{{ $refundStoreAction ?? route('tickets.refund-request.store', $order) }}" class="eb-stack" style="gap: var(--space-4);">
                @csrf
                <div class="eb-field">
                    <label class="eb-label" for="amount_minor">Refund amount (minor units, optional)</label>
                    <input id="amount_minor" name="amount_minor" type="number" min="1" max="{{ $refundableMinor }}"
                           placeholder="Leave blank for the full refundable amount" class="eb-input">
                    <p class="eb-help-text">Leave blank to request the full {{ \App\Support\Money::formatMinor($refundableMinor, $order->currency) }}.</p>
                    @error('amount_minor')<p class="eb-field-error">{{ $message }}</p>@enderror
                </div>
                <div class="eb-field">
                    <label class="eb-label" for="reason">Reason</label>
                    <textarea id="reason" name="reason" rows="4" required maxlength="1000" class="eb-input"
                              placeholder="Tell the organizer why you're requesting this refund">{{ old('reason') }}</textarea>
                    @error('reason')<p class="eb-field-error">{{ $message }}</p>@enderror
                    @error('refund')<p class="eb-field-error">{{ $message }}</p>@enderror
                </div>
                <div class="eb-cluster" style="gap: var(--space-3);">
                    <button type="submit" class="eb-btn eb-btn-primary">Send refund request</button>
                    <a href="{{ $backUrl ?? route('tickets.show', $order) }}" class="eb-btn eb-btn-ghost">Back to ticket</a>
                </div>
            </form>
        @endif
    </section>

    @if(count($requests))
        <section class="eb-card eb-checkout-body" aria-labelledby="history-heading" style="margin-top: var(--space-5);">
            <h2 id="history-heading" class="eb-text-section-title" style="margin: 0 0 var(--space-3);">Your requests</h2>
            <ul class="eb-stack" style="gap: var(--space-3); list-style: none; padding: 0; margin: 0;">
                @foreach($requests as $rr)
                    <li class="eb-card" style="padding: var(--space-3) var(--space-4);">
                        <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                            <strong>{{ \App\Support\Money::formatMinor((int) $rr->amount_minor, $rr->currency) }}</strong>
                            <span class="eb-badge">{{ str_replace('_', ' ', $rr->status) }}</span>
                        </div>
                        <p class="eb-text-supporting" style="margin: 6px 0 0;">{{ $rr->reason }}</p>
                        @if($rr->decision_reason)<p class="eb-help-text" style="margin: 6px 0 0;">Organizer: {{ $rr->decision_reason }}</p>@endif
                        @if($rr->isOpen() && ! isset($guestToken))
                            <form method="POST" action="{{ route('refund-requests.cancel', $rr) }}" style="margin-top: 8px;">
                                @csrf
                                <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Withdraw request</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
@endsection
