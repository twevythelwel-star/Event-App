<?php

declare(strict_types=1);

namespace App\Services\Organizers;

use App\Models\HostEventSetting;
use App\Models\HostOperationalRule;
use App\Models\HostPaymentPolicy;
use App\Models\Organizer;
use App\Models\User;
use App\Services\AccountSettingsService;
use App\Services\AuditLogService;

/**
 * Saves Settings → Host for one organizer: its event defaults, payment instructions and refund policy, operating
 * rules, and public storefront profile and branding. Only fields present in the input change. Existing orders keep
 * the terms they were placed under. The change is audited.
 */
final class HostSettingsUpdater
{
    /**
     * @param  array<string, mixed>  $validated  UpdateHostSettingsRequest's validated input
     * @return array{event_defaults: HostEventSetting, payment_policies: HostPaymentPolicy}
     */
    public function save(string $tenantId, array $validated, User $user): array
    {
        $eventDefaults = AccountSettingsService::updateHostEventDefaults($tenantId, $validated, $user);
        $policies = $this->savePaymentPolicy($tenantId, $validated);
        $this->saveOperationalRules($tenantId, $validated);
        $this->saveStorefrontProfile($tenantId, $validated);
        $this->saveStorefrontBranding($tenantId, $validated);

        AuditLogService::log(
            action: 'host_payment_policy_updated',
            targetEntity: 'host_payment_policies',
            targetId: (string) $policies->id,
            details: 'Host updated payment instructions and refund policy. Existing orders keep the terms they were placed under.',
            actor: $user
        );

        return ['event_defaults' => $eventDefaults, 'payment_policies' => $policies];
    }

    /**
     * Payment instructions, deposits and the refund and cancellation policy. Filling in a method's handle or
     * instructions turns that method on, unless the form sets it explicitly.
     *
     * @param  array<string, mixed>  $validated
     */
    private function savePaymentPolicy(string $tenantId, array $validated): HostPaymentPolicy
    {
        $policies = HostPaymentPolicy::firstOrNew(['organizer_id' => $tenantId]);
        if (isset($validated['enable_card'])) {
            $policies->enable_card = (bool) $validated['enable_card'];
        }
        if (isset($validated['enable_cash'])) {
            $policies->enable_cash = (bool) $validated['enable_cash'];
        }
        if (isset($validated['enable_zelle'])) {
            $policies->enable_zelle = (bool) $validated['enable_zelle'];
        }
        if (isset($validated['enable_cashapp'])) {
            $policies->enable_cashapp = (bool) $validated['enable_cashapp'];
        }
        if (isset($validated['enable_bank'])) {
            $policies->enable_bank = (bool) $validated['enable_bank'];
        }
        if (isset($validated['zelle_instructions'])) {
            $policies->zelle_instructions = $validated['zelle_instructions'];
        }
        if (isset($validated['cash_app_instructions'])) {
            $policies->cash_app_instructions = $validated['cash_app_instructions'];
        }
        if (isset($validated['zelle_handle'])) {
            $policies->zelle_handle = $validated['zelle_handle'];
        }
        if (isset($validated['cashapp_handle'])) {
            $policies->cashapp_handle = $validated['cashapp_handle'];
        }
        if (! array_key_exists('enable_zelle', $validated) && (filled($policies->zelle_handle) || filled($policies->zelle_instructions))) {
            $policies->enable_zelle = true;
        }
        if (! array_key_exists('enable_cashapp', $validated) && (filled($policies->cashapp_handle) || filled($policies->cash_app_instructions))) {
            $policies->enable_cashapp = true;
        }
        if (! array_key_exists('enable_bank', $validated) && filled($policies->bank_transfer_instructions)) {
            $policies->enable_bank = true;
        }
        if (isset($validated['bank_transfer_instructions'])) {
            $policies->bank_transfer_instructions = $validated['bank_transfer_instructions'];
        }
        if (isset($validated['require_transfer_reference'])) {
            $policies->require_transfer_reference = (bool) $validated['require_transfer_reference'];
        }
        if (isset($validated['require_sender_name'])) {
            $policies->require_sender_name = (bool) $validated['require_sender_name'];
        }
        if (isset($validated['require_receipt_snapshot'])) {
            $policies->require_receipt_snapshot = (bool) $validated['require_receipt_snapshot'];
        }
        if (isset($validated['partial_payments_enabled'])) {
            $policies->partial_payments_enabled = (bool) $validated['partial_payments_enabled'];
        }
        if (isset($validated['deposit_percentage'])) {
            $policies->deposit_percentage = (int) $validated['deposit_percentage'];
        }
        if (isset($validated['refund_policy_deadline_hours'])) {
            $policies->refund_policy_deadline_hours = (int) $validated['refund_policy_deadline_hours'];
        }
        if (isset($validated['refund_policy_notes'])) {
            $policies->refund_policy_notes = $validated['refund_policy_notes'];
        }
        foreach ([
            'refund_policy_mode', 'host_cancellation_policy', 'postponement_policy',
            'weather_cancellation_policy', 'food_order_cancellation_deadline_hours',
            'food_order_modification_deadline_hours',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $policies->{$field} = $validated[$field];
            }
        }
        $policies->save();

        return $policies;
    }

    /**
     * Operating rules: food prep buffer, capacity and portion limits, redemption and collection rules, stations.
     *
     * @param  array<string, mixed>  $validated
     */
    private function saveOperationalRules(string $tenantId, array $validated): void
    {
        $ruleAttributes = [];
        foreach (['food_prep_buffer_percent', 'max_event_capacity', 'max_per_item_portions'] as $intField) {
            if (isset($validated[$intField])) {
                $ruleAttributes[$intField] = (int) $validated[$intField];
            }
        }
        foreach (['enforce_anti_duplicate_redemption', 'allow_partial_collection'] as $boolField) {
            if (isset($validated[$boolField])) {
                $ruleAttributes[$boolField] = (bool) $validated[$boolField];
            }
        }
        if (isset($validated['stations'])) {
            $ruleAttributes['stations'] = array_values(array_filter(array_map('trim', explode(',', (string) $validated['stations']))));
        }
        if ($ruleAttributes !== []) {
            HostOperationalRule::updateOrCreate(['organizer_id' => $tenantId], $ruleAttributes);
        }
    }

    /**
     * Public storefront profile: bio and social links shown on /organizers/{slug}.
     *
     * @param  array<string, mixed>  $validated
     */
    private function saveStorefrontProfile(string $tenantId, array $validated): void
    {
        if (array_key_exists('organizer_bio', $validated) || collect($validated)->keys()->contains(fn ($k) => str_starts_with((string) $k, 'organizer_') && $k !== 'organizer_bio')) {
            $social = [];
            foreach (['website', 'instagram', 'facebook', 'x', 'tiktok', 'youtube'] as $network) {
                $key = 'organizer_'.$network;
                if (array_key_exists($key, $validated)) {
                    $url = trim((string) ($validated[$key] ?? ''));
                    if ($url !== '') {
                        $social[$network] = preg_match('#^https?://#i', $url) ? $url : 'https://'.ltrim($url, '/');
                    }
                }
            }
            $profile = [];
            if (array_key_exists('organizer_bio', $validated)) {
                $profile['bio'] = trim((string) ($validated['organizer_bio'] ?? '')) ?: null;
            }
            $profile['social_links'] = $social === [] ? null : $social;
            Organizer::whereKey($tenantId)->update($profile);
        }
    }

    /**
     * Storefront branding (tagline, accent). It shares the branding column with private keys, so it is merged.
     *
     * @param  array<string, mixed>  $validated
     */
    private function saveStorefrontBranding(string $tenantId, array $validated): void
    {
        if (array_key_exists('organizer_tagline', $validated) || array_key_exists('organizer_accent', $validated)) {
            $organizer = Organizer::findOrFail($tenantId);
            $branding = (array) ($organizer->branding ?? []);
            foreach (['organizer_tagline' => 'tagline', 'organizer_accent' => 'accent'] as $input => $key) {
                if (array_key_exists($input, $validated)) {
                    $value = trim((string) ($validated[$input] ?? ''));
                    if ($value === '') {
                        unset($branding[$key]);
                    } else {
                        $branding[$key] = $key === 'accent' ? strtolower($value) : $value;
                    }
                }
            }
            $organizer->branding = $branding === [] ? null : $branding;
            $organizer->save();
        }
    }
}
