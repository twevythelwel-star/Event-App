<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\SecurityException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OrderOversightFilterRequest;
use App\Http\Requests\Admin\ReviewOrderPaymentRequest;
use App\Models\Event;
use App\Models\Order;
use App\Services\AuditLogService;
use App\Services\OrderOperationsService;
use App\Support\AdminAuthorization as Admin;
use App\Support\PaymentStatusPresenter as Status;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class OrderOversightController extends Controller
{
    public function __construct(private readonly OrderOperationsService $operations) {}

    public function index(OrderOversightFilterRequest $request): View
    {
        $admin = $request->user();

        $filters = $request->validated();

        $query = Admin::applyOrganizerScope(Order::allTenants(), $admin)
            ->with(['event' => fn ($q) => $q->allTenants()->select('id', 'title')]);

        if ($term = strtoupper(trim((string) ($filters['q'] ?? '')))) {
            $query->where(fn ($q) => $q->where('order_number', 'like', "%{$term}%")->orWhere('ticket_code', 'like', "%{$term}%"));
        }
        if ($group = $filters['status'] ?? null) {
            $query->whereIn('status', Status::statusesFor($group));
        }
        if ($method = $filters['method'] ?? null) {
            $query->where('method', $method);
        }
        if ($eventId = $filters['event'] ?? null) {
            $query->where('event_id', $eventId);
        }
        if ($from = $filters['from'] ?? null) {
            $query->where('created_at', '>=', $from);
        }
        if ($to = $filters['to'] ?? null) {
            $query->where('created_at', '<', Carbon::parse($to)->addDay());
        }

        return view('admin.orders.index', [
            'orders' => $query->latest()->paginate(25)->withQueryString(),
            'filters' => $filters,
            'groups' => Status::GROUPS,
            'events' => Admin::applyOrganizerScope(Event::allTenants(), $admin)->orderBy('title')->get(['id', 'title']),
            'canSeeCustomers' => Gate::allows(Admin::ORDER_CUSTOMER, new Order),
        ]);
    }

    public function show(Request $request, string $order): View
    {
        $record = $this->findOrder($order);
        Gate::authorize(Admin::ORDER_VIEW, $record);

        $revealCustomer = $request->boolean('reveal') && Gate::allows(Admin::ORDER_CUSTOMER, $record);
        if ($revealCustomer) {
            AuditLogService::log(
                action: 'pii_record_viewed',
                targetEntity: 'orders',
                targetId: (string) $record->id,
                details: "Customer contact details viewed for order {$record->order_number} in the administration console.",
                actor: $request->user(),
                isPiiAccess: true,
                organizerId: (string) $record->organizer_id,
                eventId: $record->event_id ? (string) $record->event_id : null,
            );
        }

        return view('admin.orders.show', [
            'order' => $record->load(['items', 'event' => fn ($q) => $q->allTenants()->select('id', 'title', 'organizer_name')]),
            'revealCustomer' => $revealCustomer,
            'canSeeCustomer' => Gate::allows(Admin::ORDER_CUSTOMER, $record),
            'canReview' => Gate::allows(Admin::PAYMENT_REVIEW, $record) && $record->status !== 'refunded',
        ]);
    }

    public function review(ReviewOrderPaymentRequest $request): RedirectResponse
    {
        $record = $request->record();

        $data = $request->validated();

        try {
            // Same validated path the host's payment desk uses: checks capability, applies the
            // transition rules, records the audit entry and notifies the customer.
            $this->operations->updatePaymentStatus($request->user(), $record, $data);
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (SecurityException) {
            abort(403);
        }

        return back()->with('success', "Order {$record->order_number} marked ".Status::label($data['status']).'.');
    }

    private function findOrder(string $id): Order
    {
        return Order::allTenants()->whereKey($id)->firstOrFail();
    }
}
