<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Models\HostPaymentPolicy;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Arr;

/**
 * Saves the payment options a host sets while creating or editing an event (cash, Zelle, Cash App, bank
 * transfer and the verification rules) onto the organizer's HostPaymentPolicy, so checkout reflects them at once.
 */
final class HostPaymentPolicySync
{
    /** The event form fields that belong to the organizer's payment policy rather than to the event. */
    public const FIELDS = [
        'payment_policy_submitted',
        'enable_cash',
        'enable_zelle',
        'enable_cashapp',
        'enable_bank',
        'zelle_handle',
        'zelle_instructions',
        'cashapp_handle',
        'cash_app_instructions',
        'bank_transfer_instructions',
        'require_transfer_reference',
        'require_sender_name',
    ];

    /** A host who has never set payment options takes cash, and transfers must carry a reference and sender name. */
    private const NEW_POLICY_DEFAULTS = ['enable_cash' => true, 'require_transfer_reference' => true, 'require_sender_name' => true];

    private const DESTINATIONS = ['zelle_handle', 'zelle_instructions', 'cashapp_handle', 'cash_app_instructions', 'bank_transfer_instructions'];

    private const FLAGS = ['enable_cash', 'enable_zelle', 'enable_cashapp', 'enable_bank', 'require_transfer_reference', 'require_sender_name'];

    /** The organizer's payment options as the event form shows them: unsaved defaults when they have none yet. */
    public function forForm(?string $organizerId): HostPaymentPolicy
    {
        $policy = $organizerId ? HostPaymentPolicy::firstOrNew(['organizer_id' => $organizerId]) : new HostPaymentPolicy;

        return $policy->exists ? $policy : $policy->forceFill(self::NEW_POLICY_DEFAULTS);
    }

    /**
     * @param  array<string, mixed>  $data  request input, limited to FIELDS
     * @return HostPaymentPolicy|null null when the form carried no payment settings
     */
    public function sync(User $user, string $organizerId, array $data): ?HostPaymentPolicy
    {
        $relevant = Arr::except($data, ['payment_policy_submitted']);
        if (empty($data['payment_policy_submitted']) && $relevant === []) {
            return null;
        }

        $policy = HostPaymentPolicy::firstOrNew(['organizer_id' => $organizerId]);
        $wasNew = ! $policy->exists;
        $hasDestination = fn (string ...$fields): bool => collect($fields)->contains(fn (string $field) => filled($policy->getAttribute($field)));
        $hadZelleDest = $hasDestination('zelle_handle', 'zelle_instructions');
        $hadCashAppDest = $hasDestination('cashapp_handle', 'cash_app_instructions');
        $hadBankDest = $hasDestination('bank_transfer_instructions');

        if ($wasNew) {
            $policy->forceFill(self::NEW_POLICY_DEFAULTS);
        }

        foreach (self::DESTINATIONS as $field) {
            if (array_key_exists($field, $data)) {
                $trimmed = trim((string) ($data[$field] ?? ''));
                $policy->{$field} = $trimmed !== '' ? $trimmed : null;
            }
        }

        foreach (self::FLAGS as $flag) {
            if (array_key_exists($flag, $data) && $data[$flag] !== null) {
                $policy->{$flag} = (bool) $data[$flag];
            }
        }

        // Auto-enable when a host enters a brand-new handle or transfer instructions during setup.
        if (! $hadZelleDest && $hasDestination('zelle_handle', 'zelle_instructions')) {
            $policy->enable_zelle = true;
        }
        if (! $hadCashAppDest && $hasDestination('cashapp_handle', 'cash_app_instructions')) {
            $policy->enable_cashapp = true;
        }
        if (! $hadBankDest && $hasDestination('bank_transfer_instructions') && ! array_key_exists('enable_bank', $data)) {
            $policy->enable_bank = true;
        }

        // Never leave a manual method switched on without any destination.
        if (! filled($policy->zelle_handle) && ! filled($policy->zelle_instructions)) {
            $policy->enable_zelle = false;
        }
        if (! filled($policy->cashapp_handle) && ! filled($policy->cash_app_instructions)) {
            $policy->enable_cashapp = false;
        }
        if (! filled($policy->bank_transfer_instructions)) {
            $policy->enable_bank = false;
        }

        $policy->save();

        AuditLogService::log(
            action: 'host_payment_policy_updated',
            targetEntity: 'host_payment_policies',
            targetId: (string) $policy->id,
            details: 'Host configured event payment options (Zelle, Cash App, pickup, and verification rules).',
            actor: $user,
            organizerId: $organizerId,
        );

        return $policy;
    }
}
