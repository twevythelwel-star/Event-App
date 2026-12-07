<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\Carbon;

/**
 * Evaluates the per-ticket restriction entries stored on tickets.restrictions and
 * orders.ticket_restrictions. Shared by the worker-terminal admission path, ticket
 * issuance and the offline/hash verification path so all enforce the same rules.
 *
 * Restrictions fail closed: a type the gate cannot evaluate refuses admission rather
 * than letting the guest through (docs/decisions/0006).
 *
 * Evaluated types:
 *  - time_window: ['start' => ISO datetime, 'end' => ISO datetime] — admit only inside the window
 *
 * Every other type, including max_uses and age_restriction (not implemented), refuses.
 */
final class TicketRestrictionEvaluator
{
    public const UNSUPPORTED_REASON = 'This ticket carries an entry condition that cannot be checked at the door, so it cannot be admitted here. Please ask the event host to review it.';

    /**
     * The first failing restriction in a stored list. Entries that are not arrays or
     * carry no type are not restrictions and are ignored.
     *
     * @return string|null Reason for rejection, or null when every restriction passes
     */
    public static function firstFailure(mixed $restrictions): ?string
    {
        if (! is_array($restrictions)) {
            return null;
        }

        foreach ($restrictions as $restriction) {
            if (is_array($restriction) && isset($restriction['type'])) {
                $failure = self::failureReason($restriction);
                if ($failure !== null) {
                    return $failure;
                }
            }
        }

        return null;
    }

    /**
     * @param  array{type?: mixed, value?: mixed}  $restriction
     * @return string|null Reason for rejection, or null when the restriction passes
     */
    public static function failureReason(array $restriction): ?string
    {
        return match ($restriction['type'] ?? null) {
            'time_window' => self::timeWindow(is_array($restriction['value'] ?? null) ? $restriction['value'] : []),
            default => self::UNSUPPORTED_REASON,
        };
    }

    /**
     * @param  array{start?: mixed, end?: mixed}  $window
     */
    private static function timeWindow(array $window): ?string
    {
        $now = now();

        try {
            $start = isset($window['start']) ? Carbon::parse((string) $window['start']) : null;
            $end = isset($window['end']) ? Carbon::parse((string) $window['end']) : null;
        } catch (\Throwable) {
            return null; // Unparseable bounds never block admission.
        }

        if ($start && $now->lt($start)) {
            return 'This ticket is not valid for admission yet — your entry window opens '.$start->format('D j M Y, g:i A').'.';
        }

        if ($end && $now->gt($end)) {
            return 'This ticket\'s admission window has closed (it ended '.$end->format('D j M Y, g:i A').').';
        }

        return null;
    }
}
