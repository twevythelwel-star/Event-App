@extends('layouts.app')

@section('title', 'Food — ' . $event->title)
@section('page-title', 'Add food')

@section('content')

<div class="eb-checkout">
    @include('checkout._event-header')
    @include('checkout._steps', ['current' => 'Food'])

    <form method="POST" action="{{ route('checkout.food.save', $event) }}" class="eb-checkout-body" id="food-form">
        @csrf
        @if($errors->any())<x-alert type="error">{{ $errors->first() }}</x-alert>@endif

        @include('checkout._food-builder')

        <div class="eb-checkout-bar">
            <a href="{{ route($backRoute ?? 'checkout.tickets', $event) }}" class="eb-btn eb-btn-secondary">{{ ($backRoute ?? 'checkout.tickets') === 'checkout.tickets' ? 'Back to tickets' : 'Back to event' }}</a>
            <button type="submit" class="eb-btn eb-btn-primary" data-track="checkout_step" data-step="food" data-csp-click="checkout.mark-busy">Continue to checkout</button>
        </div>
    </form>
</div>


@endsection
