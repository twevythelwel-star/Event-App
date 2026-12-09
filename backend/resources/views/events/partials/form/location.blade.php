@php
    $local = fn ($instant) => $instant ? \Illuminate\Support\Carbon::parse($instant)->setTimezone($tz)->format('Y-m-d\TH:i') : '';
    $hhmm = fn ($value) => preg_match('/^\d{2}:\d{2}$/', (string) $value) ? $value : '';
    $countries = (array) config('events.market.allowed_countries', ['US']);
    $initialCountry = strtoupper(old('country_code', $e?->country_code ?? 'US'));
    $maps = app(\App\Services\Events\MapLocationService::class);
    $pinPreview = ($e?->location_verified_at && $e->latitude !== null) ? $maps->previewUrl((float) $e->latitude, (float) $e->longitude) : null;
@endphp
<x-studio-section section="location" title="When and where"
                  subtitle="All times are in the event's own time zone. An event can run past midnight or over several days.">

    <fieldset class="eb-fieldset">
        <legend class="eb-text-label">Schedule</legend>
        <div class="eb-grid-4">
            <x-form-field name="event_date_iso" type="date" label="Start date" :value="$e?->event_date_iso ? substr($e->event_date_iso, 0, 10) : ''" :required="true" />
            <x-form-field name="start_time" type="time" label="Start time" :value="$hhmm($e?->start_time)" />
            <x-form-field name="end_date_iso" type="date" label="End date" :value="$e?->end_date_iso ? substr($e->end_date_iso, 0, 10) : ''"
                          help="For events over several days. Leave empty if it ends the same night, even after midnight." />
            <x-form-field name="end_time" type="time" label="End time" :value="$hhmm($e?->end_time)" />
        </div>
        <div class="eb-grid-4">
            <x-form-field name="doors_open_time" type="time" label="Doors open" :value="$e?->doors_open_time" help="On the start date, at or before the start." />
            <x-form-field name="setup_time" type="time" label="Setup begins (optional)" :value="$e?->setup_time" help="For your team and vendors; not shown to guests." />
            <x-form-field name="timezone" type="select" label="Time zone" :value="$e?->timezone" placeholder="Work it out from the city and state"
                          tip="Every time on the event page is shown in this zone. It is worked out from the venue when left empty."
                          :options="collect($timezones)->mapWithKeys(fn ($zone) => [$zone => $zone])->all()" />
            <div></div>
        </div>
        <div class="eb-grid-3">
            <x-form-field name="ticket_sales_start_at" type="datetime-local" label="Ticket sales open" :value="$local($e?->ticket_sales_start_at)" help="Empty: on sale as soon as the event is published." />
            <x-form-field name="ticket_sales_end_at" type="datetime-local" label="Ticket sales close" :value="$local($e?->ticket_sales_end_at)" help="Empty: until the event ends." />
            <x-form-field name="early_bird_starts_at" type="datetime-local" label="Early-bird pricing starts" :value="$local($e?->early_bird_starts_at)" tip="Ticket types with an early-bird price charge it from this moment until early-bird pricing ends." help="Empty: when ticket sales open." />
            <x-form-field name="early_bird_ends_at" type="datetime-local" label="Early-bird pricing ends" :value="$local($e?->early_bird_ends_at)" help="Ticket types with an early-bird price charge it until then." />
        </div>
        <div class="eb-grid-2">
            <x-form-field name="date_str" label="Date as shown (optional)" :value="$e?->date_str" placeholder="Saturday, August 15, 2027" help="Written from the dates when left empty." />
            <x-form-field name="time_str" label="Time as shown (optional)" :value="$e?->time_str" placeholder="4:00 PM – 10:00 PM" help="Written from the times when left empty." />
        </div>
    </fieldset>

    <fieldset class="eb-fieldset">
        <legend class="eb-text-label">Venue &amp; format</legend>
        <div class="eb-grid-2">
            <x-form-field name="event_format" type="select" label="Event format" :value="$e?->event_format ?? 'in_person'"
                          :options="['in_person' => 'In-person venue', 'virtual' => 'Online / livestream only', 'hybrid' => 'Hybrid (in-person + online stream)']"
                          help="Online and hybrid events unlock the joining link exclusively on confirmed tickets." />
            <x-form-field name="virtual_url" type="url" label="Online stream / meeting URL (online &amp; hybrid)" :value="$e?->virtual_url"
                          placeholder="https://zoom.us/j/... or https://youtube.com/live/..."
                          help="Hidden on public pages — revealed only to confirmed ticket holders." />
        </div>
        <x-form-field name="virtual_access_instructions" type="textarea" label="Online joining instructions (optional)" :value="$e?->virtual_access_instructions" :rows="2"
                      placeholder="Passcode, waiting-room details, or when the stream opens." />
        <div class="eb-grid-2">
            <x-form-field name="venue_name" label="Venue name" :value="$e?->venue_name" :required="($e?->event_format ?? 'in_person') !== 'virtual'" />
            <x-form-field name="venue_type" type="select" label="Venue type" :value="$e?->venue_type" placeholder="Choose a type"
                          tip="Shown to guests on the event page and used in search filters." :options="\App\Models\Event::VENUE_TYPES" />
        </div>
        @if(count($countries) > 1)
            <x-form-field name="country_code" type="select" label="Country" :value="$e?->country_code ?? 'US'" :options="collect($countries)->mapWithKeys(fn ($c) => [$c => $c])->all()" />
        @else
            <input type="hidden" name="country_code" value="{{ $countries[0] ?? 'US' }}">
        @endif
        <div class="eb-grid-2">
            <x-form-field name="street_address" label="Street address" :value="$e?->street_address" :required="true" />
            <x-form-field name="venue_building_name" label="Building or room (optional)" :value="$e?->venue_building_name" />
        </div>
        <div class="eb-grid-3">
            <div class="eb-form-group">
                <label for="city" class="eb-label"><span>City or town</span> <span class="eb-label-required" aria-hidden="true">*</span></label>
                <input type="text" id="city" name="city" value="{{ old('city', $e?->city) }}" required maxlength="120" list="event-city-options"
                       class="eb-input @error('city') eb-input-error @enderror">
                <datalist id="event-city-options">@foreach($markets as $market)<option value="{{ $market->city }}"></option>@endforeach</datalist>
                @error('city')<div class="eb-field-error" role="alert"><span>{{ $message }}</span></div>@enderror
            </div>
            @if(count($countries) > 1)
                <div data-location-country-fields="US" @if($initialCountry !== 'US') hidden @endif>
                    <x-form-field name="state_code" id="us-state-code" type="select" label="State or territory" :value="old('state_code', $e?->state_code)" :required="true" :disabled="$initialCountry !== 'US'" placeholder="Choose a state"
                                  :options="$states->mapWithKeys(fn ($state) => [$state->code => $state->name . ' (' . $state->code . ')'])->all()" />
                    <x-form-field name="zip_code" id="us-zip-code" label="ZIP code" :value="old('zip_code', $e?->zip_code)" :required="true" :disabled="$initialCountry !== 'US'" placeholder="12345" />
                </div>
                <div data-location-country-fields="OTHER" @if($initialCountry === 'US') hidden @endif>
                    <x-form-field name="state_code" id="other-region" label="State / province / region" :value="old('state_code', $e?->state_code)" :disabled="$initialCountry === 'US'" />
                    <x-form-field name="zip_code" id="other-postal-code" label="Postal code" :value="old('zip_code', $e?->zip_code)" :disabled="$initialCountry === 'US'" />
                </div>
            @elseif(strtoupper(old('country_code', $e?->country_code ?? 'US')) === 'US')
                <x-form-field name="state_code" type="select" label="State or territory" :value="old('state_code', $e?->state_code)" :required="true" placeholder="Choose a state"
                              :options="$states->mapWithKeys(fn ($state) => [$state->code => $state->name . ' (' . $state->code . ')'])->all()" />
                <x-form-field name="zip_code" label="ZIP code" :value="old('zip_code', $e?->zip_code)" :required="true" placeholder="12345" />
            @else
                <x-form-field name="state_code" label="State / province / region" :value="old('state_code', $e?->state_code)" />
                <x-form-field name="zip_code" label="Postal code" :value="old('zip_code', $e?->zip_code)" />
            @endif
        </div>

        <div class="eb-map-confirm" data-map-lookup data-endpoint="{{ route('events.location-lookup') }}" data-enabled="{{ $maps->enabled() ? '1' : '0' }}">
            <input type="hidden" name="location_token" value="" data-location-token>
            <div class="eb-cluster">
                <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-map-find>Find this address on the map</button>
                <span class="eb-help-text" data-map-status role="status" aria-live="polite">
                    @if(!$maps->enabled()) Map lookup isn't set up for this site, so no map pin is shown. Check the address above carefully.
                    @elseif($pinPreview) This address is pinned on the map. Look it up again after changing the address.
                    @else Look the address up and choose the right place to show a map pin. @endif
                </span>
            </div>
            <ul class="eb-map-results" data-map-results hidden></ul>
            @if($pinPreview)
                <figure class="eb-map-preview" data-map-current>
                    <img src="{{ $pinPreview }}" alt="Map of {{ $e->venue_address }}" loading="lazy">
                    <figcaption class="eb-help-text">Pinned at the place found for “{{ $e->venue_address }}”.</figcaption>
                </figure>
                <label class="eb-choice-label"><input type="checkbox" class="eb-checkbox" name="clear_location_pin" value="1"> <span>Remove the map pin</span></label>
            @endif
            <figure class="eb-map-preview" data-map-chosen hidden><img src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7" alt="Map of the chosen place"><figcaption class="eb-help-text"></figcaption></figure>
        </div>

        <x-form-field name="venue_instructions" type="textarea" label="Getting in" :value="$e?->venue_instructions" :rows="2" placeholder="Entrance, check-in tent, what to bring" />
        <div class="eb-grid-2">
            <x-form-field name="parking_information" type="textarea" label="Parking" :value="$e?->parking_information" :rows="2" placeholder="Where to park, cost, rideshare drop-off" />
            <x-form-field name="accessibility_information" type="textarea" label="Accessibility" :value="$e?->accessibility_information" :rows="2" placeholder="Step-free access, seating, restrooms, quiet areas" />
        </div>
    </fieldset>
</x-studio-section>
