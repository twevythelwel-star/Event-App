<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Models\Event;
use App\Services\Checkout\TicketTierCatalog;
use App\Support\DirectoryListing;
use Illuminate\Support\Str;

class SchemaService
{
    /**
     * The schema.org Event markup for an event page, or null when the page must carry none: a directory listing whose
     * date is tentative or not yet announced (decision 0015).
     */
    public static function event(Event $event): ?string
    {
        if (! DirectoryListing::allowsEventSchema($event)) {
            return null;
        }

        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'Event',
            'name' => $event->title,
            'description' => Str::limit(strip_tags($event->description ?? ''), 300),
            'url' => route('events.show', $event->id),
            'startDate' => $event->event_date_iso ?
                $event->event_date_iso.($event->start_time ? 'T'.$event->start_time.':00' : '') :
                null,
            'endDate' => $event->ends_at?->toIso8601String(),
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'location' => [
                '@type' => 'Place',
                'name' => $event->venue_name ?? '',
                'address' => [
                    '@type' => 'PostalAddress',
                    'streetAddress' => $event->venue_address ?? '',
                    'addressLocality' => $event->city ?? '',
                    'addressRegion' => $event->state_code ?? '',
                    'postalCode' => $event->zip_code ?? '',
                    'addressCountry' => 'US',
                ],
            ],
            'organizer' => [
                '@type' => 'Organization',
                'name' => $event->organizer->name ?? 'EventBite',
            ],
        ];

        // A directory listing names its real organizer and the organizer's own ticket page; EventBite is neither the
        // organizer nor a seller of it, so it never appears as one (decision 0015).
        if (DirectoryListing::is($event)) {
            $data['organizer'] = array_filter([
                '@type' => 'Organization',
                'name' => (string) $event->source_organizer_name,
                'url' => $event->source_organizer_url ?: null,
            ]);
            if ($event->starts_at !== null) {
                $data['startDate'] = $event->starts_at->toIso8601String();
            }
            if ($ticketLink = DirectoryListing::ticketLink($event)) {
                $price = $event->source_price_url ? $event->source_price_min_minor : null;
                $data['offers'] = [array_filter([
                    '@type' => 'Offer',
                    'url' => $ticketLink['url'],
                    'price' => $price !== null ? number_format(((int) $price) / 100, 2, '.', '') : null,
                    'priceCurrency' => $price !== null ? ($event->source_price_currency ?: 'USD') : null,
                ], fn ($value) => $value !== null)];
            }
        }

        // Remove null values
        $data = array_filter($data, fn ($value) => $value !== null);

        // Add offers for the tiers currently on sale (current price incl. any early-bird step).
        $sellableTiers = DirectoryListing::is($event) ? [] : TicketTierCatalog::sellable($event);
        if (count($sellableTiers) > 0) {
            $data['offers'] = collect($sellableTiers)->map(function ($tier) use ($event) {
                return [
                    '@type' => 'Offer',
                    'name' => $tier['name'],
                    'price' => $tier['price'],
                    'priceCurrency' => $event->currency ?? 'USD',
                    'availability' => 'https://schema.org/InStock',
                    'url' => route('events.show', $event->id).'#tickets',
                ];
            })->toArray();
        }

        // Add performers if exist
        if ($event->performers->isNotEmpty()) {
            $data['performer'] = $event->performers->map(function ($performer) {
                return [
                    '@type' => 'Person',
                    'name' => $performer->name,
                ];
            })->toArray();
        }

        // The cover is the flyer, or the generated artwork when there is none.
        $data['image'] = [$event->coverImage()->src];

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    public static function organization(): string
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            'name' => 'EventBite',
            'url' => config('app.url'),
            'logo' => asset('images/brand/eventbite-wordmark.webp'),
            'description' => 'Discover events, order food, and manage EventBite tickets and payments.',
            'sameAs' => [
                'https://twitter.com/eventbite',
                'https://facebook.com/eventbite',
                'https://instagram.com/eventbite',
            ],
        ];

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    public static function website(): string
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => 'EventBite',
            'url' => config('app.url'),
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => config('app.url').'/events?q={search_term_string}',
                'query-input' => 'required name=search_term_string',
            ],
        ];

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    public static function breadcrumb(array $items): string
    {
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => collect($items)->map(function ($item, $index) {
                return [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $item['name'],
                    'item' => $item['url'],
                ];
            })->toArray(),
        ];

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
