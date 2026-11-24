@extends('layouts.app')

@section('title', 'Services — EventBite')
@section('page-title', 'Services')

@section('meta-description', 'Everything EventBite offers: ticketing, food ordering, QR check-in, live event feeds, analytics, safety tools and more.')

@push('canonical')
    <x-canonical :url="route('pages.services')" />
@endpush



@section('content')
<div class="eb-page eb-services">
    <section class="eb-about-hero">
        <x-brand-logo variant="primary" alt="EventBite" />
        <h1>One platform for the whole event</h1>
        <p class="eb-text-supporting">From discovery to event day, EventBite covers the full attendee and organizer journey.</p>
    </section>

    <div class="eb-about-grid">
        <section>
            <h2>Ticketing</h2>
            <p>Tiers, capacities, waitlists, secure transfers and QR admission with atomic,
            duplicate-safe check-in — online and offline with reconciliation.</p>
        </section>
        <section>
            <h2>Food ordering</h2>
            <p>Menus with customizations, ingredient-level inventory, demand forecasting,
            pickup windows and QR redemption at the counter.</p>
        </section>
        <section>
            <h2>Event-day operations</h2>
            <p>Staff terminals for scanning, fulfillment and incidents; cash reconciliation;
            live feeds for schedule changes, offers and emergency announcements.</p>
        </section>
        <section>
            <h2>Business tools</h2>
            <p>Budgets, expenses, P&amp;L, vendor management, audience analytics, insights and
            certificates — with an audit trail on every sensitive action.</p>
        </section>
        <section>
            <h2>Attendee wallet</h2>
            <p>Tickets, food orders, receipts, rewards, passes and certificates collected in
            one place, with Apple and Google wallet support.</p>
        </section>
        <section>
            <h2>Safety &amp; communications</h2>
            <p>Emergency plans and announcements, incident and lost-and-found logs, capacity
            monitoring, and host-to-attendee messaging by email and SMS.</p>
        </section>
    </div>

    <p><a class="eb-btn eb-btn-primary" href="{{ route('events.index') }}">Browse events</a>
       <a class="eb-btn eb-btn-secondary" href="{{ route('host.apply') }}">Host an event</a></p>
</div>
@endsection
