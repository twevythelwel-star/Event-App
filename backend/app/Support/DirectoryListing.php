<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\DirectoryVerification;
use App\Models\Event;
use App\Models\Organizer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Attributed directory listings (decision 0015): real public US events EventBite lists from public information but
 * does not host, sell or speak for.
 *
 * A directory event is an ordinary published Event row with listing_source = directory, kept under one system
 * organizer that no member belongs to, so no host dashboard, menu or ticket editor can reach it. Everything the
 * pages, cards, JSON-LD and purchase guard need to know about it is answered here, from stored columns only.
 */
final class DirectoryListing
{
    public const HOSTED = 'hosted';

    public const DIRECTORY = 'directory';

    /** The system organizer that holds every unclaimed directory listing. It has no members and no public profile. */
    public const ORGANIZER_SLUG = 'eventbite-directory';

    public const LABEL = 'Listed from public information · Not hosted on EventBite';

    public const PURCHASE_MESSAGE = 'EventBite does not sell tickets for this event. It is listed from public information: get tickets from the organizer.';

    public static function is(Event $event): bool
    {
        return array_key_exists('listing_source', $event->getAttributes()) && $event->listing_source === self::DIRECTORY;
    }

    public static function verification(Event $event): ?DirectoryVerification
    {
        if (! self::is($event) || ! array_key_exists('verification', $event->getAttributes())) {
            return null;
        }

        return DirectoryVerification::tryFrom((string) $event->verification);
    }

    /** A directory event whose date is not confirmed yet: labelled wherever its date shows. */
    public static function isTentative(Event $event): bool
    {
        return self::verification($event) === DirectoryVerification::TENTATIVE;
    }

    /** A directory event with no date yet: out of date-sorted listings and never completed by the lifecycle. */
    public static function isUndated(Event $event): bool
    {
        return self::verification($event) === DirectoryVerification::DATE_TBA;
    }

    /** Whether the page may carry schema.org Event markup: hosted events, and directory events with a confirmed date. */
    public static function allowsEventSchema(Event $event): bool
    {
        return ! self::is($event) || (self::verification($event)?->hasConfirmedDate() ?? false);
    }

    /**
     * Where to get tickets: the organizer's ticket page, else their official page.
     *
     * @return array{url: string, label: string}|null
     */
    public static function ticketLink(Event $event): ?array
    {
        $url = (string) ($event->external_ticket_url ?: $event->official_url);
        if (! self::is($event) || ! self::isWebUrl($url)) {
            return null;
        }
        $organizer = trim((string) $event->source_organizer_name);
        $whose = $organizer !== '' ? $organizer.'’s' : 'the organizer’s';

        return [
            'url' => $url,
            'label' => $event->external_ticket_url ? "Tickets on {$whose} site" : "Details on {$whose} site",
        ];
    }

    /**
     * The sources the listing was built from, official page first, without duplicates.
     *
     * @return list<string>
     */
    public static function sourceUrls(Event $event): array
    {
        $stored = $event->source_urls;
        $urls = is_string($stored) ? json_decode($stored, true) : $stored;
        $urls = array_merge([(string) $event->official_url], is_array($urls) ? $urls : []);

        return array_values(array_unique(array_filter(array_map('strval', $urls), self::isWebUrl(...))));
    }

    /** When the listing's facts were last checked against its sources, e.g. "Dec 2, 2026". */
    public static function verifiedOn(Event $event): ?string
    {
        $date = $event->verified_on;

        return $date ? Carbon::parse($date)->format('M j, Y') : null;
    }

    /**
     * The organizer's published price, only with the page it came from: "From $45 · per organizer".
     *
     * @return array{text: string, url: string}|null
     */
    public static function price(Event $event): ?array
    {
        $min = $event->source_price_min_minor;
        $url = (string) $event->source_price_url;
        if (! self::is($event) || $min === null || ! self::isWebUrl($url)) {
            return null;
        }
        $currency = (string) ($event->source_price_currency ?: 'USD');
        $max = $event->source_price_max_minor;
        $amount = Money::formatMinor((int) $min, $currency);
        $text = ($max !== null && (int) $max > (int) $min ? 'From ' : '').$amount;
        if ((int) $min === 0 && ($max === null || (int) $max === 0)) {
            $text = 'Free';
        }

        return ['text' => $text.' · per organizer', 'url' => $url];
    }

    /** The date as listings show it, marked when it is tentative or not yet announced. */
    public static function dateText(Event $event): string
    {
        if (self::isUndated($event)) {
            $period = trim((string) $event->expected_period);

            return 'Date to be announced'.($period !== '' ? ' · expected '.$period : '');
        }
        $date = trim((string) $event->date_str);

        return self::isTentative($event) ? trim($date.' · Tentative', ' ·') : $date;
    }

    /** The system organizer that holds unclaimed directory listings, created on first use. */
    public static function organizer(): Organizer
    {
        return Organizer::firstOrCreate(['slug' => self::ORGANIZER_SLUG], [
            'name' => 'EventBite Directory',
            'status' => 'active',
            'default_currency' => 'USD',
            'business_location' => 'US',
        ]);
    }

    /**
     * Keep date-to-be-announced listings out of the plain date-sorted upcoming list; a text search or any place,
     * category or tradition filter brings them in (they sort last, having no date).
     *
     * @param  Builder<Event>  $query
     * @param  array<string, mixed>  $filters
     */
    public static function hideUndatedUnlessSearched(Builder $query, array $filters): void
    {
        foreach (['q', 'category', 'bucket', 'city', 'state', 'zip', 'tradition'] as $key) {
            if (($filters[$key] ?? '') !== '') {
                return;
            }
        }

        $query->where(fn (Builder $q) => $q->whereNull('verification')->orWhere('verification', '!=', DirectoryVerification::DATE_TBA->value));
    }

    public static function isWebUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true);
    }
}
