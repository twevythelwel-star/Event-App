<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PassPurchase;
use App\Models\RewardRedemption;
use App\Models\UserPoints;
use App\Models\WaitlistEntry;
use App\Support\TicketLifecycle;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * EVENTBite Universal Wallet: one page for everything a customer holds —
 * tickets, food orders, receipts, rewards, waitlist spots and upcoming
 * reservations. Read-only aggregation of records the customer already owns;
 * every row links to the surface that can act on it.
 */
class WalletController extends Controller
{
    private const SETTLED = ['paid', 'partially_refunded', 'confirmed'];

    private const DEAD = ['refunded', 'cancelled', 'rejected', 'expired'];

    public function index(Request $request): View
    {
        $user = $request->user();

        $orders = Order::withoutGlobalScopes()
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id);
                if (! empty($user->email) && ! empty($user->email_verified_at)) {
                    $q->orWhere(fn ($sub) => $sub->whereNull('user_id')->where('email', $user->email));
                }
                if (! empty($user->phone) && ! empty($user->phone_verified_at)) {
                    $q->orWhere(fn ($sub) => $sub->whereNull('user_id')->where('customer_phone', $user->phone));
                }
                $q->orWhereHas('tickets', fn ($tq) => $tq->where('holder_user_id', $user->id));
            })
            ->with([
                'items.menuItem' => fn ($q) => $q->withoutGlobalScopes(),
                'event' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->orderByDesc('created_at')
            ->get();

        [$upcoming, $past] = $orders->partition(function (Order $o) {
            $event = $o->event;
            if (! $event) {
                return false;
            }

            return ! in_array($o->status, self::DEAD, true) && ! TicketLifecycle::eventIsOver($event);
        });

        // Food lines across all orders (ticket lines and package group headers excluded).
        $foodLines = $orders->flatMap(fn (Order $o) => $o->items
            ->filter(fn (OrderItem $i) => $i->menu_item_id !== null && $i->line_type !== OrderItem::PACKAGE)
            ->map(fn (OrderItem $i) => ['order' => $o, 'item' => $i]))
            ->values();

        // Receipts: settled orders only — pending/unpaid orders are not receipts.
        $receipts = $orders->filter(fn (Order $o) => in_array($o->status, self::SETTLED, true) && $o->total_minor > 0)->values();

        $points = UserPoints::where('user_id', $user->id)->first();
        $redemptions = RewardRedemption::where('user_id', $user->id)->with('reward')->latest('redeemed_at')->limit(10)->get();
        $waitlist = WaitlistEntry::where('user_id', $user->id)->whereIn('status', ['waiting', 'offered'])->with('event')->latest()->get();
        $passes = PassPurchase::where('user_id', $user->id)->with('product:id,name,valid_from,valid_until')->latest()->get();

        return view('wallet.index', [
            'upcoming' => $upcoming->values(),
            'past' => $past->values(),
            'foodLines' => $foodLines,
            'receipts' => $receipts,
            'points' => $points,
            'redemptions' => $redemptions,
            'waitlist' => $waitlist,
            'passes' => $passes,
        ]);
    }
}
