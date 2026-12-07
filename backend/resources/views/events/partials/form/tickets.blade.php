@php
    $toLocal = function ($iso) use ($tz) {
        try { return $iso ? \Illuminate\Support\Carbon::parse($iso)->setTimezone($tz)->format('Y-m-d\TH:i') : ''; } catch (\Throwable) { return ''; }
    };
    $tierRows = old('ticket_tiers', collect(is_array($e?->ticket_tiers) ? $e->ticket_tiers : [])
        ->filter(fn ($tier) => is_array($tier))
        ->map(fn ($tier) => [
            'id' => $tier['id'] ?? '',
            'name' => $tier['name'] ?? '',
            'description' => $tier['description'] ?? '',
            'category' => $tier['category'] ?? 'General Admission',
            'price' => (\App\Services\Checkout\TicketTierCatalog::priceMinorFor($tier, 'USD') ?? 0) / 100,
            'price_jmd' => (\App\Services\Checkout\TicketTierCatalog::priceMinorFor($tier, 'JMD') ?? 0) / 100,
            'early_bird_price' => $tier['earlyBirdPriceUSD'] ?? '',
            'available_stock' => $tier['availableStock'] ?? $tier['available_stock'] ?? '',
            'max_per_customer' => $tier['maxPerCustomer'] ?? $tier['max_per_customer'] ?? 1,
            'min_per_order' => $tier['minPerOrder'] ?? 1,
            'admission_count' => $tier['admissionCount'] ?? 1,
            'age_restriction' => $tier['ageRestriction'] ?? '',
            'admission_privileges' => $tier['admissionPrivileges'] ?? '',
            'included_food_and_drinks' => $tier['includedFoodAndDrinks'] ?? '',
            'benefits' => implode("\n", (array) ($tier['benefits'] ?? [])),
            'refund_eligible' => $tier['refundEligible'] ?? true,
            'visibility' => $tier['visibility'] ?? 'public',
            'design_style' => $tier['designStyle'] ?? 'premium_minimal',
            'accent_color' => $tier['accentColor'] ?? 'indigo',
            'background_style' => $tier['backgroundStyle'] ?? 'solid',
            'is_active' => $tier['isActive'] ?? true,
            'sale_start' => $toLocal($tier['saleStartIso'] ?? $tier['sale_start_iso'] ?? null),
            'sale_end' => $toLocal($tier['saleEndIso'] ?? $tier['sale_end_iso'] ?? null),
            'entry_start' => $toLocal($tier['entryStartIso'] ?? $tier['entry_start_iso'] ?? null),
            'entry_end' => $toLocal($tier['entryEndIso'] ?? $tier['entry_end_iso'] ?? null),
        ])->values()->all());
    $emptyTierRow = ['id' => '', 'name' => '', 'description' => '', 'price' => '', 'price_jmd' => '', 'available_stock' => '', 'max_per_customer' => 4, 'sale_start' => '', 'sale_end' => ''];
@endphp
<x-studio-section section="tickets" title="Tickets"
                  subtitle='One row per ticket type. "Tickets available" is how many are left to sell. Leave the sale dates empty to sell until the event.'>
    <x-form-field name="currency" type="select" label="Event currency" :value="old('currency', $e?->currency ?? 'USD')"
                  tip="Ticket and checkout totals use this event-wide currency. Configure both USD and JMD ticket prices below."
                  :options="collect(\App\Support\Currency::supportedCodes())->mapWithKeys(fn ($code) => [$code => $code])->all()"
                  help="Guests pay in this currency; set matching JMD prices on each ticket type for Caribbean buyers." />
    <input type="hidden" name="ticket_tiers_submitted" value="1">
    @error('ticket_tiers')<x-alert type="error">{{ $message }}</x-alert>@enderror
    <div id="tier-rows" class="eb-stack">
        @foreach($tierRows as $i => $row)
            @include('events.partials.tier-row', ['i' => $i, 'row' => $row])
        @endforeach
    </div>
    <template id="tier-template">
        @include('events.partials.tier-row', ['i' => '__INDEX__', 'row' => $emptyTierRow])
    </template>
    @if(!$e)
        <template id="studio-tier-template">
            @include('events.partials.tier-row', ['i' => '__STUDIO_INDEX__', 'row' => $emptyTierRow])
        </template>
    @endif
    <p id="tier-empty" class="eb-help-text" @if($tierRows) hidden @endif>No ticket types yet. Free events still need one, at $0.</p>
    <div class="eb-mt-4">
        <button type="button" id="add-tier" class="eb-btn eb-btn-secondary eb-btn-sm"><x-icon name="plus" size="sm" /> Add ticket type</button>
    </div>
</x-studio-section>
