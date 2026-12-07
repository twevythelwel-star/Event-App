@php
    $payPolicy = $paymentPolicy ?? ($e ? \App\Models\HostPaymentPolicy::firstOrNew(['organizer_id' => $e->organizer_id]) : new \App\Models\HostPaymentPolicy());
    if (! $payPolicy->exists) {
        $payPolicy->enable_cash = true;
        $payPolicy->require_transfer_reference = true;
        $payPolicy->require_sender_name = true;
    }
    $enableZelleVal = (bool) old('enable_zelle', $payPolicy->enable_zelle || filled($payPolicy->zelle_handle) || filled($payPolicy->zelle_instructions));
    $enableCashAppVal = (bool) old('enable_cashapp', $payPolicy->enable_cashapp || filled($payPolicy->cashapp_handle) || filled($payPolicy->cash_app_instructions));
    $enableCashVal = (bool) old('enable_cash', $payPolicy->enable_cash ?? true);
    $enableBankVal = (bool) old('enable_bank', $payPolicy->enable_bank ?? false);
    $requireRefVal = (bool) old('require_transfer_reference', $payPolicy->require_transfer_reference ?? true);
    $requireSenderVal = (bool) old('require_sender_name', $payPolicy->require_sender_name ?? true);
@endphp
<x-studio-section section="payments" title="Payments — Zelle, Cash App & pickup"
                  subtitle="Choose how guests can pay for food orders and tickets, add your Zelle and Cash App info, and set payment verification rules.">
    <input type="hidden" name="payment_policy_submitted" value="1">

    <fieldset class="eb-fieldset" style="margin-bottom: var(--space-3);">
        <legend class="eb-text-label">Zelle (USD food &amp; ticket orders)</legend>
        <input type="hidden" name="enable_zelle" value="0">
        <label class="eb-choice-label" style="margin-bottom: var(--space-3);">
            <input type="checkbox" class="eb-checkbox" name="enable_zelle" value="1" data-payment-toggle="zelle" @checked($enableZelleVal)>
            <span>Accept Zelle payments for food pre-orders and tickets</span>
        </label>
        <div class="eb-grid-2">
            <x-form-field name="zelle_handle" label="Zelle email or U.S. phone number"
                          :value="old('zelle_handle', $payPolicy->zelle_handle)"
                          placeholder="e.g. payments@yourorg.org or +1 305 555 0142"
                          help="Displayed at checkout with a one-click Copy button."
                          :error="$errors->first('zelle_handle')" />
            <x-form-field name="zelle_instructions" label="Zelle note for guests (optional)"
                          :value="old('zelle_instructions', $payPolicy->zelle_instructions)"
                          placeholder="e.g. Account name: Island Kitchen — include order code in memo"
                          :error="$errors->first('zelle_instructions')" />
        </div>
    </fieldset>

    <fieldset class="eb-fieldset" style="margin-bottom: var(--space-3);">
        <legend class="eb-text-label">Cash App (USD food &amp; ticket orders)</legend>
        <input type="hidden" name="enable_cashapp" value="0">
        <label class="eb-choice-label" style="margin-bottom: var(--space-3);">
            <input type="checkbox" class="eb-checkbox" name="enable_cashapp" value="1" data-payment-toggle="cashapp" @checked($enableCashAppVal)>
            <span>Accept Cash App transfers for food pre-orders and tickets</span>
        </label>
        <div class="eb-grid-2">
            <x-form-field name="cashapp_handle" label="Cash App $Cashtag"
                          :value="old('cashapp_handle', $payPolicy->cashapp_handle)"
                          placeholder="e.g. $IslandKitchen"
                          help="Saved with a leading $ automatically."
                          :error="$errors->first('cashapp_handle')" />
            <x-form-field name="cash_app_instructions" label="Cash App note for guests (optional)"
                          :value="old('cash_app_instructions', $payPolicy->cash_app_instructions)"
                          placeholder="e.g. Put your order code in the 'For' note"
                          :error="$errors->first('cash_app_instructions')" />
        </div>
    </fieldset>

    <fieldset class="eb-fieldset" style="margin-bottom: var(--space-3);">
        <legend class="eb-text-label">Cash at pickup &amp; bank transfer</legend>
        <div class="eb-stack" style="gap: var(--space-2); margin-bottom: var(--space-3);">
            <input type="hidden" name="enable_cash" value="0">
            <label class="eb-choice-label">
                <input type="checkbox" class="eb-checkbox" name="enable_cash" value="1" @checked($enableCashVal)>
                <span>Accept Cash at pickup (guests reserve food or tickets online and pay staff when collecting)</span>
            </label>
            <input type="hidden" name="enable_bank" value="0">
            <label class="eb-choice-label">
                <input type="checkbox" class="eb-checkbox" name="enable_bank" value="1" data-payment-toggle="bank" @checked($enableBankVal)>
                <span>Accept Bank transfer</span>
            </label>
        </div>
        <x-form-field name="bank_transfer_instructions" type="textarea" :rows="2" label="Bank transfer instructions (optional)"
                      :value="old('bank_transfer_instructions', $payPolicy->bank_transfer_instructions)"
                      placeholder="Bank name, account name, routing/account details, and reference instructions"
                      :error="$errors->first('bank_transfer_instructions')" />
    </fieldset>

    <fieldset class="eb-fieldset">
        <legend class="eb-text-label">Payment verification for Zelle, Cash App &amp; transfers</legend>
        <p class="eb-help-text" style="margin-top: 0;">Guests send their Zelle or Cash App transfer directly to your handle and provide verification details so you can confirm the payment from your dashboard.</p>
        <div class="eb-stack" style="gap: var(--space-2);">
            <input type="hidden" name="require_transfer_reference" value="0">
            <label class="eb-choice-label">
                <input type="checkbox" class="eb-checkbox" name="require_transfer_reference" value="1" @checked($requireRefVal)>
                <span>Require Zelle / Cash App confirmation number at checkout (uncheck to let guests place their food or ticket order first and submit the confirmation number afterward)</span>
            </label>
            <input type="hidden" name="require_sender_name" value="0">
            <label class="eb-choice-label">
                <input type="checkbox" class="eb-checkbox" name="require_sender_name" value="1" @checked($requireSenderVal)>
                <span>Require sender name or $Cashtag used on the payment</span>
            </label>
        </div>
    </fieldset>
</x-studio-section>
