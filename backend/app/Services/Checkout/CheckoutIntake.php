<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\Models\Affiliate;
use App\Models\DiscountCode;
use App\Models\Event;
use App\Models\MenuItem;
use App\Services\OrderPlacementException;
use Illuminate\Support\Carbon;

/**
 * What the buyer tells us with an order besides the lines: dietary needs, answers to the host's registration
 * questions and waiver, the promoter who brought them and campaign attribution, each checked and trimmed to
 * what the event defines.
 */
final class CheckoutIntake
{
    /**
     * Dietary tags the customer flagged for the whole order, kept to the tags the menu defines.
     *
     * @return list<string>|null
     */
    public function dietaryRequirements(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }
        $valid = array_keys(MenuItem::DIETARY_TAGS);
        $tags = array_values(array_unique(array_filter(array_map(
            fn ($tag) => strtolower(trim((string) $tag)),
            $raw
        ), fn (string $tag) => in_array($tag, $valid, true))));

        return $tags === [] ? null : $tags;
    }

    /**
     * Sanitize campaign attribution captured by CaptureAttribution middleware.
     *
     * @return array<string, ?string>
     */
    public function attribution(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach (['utm_source' => 120, 'utm_medium' => 120, 'utm_campaign' => 160, 'utm_content' => 160] as $key => $max) {
            $value = trim((string) ($raw[$key] ?? ''));
            if ($value !== '') {
                $clean[$key] = mb_substr($value, 0, $max);
            }
        }
        $referrer = trim((string) ($raw['referrer_host'] ?? ''));
        if ($referrer !== '' && mb_strlen($referrer) <= 190) {
            $clean['referrer_host'] = $referrer;
        }

        return $clean;
    }

    /**
     * Validate the buyer's answers to the event's registration questions and its
     * waiver acceptance. Returns [answers-array-or-null, waiver-accepted-at-or-null].
     * Answers are keyed by question id and capped; unknown question ids are dropped.
     *
     * @param  array<string, mixed>  $payload  request input: registration_answers, waiver_accepted
     * @return array{0: ?array<int, array{id: string, label: string, answer: string}>, 1: ?Carbon}
     */
    public function registrationIntake(Event $event, array $payload): array
    {
        $questions = collect(is_array($event->registration_questions) ? $event->registration_questions : [])
            ->filter(fn ($q) => is_array($q) && filled($q['id'] ?? null) && filled($q['label'] ?? null))
            ->values();

        $submitted = (array) ($payload['registration_answers'] ?? []);
        $answers = [];
        foreach ($questions as $question) {
            $id = (string) $question['id'];
            $raw = $submitted[$id] ?? null;
            if (is_array($raw)) {
                $raw = implode(', ', array_filter(array_map('strval', $raw)));
            }
            $value = trim((string) ($raw ?? ''));
            if ($value === '' && (bool) ($question['required'] ?? false)) {
                throw new OrderPlacementException('Please answer: '.(string) $question['label'].'.');
            }
            if ($value !== '') {
                // Snapshot the label too, so answers stay readable if the host edits the questions later.
                $answers[] = ['id' => $id, 'label' => (string) $question['label'], 'answer' => mb_substr($value, 0, 2000)];
            }
        }

        $waiverAcceptedAt = null;
        if (filled($event->waiver_text)) {
            if (! filter_var($payload['waiver_accepted'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw new OrderPlacementException('You must accept the event waiver to place this order.');
            }
            $waiverAcceptedAt = now();
        }

        return [$questions->isNotEmpty() && $answers !== [] ? $answers : ($questions->isNotEmpty() ? [] : null), $waiverAcceptedAt];
    }

    /** The order's promoter: the link's promoter if active for this event, else the promoter a code belongs to. */
    public function affiliateFor(Event $event, mixed $affiliateId, ?DiscountCode $code): ?string
    {
        if (filled($affiliateId) && Affiliate::where('event_id', $event->id)->where('is_active', true)->whereKey((string) $affiliateId)->exists()) {
            return (string) $affiliateId;
        }

        return $code?->affiliate_id;
    }
}
