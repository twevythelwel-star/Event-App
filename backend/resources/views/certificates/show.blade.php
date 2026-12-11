@extends('layouts.app')

@section('title', 'Certificate of attendance — ' . $event->title)

@section('content')
<div class="eb-stack iu-gap-var-space-4 iu-max-width-760px iu-margin-0-auto">
    <div class="eb-cluster iu-justify-content-space-between">
        <a href="{{ route('tickets.collection') }}" class="eb-help-text iu-text-decoration-none">← My tickets</a>
        <button type="button" class="eb-btn eb-btn-primary eb-btn-sm" data-csp-click="print">Print / save as PDF</button>
    </div>

    <section class="eb-panel iu-padding-clamp-24px-6vw-56px iu-text-align-center iu-border-3px-double-var-color-border-cbd5e1" aria-label="Certificate of attendance">
        <p class="eb-text-label iu-letter-spacing-0-18em iu-text-transform-uppercase iu-color-var-color-text-secondary iu-margin-0-0-var-space-3">EventBite · Certificate of Attendance</p>
        <h1 class="iu-font-size-clamp-22px-4vw-34px iu-margin-0-0-var-space-2">This certifies that</h1>
        <p class="iu-font-size-clamp-24px-5vw-40px iu-font-weight-800 iu-margin-0-0-var-space-4 iu-color-var-color-accent-0f766e">{{ $certificate->attendee_name }}</p>
        <p class="iu-font-size-15px iu-color-var-color-text-secondary iu-margin-0-0-var-space-2">attended</p>
        <h2 class="iu-font-size-clamp-18px-3vw-26px iu-margin-0-0-var-space-2">{{ $event->title }}</h2>
        @if($event->event_date_iso)
            <p class="iu-color-var-color-text-secondary iu-margin-0-0-var-space-4">
                {{ \Illuminate\Support\Carbon::parse($event->event_date_iso)->format('l, F j, Y') }}
                @if($event->city) · {{ $event->city }}@endif
            </p>
        @endif
        <p class="iu-font-size-12px iu-color-var-color-text-secondary iu-margin-var-space-4-0-0">
            Verification code: <strong>{{ $certificate->code }}</strong> · Issued {{ $certificate->issued_at->format('M j, Y') }}
        </p>
        <p class="iu-font-size-11px iu-color-var-color-text-secondary iu-margin-var-space-2-0-0">
            Verify this certificate at <span>{{ $certificate->verifyUrl() }}</span>
        </p>
    </section>

    <p class="eb-help-text iu-text-align-center iu-margin-0">
        Certificates are issued for settled orders that were checked in at the gate, or for events that have ended.
    </p>
</div>
@endsection
