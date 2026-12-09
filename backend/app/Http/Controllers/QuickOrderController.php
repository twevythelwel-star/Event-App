<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\QuickOrderRequest;
use App\Models\Event;
use App\Services\Checkout\QuickOrderService;
use App\Services\EventManagementService;
use App\Services\OrderPlacementException;
use App\Services\Payments\StripeConnectService;
use App\Support\QrCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * 1-tap mid-event ordering: an attendee scans a table card (or opens the link from their ticket), picks dishes
 * and pays with Apple Pay / Google Pay. Hosts print the table cards.
 */
class QuickOrderController extends Controller
{
    public function show(Request $request, string $event, QuickOrderService $quickOrders): View
    {
        $model = $this->event($event);
        abort_unless($quickOrders->isAttendee($request->user(), $model), 403, 'Quick ordering is for ticket holders of this event.');
        $table = $request->query('table');
        $table = is_string($table) && preg_match('/^[A-Za-z0-9 \-]{1,20}$/', $table) ? $table : null;

        return view('checkout.quick-order', [
            'event' => $model,
            'menu' => $quickOrders->menu($model),
            'table' => $table,
            'closedReason' => $quickOrders->closedReason($model),
            'publishableKey' => app(StripeConnectService::class)->publishableKey(),
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function quote(QuickOrderRequest $request, string $event, QuickOrderService $quickOrders): JsonResponse
    {
        $model = $this->attendeeEvent($request, $event, $quickOrders);

        return response()->json($quickOrders->quote($model, $request->user(), $request->quantities(), $request->table()));
    }

    public function place(QuickOrderRequest $request, string $event, QuickOrderService $quickOrders): JsonResponse
    {
        $model = $this->attendeeEvent($request, $event, $quickOrders);
        if ($reason = $quickOrders->closedReason($model)) {
            return response()->json(['message' => $reason], 422);
        }

        try {
            $placed = $quickOrders->place($model, $request->user(), $request->quantities(), $request->table(),
                (string) ($request->validated('idempotency_key') ?? Str::uuid()));
        } catch (OrderPlacementException|\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Phone payment is not available right now. Order at a food stand instead.'], 503);
        }

        return response()->json([
            'client_secret' => $placed['client_secret'],
            'total_minor' => (int) $placed['order']->total_minor,
            'return_url' => route('tickets.show', $placed['order']),
            'card_url' => route('tickets.pay-card', $placed['order']),
        ]);
    }

    /** Host: printable table cards whose QR opens quick ordering with the table filled in. */
    public function tableCards(Request $request, string $event): View
    {
        $model = app(EventManagementService::class)->findEvent($request->user(), $event);
        $data = $request->validate(['from' => ['nullable', 'integer', 'min:1', 'max:999'], 'to' => ['nullable', 'integer', 'min:1', 'max:999']]);
        $from = (int) ($data['from'] ?? 1);
        $to = max($from, min($from + 99, (int) ($data['to'] ?? $from + 19)));

        $cards = collect(range($from, $to))->map(fn (int $number) => [
            'table' => (string) $number,
            'qr' => QrCode::svg(route('events.quick-order', [$model->id, 'table' => $number]), 150, 'Order from table '.$number),
        ]);

        return view('checkout.table-cards', ['event' => $model, 'cards' => $cards, 'from' => $from, 'to' => $to]);
    }

    private function event(string $eventId): Event
    {
        return Event::withoutGlobalScopes()->where('status', 'published')->findOrFail($eventId);
    }

    private function attendeeEvent(Request $request, string $eventId, QuickOrderService $quickOrders): Event
    {
        $model = $this->event($eventId);
        abort_unless($quickOrders->isAttendee($request->user(), $model), 403);

        return $model;
    }
}
