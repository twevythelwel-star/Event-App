@php
    // Legal, compliance and requirements stay collapsed by default: they open themselves
    // when a relevant field has a validation error or when editing a published event.
    $complianceFieldKeys = [
        'compliance_jurisdiction_county', 'compliance_jurisdiction_municipality',
        'food_service_mode', 'alcohol_service_mode', 'uses_licensed_caterer', 'uses_licensed_alcohol_vendor',
        'food_prepared_elsewhere', 'food_prep_state_code', 'food_prep_county', 'food_prep_city',
        'alcohol_served_elsewhere', 'alcohol_service_state_code', 'alcohol_service_county', 'alcohol_service_city',
        'serves_alcohol', 'alcohol_age_verification_required', 'food_permit_status', 'food_permit_number',
        'alcohol_permit_status', 'alcohol_permit_number', 'allergen_disclosure_confirmed', 'temperature_and_sanitation_confirmed',
    ];
    $complianceDeclKeys = collect(\App\Services\Compliance\EventComplianceService::declarations())->flatMap(fn ($group) => array_keys($group['items']))->all();
    $advancedOpen = $errors->has('compliance')
        || $errors->hasAny(array_merge($complianceFieldKeys, $complianceDeclKeys))
        || ($e && $e->status === 'published');
@endphp
<div class="iu-display-flex iu-justify-content-flex-end iu-margin-0-0-4rem">
    <button type="button" class="eb-advanced-toggle" data-advanced-toggle aria-expanded="{{ $advancedOpen ? 'true' : 'false' }}">
        <span class="eb-advanced-toggle-chevron" aria-hidden="true">▾</span>
        <span data-advanced-toggle-label>{{ $advancedOpen ? 'Hide advanced options' : 'Show advanced options' }}</span>
    </button>
</div>
<x-progressive-section id="studio-advanced-compliance"
                       title="Legal, compliance & requirements"
                       subtitle="Food safety, alcohol service, event compliance declarations and the jurisdiction checklist. Everything here must be confirmed before the event can be published."
                       summary="Confirm before publishing"
                       :open="$advancedOpen"
                       status="incomplete"
                       icon="§">

    @include('events.partials.form.food-alcohol-compliance')
    @include('events.partials.form.event-compliance')
    @include('events.partials.form.requirements')
    <script nonce="{{ $cspNonce ?? '' }}" src="@vasset('js/event-form-compliance.js')"></script>

</x-progressive-section>
