<x-studio-section section="compliance" title="Food safety, alcohol service and legal compliance"
                  subtitle="Confirm safe food handling, allergen disclosures, alcohol licensing, and municipal permit compliance for this event.">

    <fieldset class="eb-fieldset" style="margin-bottom: var(--space-4);">
        <legend class="eb-text-label">Food Safety, Allergen &amp; Permit Disclosures</legend>
        <div class="eb-grid-2">
            <x-form-field name="food_permit_status" type="select" label="Food-service permit &amp; inspection status"
                          :value="old('food_permit_status', $e?->food_permit_status ?? 'licensed_caterer_or_venue')"
                          :options="\App\Models\Event::FOOD_PERMIT_STATUSES" />
            <x-form-field name="food_permit_number" label="Food-service / health permit # (if applicable)"
                          :value="old('food_permit_number', $e?->food_permit_number)"
                          placeholder="e.g. FL-DBPR-2026-8841" />
        </div>
        <div class="eb-stack" style="gap: var(--space-2); margin-top: var(--space-3);">
            <input type="hidden" name="temperature_and_sanitation_confirmed" value="0">
            <label class="eb-choice-label">
                <input type="checkbox" class="eb-checkbox" name="temperature_and_sanitation_confirmed" value="1"
                       @checked(old('temperature_and_sanitation_confirmed', $e?->temperature_and_sanitation_confirmed ?? false))>
                <span>I confirm compliance with safe food preparation, proper cooking and holding temperatures, refrigeration, handwashing, sanitation, food transport, foodborne illness prevention, and safe disposal of food and waste.</span>
            </label>
            <input type="hidden" name="allergen_disclosure_confirmed" value="0">
            <label class="eb-choice-label">
                <input type="checkbox" class="eb-checkbox" name="allergen_disclosure_confirmed" value="1"
                       @checked(old('allergen_disclosure_confirmed', $e?->allergen_disclosure_confirmed ?? false))>
                <span>I confirm major food allergens and dietary disclosures are identified on menu items and cross-contamination prevention controls are enforced across all food stations.</span>
            </label>
        </div>
    </fieldset>

    <fieldset class="eb-fieldset">
        <legend class="eb-text-label">Alcohol Service, Age Verification &amp; Licensing</legend>
        <div class="eb-stack" style="gap: var(--space-2); margin-bottom: var(--space-3);">
            <input type="hidden" name="serves_alcohol" value="0">
            <label class="eb-choice-label">
                <input type="checkbox" class="eb-checkbox" name="serves_alcohol" value="1"
                       @checked(old('serves_alcohol', $e?->serves_alcohol ?? false))>
                <span>Alcohol will be sold, supplied, or served at this event (only when legally authorized under state, county, and municipal law).</span>
            </label>
            <input type="hidden" name="alcohol_age_verification_required" value="0">
            <label class="eb-choice-label">
                <input type="checkbox" class="eb-checkbox" name="alcohol_age_verification_required" value="1"
                       @checked(old('alcohol_age_verification_required', $e?->alcohol_age_verification_required ?? false))>
                <span>Mandatory legal drinking age and valid government ID verification will be enforced on-site; alcohol will not be served to minors or prohibited persons.</span>
            </label>
        </div>
        <div class="eb-grid-2">
            <x-form-field name="alcohol_permit_status" type="select" label="Alcohol licence / permit status"
                          :value="old('alcohol_permit_status', $e?->alcohol_permit_status ?? 'no_alcohol')"
                          :options="\App\Models\Event::ALCOHOL_PERMIT_STATUSES" />
            <x-form-field name="alcohol_permit_number" label="Alcohol / special-event permit # (if applicable)"
                          :value="old('alcohol_permit_number', $e?->alcohol_permit_number)"
                          placeholder="e.g. ABT-TEMP-4410" />
        </div>
        <p class="eb-help-text eb-mt-2">
            <strong>Legal notice:</strong> Purchasing an event ticket does not automatically authorize alcohol consumption and EventBite does not grant an alcohol licence. Hosts are independently responsible for applicable alcohol-related insurance, licences, and legal obligations.
        </p>
    </fieldset>
</x-studio-section>
