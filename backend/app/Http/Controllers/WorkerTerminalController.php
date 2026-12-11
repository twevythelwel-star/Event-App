<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\EventWorkerRole;
use App\Exceptions\SecurityException;
use App\Http\Requests\RecordCashPaymentRequest;
use App\Http\Requests\TicketVerificationRequest;
use App\Http\Requests\UpdateFulfillmentRequest;
use App\Http\Requests\WalkUpSaleRequest;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Ticket;
use App\Services\AuditLogService;
use App\Services\CashLedgerService;
use App\Services\Checkout\WalkUpSaleService;
use App\Services\EventQr\EventQrService;
use App\Services\EventWorkerService;
use App\Services\OrderOperationsService;
use App\Services\OrderPlacementException;
use App\Services\Passes\PassService;
use App\Support\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkerTerminalController extends Controller
{
    /**
     * Display the dynamic worker terminal tailored to the active assignment.
     */
    public function index(Request $request, Event $event): View
    {
        // Assignment is validated by RequireActiveWorkerAssignment middleware
        $assignment = $request->attributes->get('worker_assignment');

        if (! $assignment) {
            abort(403, 'You are not assigned to this event.');
        }

        // A staff role with nothing to do at the terminal (e.g. a custom role with no permissions granted yet) does
        // not get the page; the event's host and managers always do.
        $terminalActions = ['scan_qr_tickets', 'record_cash_received', 'verify_payments', 'view_assigned_food_items', 'mark_quantities_collected', 'oversee_assigned_operations'];
        if (! $request->attributes->get('worker_runs_event')
            && ! collect($terminalActions)->contains(fn (string $action) => $assignment->canPerform($action))) {
            abort(403, 'Your staff role has no terminal permissions for this event. Ask the event host to grant them.');
        }

        // Active role defaults to assignment role or event_host
        $activeRole = $assignment->worker_role ?? EventWorkerRole::EVENT_SUPERVISOR;

        return view('dashboards.worker-terminal', [
            'event' => $event,
            'assignment' => $assignment,
            'workerRole' => $activeRole,
            // The event's host and its organizer's managers run the event: every desk, whatever the staff role.
            'runsEvent' => (bool) $request->attributes->get('worker_runs_event'),
            'station' => $assignment->station_assignment ?? 'all',
            'stats' => $activeRole === EventWorkerRole::EVENT_SUPERVISOR ? $this->supervisorStats($event) : null,
            'posCatalog' => app(WalkUpSaleService::class)->catalog($event),
        ]);
    }

    /**
     * Walk-up Box Office / Kitchen POS: sell tickets and food to a buyer at the desk and take their cash in one step.
     */
    public function walkUpSale(WalkUpSaleRequest $request, Event $event, WalkUpSaleService $sales): RedirectResponse
    {
        $back = route('worker.terminal', $event->id).'#walk-up-pos';

        try {
            $sale = $sales->sell($request->user(), $event, [
                'customer_name' => (string) $request->validated('customer_name'),
                'customer_phone' => (string) $request->validated('customer_phone'),
                'email' => $request->validated('email'),
                'items' => array_values((array) $request->validated('items')),
                'amount_tendered' => $request->validated('amount_tendered'),
                'waiver_accepted' => $request->boolean('waiver_accepted'),
                'registration_answers' => (array) $request->validated('registration_answers', []),
                'idempotency_key' => $request->validated('idempotency_key'),
            ]);
        } catch (OrderPlacementException|\InvalidArgumentException|SecurityException $e) {
            return redirect($back)->withInput()->with('pos_error', $e->getMessage());
        }

        $order = $sale['order'];

        return redirect($back)->with('pos_sale', [
            'order_number' => $order->order_number,
            'ticket_code' => $order->ticket_code,
            'customer_name' => $order->customer_name,
            'total' => Money::formatMinor((int) $order->total_minor, (string) $order->currency),
            'change' => Money::formatMinor($sale['change_minor'], (string) $order->currency),
            'receipt_number' => $sale['receipt']?->receipt_number,
            'tickets' => (int) $order->tickets()->count(),
        ]);
    }

    /**
     * Ticket check-in. The QR on a ticket carries its secret token, and that is what admits a guest.
     * A typed ticket code or order number is printed on receipts and staff screens, so it is not proof of a
     * ticket on its own: only a supervisor (or the event's host or a system administrator) may admit by it,
     * and that admission is audited as a manual check.
     */
    public function scanTicket(TicketVerificationRequest $request, Event $event): JsonResponse
    {
        $user = $request->user();
        $assignment = $request->attributes->get('worker_assignment');
        $code = trim((string) $request->input('ticket_code'));

        // Architecture A vs B guardrail: Public Event QR codes are promotional only and must NEVER admit anyone
        if (EventQrService::isPromotionalEventQrPayload($code)) {
            $reason = 'Promotional Event QR scanned — DO NOT ADMIT. Public event QR codes only open the event page and cannot admit guests.';
            AuditLogService::log(
                action: 'ticket_redemption_rejected',
                targetEntity: 'events',
                targetId: (string) $event->id,
                details: "Public promotional event QR scanned at gate by {$user->email} ({$code}). Reason: {$reason}",
                actor: $user,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id
            );

            return response()->json([
                'success' => false,
                'valid' => false,
                'already_admitted' => false,
                'promotional_qr_rejected' => true,
                'reason_code' => 'promotional_qr',
                'rejection_reason' => $reason,
                'error' => $reason,
            ], 422);
        }

        if (str_starts_with($code, PassService::TOKEN_PREFIX)) {
            $passResult = app(PassService::class)->verifyGate(
                $code,
                $event,
                $user,
                false,
                $request->validated('scan_request_id')
            );

            if (! $passResult['valid'] && ($passResult['rejection_reason'] ?? '') === 'No pass matches that code.') {
                return response()->json(array_merge($passResult, [
                    'reason_code' => 'invalid_ticket',
                    'error' => $passResult['rejection_reason'],
                ]), 404);
            }

            if (! empty($passResult['ticket'])) {
                $passResult['ticket']['customer_name'] ??= $passResult['ticket']['holder_name'] ?? null;
                $passResult['ticket']['party_size'] ??= 1;
                $passResult['ticket']['ticket_summary'] ??= '1 × '.($passResult['ticket']['pass_name'] ?? 'Event Pass');
            }

            if (! $passResult['valid']) {
                $passResult['reason_code'] ??= ! empty($passResult['already_admitted']) ? 'already_admitted' : 'invalid_pass';
                $passResult['error'] ??= $passResult['rejection_reason'];
            }

            return response()->json($passResult);
        }

        $isToken = str_starts_with($code, 'tok_');

        // Individual ticket credentials admit exactly one guest. Resolve them before
        // the order-level lookup so a per-ticket QR never falls through to the
        // whole-order pass.
        if ($isToken) {
            $ticketCredential = Ticket::findByRawToken($code);
            if ($ticketCredential !== null) {
                $credentialOrder = $ticketCredential->order;
                if ($credentialOrder === null || (string) $credentialOrder->event_id !== (string) $event->id) {
                    AuditLogService::log(
                        action: 'ticket_redemption_rejected',
                        targetEntity: 'events',
                        targetId: (string) $event->id,
                        details: "Individual ticket credential for another event rejected at gate by {$user->email}.",
                        actor: $user,
                        organizerId: (string) $event->organizer_id,
                        eventId: (string) $event->id
                    );

                    return response()->json([
                        'success' => false,
                        'valid' => false,
                        'already_admitted' => false,
                        'reason_code' => 'invalid_ticket',
                        'error' => 'No ticket for this event matches that code.',
                    ], 404);
                }

                try {
                    return response()->json(EventWorkerService::scanAndValidateTicketUnit(
                        $user,
                        $ticketCredential,
                        (string) $event->id,
                        $request->validated('scan_request_id')
                    ));
                } catch (SecurityException $e) {
                    return response()->json(['success' => false, 'reason_code' => 'unauthorized_scanner', 'error' => $e->getMessage()], 403);
                }
            }
        }

        if (! $isToken && $assignment->worker_role !== EventWorkerRole::EVENT_SUPERVISOR) {
            AuditLogService::log(
                action: 'ticket_redemption_rejected',
                targetEntity: 'events',
                targetId: (string) $event->id,
                details: "Manual non-QR code entry attempted by non-supervisor {$user->email} at event {$event->id}.",
                actor: $user,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id
            );

            return response()->json([
                'success' => false,
                'valid' => false,
                'reason_code' => 'unauthorized_manual_entry',
                'error' => 'Scan the QR code on the ticket. A typed ticket code or order number needs a supervisor.',
            ], 403);
        }

        $order = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->when($isToken,
                fn ($q) => $q->whereTicketToken($code),
                fn ($q) => $q->where(fn ($w) => $w->where('ticket_code', $code)->orWhere('order_number', $code)))
            ->first();

        if (! $order) {
            AuditLogService::log(
                action: 'ticket_redemption_rejected',
                targetEntity: 'events',
                targetId: (string) $event->id,
                details: "Unrecognized, fake, or replaced ticket code/token rejected at gate by {$user->email}.",
                actor: $user,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id
            );

            return response()->json([
                'success' => false,
                'valid' => false,
                'reason_code' => 'invalid_ticket',
                'error' => 'No ticket for this event matches that code.',
            ], 404);
        }

        try {
            $admitQty = $request->validated('admit_quantity') !== null ? (int) $request->validated('admit_quantity') : null;
            $scanResult = EventWorkerService::scanAndValidateTicket($user, $order, (string) $event->id,
                manual: ! $isToken, requestId: $request->validated('scan_request_id'), admitQuantity: $admitQty);

            return response()->json($scanResult);
        } catch (SecurityException $e) {
            return response()->json(['success' => false, 'reason_code' => 'unauthorized_scanner', 'error' => $e->getMessage()], 403);
        }
    }

    /**
     * Record cash received at the event (Payment Clerk). Goes through the cash ledger, which locks the order,
     * caps the amount at the outstanding balance, enforces the order's currency and writes the audit record.
     */
    public function recordCash(RecordCashPaymentRequest $request, Event $event, CashLedgerService $ledger): JsonResponse
    {
        $user = $request->user();
        $assignment = $request->attributes->get('worker_assignment');

        $order = Order::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->when($request->filled('order_id'),
                fn ($q) => $q->whereKey($request->input('order_id')),
                fn ($q) => $q->where('order_number', trim((string) $request->input('order_number'))))
            ->first();

        if (! $order) {
            return response()->json(['success' => false, 'error' => 'No order with that number for this event.'], 404);
        }

        // Policy check
        if (! $user->can('recordCashPayment', [$order, $assignment])) {
            return response()->json(['success' => false, 'error' => 'Permission denied.'], 403);
        }

        try {
            $result = $ledger->recordReceipt($user, [
                'order_id' => $order->id,
                'amount' => $request->input('amount'),
                'notes' => $request->input('notes'),
            ]);
        } catch (SecurityException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['success' => false, 'error' => 'No order with that number for this event.'], 404);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        $paidOrder = $result['order'];

        return response()->json([
            'success' => true,
            'receipt_number' => $result['receipt']->receipt_number,
            'order_number' => $paidOrder->order_number,
            'currency' => $paidOrder->currency,
            'amount_paid' => $paidOrder->money('amount_paid_minor')->toMajorNumber(),
            'balance' => $paidOrder->money('total_minor')->minus($paidOrder->money('amount_paid_minor'))->max(Money::zero($paidOrder->currency))->toMajorNumber(),
            'amount_paid_minor' => (int) $paidOrder->amount_paid_minor,
            'balance_minor' => $paidOrder->balanceMinor(),
            'status' => $paidOrder->status,
        ]);
    }

    /**
     * Food station lookup: find an order at this event by ticket code, QR token or order number,
     * and list its food lines with what is left to hand over. No prices or payment details.
     */
    public function lookupOrder(Request $request, Event $event): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:80']]);

        $assignment = $request->attributes->get('worker_assignment');

        $order = $this->findEventOrder($event, (string) $request->input('code'));
        if (! $order) {
            return response()->json(['success' => false, 'error' => 'No order with that code for this event.'], 404);
        }

        return response()->json(['success' => true, 'order' => $this->foodView($order, $assignment->station_assignment ?? 'all')]);
    }

    /**
     * Current paid or cash-authorized kitchen work for the assigned station. The queue is a workload view only;
     * staff still verify the order and remaining quantities through lookup before handing anything over.
     */
    public function foodQueue(Request $request, Event $event): JsonResponse
    {
        $assignment = $request->attributes->get('worker_assignment');
        $station = $assignment->station_assignment ?? 'all';

        $orders = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->where(function ($query): void {
                $query->whereIn('status', ['paid', 'confirmed', 'partially_refunded'])
                    ->orWhere('authorized_unpaid', true);
            })
            ->with('items')
            ->oldest('created_at')
            ->limit(100)
            ->get()
            ->filter(fn (Order $order) => $order->isEligibleForHandover())
            ->map(function (Order $order) use ($station): ?array {
                $items = $order->items
                    ->filter(fn (OrderItem $item) => $item->isHandoverItem() && $item->isServedAt($station)
                        && (int) $item->collected_quantity < (int) $item->quantity)
                    ->map(fn (OrderItem $item) => [
                        'id' => $item->id,
                        'name' => $item->name,
                        'category' => $item->category,
                        'quantity' => (int) $item->quantity,
                        'collected' => (int) $item->collected_quantity,
                        'remaining' => $item->remaining_quantity,
                        'preparation_status' => $item->preparation_status ?? 'pending',
                        'estimated_prep_minutes' => $item->prep_minutes,
                        'special_instructions' => $item->special_instructions,
                        'options' => $item->selected_options_summary ?? [],
                    ])->values()->all();

                if ($items === []) {
                    return null;
                }

                return [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'customer_first_name' => strtok((string) $order->customer_name, ' ') ?: 'Guest',
                    'fulfillment_status' => $order->fulfillment_status,
                    'created_at' => $order->created_at?->toIso8601String(),
                    'items' => $items,
                ];
            })
            ->filter()
            ->values();

        return response()->json(['success' => true, 'station' => $station, 'orders' => $orders]);
    }

    /**
     * Partial and full food collection for Food Station Worker. Goes through the same handover service as the
     * host screens: the item row is locked, quantities are capped, unpaid orders are refused and every handover
     * is written to the handover audit log.
     */
    public function collectFood(UpdateFulfillmentRequest $request, Event $event, OrderOperationsService $operations): JsonResponse
    {
        $user = $request->user();
        $assignment = $request->attributes->get('worker_assignment');

        $order = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->whereKey($request->input('order_id'))
            ->first();
        if (! $order) {
            return response()->json(['success' => false, 'error' => 'No such order for this event.'], 404);
        }

        $item = OrderItem::where('id', $request->input('order_item_id'))->where('order_id', $order->id)->first();
        if (! $item || ! $item->isHandoverItem()) {
            return response()->json(['success' => false, 'error' => 'That food item is not on this order.'], 422);
        }

        // A worker assigned to one station only hands over that station's items (station = item category)
        $station = $assignment->station_assignment ?? 'all';
        if (! $item->isServedAt($station)) {
            return response()->json(['success' => false, 'error' => "This item is not served at the {$station} station."], 403);
        }

        try {
            $result = $operations->recordHandover($user, $order, $item->id, (int) $request->input('quantity'), [
                'action_type' => 'collection',
                'station' => $station,
            ]);
        } catch (SecurityException $e) {
            AuditLogService::log(
                action: 'food_handover_rejected',
                targetEntity: 'orders',
                targetId: (string) $order->id,
                details: "Food handover denied for item {$item->id} on order {$order->order_number} by {$user->email}: {$e->getMessage()}",
                actor: $user,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id,
                outcome: 'denied'
            );

            return response()->json(['success' => false, 'error' => $e->getMessage()], 403);
        } catch (\InvalidArgumentException $e) {
            // Includes over-quantity attempts and unpaid-order handovers: a fraud signal worth auditing.
            AuditLogService::log(
                action: 'food_handover_rejected',
                targetEntity: 'orders',
                targetId: (string) $order->id,
                details: "Food handover rejected for item {$item->id} on order {$order->order_number} by {$user->email}: {$e->getMessage()}",
                actor: $user,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id,
                outcome: 'rejected'
            );

            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'order' => $this->foodView($result['order'], $station)]);
    }

    /**
     * Live supervisor figures as JSON so the terminal can poll without a full reload.
     * Restricted to anyone who oversees operations at this event.
     */
    public function stats(Request $request, Event $event): JsonResponse
    {
        $assignment = $request->attributes->get('worker_assignment');
        $runsEvent = (bool) $request->attributes->get('worker_runs_event');
        $mayOversee = $runsEvent
            || ($assignment !== null && ($assignment->worker_role === EventWorkerRole::EVENT_SUPERVISOR
                || $assignment->canPerform('oversee_assigned_operations')));

        if (! $mayOversee) {
            return response()->json(['error' => 'Supervisor access is required for live stats.'], 403);
        }

        return response()->json(['success' => true, 'stats' => $this->supervisorStats($event)]);
    }

    /**
     * Orders at this event whose submitted payments (transfers, wallets, references)
     * are waiting for a decision. Payment details only — no unrelated customer data.
     * Available to staff who verify payments or record cash at the desk.
     */
    public function pendingPayments(Request $request, Event $event): JsonResponse
    {
        $assignment = $request->attributes->get('worker_assignment');
        $runsEvent = (bool) $request->attributes->get('worker_runs_event');
        $mayReview = $runsEvent || ($assignment !== null
            && ($assignment->canPerform('verify_payments') || $assignment->canPerform('record_cash_received')));

        if (! $mayReview) {
            return response()->json(['error' => 'Payment desk access is required.'], 403);
        }

        $orders = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->whereIn('status', ['payment_submitted', 'under_verification'])
            ->latest('updated_at')->limit(50)->get();

        return response()->json([
            'success' => true,
            'can_verify' => $runsEvent || ($assignment !== null && $assignment->canPerform('verify_payments')),
            'orders' => $orders->map(fn (Order $o) => [
                'id' => $o->id,
                'order_number' => $o->order_number,
                'customer_name' => $o->customer_name,
                'method' => $o->method,
                'payment_reference' => $o->payment_reference,
                'sender_name' => $o->sender_name,
                'currency' => $o->currency,
                'total_minor' => (int) $o->total_minor,
                'amount_paid_minor' => (int) $o->amount_paid_minor,
                'balance_minor' => $o->balanceMinor(),
                'total_formatted' => Money::formatMinor((int) $o->total_minor, (string) $o->currency),
                'balance_formatted' => Money::formatMinor($o->balanceMinor(), (string) $o->currency),
                'status' => $o->status,
                'submitted_at' => $o->updated_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    private function findEventOrder(Event $event, string $code): ?Order
    {
        $code = trim($code);

        return Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->where(fn ($q) => $q->whereTicketToken($code)
                ->orWhere('ticket_code', $code)
                ->orWhere('order_number', $code))
            ->with('items')
            ->first();
    }

    /** What a food station may see of an order: its number, first name, payment state and food lines. */
    private function foodView(Order $order, string $station): array
    {
        $order->loadMissing('items');

        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'customer_first_name' => strtok((string) $order->customer_name, ' ') ?: 'Guest',
            'payment_verified' => $order->isEligibleForHandover(),
            'items' => $order->items
                // Package lines are shown through their items, each handed over at its own station.
                ->filter(fn (OrderItem $item) => $item->isHandoverItem())
                ->map(fn (OrderItem $item) => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'options' => $item->selected_options_summary,
                    'part_of' => $item->line_type === OrderItem::COMPONENT ? ($item->selected_options_summary[0] ?? null) : null,
                    'preparation_status' => $item->preparation_status ?? 'pending',
                    'estimated_prep_minutes' => $item->prep_minutes,
                    'payment_status' => $item->payment_status,
                    'quantity' => (int) $item->quantity,
                    'collected' => (int) $item->collected_quantity,
                    'remaining' => max(0, (int) $item->quantity - (int) $item->collected_quantity),
                    'category' => $item->category,
                    'at_this_station' => $item->isServedAt($station),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Live figures for the supervisor desk: tickets admitted, food handed over, and staff on shift.
     *
     * @return array{tickets_admitted: int, tickets_valid: int, portions_collected: int, portions_ordered: int, staff_on_shift: int}
     */
    private function supervisorStats(Event $event): array
    {
        $orders = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->whereNotIn('status', ['refunded', 'rejected', 'cancelled', 'expired'])
            ->with('items')
            ->get();

        $ticketOrders = $orders->filter(fn (Order $o) => $o->items->contains(fn (OrderItem $i) => $i->ticket_tier_id !== null));
        $foodItems = $orders->filter(fn (Order $o) => $o->isEligibleForHandover())
            ->flatMap(fn (Order $o) => $o->items->filter(fn (OrderItem $i) => $i->isHandoverItem()));

        return [
            'tickets_admitted' => $ticketOrders->whereNotNull('checked_in_at')->count(),
            'tickets_valid' => $ticketOrders->filter(fn (Order $o) => in_array($o->status, ['paid', 'confirmed'], true))->count(),
            'portions_collected' => (int) $foodItems->sum('collected_quantity'),
            'portions_ordered' => (int) $foodItems->sum('quantity'),
            'staff_on_shift' => EventWorkerAssignment::withoutGlobalScopes()
                ->where('event_id', $event->id)
                ->where('is_active', true)
                ->get()
                ->filter(fn (EventWorkerAssignment $a) => $a->isCurrentlyActive())
                ->count(),
        ];
    }
}
