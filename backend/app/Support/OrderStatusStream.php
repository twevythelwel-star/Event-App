<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Controllers\Api\OrderStatusController;
use App\Models\Order;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One server-sent "order.status" event for a ticket page. The response ends
 * after one event and asks the browser to reconnect in five seconds, so an
 * EventSource keeps the page current (payment confirmed, food preparing,
 * ready for pickup) without holding a PHP worker open.
 */
class OrderStatusStream
{
    public static function response(Order $order): StreamedResponse
    {
        $order->refresh();
        $fulfillment = (string) ($order->fulfillment_status ?? 'unprepared');

        $payload = json_encode([
            'id' => (string) $order->id,
            'status' => (string) $order->status,
            'fulfillment_status' => $fulfillment,
            'fulfillment_label' => OrderStatusController::FULFILLMENT_LABELS[$fulfillment] ?? ucwords(str_replace('_', ' ', $fulfillment)),
            'all_handed_over' => (bool) $order->all_handed_over,
            'updated_at' => $order->updated_at?->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES);

        return response()->stream(function () use ($payload): void {
            echo "retry: 5000\n";
            echo "event: order.status\n";
            echo "data: {$payload}\n\n";
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            flush();
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
