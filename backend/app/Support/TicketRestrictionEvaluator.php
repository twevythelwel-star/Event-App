<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\Carbon;

/**
 * Evaluates the per-ticket restriction entries stored on tickets.restrictions and
 * orders.ticket_restrictions. Shared by the worker-terminal admission path and the
 * offline/hash verification path so both enforce the same rules.
 *
 * Supported types:
 *  - time_window:      ['start' => ISO datetime, 'end' => ISO datetime] — admit only inside the window
 *  - max_uses:         placeholder (per-ticket use counting is not implemented)
 *  - age_restriction:  placeholder (requires a date of birth we do not collect)
 */
final class TicketRestrictionEvaluator
{
    /**
     * @param  array{type?: string, value?: mixed}  $restriction
     * @return string|null Reason for rejection, or null when the restriction passes or is unknown
     */
    public static function failureReason(array $restriction): ?string
    {
        return match ($restriction['type'] ?? null) {
            'time_window' => self::timeWindow(is_array($restriction['value'] ?? null) ? $restriction['value'] : []),
            // 'max_uses' and 'age_restriction' have no data to evaluate yet; they pass.
            default => null,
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
