<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Enums\AccountType;
use App\Models\Order;
use App\Models\User;

/**
 * Who may see an order: its account owner, a buyer whose verified email or phone matches an unlinked order, or a
 * System Administrator; and looking an order up by its secure token, or by its code with the buyer's phone.
 */
final class OrderAccess
{
    /**
     * Securely retrieve an order via secure token or ticket code + customer phone verification.
     * Enforces IDOR protection when a requesting authenticated user is provided.
     *
     * @return array{success: bool, order?: Order, error?: string, status_code?: int}
     */
    public function retrieveOrderSecurely(string $identifier, ?string $phoneOrToken = null, ?User $requestingUser = null): array
    {
        $cleanId = trim($identifier);

        // Path A: Authenticated by Cryptographic Secure Token (verified via SHA-256 hash)
        if (str_starts_with($cleanId, 'tok_')) {
            $order = Order::whereTicketToken($cleanId)->with('items')->first();
            if ($order && ! $order->isTicketRevoked()) {
                if ($requestingUser !== null && ! $this->isOwnedBy($order, $requestingUser)) {
                    return [
                        'success' => false,
                        'error' => 'Access Denied: You do not have permission to view this order.',
                        'status_code' => 403,
                    ];
                }

                return ['success' => true, 'order' => $order];
            }
        }

        // Path B: Ticket Code or Order Number + Phone match
        $order = Order::where(function ($q) use ($cleanId) {
            $q->where('ticket_code', $cleanId)
                ->orWhere('order_number', $cleanId);
        })->with('items')->first();

        if (! $order) {
            return ['success' => false, 'error' => 'Order not found with that ticket code or order number.', 'status_code' => 404];
        }

        // IDOR Protection: If an authenticated user is requesting, assert ownership
        if ($requestingUser !== null && ! $this->isOwnedBy($order, $requestingUser)) {
            return [
                'success' => false,
                'error' => 'Access Denied: You do not have permission to view or retrieve this order.',
                'status_code' => 403,
            ];
        }

        if ($phoneOrToken) {
            $cleanInputPhone = preg_replace('/\D/', '', $phoneOrToken);
            $cleanOrderPhone = preg_replace('/\D/', '', (string) $order->customer_phone);
            $tokenMatches = $order->secure_ticket_token_hash
                ? hash_equals((string) $order->secure_ticket_token_hash, Order::hashTicketToken($phoneOrToken))
                : $order->secure_ticket_token === $phoneOrToken;

            if (($cleanInputPhone !== '' && str_contains($cleanOrderPhone, $cleanInputPhone)) || $tokenMatches) {
                return ['success' => true, 'order' => $order];
            }
        }

        return [
            'success' => false,
            'error' => 'Authentication failed: A matching phone number or secure token is required to view this order.',
            'status_code' => 401,
        ];
    }

    /** Whether this user's account owns the order (or may act as its owner). */
    public function isOwnedBy(Order $order, User $user): bool
    {
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        // Once an order is linked to a user account, user_id is authoritative — another account
        // with a matching unverified or recycled phone/email must never access or hijack it.
        if (! empty($order->user_id)) {
            return (int) $order->user_id === (int) $user->id;
        }

        if (! empty($user->email_verified_at) && ! empty($order->email) && ! empty($user->email)
            && strtolower(trim((string) $order->email)) === strtolower(trim((string) $user->email))) {
            return true;
        }

        if (! empty($user->phone_verified_at) && ! empty($order->customer_phone) && ! empty($user->phone)) {
            $cleanOrderPhone = preg_replace('/\D/', '', (string) $order->customer_phone);
            $cleanUserPhone = preg_replace('/\D/', '', (string) $user->phone);
            if ($cleanOrderPhone !== '' && $cleanOrderPhone === $cleanUserPhone) {
                return true;
            }
        }

        return false;
    }
}
