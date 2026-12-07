@php
    $complianceService = app(\App\Services\Compliance\EventComplianceService::class);
    $complianceStatus = $e ? $complianceService->status($e) : null;
    $complianceAck = $complianceStatus['acknowledgement'] ?? null;
    $complianceStateCode = old('state_code', $e?->state_code);
    $complianceStateName = $complianceStateCode ? (collect($states ?? [])->firstWhere('code', $complianceStateCode)?->name ?? $complianceStateCode) : null;
@endphp
<x-studio-section section="event-compliance" title="Event Compliance" heading-id="event-compliance-heading" data-event-compliance aria-labelledby="event-compliance-heading"
                  subtitle="Confirm these for this event. They are separate from the policies you accepted when you registered: every new event needs them, and they are recorded for this event only.">

    @error('compliance')<x-alert type="error" title="Event Compliance">{{ $message }}</x-alert>@enderror
    @if($complianceStatus && $complianceStatus['state'] === 'current')
        <x-alert type="success" title="Confirmed for this event">
            Confirmed on {{ $complianceAck->accepted_at_utc->setTimezone($e->timezone ?: config('app.timezone'))->format('j M Y, g:i A') }}
            for {{ $complianceAck->jurisdictionLabel() }}. Changing the event's jurisdiction, food-service or alcohol-service arrangements will ask you to confirm them again.
        </x-alert>
    @elseif($complianceStatus && $complianceStatus['state'] === 'outdated')
        <x-alert type="warning" title="Confirm these again">
            The event's jurisdiction, food-service or alcohol-service arrangements changed after these were confirmed on
            {{ $complianceAck->accepted_at_utc->setTimezone($e->timezone ?: config('app.timezone'))->format('j M Y') }}. The event cannot be published until you confirm them for what it does now.
        </x-alert>
    @elseif($complianceStatus)
        <x-alert type="info" title="Not confirmed yet">
            @if($e->status === 'published')
                This event has no Event Compliance acknowledgement yet. Give its jurisdiction and confirm every declaration below.
            @else
                This event cannot be published until its jurisdiction is given and every declaration is confirmed.
            @endif
        </x-alert>
    @endif

    <fieldset class="eb-fieldset" style="margin-bottom: var(--space-4);">
        <legend class="eb-text-label">Applicable jurisdiction <span class="eb-label-required" aria-hidden="true">*</span></legend>
        <p class="eb-help-text" id="compliance-jurisdiction-help">Where the event's laws, permits and inspections come from. Give the county, the city or municipality, or both.</p>
        <p class="eb-help-text">Country: <strong>United States</strong> · State: <strong data-compliance-state>{{ $complianceStateName ?? 'choose it under When and where' }}</strong></p>
        <div class="eb-grid-2">
            <x-form-field name="compliance_jurisdiction_county" label="County" :value="old('compliance_jurisdiction_county', $e?->compliance_jurisdiction_county)"
                          placeholder="e.g. Miami-Dade County" maxlength="120" />
            <x-form-field name="compliance_jurisdiction_municipality" label="City or municipality" :value="old('compliance_jurisdiction_municipality', $e?->compliance_jurisdiction_municipality)"
                          placeholder="e.g. City of Miami" maxlength="120" />
        </div>
    </fieldset>

    @php
        $stateOptions = collect($states ?? [])->mapWithKeys(fn ($s) => [$s->code => $s->name])->all();
        $flagValue = fn (string $name) => old($name, $e?->{$name}) ? '1' : '0';
    @endphp
    <fieldset class="eb-fieldset" style="margin-bottom: var(--space-4);" data-arrangements>
        <legend class="eb-text-label">How food and alcohol are provided</legend>
        <p class="eb-help-text">These decide which requirements apply to this event, and where.</p>
        <div class="eb-grid-2">
            <x-form-field name="food_service_mode" type="select" label="Food at this event" :value="old('food_service_mode', $e?->food_service_mode)"
                          :options="\App\Models\Compliance\ComplianceEventRule::FOOD_MODES" placeholder="Choose one" />
            <x-form-field name="alcohol_service_mode" type="select" label="Alcohol at this event" :value="old('alcohol_service_mode', $e?->alcohol_service_mode)"
                          :options="\App\Models\Compliance\ComplianceEventRule::ALCOHOL_MODES" placeholder="Choose one" />
        </div>
        <div class="eb-stack" style="gap: var(--space-2); margin-top: var(--space-2);">
            @foreach(['uses_licensed_caterer' => 'A licensed caterer prepares or serves the food.', 'uses_licensed_alcohol_vendor' => 'A licensed alcohol vendor sells or serves the alcohol.',
                      'food_prepared_elsewhere' => 'Food is prepared somewhere other than the event location.', 'alcohol_served_elsewhere' => 'Alcohol is served somewhere other than the event address (for example a separate licensed area).'] as $flag => $text)
                <input type="hidden" name="{{ $flag }}" value="0">
                <label class="eb-choice-label"><input type="checkbox" class="eb-checkbox" name="{{ $flag }}" value="1" @checked($flagValue($flag) === '1') data-arrangement-toggle="{{ $flag }}"><span>{{ $text }}</span></label>
            @endforeach
        </div>
        @foreach(['food_prepared_elsewhere' => ['food_prep', 'Where the food is prepared'], 'alcohol_served_elsewhere' => ['alcohol_service', 'Where the alcohol is served']] as $flag => [$prefix, $title])
            <div class="eb-grid-3 eb-mt-2" data-arrangement-location="{{ $flag }}" @if($flagValue($flag) !== '1') hidden @endif>
                <x-form-field :name="$prefix . '_state_code'" type="select" :label="$title . ': state'" :value="old($prefix . '_state_code', $e?->{$prefix . '_state_code'})" :options="$stateOptions" placeholder="Same state" />
                <x-form-field :name="$prefix . '_county'" label="County" :value="old($prefix . '_county', $e?->{$prefix . '_county'})" maxlength="120" />
                <x-form-field :name="$prefix . '_city'" label="City or municipality" :value="old($prefix . '_city', $e?->{$prefix . '_city'})" maxlength="120" />
            </div>
        @endforeach
    </fieldset>

    <p class="eb-help-text" data-compliance-locked role="status">Give the state and the county or city above before confirming the declarations.</p>
    @foreach(\App\Services\Compliance\EventComplianceService::declarations() as $group)
        <fieldset class="eb-fieldset eb-mb-3">
            <legend class="eb-text-label">{{ $group['title'] }}</legend>
            <div class="eb-stack" style="gap: var(--space-2);">
                @foreach($group['items'] as $field => $statement)
                    <label class="eb-choice-label">
                        <input type="checkbox" class="eb-checkbox" name="{{ $field }}" value="1" data-compliance-declaration @checked(old($field))>
                        <span>{{ $statement }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endforeach
    <p class="eb-help-text">Every declaration is required. When you save, they are stored with the jurisdiction and the food and alcohol arrangements they cover.</p>
</x-studio-section>
