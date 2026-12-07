<x-studio-section section="menu" title="Food ordering"
                  subtitle="Create the dishes and drinks guests can order. Cuisine, serving category and pricing style connect to EventBite's existing menu and checkout.">
    <input type="hidden" name="menu_items_submitted" value="1">
    @php
        $windowRows = old('food_pickup_windows', $e?->pickupWindows() ?? []);
        $deadline = $e?->advance_order_deadline ? \Illuminate\Support\Carbon::parse($e->advance_order_deadline)->setTimezone($tz)->format('Y-m-d\TH:i') : '';
    @endphp
    <input type="hidden" name="supports_food_ordering" value="0">
    <label class="eb-choice-label"><input type="checkbox" class="eb-checkbox" name="supports_food_ordering" value="1" @checked(old('supports_food_ordering', $e?->supports_food_ordering ?? true))> <span>Guests can order food for this event</span></label>
    <div class="eb-grid-3">
        <x-form-field name="food_ordering_mode" type="select" label="When guests can order" :value="$e?->food_ordering_mode ?? 'preorder'" :options="\App\Models\Event::FOOD_ORDERING_MODES" />
        <x-form-field name="advance_order_deadline" type="datetime-local" label="Preorders close" :value="$deadline" :required="true"
                      help="In the event's time zone." />
        <x-form-field name="food_fulfillment" type="select" label="How guests get food" :value="$e?->food_fulfillment ?? 'pickup'" :options="\App\Models\Event::FOOD_FULFILLMENT" />
    </div>
    <div class="eb-grid-4">
        <x-form-field name="food_service_start_time" type="time" label="Food service starts" :value="$e?->food_service_start_time" help="Event-day orders are taken during service." />
        <x-form-field name="food_service_end_time" type="time" label="Food service ends" :value="$e?->food_service_end_time" />
        <x-form-field name="packaging_fee_usd" type="number" label="Packaging fee per order ($)" :value="$e?->packaging_fee_usd ?? '0.00'" :min="0" :step="0.25" />
        <x-form-field name="food_service_fee" type="number" label="Food service fee per order ($)" :value="old('food_service_fee', \App\Support\Money::ofMinor((int) ($e?->food_service_fee_minor ?? 0), 'USD')->toDecimalString())" :min="0" :step="0.25" />
    </div>
    <div class="eb-grid-3">
        <x-form-field name="pickup_instructions" label="Where to collect food" :value="$e?->pickup_instructions" placeholder="e.g. Show your ticket QR at the food tent" />
        <x-form-field name="food_delivery_instructions" label="Delivery to tables or areas (if offered)" :value="$e?->food_delivery_instructions" placeholder="e.g. We deliver to tables 1–40 and the VIP tent" />
        <x-form-field name="food_max_orders" type="number" label="Most food orders in total (optional)" :value="$e?->food_max_orders" :min="1" help="Food ordering closes when reached." />
    </div>
    <div class="eb-grid-2">
        <x-form-field name="fundraising_goal" type="number" label="Fundraising goal (optional)" :value="old('fundraising_goal', $e?->fundraising_goal_minor !== null ? \App\Support\Money::ofMinor((int) $e->fundraising_goal_minor, $e->currency ?: 'USD')->toDecimalString() : '')" :min="0" :step="0.01"
                      help="Shown as a progress bar on the event page. Donations come from custom-amount menu items guests can add." />
        <x-form-field name="fundraising_label" label="Fundraising story (optional)" :value="$e?->fundraising_label" placeholder="e.g. Help us reach $5,000 for the community kitchen" maxlength="160" />
    </div>
    <fieldset class="eb-fieldset">
        <legend class="eb-text-label">Pickup windows (optional)</legend>
        <p class="eb-help-text" style="margin-top: 0;">Guests choose one when they order. Each window can take a limited number of orders. Windows must fall within food service hours.</p>
        <div class="eb-stack" data-window-rows style="gap: var(--space-2);">
            @foreach($windowRows as $w => $window)
                <div class="eb-grid-4" data-window-row>
                    <x-form-field :name="'food_pickup_windows[' . $w . '][start]'" :id="'pw-' . $w . '-start'" type="time" label="From" :value="$window['start'] ?? ''" />
                    <x-form-field :name="'food_pickup_windows[' . $w . '][end]'" :id="'pw-' . $w . '-end'" type="time" label="Until" :value="$window['end'] ?? ''" />
                    <x-form-field :name="'food_pickup_windows[' . $w . '][max_orders]'" :id="'pw-' . $w . '-max'" type="number" label="Most orders" :value="$window['max_orders'] ?? ''" :min="1" />
                    <div class="eb-form-group" style="align-self: end;"><button type="button" class="eb-btn eb-btn-ghost eb-btn-sm" data-window-remove>Remove</button></div>
                </div>
            @endforeach
        </div>
        <template id="window-template">
            <div class="eb-grid-4" data-window-row>
                <div class="eb-form-group"><label class="eb-label" for="pw-__I__-start">From</label><input class="eb-input" id="pw-__I__-start" type="time" name="food_pickup_windows[__I__][start]"></div>
                <div class="eb-form-group"><label class="eb-label" for="pw-__I__-end">Until</label><input class="eb-input" id="pw-__I__-end" type="time" name="food_pickup_windows[__I__][end]"></div>
                <div class="eb-form-group"><label class="eb-label" for="pw-__I__-max">Most orders</label><input class="eb-input" id="pw-__I__-max" type="number" min="1" name="food_pickup_windows[__I__][max_orders]"></div>
                <div class="eb-form-group" style="align-self: end;"><button type="button" class="eb-btn eb-btn-ghost eb-btn-sm" data-window-remove>Remove</button></div>
            </div>
        </template>
        <input type="hidden" name="food_pickup_windows_submitted" value="1">
        <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" data-window-add>＋ Add pickup window</button>
    </fieldset>
    @if(!$e)
        <div id="studio-menu-rows"></div>
        <p class="studio-menu-empty" id="studio-menu-empty">No dishes yet. Add the food, drinks or meal combinations guests can order.</p>
        <button type="button" class="eb-btn eb-btn-secondary eb-btn-sm" id="studio-add-menu">＋ Add menu item</button>
        <template id="studio-menu-template">
            <div class="studio-menu-row" data-menu-row>
                <button type="button" class="studio-menu-remove" data-menu-remove aria-label="Remove menu item">Remove ×</button>
                <div class="eb-grid-3">
                    <div class="eb-form-group"><label class="eb-label" for="studio-menu-__I__-name">Item name *</label><input class="eb-input" id="studio-menu-__I__-name" data-menu-field="name" maxlength="150" placeholder="Jerk chicken plate" required></div>
                    <div class="eb-form-group"><label class="eb-label" for="studio-menu-__I__-category">Menu section *</label><select class="eb-input" id="studio-menu-__I__-category" data-menu-field="category" required><option>Food</option><option>Meals</option><option>Sides</option><option>Drinks</option><option>Desserts</option><option>Combos</option><option>Other</option></select></div>
                    <div class="eb-form-group"><label class="eb-label" for="studio-menu-__I__-cuisine">Cuisine</label><select class="eb-input" id="studio-menu-__I__-cuisine" data-menu-field="cuisine"><option value="">Choose a cuisine</option>@foreach($traditionCatalog as $key => $tradition)<option value="{{ $key }}">{{ $tradition['label'] }}</option>@endforeach</select></div>
                </div>
                <div class="eb-grid-3">
                    <div class="eb-form-group"><label class="eb-label" for="studio-menu-__I__-price_usd">Price (USD) *</label><input class="eb-input" id="studio-menu-__I__-price_usd" data-menu-field="price_usd" type="number" min="0" step="0.01" value="0" required></div>
                    <div class="eb-form-group"><label class="eb-label" for="studio-menu-__I__-price_jmd">Price (JMD)</label><input class="eb-input" id="studio-menu-__I__-price_jmd" data-menu-field="price_jmd" type="number" min="0" step="1" value="0"></div>
                    <div class="eb-form-group"><label class="eb-label" for="studio-menu-__I__-pricing_type">Pricing style</label><select class="eb-input" id="studio-menu-__I__-pricing_type" data-menu-field="pricing_type"><option value="fixed">Fixed price</option><option value="customizable">Customizable*</option><option value="custom_amount">Custom amount*</option></select></div>
                </div>
                <div class="eb-grid-2"><div class="eb-form-group"><label class="eb-label" for="studio-menu-__I__-description">Description</label><input class="eb-input" id="studio-menu-__I__-description" data-menu-field="description" maxlength="1000" placeholder="What is included?"></div><div class="eb-form-group"><label class="eb-label" for="studio-menu-__I__-available_stock">Available portions (optional)</label><input class="eb-input" id="studio-menu-__I__-available_stock" data-menu-field="available_stock" type="number" min="0" placeholder="Leave blank for unlimited"></div></div>
                <label class="eb-choice-label"><input type="checkbox" class="eb-checkbox" data-menu-field="allow_special_instructions"><span>Allow guest special instructions</span></label>
                <p class="eb-help-text">* Add customizable choices or custom amount settings from the event menu after creating the event.</p>
            </div>
        </template>
    @else
        @if($e?->menuItems)
            <div class="eb-grid-2">@foreach($e->menuItems as $item)<div class="studio-menu-row"><strong>{{ $item->name }}</strong><span class="eb-help-text">{{ ucfirst($item->category) }} · {{ $item->cuisine ? ($traditionCatalog[$item->cuisine]['label'] ?? $item->cuisine) : 'Cuisine not specified' }} · ${{ number_format((float) $item->price_usd, 2) }}</span></div>@endforeach</div>
        @endif
        <p class="eb-help-text eb-cluster">Build the full menu, meal packages and photos in the menu studio, and preview it as guests will see it.
            <a class="eb-btn eb-btn-secondary eb-btn-sm" href="{{ route('events.menu-studio', $e->id) }}">Open menu studio</a></p>
    @endif
</x-studio-section>
