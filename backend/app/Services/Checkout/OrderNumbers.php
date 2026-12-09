<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Order;

/**
 * A new order's public numbers: the order number (ORD-year-six digits) and the ticket code (SFF- and eight
 * characters), drawn independently so knowing one does not give away the other.
 */
final class OrderNumbers
{
    /** Without look-alikes (no 0/O, 1/I/L). */
    private const TICKET_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /**
     * Re-drawn on collision so the unique indexes never reject a checkout.
     *
     * @return array{0: string, 1: string} order number, ticket code
     */
    public function next(): array
    {
        $year = date('Y');
        do {
            $orderNumber = "ORD-{$year}-".random_int(100000, 999999);
            $ticketCode = 'SFF-'.$this->ticketSuffix();
        } while (Order::withoutGlobalScopes()->where('order_number', $orderNumber)->orWhere('ticket_code', $ticketCode)->exists());

        return [$orderNumber, $ticketCode];
    }

    private function ticketSuffix(): string
    {
        $suffix = '';
        for ($i = 0; $i < 8; $i++) {
            $suffix .= self::TICKET_ALPHABET[random_int(0, strlen(self::TICKET_ALPHABET) - 1)];
        }

        return $suffix;
    }
}
