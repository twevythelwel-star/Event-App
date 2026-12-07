<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\Event;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderItem;
use App\Support\Money;

/**
 * Post-event report generator: compiles the financial, attendance and
 * operational picture of a finished event into one document with AI-written
 * insights and recommendations. Falls back to the plain summary when the
 * provider is unavailable.
 */
final class ReportGenerator
{
    private const PAID_STATUSES = ['paid', 'confirmed', 'partially_refunded'];

    public function __construct(protected AICoPilotService $ai) {}

    /**
     * @return array<string, mixed>
     */
    public function generate(Event $event): array
    {
        $base = Order::withoutGlobalScopes()
            ->where('event_id', $event->id)->whereNull('deleted_at')
            ->where('currency', 'USD');

        $paid = (clone $base)->whereIn('status', self::PAID_STATUSES);
        $all = (clone $base);
        $orderIds = (clone $base)->select('id');

        $fees = (int) OrderCharge::whereIn('order_id', $orderIds)->where('currency', 'USD')
            ->whereIn('kind', OrderCharge::FEE_KINDS)->sum('amount_minor');
        $taxes = (int) OrderCharge::whereIn('order_id', $orderIds)->where('currency', 'USD')
            ->where('kind', OrderCharge::TAX_KIND)->sum('amount_minor');

        $ticketItems = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereNull('orders.deleted_at')
            ->whereNotNull('order_items.ticket_tier_id');
        $ticketsSold = (int) (clone $ticketItems)->sum('order_items.quantity');
        $ticketsChecked = (int) (clone $ticketItems)->whereNotNull('orders.checked_in_at')->sum('order_items.quantity');

        $foodItems = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)->whereNull('orders.deleted_at')
            ->whereNotNull('order_items.menu_item_id')
            ->where('order_items.line_type', '!=', OrderItem::PACKAGE);
        $foodQty = (int) (clone $foodItems)->sum('order_items.quantity');
        $foodCollected = (int) (clone $foodItems)->sum('order_items.collected_quantity');

        $gross = (int) (clone $all)->sum('total_minor');
        $refunded = (int) (clone $all)->sum('refunded_minor');
        $attendance = (int) ($event->expected_attendance ?? 0);
        $actualAttendance = $ticketsChecked > 0 ? $ticketsChecked : null;

        $money = fn (int $minor) => Money::ofMinor($minor, 'USD')->toMajorNumber();

        $report = [
            'event_id' => $event->id,
            'event_title' => $event->title,
            'generated_at' => now()->toIso8601String(),
            'executive_summary' => $this->executiveSummary($event, $all->count(), $ticketsSold, $ticketsChecked, (float) $money($gross)),
            'financial' => [
                'currency' => 'USD',
                'gross_sales' => $money($gross),
                'net_after_fees_taxes_refunds' => $money($gross - $fees - $taxes - $refunded),
                'platform_and_host_fees' => $money($fees),
                'taxes' => $money($taxes),
                'refunds' => $money($refunded),
                'paid_orders' => (clone $paid)->count(),
                'total_orders' => (clone $all)->count(),
            ],
            'attendance' => [
                'tickets_sold' => $ticketsSold,
                'tickets_checked_in' => $ticketsChecked,
                'check_in_rate_pct' => $ticketsSold > 0 ? round($ticketsChecked / $ticketsSold * 100, 1) : null,
                'expected_attendance' => $attendance > 0 ? $attendance : null,
                'actual_attendance' => $actualAttendance,
                'variance_pct' => $attendance > 0 && $actualAttendance !== null
                    ? round(($actualAttendance - $attendance) / $attendance * 100, 1) : null,
            ],
            'food' => [
                'portions_sold' => $foodQty,
                'portions_collected' => $foodCollected,
                'waste_pct' => $foodQty > 0 ? round(max(0, $foodQty - $foodCollected) / $foodQty * 100, 1) : null,
            ],
            'insights' => $this->insights($event, $ticketsSold, $ticketsChecked, $foodQty, $foodCollected, $money($gross)),
            'recommendations' => $this->recommendations($ticketsSold, $ticketsChecked, $foodQty, $foodCollected, $event),
            'ai_insights' => null,
            'ai_enhanced' => false,
        ];

        $ai = $this->aiInsights($event, $report);
        if ($ai !== null) {
            $report['ai_insights'] = $ai;
            $report['ai_enhanced'] = true;
        }

        return $report;
    }

    private function executiveSummary(Event $event, int $orders, int $tickets, int $checked, float $gross): string
    {
        $rate = $tickets > 0 ? round($checked / $tickets * 100) : 0;

        return "{$event->title} closed with {$orders} order(s), {$tickets} ticket(s) sold and {$checked} check-ins ({$rate}% of tickets used). "
            ."Gross sales reached \${$gross}. See the sections below for the full breakdown.";
    }

    /**
     * @return array<int, string>
     */
    private function insights(Event $event, int $tickets, int $checked, int $food, int $collected, float $gross): array
    {
        $insights = [];
        $rate = $tickets > 0 ? round($checked / $tickets * 100, 1) : null;
        if ($rate !== null && $rate < 70) {
            $insights[] = "Only {$rate}% of sold tickets were checked in — some buyers did not attend or tickets changed hands.";
        } elseif ($rate !== null) {
            $insights[] = "Check-in rate of {$rate}% indicates strong attendance versus tickets sold.";
        }
        if ($food > 0) {
            $waste = round(max(0, $food - $collected) / $food * 100, 1);
            $insights[] = $waste > 20
                ? "Food waste is elevated at {$waste}% of portions — tighten the prep forecast next time."
                : "Food collection kept waste to {$waste}% of portions.";
        }
        if ((int) ($event->expected_attendance ?? 0) > 0 && $checked > 0) {
            $variance = round(($checked - $event->expected_attendance) / $event->expected_attendance * 100, 1);
            $insights[] = $variance > 10
                ? "Attendance exceeded the expected headcount by {$variance}% — plan for more capacity next edition."
                : "Attendance landed within {$variance}% of the expected headcount.";
        }
        if ($insights === []) {
            $insights[] = 'The event has limited recorded activity — insights will deepen as orders and check-ins accumulate.';
        }

        return $insights;
    }

    /**
     * @return array<int, array{area: string, recommendation: string}>
     */
    private function recommendations(int $tickets, int $checked, int $food, int $collected, Event $event): array
    {
        $rec = [];
        if ($tickets > 0 && $checked / $tickets < 0.7) {
            $rec[] = ['area' => 'marketing', 'recommendation' => 'Run a reminder campaign 48h before the event and resend the digital ticket link — check-in rate suggests some buyers forgot.'];
        }
        if ($food > $collected * 1.2 && $food > 0) {
            $rec[] = ['area' => 'food', 'recommendation' => 'Reduce projected portions by ~15% or offer a pre-order cutoff to cut waste.'];
        }
        if ((int) ($event->expected_attendance ?? 0) > 0 && $checked > $event->expected_attendance * 1.1) {
            $rec[] = ['area' => 'operations', 'recommendation' => 'Attendance beat the forecast — add check-in lanes and food service capacity for the next event.'];
        }
        if ($rec === []) {
            $rec[] = ['area' => 'general', 'recommendation' => 'Publish a short thank-you recap with photos to keep attendees subscribed for the next edition.'];
        }

        return $rec;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function aiInsights(Event $event, array $report): ?string
    {
        if (! $this->ai->available()) {
            return null;
        }

        return $this->ai->complete('post_event_report',
            'You are an event analyst writing a post-event report for the host. Given the report data, write 3-5 sentences of genuine insights (what went well, what underperformed, the biggest takeaway) plus one forward-looking recommendation. Plain language, honest, no hype.',
            json_encode([
                'event' => $event->only(['title', 'category', 'date_str', 'venue_name']),
                'report' => [
                    'financial' => $report['financial'],
                    'attendance' => $report['attendance'],
                    'food' => $report['food'],
                    'insights' => $report['insights'],
                    'recommendations' => $report['recommendations'],
                ],
            ]),
            ['max_tokens' => 500, 'temperature' => 0.5]);
    }
}
