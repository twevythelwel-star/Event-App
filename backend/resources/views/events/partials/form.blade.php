{{--
    The event form, shared by Create and Edit. $event is null when creating.
    Each card of the form is its own partial under events/partials/form; they all see the variables set here.
    Ticket types are rows of ticket_tiers[n][...]; the controller turns them into the stored tier format.
--}}
@php
    $e = $event ?? null;
    $tz = $e?->timezone ?: config('events.market.default_timezone', 'America/New_York');
    $traditionCatalog = (array) ($traditions ?? config('traditions', []));
@endphp

@include('events.partials.form.overview')
@include('events.partials.form.identity')
@include('events.partials.form.location')
@include('events.partials.form.contact')
@include('events.partials.form.menu')
@include('events.partials.form.policy')
@include('events.partials.form.advanced-compliance')
@include('events.partials.form.tickets')
@include('events.partials.form.payments')
@include('events.partials.form.branding')

<script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/event-form.js')"></script>
