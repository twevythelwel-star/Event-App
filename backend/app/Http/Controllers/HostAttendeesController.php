<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\EventManagementService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Per-event attendee directory for hosts: a searchable, filterable list of the
 * people who bought tickets or ordered food. This is the CRM-lite view — full
 * exports remain on the GDPR export page.
 */
class HostAttendeesController extends Controller
{
    public function index(Request $request, string $event): View
    {
        $eventModel = app(EventManagementService::class)->findEvent($request->user(), $event);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'max:30'],
            'attendance' => ['nullable', 'in:attended,not_attended'],
        ]);

        $query = Order::allTenants()->where('event_id', $eventModel->id)
            ->with('user:id,name,email')
            ->latest('created_at');

        if ($term = trim((string) ($filters['q'] ?? ''))) {
            $query->where(fn ($q) => $q
                ->where('customer_name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")
                ->orWhere('guest_name', 'like', "%{$term}%")
                ->orWhere('guest_email', 'like', "%{$term}%")
                ->orWhere('order_number', 'like', "%{$term}%")
                ->orWhere('ticket_code', 'like', "%{$term}%"));
        }
        if ($status = $filters['status'] ?? null) {
            $query->where('status', $status);
        }
        if (($filters['attendance'] ?? null) === 'attended') {
            $query->whereNotNull('checked_in_at');
        } elseif (($filters['attendance'] ?? null) === 'not_attended') {
            $query->whereNull('checked_in_at');
        }

        $orders = $query->paginate(30)->withQueryString();

        $stats = [
            'total' => Order::allTenants()->where('event_id', $eventModel->id)->count(),
            'attended' => Order::allTenants()->where('event_id', $eventModel->id)->whereNotNull('checked_in_at')->count(),
            'accounts' => Order::allTenants()->where('event_id', $eventModel->id)->whereNotNull('user_id')->distinct()->count('user_id'),
            'guests' => Order::allTenants()->where('event_id', $eventModel->id)->where('is_guest_order', true)->count(),
        ];

        return view('host.attendees', [
            'eventModel' => $eventModel,
            'orders' => $orders,
            'filters' => $filters,
            'stats' => $stats,
            'statuses' => ['pending', 'paid', 'partially_paid', 'confirmed', 'partially_refunded', 'refunded', 'rejected', 'cancelled', 'expired'],
        ]);
    }
}
