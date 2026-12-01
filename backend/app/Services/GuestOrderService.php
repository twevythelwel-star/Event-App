<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\User;

/**
 * Guest checkout support: secure order access tokens, guest order lookup and
 * merging guest orders into an account when the guest registers later.
 *
 * The raw access token (gtok_… , 256 bits of CSPRNG entropy) is shown to the guest
 * exactly once — in the confirmation redirect and the confirmation email. The
 * database stores only its SHA-256 hash, so a database leak never exposes working
 * order links, and order enumeration is impossible without the token.
 */
class GuestOrderService
{
    /**
     * Issue (or rotate) the guest access token for an order. Returns the raw token;
     * only its SHA-256 hash and an expiry are persisted.
     */
    public function issueAccessToken(Order $order): string
    {
        $rawToken = 'gtok_'.bin2hex(random_bytes(32));
        $order->forceFill([
            'guest_token_hash' => hash('sha256', $rawToken),
            'guest_token_expires_at' => now()->addDays($this->tokenDays()),
        ])->save();

        return $rawToken;
    }

    /**
     * The public tracking URL for a guest order. The raw token is only ever available
     * at issuance time (it is never stored), so callers must pass the token they just
     * received — typically to build the confirmation email/redirect.
     */
    public function trackingUrl(Order $order, string $rawToken): string
    {
        return route('guest.orders.show', ['order' => $order->id, 'token' => $rawToken]);
    }

    public function ticketUrl(Order $order, string $rawToken): string
    {
        return route('guest.orders.ticket', ['order' => $order->id, 'token' => $rawToken]);
    }

    /**
     * Resolve a guest order from its public id + raw access token. Returns null for
     * anything that does not match exactly — wrong token, wrong order, expired token,
     * or an order that is not a guest order — so probing reveals nothing.
     */
    public function findForToken(string $orderId, string $rawToken): ?Order
    {
        $token = trim($rawToken);
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        $order = Order::withoutGlobalScopes()->find($orderId);
        if (! $order || ! $order->is_guest_order || empty($order->guest_token_hash)) {
            return null;
        }
        if ($order->guest_token_expires_at && $order->guest_token_expires_at->isPast()) {
            return null;
        }
        if (! hash_equals((string) $order->guest_token_hash, hash('sha256', $token))) {
            return null;
        }

        return $order;
    }

    /** Whether the order's guest access token is still valid (for views deciding what to show). */
    public function tokenValid(Order $order): bool
    {
        return $order->is_guest_order
            && ! empty($order->guest_token_hash)
            && ($order->guest_token_expires_at === null || $order->guest_token_expires_at->isFuture());
    }

    /**
     * Attach this user's past guest orders (matched by the email they checked out with)
     * to their new account so they appear in My tickets and order history. The guest
     * flag and contact snapshot are preserved for audit; only user_id is filled.
     *
     * @return int number of orders linked
     */
    public function mergeForUser(User $user): int
    {
        if (empty($user->email_verified_at)) {
            return 0;
        }

        $email = strtolower(trim((string) $user->email));
        if ($email === '') {
            return 0;
        }

        return Order::withoutGlobalScopes()
            ->where('is_guest_order', true)
            ->whereNull('user_id')
            ->where('guest_email', $email)
            ->update(['user_id' => $user->id]);
    }

    /**
     * Days a guest tracking link stays valid. Defaults to just over a year so a guest
     * can always find their ticket after the event; hosts can shorten it via config.
     */
    private function tokenDays(): int
    {
        return max(1, (int) config('commerce.guest_token_days', 400));
    }
}
