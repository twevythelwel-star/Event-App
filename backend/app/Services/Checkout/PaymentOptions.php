<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Payments\PaymentMethods;

/**
 * Payment methods a customer may choose for an event. The rules (platform, processor configuration and
 * approval, organiser switches, currency and amount) live in App\Payments\PaymentMethods.
 */
final class PaymentOptions
{
    /**
     * @return list<array{value: string, kind: string, label: string, description: string, icon: string, instructions: ?string}>
     */
    public static function forEvent(Event $event, ?int $amountMinor = null): array
    {
        return PaymentMethods::availableFor($event, $amountMinor);
    }

    /**
     * The organiser's transfer instructions for an order's method. Shown for an order already placed even if
     * the organiser has since switched the method off, so the customer can still finish paying.
     */
    public static function instructionsFor(Event $event, string $method): ?string
    {
        $instructionsField = PaymentMethods::instructionsField($method);
        $handleField = PaymentMethods::handleField($method);
        if ($instructionsField === null && $handleField === null) {
            return null;
        }

        $policy = HostPaymentPolicy::where('organizer_id', $event->organizer_id)
            ->first(['zelle_handle', 'cashapp_handle', 'zelle_instructions', 'cash_app_instructions', 'bank_transfer_instructions']);
        $handle = $handleField !== null ? trim((string) ($policy?->{$handleField} ?? '')) : '';
        $instructions = $instructionsField !== null ? trim((string) ($policy?->{$instructionsField} ?? '')) : '';

        $parts = [];
        if ($handle !== '') {
            $parts[] = 'Send to '.$handle.'.';
        }
        if ($instructions !== '') {
            $parts[] = $instructions;
        }

        return $parts === [] ? null : implode("\n\n", $parts);
    }

    /**
     * The structured payout handle (Zelle email/phone or Cash App $Cashtag) for an order's method, if configured.
     */
    public static function handleFor(Event $event, string $method): ?string
    {
        $handleField = PaymentMethods::handleField($method);
        if ($handleField === null) {
            return null;
        }

        $policy = HostPaymentPolicy::where('organizer_id', $event->organizer_id)->first([$handleField]);
        $handle = trim((string) ($policy?->{$handleField} ?? ''));

        return $handle !== '' ? $handle : null;
    }
}
