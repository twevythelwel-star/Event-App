@extends('layouts.app')

@section('title', 'About EventBite')
@section('page-title', 'About EventBite')

@section('meta-description', 'EventBite is a platform for discovering events, buying tickets and ordering food in one place.')

@push('canonical')
    <x-canonical :url="route('pages.about')" />
@endpush



@section('content')
<div class="eb-page eb-about">
    <section class="eb-about-hero">
        <x-brand-logo variant="primary" alt="EventBite" />
        <h1>Events, tickets &amp; food — in one place</h1>
        <p class="eb-text-supporting">
            EventBite helps people discover what's happening in their city and gives organizers
            the tools to sell tickets, take food pre-orders and run the event day — all from one platform.
        </p>
    </section>

    <div class="eb-about-grid">
        <section>
            <h2>For attendees</h2>
            <p>Find events near you, buy tickets securely, order food ahead of time, and keep
            everything — tickets, orders, receipts and rewards — in your EventBite wallet.
            QR check-in at the gate and QR pickup for food keep event day simple.</p>
        </section>
        <section>
            <h2>For organizers</h2>
            <p>Hosts get ticketing with real inventory controls, food menus with kitchen
            forecasting, QR staff check-in terminals, live event feeds, emergency tools,
            audience analytics and financial reporting — with every sensitive action audited.</p>
        </section>
        <section>
            <h2>For staff &amp; vendors</h2>
            <p>Event-day staff get role-scoped terminals for admission scanning, food fulfillment
            and incident reporting. Vendors apply for booths, sign contracts and track their
            sales through the partners studio.</p>
        </section>
    </div>

    <p><a class="eb-btn eb-btn-primary" href="{{ route('register') }}">Create free account</a>
       <a class="eb-btn eb-btn-secondary" href="{{ route('host.apply') }}">Apply to host</a></p>
</div>
@endsection
