@extends('layouts.app')

@section('title', 'Certificate verification — EventBite')

@section('content')
<div class="eb-stack" style="gap: var(--space-4); max-width: 560px; margin: 0 auto;">
    <section class="eb-panel" style="padding: var(--space-6); text-align: center;">
        @if($certificate)
            <x-icon name="check" size="lg" />
            <h1 class="eb-text-page-title" style="margin: var(--space-3) 0 var(--space-2);">Verified certificate</h1>
            <p style="margin: 0 0 var(--space-4);">
                <strong>{{ $certificate->attendee_name }}</strong> attended
                <strong>{{ $certificate->event->title ?? 'an EventBite event' }}</strong>
                @if($certificate->event?->event_date_iso)
                    on {{ \Illuminate\Support\Carbon::parse($certificate->event->event_date_iso)->format('F j, Y') }}
                @endif.
            </p>
            <p class="eb-help-text eb-m-0">Code {{ $certificate->code }} · Issued {{ $certificate->issued_at->format('M j, Y') }}</p>
        @else
            <x-icon name="warning" size="lg" />
            <h1 class="eb-text-page-title" style="margin: var(--space-3) 0 var(--space-2);">Certificate not found</h1>
            <p class="eb-text-supporting eb-m-0">This verification code does not match any issued certificate. Check the code and try again.</p>
        @endif
    </section>
</div>
@endsection
