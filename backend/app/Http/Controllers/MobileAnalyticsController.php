<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Lightweight mobile engagement analytics (public/js/mobile-enhancements.js).
 *
 * Same bounded-cache pattern as PerformanceVitalsController: counters live in the cache for a
 * rolling day, so mobile feature usage (page views, calendar adds, shares, checkout steps) can be
 * inspected without a dedicated table. Payloads are validated and clamped — a bad client cannot
 * grow the cache entry unboundedly.
 */
class MobileAnalyticsController extends Controller
{
    /** Engagement events the client may report. */
    private const EVENTS = [
        'view',
        'calendar_add',
        'share',
        'checkout_step',
        'series_view',
        'series_generate',
        'reveal',
    ];

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'event' => ['required', 'string', 'in:'.implode(',', self::EVENTS)],
            'path' => ['nullable', 'string', 'max:255'],
            'device' => ['nullable', 'string', 'max:20'],
            'meta' => ['nullable', 'string', 'max:60'],
        ]);

        $day = now()->toDateString();
        $key = "mobile_analytics:{$day}";

        Cache::add($key, [], now()->addDays(2));
        $counts = Cache::get($key, []);

        $name = $validated['event'];
        $counts[$name] = ($counts[$name] ?? 0) + 1;
        // Funnel steps (e.g. checkout_step: tickets → food → review → place) are
        // counted per step name so conversion between steps is measurable.
        if (! empty($validated['meta'])) {
            $step = mb_substr(preg_replace('/[^a-z0-9_\-]/i', '', (string) $validated['meta']), 0, 40);
            if ($step !== '') {
                $counts['steps'][$name.':'.$step] = ($counts['steps'][$name.':'.$step] ?? 0) + 1;
            }
        }
        $path = '/'.ltrim((string) ($validated['path'] ?? ''), '/');
        if ($path !== '/' && strlen($path) <= 255) {
            $counts['paths'][$path] = ($counts['paths'][$path] ?? 0) + 1;
        }
        if (! empty($validated['device'])) {
            $counts['devices'][$validated['device']] = ($counts['devices'][$validated['device']] ?? 0) + 1;
        }

        // Bound the map sizes so a crawler cannot create unbounded keys.
        if (isset($counts['paths']) && count($counts['paths']) > 500) {
            arsort($counts['paths']);
            $counts['paths'] = array_slice($counts['paths'], 0, 500, true);
        }
        if (isset($counts['devices']) && count($counts['devices']) > 50) {
            arsort($counts['devices']);
            $counts['devices'] = array_slice($counts['devices'], 0, 50, true);
        }

        Cache::put($key, $counts, now()->addDays(2));

        return response()->json(['ok' => true], 202);
    }
}
