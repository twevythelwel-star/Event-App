@extends('layouts.app')

@section('title', 'Pricing — EventBite')
@section('page-title', 'Pricing')

@section('meta-description', 'EventBite pricing: free for attendees, free to apply as a host, with a Business Suite for professional organizers.')

@push('canonical')
    <x-canonical :url="route('pages.pricing')" />
@endpush



@section('content')
<div class="eb-page eb-pricing">
    <section class="eb-about-hero">
        <x-brand-logo variant="primary" alt="EventBite" />
        <h1>Simple, honest pricing</h1>
        <p class="eb-text-supporting">Attendees always browse and buy for free. Hosts set their own ticket and food prices.</p>
    </section>

    <div class="eb-about-grid">
        <section>
            <h2>Attendees — free</h2>
            <p>Create an account, discover events, buy tickets and order food at the prices
            set by each host. You pay the listed price — no EventBite booking fee added at checkout.</p>
        </section>
        <section>
            <h2>Hosts — free to start</h2>
            <p>Applying to host is free. Hosts set their own ticket tiers, food prices and
            capacities, and keep full control of their event, staff and finances.</p>
        </section>
        <section>
            <h2>Business Suite — for professional organizers</h2>
            <p>Multi-event organizers can enable the Business Suite from the host dashboard for
            portfolio analytics, cross-event P&amp;L, audience intelligence, vendor and inventory
            tools in one place. Billing options are coming soon.</p>
        </section>
    </div>

    <p><a class="eb-btn eb-btn-primary" href="{{ route('register') }}">Get started free</a>
       <a class="eb-btn eb-btn-secondary" href="{{ route('host.apply') }}">Apply to host</a></p>
</div>
@endsection
