<?php

declare(strict_types=1);

namespace App\Services\Seo;

use App\Models\Event;
use Illuminate\Support\Str;

class MetaDescriptionService
{
    public static function forEvent(Event $event): string
    {
        $description = Str::limit(strip_tags($event->description ?? ''), 160);

        if (empty($description)) {
            $venue = $event->venue_name ?? 'TBA';
            $city = $event->city ?? 'TBA';
            $description = "Join us for {$event->title} at {$venue} in {$city}.";
        }

        return $description.' Tickets available on EventBite.';
    }

    public static function forEventsListing(): string
    {
        return 'Browse upcoming events across the U.S. Find live music concerts, food festivals, cultural celebrations, family-friendly activities, and community events. Book tickets online.';
    }

    public static function forHomepage(): string
    {
        return 'Discover and book tickets for live music, food festivals, cultural celebrations, and community events across the United States. EventBite is your premium event discovery platform.';
    }

    /** @param  array{summary: string, ...}  $page  an entry of LegalPages::PAGES */
    public static function forLegal(array $page): string
    {
        return $page['summary'];
    }
}
