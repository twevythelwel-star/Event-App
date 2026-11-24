@extends('layouts.app')

@section('title', 'Contact EventBite')
@section('page-title', 'Contact')

@section('meta-description', 'Get help with EventBite — attendee support, hosting questions and event-day assistance.')

@push('canonical')
    <x-canonical :url="route('pages.contact')" />
@endpush



@section('content')
<div class="eb-page eb-contact">
    <section class="eb-about-hero">
        <x-brand-logo variant="primary" alt="EventBite" />
        <h1>Contact us</h1>
        <p class="eb-text-supporting">We're here to help — pick the channel that fits your question.</p>
    </section>

    <div class="eb-about-grid">
        <section>
            <h2>Attendee support</h2>
            <p>Questions about a ticket, order, refund or pickup? Sign in and open
            <strong>Account Settings → Support</strong> to send us a request — include your
            order number if you have one and we'll get back to you.</p>
            <p><a class="eb-btn eb-btn-secondary" href="{{ route('login') }}">Sign in for support</a></p>
        </section>
        <section>
            <h2>Hosting questions</h2>
            <p>Want to host an event or need help with the host dashboard? Start an application
            or reach out through your host account once approved.</p>
            <p><a class="eb-btn eb-btn-secondary" href="{{ route('host.apply') }}">Apply to host</a></p>
        </section>
        <section>
            <h2>Event-day emergencies</h2>
            <p>If you are at a live EventBite event and need urgent help, alert event staff —
            they have dedicated emergency and incident tools. For medical emergencies always
            call your local emergency number first.</p>
        </section>
    </div>
</div>
@endsection
