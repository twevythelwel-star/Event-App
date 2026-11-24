<?php

declare(strict_types=1);

namespace App\Services\Seo;

use Illuminate\Http\Request;

/**
 * Decides the default robots directive for a request. Public discovery pages stay
 * indexable; account, staff, admin, checkout and studio surfaces are private and
 * must never be indexed even if a crawler reaches them while authenticated.
 * Mirrors the Disallow list in robots.txt — keep the two in sync.
 */
class RobotsMeta
{
    /** Path patterns (request()->is()) that must never be indexed. */
    private const PRIVATE_PATTERNS = [
        // Authentication & account recovery
        'login', 'register', 'forgot-password', 'reset-password', 'email/*',
        'password/*',
        // Account areas
        'attendee*', 'my-tickets*', 'saved*', 'settings*', 'tickets*',
        'wallet*', 'orders*', 'order-retrieve*', 'guest*',
        // Host / staff / admin consoles
        'host*', 'worker*', 'admin*', 'system-admin*',
        'staff-codes*', 'staff-assignments*',
        // Checkout & order flows (guest + authenticated)
        'events/*/order*', 'checkout*',
        // Host-only event studios & operations
        'events/create*', 'events/*/edit*', 'events/*/preview*',
        'events/*/ticketing*', 'events/*/menu-studio*', 'events/*/partners*',
        'events/*/venue-designer*', 'events/*/schedule-studio*',
        'events/*/requirements*', 'events/*/qr*',
        'events/*/attendees*', 'events/*/finances*', 'events/*/emergency*',
        'events/*/communication*', 'events/*/widget*', 'events/*/staff*',
        'events/*/insights*', 'events/*/reviews*', 'events/*/inventory*',
        'events/*/translations*',
        // Other private/sensitive surfaces
        'passes/*', 'vendors/*', 'vendor-applications*', 'policies*',
        'compliance-evidence/*', 'ticket-transfers/*', 'calendar/*',
        'certificates/*', 'e/*', 'mobile*', 'api*', 'csp-report*', 'performance/*',
    ];

    public static function default(Request $request): string
    {
        foreach (self::PRIVATE_PATTERNS as $pattern) {
            if ($request->is($pattern)) {
                return 'noindex, nofollow';
            }
        }

        return 'index, follow';
    }
}
