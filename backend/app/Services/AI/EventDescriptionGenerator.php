<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\Event;

/**
 * Event creation assistant: description, category, venue-type, pricing and
 * marketing copy suggestions. Always returns a complete suggestion set —
 * keyword heuristics are the baseline and the configured AI provider, when
 * available, rewrites/enriches the copy.
 */
final class EventDescriptionGenerator
{
    /** Rough keyword → suggested event categories for classification fallback. */
    private const CATEGORY_KEYWORDS = [
        'food' => ['food', 'cook', 'cooking', 'bbq', 'barbecue', 'jerk', 'fish', 'fry', 'dinner', 'brunch', 'tasting', 'cuisine', 'menu'],
        'music' => ['music', 'concert', 'band', 'dj', 'live', 'gig', 'festival', 'karaoke', 'dance', 'reggae', 'soca', 'dancehall'],
        'community' => ['community', 'festival', 'fair', 'cultural', 'heritage', 'celebration', 'parade', 'block party', 'neighbourhood', 'neighborhood'],
        'sports' => ['sports', 'tournament', 'game', 'match', 'fitness', 'yoga', 'run', 'marathon', 'soccer', 'basketball'],
        'arts' => ['art', 'gallery', 'exhibition', 'craft', 'workshop', 'painting', 'theatre', 'theater', 'performance art'],
        'family' => ['family', 'kids', 'children', 'birthday', 'play', 'puppet'],
        'business' => ['networking', 'conference', 'workshop', 'seminar', 'pitch', 'startup', 'business'],
        'nightlife' => ['night', 'club', 'party', 'lounge', 'happy hour', 'after dark'],
    ];

    private const VENUE_HINTS = [
        'outdoor' => 'park', 'park' => 'park', 'beach' => 'beach', 'waterfront' => 'beach',
        'hall' => 'hall', 'community center' => 'hall', 'indoor' => 'hall',
        'restaurant' => 'restaurant', 'bar' => 'restaurant', 'dinner' => 'restaurant',
        'church' => 'church', 'worship' => 'church', 'school' => 'school', 'campus' => 'school',
        'stadium' => 'stadium', 'arena' => 'stadium', 'street' => 'street', 'block party' => 'street',
        'private' => 'private', 'home' => 'private', 'backyard' => 'private',
    ];

    public function __construct(protected AICoPilotService $ai) {}

    /**
     * Produce the full event-creation assistance bundle.
     *
     * @param  array<string, mixed>  $input  Validated host input (see AIEventCreationRequest).
     * @return array<string, mixed>
     */
    public function assist(array $input): array
    {
        $prompt = trim((string) ($input['prompt'] ?? ''));
        $base = [
            'title' => $this->suggestTitle($input, $prompt),
            'tagline' => $this->suggestTagline($input, $prompt),
            'description' => $this->fallbackDescription($input, $prompt),
            'category' => $this->suggestCategory($prompt, $input['category'] ?? null),
            'category_alternatives' => $this->categoryAlternatives($prompt),
            'venue_type' => $this->suggestVenueType($input),
            'venue_type_alternatives' => $this->venueAlternatives($input),
            'pricing' => $this->suggestPricing($input),
            'marketing_copy' => $this->suggestMarketingCopy($input, $prompt),
            'ai_enhanced' => false,
        ];

        $ai = $this->aiPayload($input, $prompt);
        if ($ai !== null) {
            $base = array_merge($base, array_filter($ai, fn ($v) => is_string($v) && trim($v) !== ''));
            $base['ai_enhanced'] = true;
        }

        return $base;
    }

    /**
     * Marketing copy for an existing event (flyer/social captions).
     */
    public function marketingCopy(Event $event, ?string $audience = null): array
    {
        $copy = [
            'social_caption' => $this->fallbackMarketingCopy([
                'title' => $event->title, 'tagline' => $event->tagline, 'category' => $event->category,
                'city' => $event->city, 'venue_name' => $event->venue_name, 'date_str' => $event->date_str,
            ], (string) $event->title),
            'email_subject' => 'You are invited: '.$event->title,
            'ai_enhanced' => false,
        ];

        $ai = $this->ai->completeJson('marketing_copy', $this->systemPrompt(), json_encode([
            'task' => 'Write marketing copy',
            'event' => $event->only(['title', 'tagline', 'description', 'category', 'city', 'venue_name', 'date_str', 'time_str']),
            'audience' => $audience,
        ]));
        if (is_array($ai) && isset($ai['social_caption'], $ai['email_subject'])) {
            $copy['social_caption'] = (string) $ai['social_caption'];
            $copy['email_subject'] = (string) $ai['email_subject'];
            $copy['ai_enhanced'] = true;
        }

        return $copy;
    }

    private function aiPayload(array $input, string $prompt): ?array
    {
        return $this->ai->completeJson('event_creation_assist', $this->systemPrompt(), json_encode([
            'task' => 'Help a host plan a new event. Return JSON keys: title, tagline, description, category, venue_type, pricing_notes, social_caption.',
            'host_brief' => $prompt,
            'context' => array_intersect_key($input, array_flip(['title', 'category', 'city', 'state_code', 'venue_type', 'event_format', 'expected_attendance', 'budget', 'currency', 'languages'])),
        ]));
    }

    private function systemPrompt(): string
    {
        return 'You are the EventBite event-planning co-pilot. You help community event hosts plan events: '
            .'write clear, welcoming descriptions; pick sensible categories, venue types and pricing; and draft short marketing copy. '
            .'Be concise, practical and inclusive. Never invent facts the host did not give (dates, prices, locations). '
            .'Respond with valid JSON only when asked for JSON.';
    }

    private function suggestTitle(array $input, string $prompt): string
    {
        if (filled($input['title'] ?? null)) {
            return (string) $input['title'];
        }
        $words = preg_split('/\s+/', mb_strtolower($prompt)) ?: [];
        $keywords = array_values(array_filter($words, fn ($w) => mb_strlen($w) > 3 && ! in_array($w, ['with', 'from', 'that', 'this', 'have', 'will', 'would', 'could', 'should', 'event', 'host', 'hosted'], true)));
        $picked = implode(' ', array_slice(array_unique($keywords), 0, 4));

        return $picked !== '' ? ucwords($picked).' Event' : 'Community Event';
    }

    private function suggestTagline(array $input, string $prompt): string
    {
        if (filled($input['tagline'] ?? null)) {
            return (string) $input['tagline'];
        }
        $category = $this->suggestCategory($prompt, $input['category'] ?? null);

        return match ($category) {
            'food' => 'A night of good food, good people and good vibes.',
            'music' => 'Live music, great company and a night to remember.',
            'community' => 'Our community, our celebration — come as you are.',
            'sports' => 'Come compete, come watch, come be part of it.',
            'arts' => 'Where local talent takes the spotlight.',
            'family' => 'A fun-filled day the whole family will enjoy.',
            'business' => 'Connect, learn and grow with your community.',
            'nightlife' => 'The night starts here — tickets while they last.',
            default => 'An event worth showing up for.',
        };
    }

    private function fallbackDescription(array $input, string $prompt): string
    {
        $parts = [];
        if ($prompt !== '') {
            $parts[] = ucfirst($prompt).'.';
        }
        $category = $this->suggestCategory($prompt, $input['category'] ?? null);
        $parts[] = match ($category) {
            'food' => 'Expect a menu worth gathering around, prepared fresh for everyone.',
            'music' => 'Expect live performances, curated sounds and a crowd ready to move.',
            'community' => 'Expect neighbours, traditions and a celebration of everything this community stands for.',
            'sports' => 'Expect friendly competition and plenty of energy from start to finish.',
            'arts' => 'Expect creativity on display and a chance to see local talent up close.',
            'family' => 'Expect activities for all ages and a relaxed, welcoming atmosphere.',
            'business' => 'Expect practical sessions, real connections and actionable takeaways.',
            'nightlife' => 'Expect a vibrant night with music, drinks and dancing.',
            default => 'Expect a well-organised, welcoming event made for this community.',
        };
        if (filled($input['city'] ?? null)) {
            $parts[] = 'Join us in '.$input['city'].'.';
        }
        $parts[] = 'Come early, bring your people and make it an evening to remember.';

        return implode(' ', $parts);
    }

    /**
     * @return string|null A category slug from EventBite's cultural categories, or null.
     */
    private function suggestCategory(string $prompt, mixed $hint): ?string
    {
        if (is_string($hint) && trim($hint) !== '') {
            return strtolower(trim($hint));
        }
        $haystack = mb_strtolower($prompt);
        $best = null;
        $bestScore = 0;
        foreach (self::CATEGORY_KEYWORDS as $category => $keywords) {
            $score = 0;
            foreach ($keywords as $keyword) {
                if (str_contains($haystack, $keyword)) {
                    $score++;
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $category;
            }
        }

        return $bestScore > 0 ? $best : 'community';
    }

    private function categoryAlternatives(string $prompt): array
    {
        $scores = [];
        $haystack = mb_strtolower($prompt);
        foreach (self::CATEGORY_KEYWORDS as $category => $keywords) {
            $scores[$category] = count(array_filter($keywords, fn ($k) => str_contains($haystack, $k)));
        }
        arsort($scores);

        return array_slice(array_keys($scores), 0, 3);
    }

    private function suggestVenueType(array $input): string
    {
        $haystack = mb_strtolower(implode(' ', array_filter([
            $input['prompt'] ?? null, $input['city'] ?? null, $input['venue_type'] ?? null,
        ])));
        foreach (self::VENUE_HINTS as $needle => $type) {
            if (str_contains($haystack, $needle)) {
                return $type;
            }
        }
        $format = (string) ($input['event_format'] ?? 'in_person');

        return $format === 'virtual' ? 'other' : 'hall';
    }

    private function venueAlternatives(array $input): array
    {
        $primary = $this->suggestVenueType($input);
        $alts = array_values(array_diff(array_keys(Event::VENUE_TYPES), [$primary]));

        return array_slice(array_merge([$primary], $alts), 0, 3);
    }

    /**
     * Pricing guidance tuned to the stated crowd size and kind of event.
     *
     * @return array<string, mixed>
     */
    private function suggestPricing(array $input): array
    {
        $attendance = (int) ($input['expected_attendance'] ?? 0);
        $category = $this->suggestCategory((string) ($input['prompt'] ?? ''), $input['category'] ?? null);
        $budget = (float) ($input['budget'] ?? 0);

        $base = match ($category) {
            'music', 'nightlife' => 25.00,
            'food' => 30.00,
            'sports' => 15.00,
            'community', 'family' => 10.00,
            'arts' => 15.00,
            'business' => 40.00,
            default => 20.00,
        };
        // Bigger crowds usually mean a lower per-ticket price point.
        if ($attendance >= 300) {
            $base *= 0.8;
        } elseif ($attendance > 0 && $attendance <= 50) {
            $base *= 1.25;
        }
        if ($budget > 0 && $attendance > 0) {
            $perHead = $budget / $attendance;
            if ($perHead > 0 && $perHead < $base) {
                $base = round($perHead * 0.9, 2);
            }
        }

        $price = max(5.0, round($base, 2));

        return [
            'suggested_ticket_price' => $price,
            'currency' => $input['currency'] ?? 'USD',
            'strategy' => $attendance >= 300
                ? 'Volume pricing: keep the ticket affordable, add an early-bird tier and premium VIP table packages.'
                : 'Premium pricing: fewer guests, a higher price, and add-ons (meal packages, meet-and-greet) to lift revenue.',
            'tiers' => [
                ['name' => 'Early bird', 'price' => round($price * 0.8, 2)],
                ['name' => 'General admission', 'price' => $price],
                ['name' => 'VIP / support the host', 'price' => round($price * 1.75, 2)],
            ],
            'notes' => 'Confirm local expectations before publishing; community events often use pay-what-you-can or donation tiers instead of fixed prices.',
        ];
    }

    /**
     * @return array{social_caption: string, email_subject: string}
     */
    private function suggestMarketingCopy(array $input, string $prompt): array
    {
        $title = $this->suggestTitle($input, $prompt);
        $tagline = $this->suggestTagline($input, $prompt);
        $where = trim(((string) ($input['city'] ?? '')).' '.((string) ($input['venue_type'] ?? '')));

        $social = trim("{$title} — {$tagline}".($where !== '' ? " 📍 {$where}" : '').' Tickets and details on EventBite. Come through!');

        return [
            'social_caption' => $social,
            'email_subject' => "You're invited: {$title}",
        ];
    }

    private function fallbackMarketingCopy(array $event, string $title): string
    {
        $bits = array_filter([$title, $event['tagline'] ?? null, isset($event['city']) ? "in {$event['city']}" : null]);

        return implode(' — ', $bits).'. Tickets on EventBite — come through!';
    }
}
