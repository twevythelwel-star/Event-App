@extends('layouts.app')
@section('title', 'Refund requests — EventBite')
@section('page-title', 'Refund requests')

@section('content')
<div class="eb-checkout iu-max-width-860px iu-margin-0-auto">
    <section class="eb-card eb-checkout-body">
        <h2 class="eb-text-section-title iu-margin-0-0-var-space-2">Your refund requests</h2>
        <p class="eb-text-supporting iu-margin-0-0-var-space-4">Track the status of every refund you’ve asked for.</p>

        @forelse($requests as $rr)
            @php $o = $rr->order; @endphp
            <article class="eb-card iu-padding-var-space-4 iu-margin-bottom-var-space-3">
                <div class="iu-display-flex iu-justify-content-space-between iu-gap-12px iu-flex-wrap-wrap">
                    <div>
                        <strong>{{ \App\Support\Money::formatMinor((int) $rr->amount_minor, $rr->currency) }}</strong>
                        <span class="eb-text-supporting"> · Order {{ $o?->order_number }}</span>
                    </div>
                    <span class="eb-badge">{{ str_replace('_', ' ', $rr->status) }}</span>
                </div>
                <p class="eb-text-supporting iu-margin-6px-0-0">
                    {{ $o?->event?->title ?? 'Event' }} · {{ $rr->created_at?->diffForHumans() }}
                </p>
                <p class="iu-margin-6px-0-0">{{ $rr->reason }}</p>
                @if($rr->decision_reason)<p class="eb-help-text iu-margin-6px-0-0">Organizer: {{ $rr->decision_reason }}</p>@endif
                @if($rr->isOpen())
                    <form class="iu-margin-top-8px" method="POST" action="{{ route('refund-requests.cancel', $rr) }}">
                        @csrf
                        <button type="submit" class="eb-btn eb-btn-ghost eb-btn-sm">Withdraw request</button>
                    </form>
                @endif
                @if($o)<a href="{{ route('tickets.refund-request', $o) }}" class="eb-btn eb-btn-ghost eb-btn-sm iu-margin-top-8px iu-display-inline-block">View order</a>@endif
            </article>
        @empty
            <x-empty-state icon="receipt" title="No refund requests" description="When you request a refund for an order, it will show up here." />
        @endforelse

        <div class="eb-mt-4">{{ $requests->links() }}</div>
    </section>
</div>
@endsection
