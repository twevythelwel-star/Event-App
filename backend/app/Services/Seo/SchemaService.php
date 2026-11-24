<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Services\Checkout\TicketTierCatalog;
use Illuminate\Support\Str;

class SchemaService
{
    public static function event($event): string
    {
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

        // Remove null values
        $data = array_filter($data, fn ($value) => $value !== null);

        // Add offers for the tiers currently on sale (current price incl. any early-bird step).
        $sellableTiers = TicketTierCatalog::sellable($event);
        if (count($sellableTiers) > 0) {
            $data['offers'] = collect($sellableTiers)->map(function ($tier) use ($event) {
                return [
                    '@type' => 'Offer',
                    'name' => $tier['name'] ?? 'General Admission',
                    'price' => $tier['price'] ?? 0,
                    'priceCurrency' => $event->currency ?? 'USD',
                    'availability' => 'https://schema.org/InStock',
                    'url' => route('events.show', $event->id).'#tickets',
                ];
            })->toArray();
        }

        // Add performers if exist
        if ($event->performers && $event->performers->count() > 0) {
            $data['performer'] = $event->performers->map(function ($performer) {
                return [
                    '@type' => 'Person',
                    'name' => $performer->name,
                ];
            })->toArray();
        }

        // Add image if exists
        if ($event->coverImage()) {
            $data['image'] = [$event->coverImage()->src];
        }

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
