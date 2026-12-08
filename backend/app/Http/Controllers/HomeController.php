<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Models\TargetMarket;
use App\Services\Discovery\HomeSections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

/**
 * The public homepage: multicultural event discovery across the United States, built from real event records.
 * Signed-in users go straight to their own dashboard, as before.
 */
class HomeController extends Controller
{
    public function index(Request $request): View|JsonResponse|RedirectResponse
    {
        if ($user = $request->user()) {
            // One experience for every device: signed-in users go straight to their own dashboard.
            // (Responsive design replaced the old User-Agent mobile detection — see docs/responsive-design.md.)
            // getActiveRole() falls back to attendee when the stored context role is no longer held.
            return redirect()->route(match ($user->getActiveRole()) {
                AccountType::SYSTEM_ADMIN => 'system-admin.dashboard',
                AccountType::ADMINISTRATOR => 'admin.dashboard',
                AccountType::EVENT_HOST => 'host.dashboard',
                AccountType::ATTENDEE => 'attendee.dashboard',
            });
        }

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => HomeSections::upcoming()]);
        }

        // The location selector defaults to the whole United States; choosing a market adds "Near <city>".
        $market = $request->filled('market')
            ? TargetMarket::where('is_enabled', true)->find((string) $request->query('market'))
            : null;

        // Enabled target markets change rarely; cache them briefly (config/performance.php).
        $allMarkets = Cache::remember('perf:markets:all',
            (int) config('performance.cache.markets_ttl', 300),
            fn () => TargetMarket::where('is_enabled', true)->orderBy('state_code')->orderBy('city')->get());

        // Personalized rail for returning guests: events they recently viewed, most recent first.
        // The homepage audience is guests (signed-in users are redirected to their dashboard),
        // so "personalized" means session history rather than an account profile.
        $recentIds = collect($request->session()->get('recently_viewed', []))->map('strval')->all();
        $pickedForYou = $recentIds === [] ? collect() : HomeSections::upcoming()
            ->filter(fn ($event) => in_array((string) $event->id, $recentIds, true))
            ->sortBy(fn ($event) => array_search((string) $event->id, $recentIds, true))
            ->take(4)->values();

        return view('welcome', HomeSections::build($market) + [
            'allMarkets' => $allMarkets,
            'pickedForYou' => $pickedForYou,
        ]);
    }
}
