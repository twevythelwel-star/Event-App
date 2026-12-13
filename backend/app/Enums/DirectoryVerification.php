<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How sure the directory is of a listing's facts (decision 0015), as the research recorded it.
 *
 * Verified and corroborated listings have a confirmed date. A tentative listing has a date that is not yet
 * confirmed, so it is labelled wherever the date shows and never marked up as an Event for search engines. A
 * date-to-be-announced listing has no date at all: it stays out of date-sorted listings and the lifecycle never
 * completes it.
 */
enum DirectoryVerification: string
{
    case VERIFIED = 'VERIFIED';
    case CORROBORATED = 'CORROBORATED';
    case TENTATIVE = 'TENTATIVE';
    case DATE_TBA = 'DATE_TBA';

    public function label(): string
    {
        return match ($this) {
            self::VERIFIED => 'Verified with organizer',
            self::CORROBORATED => 'Corroborated',
            self::TENTATIVE => 'Tentative date',
            self::DATE_TBA => 'Date to be announced',
        };
    }

    /** Whether the date is confirmed: only these count as genuine upcoming events and may carry Event markup. */
    public function hasConfirmedDate(): bool
    {
        return $this === self::VERIFIED || $this === self::CORROBORATED;
    }

    public function hasDate(): bool
    {
        return $this !== self::DATE_TBA;
    }
}
