<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Event;
use App\Models\HostPaymentPolicy;
use App\Payments\PaymentMethods;
use App\Services\OrderPlacementException;
use App\Support\Money;

/**
 * The payment state a new order starts in. An order is never marked paid merely because it was submitted:
 * only a zero total is settled at once; cash at pickup waits for staff to record it; a manual transfer with
 * proof waits for the host to verify it.
 */
final class InitialPaymentState
{
    /**
     * @return array{method: string, is_free: bool, status: string, authorized_unpaid: bool}
     *
     * @throws OrderPlacementException when a paid order asks to be free, or lacks the transfer proof the host requires
     */
    public function decide(Event $event, string $method, int $totalMinor, string $currency, string $paymentReference, string $senderName): array
    {
        return $this->decideForOrganizer((string) $event->organizer_id, $method, $totalMinor, $currency, $paymentReference, $senderName);
    }

    /**
     * The same decision for an organizer-scoped order that is not an event (restaurant ordering).
     *
     * @return array{method: string, is_free: bool, status: string, authorized_unpaid: bool}
     *
     * @throws OrderPlacementException when a paid order asks to be free, or lacks the transfer proof the host requires
     */
    public function decideForOrganizer(string $organizerId, string $method, int $totalMinor, string $currency, string $paymentReference, string $senderName): array
    {
        // Zero-dollar checkout (free ticket types, 100% discounts): nothing is owed, so the order is confirmed
        // immediately with method 'free', the same settled state comp orders reach, minus the comp flag.
        $isFree = $totalMinor <= 0;
        if ($isFree) {
            return ['method' => 'free', 'is_free' => true, 'status' => 'paid', 'authorized_unpaid' => false];
        }
        if ($method === 'free') {
            // The cart stopped being free since review (a 100% code ran out, a price step moved) or a client
            // asked for 'free' on a paid cart: never save a paid order with no way to pay it.
            throw new OrderPlacementException('Your total is no longer free ('.Money::formatMinor($totalMinor, $currency).'). Review your order and choose how to pay.');
        }

        // When the organizer requires a transfer reference (and/or sender name) for manual methods, the order
        // cannot be placed without it, whichever checkout it came from.
        if (PaymentMethods::kind($method) === PaymentMethods::MANUAL) {
            $policy = HostPaymentPolicy::where('organizer_id', $organizerId)->first();
            if ($policy?->require_transfer_reference && mb_strlen($paymentReference) < 3) {
                throw new OrderPlacementException('This organizer requires the transfer reference from your bank or app before the order can be placed.');
            }
            if ($policy?->require_sender_name && mb_strlen($senderName) < 2) {
                throw new OrderPlacementException('This organizer requires the name on the transfer before the order can be placed.');
            }
        }

        if ($method === 'cash') {
            return ['method' => $method, 'is_free' => false, 'status' => 'awaiting_payment', 'authorized_unpaid' => true];
        }
        $hasTransferProof = $paymentReference !== '' || $senderName !== '';

        return ['method' => $method, 'is_free' => false, 'status' => $hasTransferProof ? 'payment_submitted' : 'awaiting_payment', 'authorized_unpaid' => false];
    }
}
