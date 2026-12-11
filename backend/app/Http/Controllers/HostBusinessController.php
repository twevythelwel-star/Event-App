<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventExpense;
use App\Models\EventIncident;
use App\Models\Ingredient;
use App\Models\Order;
use App\Models\VendorApplication;
use App\Support\BusinessSuite;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Business Suite: the portfolio-level business-management hub for
 * professional organizers. Aggregates real records across every event the
 * host's Suite-enabled organizers run, and deep-links into the per-event
 * tools (finances, CRM, vendors, inventory, marketing, AI).
 */
class HostBusinessController extends Controller
{
    private const SETTLED = ['paid', 'partially_refunded', 'confirmed'];

    public function index(Request $request): View
    {
        $organizers = BusinessSuite::enabledOrganizers($request->user());
        $enabled = $organizers->isNotEmpty();
        $orgIds = $organizers->pluck('id');

        $stats = null;
        $topEvents = collect();
        if ($enabled) {
            $eventIds = Event::withoutGlobalScopes()->whereIn('organizer_id', $orgIds)->whereNull('deleted_at')->pluck('id');

            // Revenue & expenses per currency — never summed across currencies.
            $revenue = Order::withoutGlobalScopes()->whereIn('event_id', $eventIds)->whereIn('status', self::SETTLED)
                ->selectRaw('currency, SUM(total_minor) - SUM(refunded_minor) as net_minor, COUNT(*) as orders')
                ->groupBy('currency')->get();
            $expenses = EventExpense::whereIn('event_id', $eventIds)->where('status', 'paid')
                ->selectRaw('currency, SUM(amount_minor) as total_minor')->groupBy('currency')->get();

            $stats = [
                'events' => $eventIds->count(),
                'upcoming_events' => Event::withoutGlobalScopes()->whereIn('id', $eventIds)
                    ->where('status', 'published')
                    ->where(fn ($q) => $q->whereNull('event_date_iso')->orWhereDate('event_date_iso', '>=', now()->toDateString()))
                    ->count(),
                'orders' => Order::withoutGlobalScopes()->whereIn('event_id', $eventIds)->whereIn('status', self::SETTLED)->count(),
                'customers' => Order::withoutGlobalScopes()->whereIn('event_id', $eventIds)->whereIn('status', self::SETTLED)
                    ->whereNotNull('user_id')->distinct()->count('user_id'),
                'pending_payments' => Order::withoutGlobalScopes()->whereIn('event_id', $eventIds)
                    ->whereIn('status', ['payment_submitted', 'under_verification', 'pending_verification', 'awaiting_payment'])->count(),
                'open_incidents' => EventIncident::whereIn('event_id', $eventIds)->where('status', 'open')->count(),
                'low_stock' => Ingredient::whereIn('event_id', $eventIds)->where('is_active', true)->get()
                    ->filter->isLow()->count(),
                'vendors' => VendorApplication::whereIn('event_id', $eventIds)->where('status', 'approved')->count(),
                'revenue' => $revenue,
                'expenses' => $expenses,
            ];

            // Top events by settled revenue (per-currency, take the primary).
            $topEvents = Order::withoutGlobalScopes()->whereIn('orders.event_id', $eventIds)->whereIn('orders.status', self::SETTLED)
                ->join('events', 'events.id', '=', 'orders.event_id')
                ->selectRaw('events.id, events.title, events.currency, SUM(orders.total_minor) - SUM(orders.refunded_minor) as net_minor, COUNT(*) as orders')
                ->groupBy('events.id', 'events.title', 'events.currency')
                ->orderByDesc('net_minor')->limit(5)->get();
        }

        return view('host.business-suite', [
            'organizers' => $organizers,
            'enabled' => $enabled,
            'stats' => $stats,
            'topEvents' => $topEvents,
        ]);
    }
}
