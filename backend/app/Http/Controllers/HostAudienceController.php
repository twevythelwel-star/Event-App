<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\Event;
use App\Models\EventReview;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\UserPoints;
use App\Services\EventManagementService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Audience Intelligence: aggregate, read-only analytics over the organizer's
 * real order data — repeat customers, event/category appeal, best-selling
 * ticket tiers and food items, and promotion performance.
 *
 * Privacy: every figure is scoped to orders belonging to organizers this user
 * manages. Guest-checkout orders (no user account) are excluded from per-person
 * rows but still count in event/tier/food aggregates. No messaging is sent from
 * this page; marketing sends remain gated by the recipient's notification
 * preferences elsewhere in the app.
 */
class HostAudienceController extends Controller
{
    private const LAPSED_DAYS = 180;

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->hasRole(AccountType::EVENT_HOST) || $user->hasRole(AccountType::SYSTEM_ADMIN), 403);

        [$orders, $organizerIds] = $this->scopedOrders($user);
        $events = $this->scopedEvents($organizerIds);
        $eventTitles = $events->pluck('title', 'id');
        $eventCategories = $events->mapWithKeys(fn ($e) => [$e->id => $e->category])->filter();

        // ---- Per-customer aggregates (registered customers only) ----
        $customers = [];
        foreach ($orders->whereNotNull('user_id')->groupBy('user_id') as $userId => $userOrders) {
            $first = $userOrders->sortBy('created_at')->first();
            $last = $userOrders->sortByDesc('created_at')->first();
            $spend = [];
            foreach ($userOrders as $o) {
                $cur = $o->currency ?: 'USD';
                $spend[$cur] = ($spend[$cur] ?? 0) + (int) $o->total_minor;
            }
            $customers[$userId] = [
                'user' => $userOrders->first()->user,
                'orders' => $userOrders->count(),
                'events' => $userOrders->pluck('event_id')->unique()->count(),
                'spend' => $spend,
                'first_order' => $first?->created_at,
                'last_order' => $last?->created_at,
                'checked_in' => $userOrders->whereNotNull('checked_in_at')->count(),
                'primary_currency' => array_key_first($spend) ?: 'USD',
            ];
        }

        $customerRows = collect($customers)->map(function (array $c, $userId) {
            $c['segment'] = $this->segment($c);
            $c['user_id'] = $userId;
            unset($c['user']);

            return $c;
        })->sortByDesc(fn ($c) => [$c['segment'] === 'VIP' ? 3 : ($c['segment'] === 'Regular' ? 2 : 1), $c['orders']])->values();

        // Loyalty points and profiles for the visible customers (two queries total).
        $customerIds = $customerRows->pluck('user_id');
        $points = UserPoints::whereIn('user_id', $customerIds)->pluck('lifetime_points', 'user_id');
        $profiles = User::whereIn('id', $customerIds)->get(['id', 'name', 'email'])->keyBy('id');
        $customerRows = $customerRows->map(function ($c) use ($points, $profiles) {
            $c['lifetime_points'] = (int) ($points[$c['user_id']] ?? 0);
            $c['name'] = $profiles[$c['user_id']]->name ?? 'Customer';
            $c['email'] = $profiles[$c['user_id']]->email ?? '';

            return $c;
        });

        // ---- Event-level intelligence ----
        $settledIds = $orders->whereIn('status', ['paid', 'partially_refunded', 'confirmed'])->pluck('id');
        $items = $settledIds->isEmpty() ? collect() : OrderItem::whereIn('order_id', $settledIds)->get(['order_id', 'ticket_tier_id', 'menu_item_id', 'name', 'category', 'quantity', 'line_total_minor', 'line_type']);

        // Order items don't carry event_id directly — join via orders.
        $orderEvent = $orders->pluck('event_id', 'id');
        $items = $items->map(function ($i) use ($orderEvent) {
            $i->event_id = $orderEvent[$i->order_id] ?? null;

            return $i;
        })->whereNotNull('event_id');

        $topTiers = $items->whereNotNull('ticket_tier_id')->groupBy('name')
            ->map(fn ($g) => ['name' => $g->first()->name, 'units' => (int) $g->sum('quantity'), 'revenue_minor' => (int) $g->sum('line_total_minor')])
            ->sortByDesc('units')->take(10)->values();

        $topFood = $items->whereNotNull('menu_item_id')->where('line_type', '!=', OrderItem::PACKAGE)
            ->groupBy('name')
            ->map(fn ($g) => ['name' => $g->first()->name, 'units' => (int) $g->sum('quantity'), 'revenue_minor' => (int) $g->sum('line_total_minor')])
            ->sortByDesc('units')->take(10)->values();

        // Repeat-customer share per event.
        $eventCustomers = $orders->whereNotNull('user_id')->groupBy('event_id')
            ->map(fn ($os) => $os->pluck('user_id')->unique());
        $allCustomerEvents = $orders->whereNotNull('user_id')->groupBy('user_id')
            ->map(fn ($os) => $os->pluck('event_id')->unique());
        $repeatShare = $eventCustomers->map(function ($customerIds, $eventId) use ($allCustomerEvents) {
            $repeat = $customerIds->filter(fn ($uid) => ($allCustomerEvents[$uid] ?? collect())->count() > 1)->count();

            return ['event_id' => $eventId, 'customers' => $customerIds->count(), 'repeat' => $repeat,
                'rate' => $customerIds->count() ? (int) round(($repeat / $customerIds->count()) * 100) : 0];
        })->sortByDesc('rate')->take(8)->values()
            ->map(fn ($r) => $r + ['title' => $eventTitles[$r['event_id']] ?? 'Event']);

        // Promotion performance: redemptions per discount code across these organizers' events.
        $codeIds = DiscountCode::withoutGlobalScopes()->whereIn('event_id', $events->pluck('id'))->pluck('id');
        $promoRows = $codeIds->isEmpty() ? collect() : DiscountRedemption::whereIn('discount_code_id', $codeIds)
            ->selectRaw('discount_code_id, COUNT(*) as redemptions, SUM(amount_minor) as discount_minor')
            ->groupBy('discount_code_id')->get();
        $codes = DiscountCode::withoutGlobalScopes()->whereIn('id', $codeIds)->get(['id', 'code', 'kind', 'amount'])->keyBy('id');
        $promotions = $promoRows->map(fn ($r) => [
            'code' => $codes[$r->discount_code_id]->code ?? '—',
            'kind' => $codes[$r->discount_code_id]->kind ?? '',
            'redemptions' => (int) $r->redemptions,
            'discount_minor' => (int) $r->discount_minor,
        ])->sortByDesc('redemptions')->take(10)->values();

        // Category appeal: which event categories bring the most customers/orders.
        $categoryStats = $orders->groupBy(fn ($o) => $eventCategories[$o->event_id] ?? 'Other')
            ->map(fn ($os, $cat) => ['category' => $cat, 'orders' => $os->count(), 'customers' => $os->whereNotNull('user_id')->pluck('user_id')->unique()->count()])
            ->sortByDesc('orders')->take(8)->values();

        $kpis = [
            'customers' => count($customers),
            'repeat_customers' => collect($customers)->filter(fn ($c) => $c['events'] > 1)->count(),
            'avg_orders' => count($customers) ? round($orders->whereNotNull('user_id')->count() / max(1, count($customers)), 1) : 0,
            'vip' => $customerRows->where('segment', 'VIP')->count(),
            'lapsed' => $customerRows->where('segment', 'Lapsed')->count(),
        ];

        return view('host.audience', [
            'kpis' => $kpis,
            'customers' => $customerRows->take(100),
            'repeatShare' => $repeatShare,
            'topTiers' => $topTiers,
            'topFood' => $topFood,
            'promotions' => $promotions,
            'categoryStats' => $categoryStats,
            'segmentCounts' => $customerRows->groupBy('segment')->map->count(),
        ]);
    }

    /** Single-customer drilldown: purchase history, events attended, feedback, loyalty. */
    public function customer(Request $request, string $userId): View
    {
        $user = $request->user();
        abort_unless($user->hasRole(AccountType::EVENT_HOST) || $user->hasRole(AccountType::SYSTEM_ADMIN), 403);

        [$orders] = $this->scopedOrders($user);
        $customerOrders = $orders->filter(fn ($o) => (string) $o->user_id === (string) $userId)->sortByDesc('created_at')->values();
        abort_if($customerOrders->isEmpty(), 404);

        $customer = User::findOrFail($userId);
        $events = Event::withoutGlobalScopes()->whereIn('id', $customerOrders->pluck('event_id')->unique())->get(['id', 'title', 'starts_at', 'event_date_iso'])->keyBy('id');
        $reviews = EventReview::where('user_id', $userId)->whereIn('event_id', $events->keys())->get();
        $points = UserPoints::where('user_id', $userId)->first();

        $history = $customerOrders->map(function ($o) use ($events) {
            $e = $events[$o->event_id] ?? null;

            return [
                'order' => $o,
                'event_title' => $e?->title ?? 'Event',
                'event_when' => $e?->starts_at?->format('M j, Y') ?? ($e?->event_date_iso ? Carbon::parse($e->event_date_iso)->format('M j, Y') : ''),
            ];
        });

        return view('host.audience-customer', [
            'customer' => $customer,
            'history' => $history,
            'eventsAttended' => $customerOrders->whereNotNull('checked_in_at')->pluck('event_id')->unique()->map(fn ($id) => $events[$id]?->title)->filter()->values(),
            'reviews' => $reviews,
            'points' => $points,
            'segment' => $this->segment([
                'orders' => $customerOrders->count(),
                'events' => $customerOrders->pluck('event_id')->unique()->count(),
                'last_order' => $customerOrders->first()?->created_at,
            ]),
        ]);
    }

    private function segment(array $c): string
    {
        $last = $c['last_order'] ? Carbon::parse($c['last_order']) : null;
        $lapsed = $last && $last->lt(now()->subDays(self::LAPSED_DAYS));
        if (($c['orders'] ?? 0) >= 5) {
            return 'VIP';
        }
        if (($c['events'] ?? 0) > 1 || ($c['orders'] ?? 0) >= 3) {
            return $lapsed ? 'Lapsed' : 'Regular';
        }

        return $lapsed ? 'Lapsed' : 'New';
    }

    /** @return array{0: Collection, 1: ?\Illuminate\Support\Collection} */
    private function scopedOrders(User $user): array
    {
        $organizerIds = app(EventManagementService::class)->manageableOrganizerIds($user);
        $query = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->whereNotNull('user_id')
            ->with('user:id,name,email')
            ->orderByDesc('created_at');
        // Guests have no user_id and are excluded from per-person CRM rows.
        if ($organizerIds !== null) {
            $query->whereIn('organizer_id', $organizerIds);
        }

        return [$query->get(['id', 'organizer_id', 'event_id', 'user_id', 'order_number', 'customer_name', 'email', 'status', 'currency', 'total_minor', 'checked_in_at', 'created_at']), $organizerIds];
    }

    private function scopedEvents($organizerIds)
    {
        $query = Event::withoutGlobalScopes()->whereNull('deleted_at');
        if ($organizerIds !== null) {
            $query->whereIn('organizer_id', $organizerIds);
        }

        return $query->get(['id', 'organizer_id', 'title', 'category', 'starts_at', 'event_date_iso']);
    }
}
