<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Core Web Vitals ingest endpoint (public/js/performance-monitor.js).
 *
 * Accepts a small JSON payload — path, metric timings, which budgets were
 * exceeded — and keeps a bounded in-cache sample set so a lightweight
 * performance dashboard / alert can read it without a database table.
 * Writes are throttled per IP at the route; payloads are validated and
 * clamped so a bad client cannot grow the cache entry unboundedly.
 */
class PerformanceVitalsController extends Controller
{
    /** Metrics accepted from the client, with sane clamps (ms / unitless). */
    private const METRICS = [
        'fcp' => 60000.0,
        'lcp' => 60000.0,
        'cls' => 10.0,
        'inp' => 60000.0,
        'ttfb' => 60000.0,
        'tbt' => 600000.0,
        'tti' => 600000.0,
    ];

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['nullable', 'string', 'max:255'],
            'metrics' => ['required', 'array'],
            'metrics.*' => ['nullable', 'numeric'],
            'exceeded' => ['nullable', 'array'],
            'exceeded.*' => ['string', 'max:20'],
            'connection' => ['nullable', 'string', 'max:20'],
            'debug' => ['nullable', 'boolean'],
        ]);

        $metrics = [];
        foreach (self::METRICS as $name => $max) {
            $value = $validated['metrics'][$name] ?? null;
            if ($value === null) {
                continue;
            }
            $metrics[$name] = max(0.0, min((float) $value, $max));
        }

        if ($metrics === []) {
            return response()->json(['success' => false, 'message' => 'No metrics supplied.'], 422);
        }

        $sample = [
            'path' => mb_substr((string) ($validated['path'] ?? '/'), 0, 255),
            'metrics' => $metrics,
            'exceeded' => array_values(array_intersect(
                (array) ($validated['exceeded'] ?? []),
                array_keys(self::METRICS)
            )),
            'connection' => $validated['connection'] ?? null,
            'debug' => (bool) ($validated['debug'] ?? false),
            'at' => now()->toIso8601String(),
        ];

        // Bounded ring buffer in the cache store: newest last, oldest dropped.
        $max = max(10, (int) config('performance.monitoring.max_samples', 200));
        $samples = Cache::get('perf:vitals:samples', []);
        $samples[] = $sample;
        if (count($samples) > $max) {
            $samples = array_slice($samples, -$max);
        }
        Cache::put('perf:vitals:samples', $samples, now()->addHours(6));

        // Budget breaches are worth a log line so alerts can hook the log drain.
        if ($sample['exceeded'] !== []) {
            Log::warning('performance.budget_exceeded', [
                'path' => $sample['path'],
                'exceeded' => $sample['exceeded'],
                'metrics' => $sample['metrics'],
            ]);
        }

        return response()->json(['success' => true]);
    }
}
