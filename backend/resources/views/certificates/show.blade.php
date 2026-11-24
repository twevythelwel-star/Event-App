@extends('layouts.app')

@section('title', 'Certificate of attendance — ' . $event->title)

@section('content')
<div class="eb-stack" style="gap: var(--space-4); max-width: 760px; margin: 0 auto;">
    <div class="eb-cluster" style="justify-content: space-between;">
        <a href="{{ route('tickets.collection') }}" class="eb-help-text" style="text-decoration: none;">← My tickets</a>
        <button type="button" class="eb-btn eb-btn-primary eb-btn-sm" data-csp-click="print">Print / save as PDF</button>
    </div>

    <section class="eb-panel" aria-label="Certificate of attendance" style="padding: clamp(24px, 6vw, 56px); text-align: center; border: 3px double var(--color-border, #cbd5e1);">
        <p class="eb-text-label" style="letter-spacing: 0.18em; text-transform: uppercase; color: var(--color-text-secondary); margin: 0 0 var(--space-3);">EventBite · Certificate of Attendance</p>
        <h1 style="font-size: clamp(22px, 4vw, 34px); margin: 0 0 var(--space-2);">This certifies that</h1>
        <p style="font-size: clamp(24px, 5vw, 40px); font-weight: 800; margin: 0 0 var(--space-4); color: var(--color-accent, #0f766e);">{{ $certificate->attendee_name }}</p>
        <p style="font-size: 15px; color: var(--color-text-secondary); margin: 0 0 var(--space-2);">attended</p>
        <h2 style="font-size: clamp(18px, 3vw, 26px); margin: 0 0 var(--space-2);">{{ $event->title }}</h2>
        @if($event->event_date_iso)
            <p style="color: var(--color-text-secondary); margin: 0 0 var(--space-4);">
                {{ \Illuminate\Support\Carbon::parse($event->event_date_iso)->format('l, F j, Y') }}
                @if($event->city) · {{ $event->city }}@endif
            </p>
        @endif
        <p style="font-size: 12px; color: var(--color-text-secondary); margin: var(--space-4) 0 0;">
            Verification code: <strong>{{ $certificate->code }}</strong> · Issued {{ $certificate->issued_at->format('M j, Y') }}
        </p>
        <p style="font-size: 11px; color: var(--color-text-secondary); margin: var(--space-2) 0 0;">
            Verify this certificate at <span>{{ $certificate->verifyUrl() }}</span>
        </p>
    </section>

    <p class="eb-help-text" style="text-align: center; margin: 0;">
        Certificates are issued for settled orders that were checked in at the gate, or for events that have ended.
    </p>
</div>
@endsection
