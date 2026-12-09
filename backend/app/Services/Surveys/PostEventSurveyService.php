<?php

declare(strict_types=1);

namespace App\Services\Surveys;

use App\Models\DiscountCode;
use App\Models\Event;
use App\Models\EventSurveyResponse;
use App\Models\Order;
use App\Services\AccountSettingsService;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Post-event NPS: a few hours after an event ends every buyer with a settled order gets one survey link (signed,
 * so guests can answer too). Answering issues a single-use come-back code for the organizer's next published
 * event, shown on the thank-you page.
 */
final class PostEventSurveyService
{
    /** Orders that really attended or paid, so their opinion counts. */
    public const ELIGIBLE_STATUSES = ['paid', 'partially_refunded', 'confirmed', 'completed'];

    /** Ask this long after the event ends, and stop asking after the window closes. */
    public const SEND_AFTER_HOURS = 2;

    public const SEND_WINDOW_DAYS = 7;

    /** How long a survey link works. */
    public const LINK_VALID_DAYS = 21;

    public function __construct(private readonly NotificationService $notifications) {}

    /** @return int surveys sent */
    public function sendDue(): int
    {
        $events = Event::withoutGlobalScopes()->whereNotNull('ends_at')
            ->whereBetween('ends_at', [now()->subDays(self::SEND_WINDOW_DAYS), now()->subHours(self::SEND_AFTER_HOURS)])
            ->whereIn('status', ['published', 'completed'])
            ->pluck('id');

        $sent = 0;
        Order::withoutGlobalScopes()->whereIn('event_id', $events)->whereNull('deleted_at')
            ->whereIn('status', self::ELIGIBLE_STATUSES)->whereNull('survey_requested_at')
            ->with(['user', 'event' => fn ($q) => $q->withoutGlobalScopes()])
            ->chunkById(200, function ($orders) use (&$sent): void {
                foreach ($orders as $order) {
                    // Claim first, so an overlapping run can't ask twice.
                    $claimed = Order::withoutGlobalScopes()->whereKey($order->id)->whereNull('survey_requested_at')
                        ->update(['survey_requested_at' => now()]);
                    if ($claimed === 1) {
                        $this->notifications->queueForOrder($order, 'post_event_survey', ['url' => $this->surveyUrl($order)], 'survey');
                        $sent++;
                    }
                }
            });

        return $sent;
    }

    public function surveyUrl(Order $order): string
    {
        return URL::temporarySignedRoute('surveys.show', now()->addDays(self::LINK_VALID_DAYS), ['order' => $order->id]);
    }

    /**
     * Record the buyer's answer once and issue their come-back code (if the organizer has another event coming).
     */
    public function respond(Order $order, int $score, ?string $comment): EventSurveyResponse
    {
        return DB::transaction(function () use ($order, $score, $comment): EventSurveyResponse {
            $existing = EventSurveyResponse::where('order_id', $order->id)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            $response = EventSurveyResponse::create([
                'event_id' => $order->event_id,
                'order_id' => $order->id,
                'organizer_id' => $order->organizer_id,
                'user_id' => $order->user_id,
                'score' => max(0, min(10, $score)),
                'comment' => $comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 1000) : null,
            ]);

            $code = $this->issueComebackCode($order);
            if ($code) {
                $response->forceFill(['reengagement_discount_code_id' => $code->id])->save();
                // The code is always on the thank-you page; a message about it is marketing, so only to opted-in accounts.
                if ($order->user && AccountSettingsService::wantsNotification($order->user, 'marketing')) {
                    $this->notifications->queueForOrder($order, 'reengagement_offer', [
                        'code' => $code->code, 'percent' => $code->amount, 'next_event' => $this->nextEvent($order)?->title,
                    ], 'comeback');
                }
            }

            return $response;
        });
    }

    /** The organizer's next published event that still sells tickets, if any. */
    public function nextEvent(Order $order): ?Event
    {
        if (! $order->organizer_id) {
            return null;
        }

        return Event::withoutGlobalScopes()->where('organizer_id', $order->organizer_id)
            ->where('status', 'published')->where('id', '!=', $order->event_id)
            ->where('starts_at', '>', now())->orderBy('starts_at')->first();
    }

    private function issueComebackCode(Order $order): ?DiscountCode
    {
        $percent = (int) config('commerce.reengagement_discount_percent', 10);
        $next = $this->nextEvent($order);
        if ($next === null || $percent <= 0) {
            return null;
        }

        return DiscountCode::create([
            'event_id' => $next->id,
            'code' => 'BACK'.strtoupper(Str::random(6)),
            'description' => 'Thank-you code for answering the survey for '.($order->event?->title ?? 'a past event'),
            'kind' => 'percent',
            'amount' => min(50, $percent),
            'applies_to' => 'tickets',
            'max_uses' => 1,
            'max_uses_per_customer' => 1,
            'starts_at' => now(),
            'ends_at' => $next->starts_at,
            'is_active' => true,
        ]);
    }

    /**
     * Net Promoter Score for an event: % promoters minus % detractors, with the counts behind it.
     *
     * @return array{responses: int, nps: int|null, promoters: int, passives: int, detractors: int, surveyed: int}
     */
    public static function summaryFor(Event $event): array
    {
        $scores = EventSurveyResponse::where('event_id', $event->id)->pluck('score');
        $total = $scores->count();
        $promoters = $scores->filter(fn ($s) => $s >= 9)->count();
        $detractors = $scores->filter(fn ($s) => $s <= 6)->count();

        return [
            'responses' => $total,
            'nps' => $total > 0 ? (int) round(($promoters - $detractors) * 100 / $total) : null,
            'promoters' => $promoters,
            'passives' => $total - $promoters - $detractors,
            'detractors' => $detractors,
            'surveyed' => Order::withoutGlobalScopes()->where('event_id', $event->id)->whereNotNull('survey_requested_at')->count(),
        ];
    }
}
