@extends('layouts.app')

@section('title', 'Create your event — simple setup — EventBite')
@section('page-title', 'Simple event setup')

@php
    $e = $draft ?? null;
    $prefill = (array) ($templates[$template]['fields'] ?? []);
    $val = function (string $name, $fallback = '') use ($prefill, $e) {
        $old = old($name);
        if ($old !== null) { return $old; }
        if (array_key_exists($name, $prefill)) { return $prefill[$name]; }
        return $fallback;
    };
    $tz = $e?->timezone ?: config('events.market.default_timezone', 'America/New_York');
    $hhmm = fn ($value) => preg_match('/^\d{2}:\d{2}$/', (string) $value) ? $value : '';
    $countries = (array) config('events.market.allowed_countries', ['US']);
    $initialCountry = strtoupper(old('country_code', $e?->country_code ?? 'US'));
    // Draft ticket types become wizard rows (the advanced fields stay in the full studio).
    $wizardTierRows = old('ticket_tiers');
    if (!is_array($wizardTierRows)) {
        $wizardTierRows = collect(is_array($e?->ticket_tiers) ? $e->ticket_tiers : [])->filter(fn ($t) => is_array($t))->map(fn ($t) => [
        'name' => $t['name'] ?? '',
        'description' => $t['description'] ?? '',
        'price' => (\App\Services\Checkout\TicketTierCatalog::priceMinorFor($t, 'USD') ?? 0) / 100,
        'price_jmd' => (\App\Services\Checkout\TicketTierCatalog::priceMinorFor($t, 'JMD') ?? 0) / 100,
        'available_stock' => $t['availableStock'] ?? $t['available_stock'] ?? '',
        'max_per_customer' => $t['maxPerCustomer'] ?? $t['max_per_customer'] ?? 1,
    ])->values()->all();
    }
    if ($wizardTierRows === [] && isset($prefill['ticket_tiers.0.name'])) {
        $wizardTierRows = [[
            'name' => $prefill['ticket_tiers.0.name'] ?? '',
            'description' => $prefill['ticket_tiers.0.description'] ?? '',
            'price' => $prefill['ticket_tiers.0.price'] ?? '',
            'price_jmd' => '',
            'available_stock' => $prefill['ticket_tiers.0.available_stock'] ?? '',
            'max_per_customer' => $prefill['ticket_tiers.0.max_per_customer'] ?? 1,
        ]];
    }
    if ($wizardTierRows === []) {
        // Always start with one row so first-time hosts see what a ticket type needs.
        $wizardTierRows = [['name' => '', 'description' => '', 'price' => '', 'price_jmd' => '', 'available_stock' => '', 'max_per_customer' => 1]];
    }
    $wizardTemplate = old('wizard_template', $template);
    // Next free ticket_tiers index: old() keeps the submitted keys, which may skip numbers.
    $tierNextIndex = collect($wizardTierRows)->keys()->map(fn ($k) => is_numeric($k) ? (int) $k + 1 : 1)->max() ?? 1;
@endphp

@section('content')
<div class="eb-wizard" id="event-wizard">
    <x-page-header title="Create your event"
                   badge="Simple setup"
                   description="Six short steps, about five minutes. You can save a draft at any point and finish the advanced details later in the full studio.">
        <x-slot:actions>
            <div class="eb-cluster" style="gap: var(--space-2);">
                <x-button variant="secondary" size="sm" :href="route('host.dashboard')">Host dashboard</x-button>
                <x-button variant="ghost" size="sm" :href="route('events.create')">Prefer the full studio?</x-button>
            </div>
        </x-slot:actions>
    </x-page-header>

    @if($firstVisit ?? false)
        <div class="eb-onboarding-card" role="note">
            <h2>Welcome — let's get your first event live</h2>
            <p>Pick a starting template below (or start blank), then work through the six steps. Everything you enter here can be refined later; nothing is public until you publish. Stuck? The <a href="{{ route('host.compliance') }}">compliance checklist</a> and the <a href="{{ route('host.dashboard') }}">host dashboard</a> have guides for every step.</p>
        </div>
    @endif

    @if($errors->any())
        <x-alert type="error" title="Let's fix a few details">
            {{ $errors->count() }} {{ \Illuminate\Support\Str::plural('field needs', $errors->count()) }} attention: {{ $errors->first() }}
            The step containing it opens automatically when you continue.
        </x-alert>
    @endif

    {{-- Starter templates: links work without JavaScript (?template= prefills server-side);
         with JavaScript the click is intercepted and fields are filled in place. --}}
    <div>
        <p class="eb-text-label" style="margin: 0 0 .5rem;">Start from a template <span class="eb-help-text">(optional — every field stays editable)</span></p>
        <div class="eb-wizard-templates" role="group" aria-label="Event templates">
            @foreach($templates as $key => $templateDef)
                <a href="{{ route('events.create.wizard', array_filter(['template' => $key, 'draft' => $e?->id])) }}"
                   class="eb-wizard-template" data-wizard-template="{{ $key }}"
                   @if($wizardTemplate === $key) aria-pressed="true" @else aria-pressed="false" @endif>
                    <strong>{{ $templateDef['label'] }}</strong>
                    <span>{{ $templateDef['blurb'] }}</span>
                </a>
            @endforeach
        </div>
    </div>

    <ol class="eb-wizard-steps" aria-label="Setup steps">
        @foreach($steps as $step)
            <li>
                <button type="button" class="eb-wizard-step-dot" data-goto-step="{{ $step['number'] }}"
                        aria-label="Step {{ $step['number'] }}: {{ $step['title'] }}">
                    <span class="eb-wizard-step-num" aria-hidden="true">{{ $step['number'] }}</span>
                    <span>{{ $step['title'] }}</span>
                </button>
            </li>
        @endforeach
    </ol>
    <div class="eb-wizard-progressbar" role="progressbar" aria-valuemin="0" aria-valuemax="{{ count($steps) }}"
         aria-valuenow="1" aria-valuetext="Step 1 of {{ count($steps) }}: {{ $steps[0]['title'] }}"
         aria-label="Event setup progress" data-wizard-progress>
        <span data-wizard-progress-fill></span>
    </div>

    <form action="{{ route('events.store') }}" method="POST" enctype="multipart/form-data" id="event-wizard-form" novalidate>
        @csrf
        <input type="hidden" name="status" id="wizard-submit-status" value="draft">
        <input type="hidden" name="creation_key" value="{{ old('creation_key', (string) \Illuminate\Support\Str::uuid()) }}">
        <input type="hidden" name="wizard_template" value="{{ $wizardTemplate }}">

        {{-- Step 1: basics --}}
        <section class="eb-wizard-panel eb-wizard-step" data-wizard-step="1" data-step-key="basics" role="group"
                 aria-label="Step 1 of {{ count($steps) }}: The basics"
                 data-step-fields="title,category">
            <span class="eb-kicker">STEP 1 OF {{ count($steps) }}</span>
            <h2 class="eb-wizard-step-title">The basics</h2>
            <p class="eb-wizard-step-desc">{{ $steps[0]['description'] }}</p>
            <div class="eb-grid-2">
                <x-form-field name="title" label="Event name" :value="$val('title', $e?->title)" :required="true" placeholder="e.g. Summer Food and Music Festival" />
                <x-form-field name="tagline" label="Tagline" :value="$val('tagline', $e?->tagline)" placeholder="One line about the event" />
            </div>
            <div class="eb-grid-2">
                <x-form-field name="category" label="Event category" :value="$val('category', $e?->category)" type="select" :required="true"
                              :options="['Community'=>'Community','Food'=>'Food & drink','Music'=>'Music','Culture'=>'Arts & culture','Sports'=>'Sports','Fundraiser'=>'Fundraiser','Market'=>'Market','Workshop'=>'Workshop','Other'=>'Other']" placeholder="Choose a category" />
                @php $photoSubject = old('photo_subject', $e?->photo_subject); @endphp
                <div class="eb-field">
                    <label class="eb-label" for="eb-field-photo-subject">What kind of event is this? <span class="eb-help-text">(optional)</span><x-tooltip text="Picks an illustrative photo for guests until you upload your own flyer." /></label>
                    <select id="eb-field-photo-subject" name="photo_subject" class="eb-input">
                        <option value="">Not specified</option>
                        @foreach(\App\Services\PhotoLibrary::subjectOptions() as $group => $options)
                            <optgroup label="{{ $group }}">@foreach($options as $value => $label)<option value="{{ $value }}" @selected($photoSubject === $value)>{{ $label }}</option>@endforeach</optgroup>
                        @endforeach
                    </select>
                </div>
            </div>
            <x-form-field name="description" type="textarea" label="Description" :rows="5" :value="$val('description', $e?->description)"
                          placeholder="What happens, who it is for, what guests should know." />
            <div class="eb-wizard-nav">
                <span class="eb-wizard-status" data-step-status role="status" aria-live="polite"></span>
                <button type="button" class="eb-btn eb-btn-primary" data-wizard-next>Continue →</button>
            </div>
        </section>

        {{-- Step 2: when & where --}}
        <section class="eb-wizard-panel eb-wizard-step" data-wizard-step="2" data-step-key="when-where" role="group"
                 aria-label="Step 2 of {{ count($steps) }}: When and where"
                 data-step-fields="event_date_iso,venue_name,street_address,city,state_code,zip_code">
            <span class="eb-kicker">STEP 2 OF {{ count($steps) }}</span>
            <h2 class="eb-wizard-step-title">When &amp; where</h2>
            <p class="eb-wizard-step-desc">{{ $steps[1]['description'] }} All times are in the event's own time zone.</p>
            <fieldset class="eb-fieldset">
                <legend class="eb-text-label">Schedule</legend>
                <div class="eb-grid-4">
                    <x-form-field name="event_date_iso" type="date" label="Start date" :value="$e?->event_date_iso ? substr($e->event_date_iso, 0, 10) : ''" :required="true" />
                    <x-form-field name="start_time" type="time" label="Start time" :value="$hhmm($e?->start_time)" />
                    <x-form-field name="end_date_iso" type="date" label="End date (optional)" :value="$e?->end_date_iso ? substr($e->end_date_iso, 0, 10) : ''" help="For events over several days or past midnight." />
                    <x-form-field name="end_time" type="time" label="End time" :value="$hhmm($e?->end_time)" />
                </div>
                <div class="eb-grid-2">
                    <x-form-field name="timezone" type="select" label="Time zone" :value="$e?->timezone"
                                  tip="Every time on the event page is shown in this zone. It is worked out from the venue when left empty."
                                  placeholder="Work it out from the city and state"
                                  :options="collect($timezones)->mapWithKeys(fn ($zone) => [$zone => $zone])->all()" />
                    <x-form-field name="venue_type" type="select" label="Venue type (optional)" :value="$e?->venue_type" placeholder="Choose a type"
                                  :options="\App\Models\Event::VENUE_TYPES" />
                </div>
            </fieldset>
            <fieldset class="eb-fieldset">
                <legend class="eb-text-label">Venue</legend>
                <div class="eb-grid-2">
                    <x-form-field name="venue_name" label="Venue name" :value="$val('venue_name', $e?->venue_name)" :required="true" />
                    <x-form-field name="venue_building_name" label="Building or room (optional)" :value="$e?->venue_building_name" />
                </div>
                @if(count($countries) > 1)
                    <x-form-field name="country_code" type="select" label="Country" :value="$e?->country_code ?? 'US'" :options="collect($countries)->mapWithKeys(fn ($c) => [$c => $c])->all()" />
                @else
                    <input type="hidden" name="country_code" value="{{ $countries[0] ?? 'US' }}">
                @endif
                <x-form-field name="street_address" label="Street address" :value="$val('street_address', $e?->street_address)" :required="true" />
                <div class="eb-grid-3">
                    <div class="eb-form-group">
                        <label for="city" class="eb-label"><span>City or town</span> <span class="eb-label-required" aria-hidden="true">*</span></label>
                        <input type="text" id="city" name="city" value="{{ $val('city', $e?->city) }}" required maxlength="120" list="event-city-options" class="eb-input @error('city') eb-input-error @enderror">
                        <datalist id="event-city-options">@foreach($markets as $market)<option value="{{ $market->city }}"></option>@endforeach</datalist>
                        @error('city')<div class="eb-field-error" role="alert"><span>{{ $message }}</span></div>@enderror
                    </div>
                    @if(($countries[0] ?? 'US') === 'US' || $initialCountry === 'US')
                        <x-form-field name="state_code" type="select" label="State" :value="old('state_code', $e?->state_code)" :required="true" placeholder="Choose a state"
                                      :options="$states->mapWithKeys(fn ($state) => [$state->code => $state->name . ' (' . $state->code . ')'])->all()" />
                        <x-form-field name="zip_code" label="ZIP code" :value="old('zip_code', $e?->zip_code)" :required="true" placeholder="12345" />
                    @else
                        <x-form-field name="state_code" label="State / province / region" :value="old('state_code', $e?->state_code)" />
                        <x-form-field name="zip_code" label="Postal code" :value="old('zip_code', $e?->zip_code)" />
                    @endif
                </div>
            </fieldset>
            <div class="eb-wizard-nav">
                <span class="eb-wizard-status" data-step-status role="status" aria-live="polite"></span>
                <div class="eb-cluster">
                    <button type="button" class="eb-btn eb-btn-ghost" data-wizard-back>← Back</button>
                    <button type="button" class="eb-btn eb-btn-primary" data-wizard-next>Continue →</button>
                </div>
            </div>
        </section>

        {{-- Step 3: contact --}}
        <section class="eb-wizard-panel eb-wizard-step" data-wizard-step="3" data-step-key="contact" role="group"
                 aria-label="Step 3 of {{ count($steps) }}: How guests reach you"
                 data-step-fields="organizer_name,organizer_phone">
            <span class="eb-kicker">STEP 3 OF {{ count($steps) }}</span>
            <h2 class="eb-wizard-step-title">How guests reach you</h2>
            <p class="eb-wizard-step-desc">{{ $steps[2]['description'] }}</p>
            <div class="eb-grid-2">
                <x-form-field name="organizer_name" label="Host or organization name" :value="$val('organizer_name', $e?->organizer_name ?? auth()->user()?->name)" :required="true" />
                <x-form-field name="organizer_phone" type="tel" label="Phone" :value="$val('organizer_phone', $e?->organizer_phone ?? auth()->user()?->phone)" :required="true" />
                <x-form-field name="organizer_whatsapp" type="tel" label="WhatsApp (optional)" :value="$e?->organizer_whatsapp" />
                <x-form-field name="organizer_email" type="email" label="Support email (optional)" :value="$val('organizer_email', $e?->organizer_email ?? auth()->user()?->email)" />
            </div>
            <div class="eb-wizard-nav">
                <span class="eb-wizard-status" data-step-status role="status" aria-live="polite"></span>
                <div class="eb-cluster">
                    <button type="button" class="eb-btn eb-btn-ghost" data-wizard-back>← Back</button>
                    <button type="button" class="eb-btn eb-btn-primary" data-wizard-next>Continue →</button>
                </div>
            </div>
        </section>

        {{-- Step 4: tickets --}}
        <section class="eb-wizard-panel eb-wizard-step" data-wizard-step="4" data-step-key="tickets" role="group"
                 aria-label="Step 4 of {{ count($steps) }}: Tickets"
                 data-step-fields="currency,ticket_tiers">
            <span class="eb-kicker">STEP 4 OF {{ count($steps) }}</span>
            <h2 class="eb-wizard-step-title">Tickets</h2>
            <p class="eb-wizard-step-desc">{{ $steps[3]['description'] }} Free events still need one ticket type at $0.</p>
            <x-form-field name="currency" type="select" label="Event currency" :value="old('currency', $e?->currency ?? 'USD')"
                          tip="Ticket and checkout totals use this event-wide currency."
                          :options="collect(\App\Support\Currency::supportedCodes())->mapWithKeys(fn ($code) => [$code => $code])->all()" />
            <input type="hidden" name="ticket_tiers_submitted" value="1">
            @error('ticket_tiers')<x-alert type="error">{{ $message }}</x-alert>@enderror
            <div id="wizard-tier-rows" class="eb-stack" data-next-index="{{ $tierNextIndex }}">
                @foreach($wizardTierRows as $i => $row)
                    <div class="eb-grid-3" data-wizard-tier-row style="grid-column: 1 / -1; padding: .8rem; border: 1px solid var(--color-border); border-radius: 12px;">
                        <x-form-field :name="'ticket_tiers[' . $i . '][name]'" label="Ticket name" :value="$row['name']" :required="true" placeholder="e.g. General admission" />
                        <x-form-field :name="'ticket_tiers[' . $i . '][price]'" type="number" label="Price (USD)" :value="$row['price']" :required="true" :min="0" :step="0.01" placeholder="0.00" />
                        <x-form-field :name="'ticket_tiers[' . $i . '][available_stock]'" type="number" label="Tickets available" :value="$row['available_stock']" :required="true" :min="1" placeholder="100" />
                        <x-form-field :name="'ticket_tiers[' . $i . '][max_per_customer]'" type="number" label="Max per customer" :value="$row['max_per_customer']" :required="true" :min="1" :max="100" />
                        <x-form-field :name="'ticket_tiers[' . $i . '][price_jmd]'" type="number" label="Price (JMD, optional)" :value="$row['price_jmd']" :min="0" :step="1" placeholder="Leave empty to skip" />
                        <x-form-field :name="'ticket_tiers[' . $i . '][description]'" label="What's included (optional)" :value="$row['description']" placeholder="Entry, welcome drink…" />
                        <input type="hidden" :name="'ticket_tiers[' . $i . '][category]'" value="General Admission">
                        <div><button type="button" class="eb-btn eb-btn-ghost eb-btn-sm" data-wizard-tier-remove>Remove</button></div>
                    </div>
                @endforeach
            </div>
            <template id="wizard-tier-template">
                <div class="eb-grid-3" data-wizard-tier-row style="grid-column: 1 / -1; padding: .8rem; border: 1px solid var(--color-border); border-radius: 12px;">
                    <x-form-field name="ticket_tiers[__INDEX__][name]" label="Ticket name" :required="true" placeholder="e.g. VIP" />
                    <x-form-field name="ticket_tiers[__INDEX__][price]" type="number" label="Price (USD)" :required="true" :min="0" :step="0.01" placeholder="0.00" />
                    <x-form-field name="ticket_tiers[__INDEX__][available_stock]" type="number" label="Tickets available" :required="true" :min="1" placeholder="100" />
                    <x-form-field name="ticket_tiers[__INDEX__][max_per_customer]" type="number" label="Max per customer" value="4" :required="true" :min="1" :max="100" />
                    <x-form-field name="ticket_tiers[__INDEX__][price_jmd]" type="number" label="Price (JMD, optional)" :min="0" :step="1" placeholder="Leave empty to skip" />
                    <x-form-field name="ticket_tiers[__INDEX__][description]" label="What's included (optional)" placeholder="Entry, welcome drink…" />
                    <input type="hidden" name="ticket_tiers[__INDEX__][category]" value="General Admission">
                    <div><button type="button" class="eb-btn eb-btn-ghost eb-btn-sm" data-wizard-tier-remove>Remove</button></div>
                </div>
            </template>
            <p id="wizard-tier-empty" class="eb-help-text" @if(count($wizardTierRows)) hidden @endif>No ticket types yet — add at least one below.</p>
            <div class="eb-mt-3">
                <button type="button" id="wizard-add-tier" class="eb-btn eb-btn-secondary eb-btn-sm">+ Add another ticket type</button>
                <x-tooltip text="VIP, early-bird and group tickets can wait — add them from the full studio once the event exists." />
            </div>

            @php
                $wizPay = $paymentPolicy ?? ($e ? \App\Models\HostPaymentPolicy::firstOrNew(['organizer_id' => $e->organizer_id]) : new \App\Models\HostPaymentPolicy());
                if (! $wizPay->exists) {
                    $wizPay->enable_cash = true;
                    $wizPay->require_transfer_reference = true;
                    $wizPay->require_sender_name = true;
                }
                $wizZelle = (bool) old('enable_zelle', $wizPay->enable_zelle || filled($wizPay->zelle_handle) || filled($wizPay->zelle_instructions));
                $wizCashApp = (bool) old('enable_cashapp', $wizPay->enable_cashapp || filled($wizPay->cashapp_handle) || filled($wizPay->cash_app_instructions));
                $wizCash = (bool) old('enable_cash', $wizPay->enable_cash ?? true);
                $wizReqRef = (bool) old('require_transfer_reference', $wizPay->require_transfer_reference ?? true);
                $wizReqSender = (bool) old('require_sender_name', $wizPay->require_sender_name ?? true);
            @endphp
            <fieldset class="eb-fieldset eb-mt-4">
                <legend class="eb-text-label">Payment options — Zelle, Cash App &amp; pickup</legend>
                <p class="eb-help-text" style="margin-top: 0;">Guests can use these payment methods to pay for both food orders and tickets, and submit their confirmation details for your verification.</p>
                <input type="hidden" name="payment_policy_submitted" value="1">
                <div class="eb-grid-2">
                    <div class="eb-stack" style="gap: var(--space-2); padding: .75rem; border: 1px solid var(--color-border); border-radius: 10px;">
                        <input type="hidden" name="enable_zelle" value="0">
                        <label class="eb-choice-label">
                            <input type="checkbox" class="eb-checkbox" name="enable_zelle" value="1" data-wiz-pay-toggle="zelle" @checked($wizZelle)>
                            <span><strong>Accept Zelle</strong> (USD)</span>
                        </label>
                        <x-form-field name="zelle_handle" label="Zelle email or U.S. phone"
                                      :value="old('zelle_handle', $wizPay->zelle_handle)"
                                      placeholder="e.g. pay@yourorg.org or +1 305 555 0142"
                                      :error="$errors->first('zelle_handle')" />
                        <x-form-field name="zelle_instructions" label="Zelle note (optional)"
                                      :value="old('zelle_instructions', $wizPay->zelle_instructions)"
                                      placeholder="e.g. Include your order code in memo"
                                      :error="$errors->first('zelle_instructions')" />
                    </div>
                    <div class="eb-stack" style="gap: var(--space-2); padding: .75rem; border: 1px solid var(--color-border); border-radius: 10px;">
                        <input type="hidden" name="enable_cashapp" value="0">
                        <label class="eb-choice-label">
                            <input type="checkbox" class="eb-checkbox" name="enable_cashapp" value="1" data-wiz-pay-toggle="cashapp" @checked($wizCashApp)>
                            <span><strong>Accept Cash App</strong> (USD)</span>
                        </label>
                        <x-form-field name="cashapp_handle" label="Cash App $Cashtag"
                                      :value="old('cashapp_handle', $wizPay->cashapp_handle)"
                                      placeholder="e.g. $YourCashtag"
                                      :error="$errors->first('cashapp_handle')" />
                        <x-form-field name="cash_app_instructions" label="Cash App note (optional)"
                                      :value="old('cash_app_instructions', $wizPay->cash_app_instructions)"
                                      placeholder="e.g. Put order code in 'For' line"
                                      :error="$errors->first('cash_app_instructions')" />
                    </div>
                </div>
                <div class="eb-stack" style="gap: var(--space-2); margin-top: var(--space-3);">
                    <input type="hidden" name="enable_cash" value="0">
                    <label class="eb-choice-label">
                        <input type="checkbox" class="eb-checkbox" name="enable_cash" value="1" @checked($wizCash)>
                        <span>Accept Cash at pickup (guests pay staff when collecting food or tickets)</span>
                    </label>
                    <input type="hidden" name="require_transfer_reference" value="0">
                    <label class="eb-choice-label">
                        <input type="checkbox" class="eb-checkbox" name="require_transfer_reference" value="1" @checked($wizReqRef)>
                        <span>Require Zelle / Cash App confirmation number at checkout (uncheck to allow submitting after ordering)</span>
                    </label>
                    <input type="hidden" name="require_sender_name" value="0">
                    <label class="eb-choice-label">
                        <input type="checkbox" class="eb-checkbox" name="require_sender_name" value="1" @checked($wizReqSender)>
                        <span>Require sender name or $Cashtag used to pay</span>
                    </label>
                </div>
            </fieldset>
            <div class="eb-wizard-nav">
                <span class="eb-wizard-status" data-step-status role="status" aria-live="polite"></span>
                <div class="eb-cluster">
                    <button type="button" class="eb-btn eb-btn-ghost" data-wizard-back>← Back</button>
                    <button type="button" class="eb-btn eb-btn-primary" data-wizard-next>Continue →</button>
                </div>
            </div>
        </section>

        {{-- Step 5: legal confirmations --}}
        <section class="eb-wizard-panel eb-wizard-step" data-wizard-step="5" data-step-key="compliance" role="group"
                 aria-label="Step 5 of {{ count($steps) }}: Legal confirmations"
                 data-step-fields="compliance_jurisdiction_county,compliance_jurisdiction_municipality">
            <span class="eb-kicker">STEP 5 OF {{ count($steps) }}</span>
            <h2 class="eb-wizard-step-title">Legal confirmations</h2>
            <p class="eb-wizard-step-desc">{{ $steps[4]['description'] }} These are recorded for this event only — they are separate from the policies you accepted at sign-up. Required fields are marked; everything else can wait for the full studio.</p>

            <fieldset class="eb-fieldset">
                <legend class="eb-text-label">Applicable jurisdiction <span class="eb-label-required" aria-hidden="true">*</span></legend>
                <p class="eb-help-text">Country: <strong>United States</strong> · State: <strong>{{ $states->firstWhere('code', old('state_code', $e?->state_code))?->name ?? old('state_code', $e?->state_code) ?? 'the state chosen in step 2' }}</strong></p>
                <div class="eb-grid-2">
                    <x-form-field name="compliance_jurisdiction_county" label="County" :value="old('compliance_jurisdiction_county', $e?->compliance_jurisdiction_county)" placeholder="e.g. Miami-Dade County" />
                    <x-form-field name="compliance_jurisdiction_municipality" label="City or municipality" :value="old('compliance_jurisdiction_municipality', $e?->compliance_jurisdiction_municipality)" placeholder="e.g. City of Miami" />
                </div>
                <p class="eb-help-text">Give the county, the city or municipality, or both.</p>
            </fieldset>

            <fieldset class="eb-fieldset">
                <legend class="eb-text-label">How food and alcohol are provided <span class="eb-help-text">(optional for now)</span></legend>
                <div class="eb-grid-2">
                    <x-form-field name="food_service_mode" type="select" label="Food at this event" :value="old('food_service_mode', $e?->food_service_mode)"
                                  :options="\App\Models\Compliance\ComplianceEventRule::FOOD_MODES" placeholder="Choose one" />
                    <x-form-field name="alcohol_service_mode" type="select" label="Alcohol at this event" :value="old('alcohol_service_mode', $e?->alcohol_service_mode)"
                                  :options="\App\Models\Compliance\ComplianceEventRule::ALCOHOL_MODES" placeholder="Choose one" />
                </div>
            </fieldset>

            <div style="display: flex; justify-content: flex-end; margin-bottom: var(--space-2);">
                <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" id="wizard-confirm-all">Confirm all declarations</button>
            </div>
            @foreach($declarationGroups as $group)
                <fieldset class="eb-fieldset eb-mb-3">
                    <legend class="eb-text-label">{{ $group['title'] }}</legend>
                    <div class="eb-stack" style="gap: var(--space-2);">
                        @foreach($group['items'] as $field => $statement)
                            <label class="eb-choice-label">
                                <input type="checkbox" class="eb-checkbox" name="{{ $field }}" value="1" data-decl-box @checked(old($field))>
                                <span>{{ $statement }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endforeach
            <p class="eb-help-text">Every declaration is required before the event can be saved. They are stored with the jurisdiction and arrangements they cover.</p>
            <div class="eb-wizard-nav">
                <span class="eb-wizard-status" data-step-status role="status" aria-live="polite"></span>
                <div class="eb-cluster">
                    <button type="button" class="eb-btn eb-btn-ghost" data-wizard-back>← Back</button>
                    <button type="button" class="eb-btn eb-btn-primary" data-wizard-next>Continue →</button>
                </div>
            </div>
        </section>

        {{-- Step 6: review & publish --}}
        <section class="eb-wizard-panel eb-wizard-step" data-wizard-step="6" data-step-key="review" role="group"
                 aria-label="Step {{ count($steps) }} of {{ count($steps) }}: Review and publish">
            <span class="eb-kicker">STEP {{ count($steps) }} OF {{ count($steps) }}</span>
            <h2 class="eb-wizard-step-title">Review &amp; publish</h2>
            <p class="eb-wizard-step-desc">{{ $steps[5]['description'] }} Saving a draft never publishes anything — guests only see the event once it is published and passes the readiness check.</p>
            <ul class="eb-wizard-review">
                <li><span>Event</span><span data-review="title">—</span></li>
                <li><span>When</span><span data-review="when">—</span></li>
                <li><span>Where</span><span data-review="where">—</span></li>
                <li><span>Contact</span><span data-review="contact">—</span></li>
                <li><span>Tickets</span><span data-review="tickets">—</span></li>
                <li><span>Payments</span><span data-review="payments">—</span></li>
                <li><span>Compliance</span><span data-review="compliance">—</span></li>
            </ul>
            <details class="eb-progressive eb-mb-3">
                <summary class="eb-progressive-summary">
                    <span class="eb-progressive-heading">
                        <span class="eb-progressive-title">Extras (optional)</span>
                        <span class="eb-progressive-subtitle">Flyer image, menu items, schedule and branding can all be added after saving from the full studio.</span>
                    </span>
                    <span class="eb-progressive-chevron" aria-hidden="true">▾</span>
                </summary>
                <div class="eb-progressive-body">
                    <x-form-field name="flyer" type="file" label="Event flyer (optional)" accept="image/jpeg,image/png,image/webp"
                                  help="JPG, PNG or WebP, up to 5 MB. You can add or replace it later." />
                    <x-form-field name="flyer_alt_text" label="Flyer alt text (optional)" placeholder="Describe the flyer for screen readers" />
                </div>
            </details>
            <div class="eb-cluster" style="justify-content: space-between; flex-wrap: wrap;">
                <span class="eb-wizard-status" data-step-status role="status" aria-live="polite"></span>
                <div class="eb-cluster">
                    <button type="button" class="eb-btn eb-btn-ghost" data-wizard-back>← Back</button>
                    <button type="submit" name="status" value="draft" class="eb-btn eb-btn-secondary">Save draft</button>
                    <button type="submit" name="status" value="published" class="eb-btn eb-btn-primary" id="wizard-publish">Publish event →</button>
                </div>
            </div>
            <p class="eb-help-text eb-mt-3">Need tickets tiers, menus, schedules or branding now? <a href="{{ route('events.create') }}">Switch to the full studio</a> — everything you typed here is not carried over, so finish this quick version first if you can.</p>
        </section>
    </form>
</div>
@endsection

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
(function () {
    const form = document.getElementById('event-wizard-form');
    if (!form) { return; }

    const panels = Array.from(document.querySelectorAll('[data-wizard-step]'));
    const dots = Array.from(document.querySelectorAll('[data-goto-step]'));
    const progressBar = document.querySelector('[data-wizard-progress]');
    const progressFill = document.querySelector('[data-wizard-progress-fill]');
    let current = 0;

    const fieldValue = function (name) {
        const el = form.elements[name];
        if (!el) { return ''; }
        if (el instanceof RadioNodeList) { return el.value || ''; }
        return (el.value || '').trim();
    };

    const stepComplete = function (panel) {
        const key = panel.dataset.stepKey;
        if (key === 'review') { return true; }
        if (key === 'compliance') {
            const boxes = Array.from(panel.querySelectorAll('[data-decl-box]'));
            const county = fieldValue('compliance_jurisdiction_county');
            const muni = fieldValue('compliance_jurisdiction_municipality');
            return (county !== '' || muni !== '') && boxes.length > 0 && boxes.every(b => b.checked);
        }
        if (key === 'tickets') {
            return Array.from(panel.querySelectorAll('[data-wizard-tier-row] [name$="[name]"]')).some(el => el.value.trim() !== '');
        }
        const names = (panel.dataset.stepFields || '').split(',').filter(Boolean);
        return names.every(name => fieldValue(name) !== '');
    };

    const refreshDots = function () {
        dots.forEach(function (dot, i) {
            const panel = panels[i];
            dot.classList.toggle('is-active', i === current);
            dot.classList.toggle('is-complete', i !== current && stepComplete(panel));
            if (i === current) {
                dot.setAttribute('aria-current', 'step');
            } else {
                dot.removeAttribute('aria-current');
            }
        });
        panels.forEach(function (panel) {
            const status = panel.querySelector('[data-step-status]');
            if (status) { status.textContent = stepComplete(panel) ? '✓ Looks complete' : ''; }
        });
    };

    const show = function (index, focus) {
        current = Math.max(0, Math.min(index, panels.length - 1));
        panels.forEach(function (panel, i) {
            panel.hidden = i !== current;
        });
        dots.forEach(function (dot, i) {
            dot.classList.toggle('is-active', i === current);
        });
        refreshDots();
        // Keep the progressbar in sync for assistive technology.
        if (progressBar) {
            progressBar.setAttribute('aria-valuenow', String(current + 1));
            progressBar.setAttribute('aria-valuetext', 'Step ' + (current + 1) + ' of ' + panels.length);
            const stepTitle = panels[current].querySelector('.eb-wizard-step-title');
            if (stepTitle) {
                progressBar.setAttribute('aria-valuetext', 'Step ' + (current + 1) + ' of ' + panels.length + ': ' + stepTitle.textContent.trim());
            }
        }
        if (progressFill) {
            progressFill.style.width = ((current + 1) / panels.length * 100) + '%';
        }
        if (focus !== false) {
            panels[current].scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        updateReview();
    };

    // Per-step "Continue": validate only this step's controls before moving on.
    const validateStep = function (panel) {
        const controls = Array.from(panel.querySelectorAll('input, select, textarea'))
            .filter(el => !el.disabled && el.willValidate && el.offsetParent !== null);
        const invalid = controls.find(el => !el.checkValidity());
        if (invalid) {
            invalid.reportValidity();
            invalid.focus();
            return false;
        }
        // Declaration checkboxes are required by the server but have no `required`
        // attribute (they unlock with the jurisdiction); check them here instead.
        if (panel.dataset.stepKey === 'compliance') {
            const boxes = Array.from(panel.querySelectorAll('[data-decl-box]'));
            const county = fieldValue('compliance_jurisdiction_county');
            const muni = fieldValue('compliance_jurisdiction_municipality');
            if ((county === '' && muni === '') || boxes.some(b => !b.checked)) {
                panel.querySelector('[data-step-status]').textContent = 'Complete the jurisdiction and every declaration to continue.';
                return false;
            }
        }
        return true;
    };

    form.addEventListener('click', function (event) {
        const next = event.target.closest('[data-wizard-next]');
        const back = event.target.closest('[data-wizard-back]');
        const dot = event.target.closest('[data-goto-step]');
        if (next) {
            if (validateStep(panels[current])) { show(current + 1); }
        } else if (back) {
            show(current - 1);
        } else if (dot) {
            show(parseInt(dot.dataset.gotoStep, 10) - 1);
        }
    });

    // Dynamic ticket rows.
    const tierRows = document.getElementById('wizard-tier-rows');
    const tierTemplate = document.getElementById('wizard-tier-template');
    const tierEmpty = document.getElementById('wizard-tier-empty');
    let tierIndex = parseInt(tierRows?.dataset.nextIndex || '0', 10);
    const syncTierEmpty = function () {
        if (tierEmpty) { tierEmpty.hidden = tierRows.children.length > 0; }
        refreshDots();
    };
    document.getElementById('wizard-add-tier')?.addEventListener('click', function () {
        tierRows.insertAdjacentHTML('beforeend', tierTemplate.innerHTML.replaceAll('__INDEX__', String(tierIndex++)));
        syncTierEmpty();
        tierRows.lastElementChild.querySelector('input').focus();
        refreshDots();
    });
    tierRows?.addEventListener('click', function (event) {
        const remove = event.target.closest('[data-wizard-tier-remove]');
        if (!remove) { return; }
        remove.closest('[data-wizard-tier-row]').remove();
        syncTierEmpty();
        refreshDots();
    });

    // "Confirm all declarations" convenience for the legal step.
    document.getElementById('wizard-confirm-all')?.addEventListener('click', function () {
        form.querySelectorAll('[data-decl-box]').forEach(b => { b.checked = true; });
        refreshDots();
    });

    // Auto-check Zelle / Cash App when typing a handle or note.
    [['zelle', ['zelle_handle', 'zelle_instructions']], ['cashapp', ['cashapp_handle', 'cash_app_instructions']]].forEach(function ([key, names]) {
        const box = form.querySelector('[data-wiz-pay-toggle="' + key + '"]');
        if (!box) { return; }
        names.forEach(function (n) {
            form.querySelector('[name="' + n + '"]')?.addEventListener('input', function (ev) {
                if (ev.target.value.trim() !== '') { box.checked = true; updateReview(); }
            });
        });
    });

    // Starter templates: apply values in place (the href fallback prefills server-side).
    const templates = @json($templates);
    document.querySelectorAll('[data-wizard-template]').forEach(function (link) {
        link.addEventListener('click', function (event) {
            event.preventDefault();
            const key = link.dataset.wizardTemplate;
            const def = templates[key];
            if (!def) { return; }
            Object.entries(def.fields || {}).forEach(function ([name, value]) {
                const el = form.elements[name];
                if (!el) { return; }
                if (el instanceof RadioNodeList) { return; }
                el.value = value;
                el.dispatchEvent(new Event('input', { bubbles: true }));
                el.dispatchEvent(new Event('change', { bubbles: true }));
            });
            document.querySelectorAll('[data-wizard-template]').forEach(b => b.setAttribute('aria-pressed', b === link ? 'true' : 'false'));
            const hidden = form.querySelector('[name="wizard_template"]');
            if (hidden) { hidden.value = key; }
            refreshDots();
        });
    });

    // Review summary: filled from the live form whenever it is shown or edited.
    const fmtDate = function (iso) {
        if (!iso) { return ''; }
        const d = new Date(iso + 'T12:00:00');
        return isNaN(d) ? iso : d.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
    };
    const updateReview = function () {
        const set = function (key, text) {
            const el = form.querySelector('[data-review="' + key + '"]');
            if (el) { el.textContent = text || '—'; }
        };
        set('title', fieldValue('title'));
        const when = [fmtDate(fieldValue('event_date_iso')), fieldValue('start_time')].filter(Boolean).join(' · ');
        set('when', when);
        const where = [fieldValue('venue_name'), fieldValue('city'), fieldValue('state_code')].filter(Boolean).join(', ');
        set('where', where || fieldValue('street_address'));
        set('contact', [fieldValue('organizer_name'), fieldValue('organizer_phone')].filter(Boolean).join(' · '));
        const tierNames = Array.from(form.querySelectorAll('[data-wizard-tier-row] [name$="[name]"]')).map(el => el.value.trim()).filter(Boolean);
        set('tickets', tierNames.length ? tierNames.join(', ') : 'No ticket types yet');
        const payParts = [];
        const zelleBox = form.querySelector('input[type="checkbox"][name="enable_zelle"]');
        const cashAppBox = form.querySelector('input[type="checkbox"][name="enable_cashapp"]');
        const cashBox = form.querySelector('input[type="checkbox"][name="enable_cash"]');
        if (zelleBox?.checked || fieldValue('zelle_handle')) {
            payParts.push('Zelle' + (fieldValue('zelle_handle') ? ' (' + fieldValue('zelle_handle') + ')' : ''));
        }
        if (cashAppBox?.checked || fieldValue('cashapp_handle')) {
            payParts.push('Cash App' + (fieldValue('cashapp_handle') ? ' (' + fieldValue('cashapp_handle') + ')' : ''));
        }
        if (cashBox?.checked) {
            payParts.push('Cash at pickup');
        }
        set('payments', payParts.length ? payParts.join(' · ') : 'Set in studio');
        const declTotal = form.querySelectorAll('[data-decl-box]').length;
        const declDone = Array.from(form.querySelectorAll('[data-decl-box]')).filter(b => b.checked).length;
        const jur = [fieldValue('compliance_jurisdiction_county'), fieldValue('compliance_jurisdiction_municipality')].filter(Boolean).join(', ');
        set('compliance', jur ? jur + ' · ' + declDone + '/' + declTotal + ' declarations' : declDone + '/' + declTotal + ' declarations');
    };

    // Whole-form submit: reveal the first step containing an invalid control.
    form.addEventListener('submit', function (event) {
        const invalid = Array.from(form.querySelectorAll(':invalid')).find(el => el.offsetParent !== null || el.type !== 'hidden');
        if (invalid) {
            event.preventDefault();
            const step = invalid.closest('[data-wizard-step]');
            if (step) {
                show(parseInt(step.dataset.wizardStep, 10) - 1, false);
                setTimeout(() => invalid.scrollIntoView({ behavior: 'smooth', block: 'center' }), 60);
            }
        }
    });

    form.addEventListener('input', refreshDots);
    form.addEventListener('change', function () { refreshDots(); updateReview(); });
    new MutationObserver(refreshDots).observe(tierRows, { childList: true });

    // With JS active, only the current step is visible. When the server sent the
    // form back with errors, open the first step that contains one of them.
    panels.forEach(function (panel, i) { panel.hidden = i !== 0; });
    const errorRoots = @json($errors->keys()).map(function (key) { return key.split(/[.\[]/)[0]; });
    let errorStep = -1;
    if (errorRoots.length) {
        panels.forEach(function (panel, i) {
            if (errorStep !== -1) { return; }
            const hasError = Array.from(panel.querySelectorAll('[name]')).some(function (el) {
                return errorRoots.indexOf(el.name.split('[')[0]) !== -1;
            });
            if (hasError) { errorStep = i; }
        });
    }
    show(errorStep !== -1 ? errorStep : 0, false);
})();
</script>
@endpush
