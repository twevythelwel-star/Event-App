<x-studio-section section="requirements" title="Requirements for this event" heading-id="requirements-heading" aria-labelledby="requirements-heading">
    <x-slot:subtitle>Identified from the event's location and the details above, and updated as you change them.
        @if($e)<a href="{{ route('events.requirements', $e->id) }}">Submit permits and licences for verification</a>@endif</x-slot:subtitle>
    <div data-requirements-preview data-preview-url="{{ route('events.requirements.preview') }}" data-event-id="{{ $e?->id }}" aria-live="polite">
        @if($e)
            @include('events.partials.requirements-checklist', [
                'checklist' => app(\App\Services\Compliance\EventRequirementChecklist::class)->build(\App\Services\Compliance\EventRequirementChecklist::factsFromEvent($e), $e),
                'event' => $e, 'interactive' => false,
            ])
        @else
            <p class="eb-help-text">Choose the event's state and city to see its requirements.</p>
        @endif
    </div>
</x-studio-section>
