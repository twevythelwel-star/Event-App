<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Deep readiness checks for load balancers and uptime monitors, beyond the
 * framework's liveness probe at /up:
 *
 *  - database and cache must answer, or the instance is "down" (HTTP 503);
 *  - a stuck queue (old unclaimed jobs, a burst of failures) or a scheduler
 *    that stopped beating marks it "degraded" (still HTTP 200, so the
 *    instance stays in rotation while someone looks).
 *
 * Only check names and states are reported; error details go to the log.
 */
final class Readiness
{
    public const HEARTBEAT_KEY = 'ops:scheduler-heartbeat';

    private const HEARTBEAT_STALE_SECONDS = 180;

    private const QUEUE_WAIT_SECONDS = 300;

    private const QUEUE_BACKLOG_LIMIT = 500;

    private const FAILED_JOBS_PER_HOUR_LIMIT = 20;

    /** Called every minute by the scheduler (routes/console.php). */
    public static function beat(): void
    {
        Cache::forever(self::HEARTBEAT_KEY, now()->getTimestamp());
    }

    /**
     * @return array{status: 'ok'|'degraded'|'down', checks: array<string, string>}
     */
    public function report(): array
    {
        $checks = [
            'database' => $this->database(),
            'cache' => $this->cache(),
            'queue' => $this->queue(),
            'scheduler' => $this->scheduler(),
        ];

        $status = match (true) {
            $checks['database'] !== 'ok' || $checks['cache'] !== 'ok' => 'down',
            in_array($checks['queue'], ['backlogged', 'failing'], true) || $checks['scheduler'] === 'stale' => 'degraded',
            default => 'ok',
        };

        return ['status' => $status, 'checks' => $checks];
    }

    private function database(): string
    {
        try {
            DB::select('select 1');

            return 'ok';
        } catch (\Throwable $e) {
            report($e);

            return 'unreachable';
        }
    }

    private function cache(): string
    {
        try {
            $key = 'ops:readiness:'.Str::random(8);
            Cache::put($key, 'ok', 10);
            $value = Cache::pull($key);

            return $value === 'ok' ? 'ok' : 'unreachable';
        } catch (\Throwable $e) {
            report($e);

            return 'unreachable';
        }
    }

    /** Only the database queue can be inspected from here; other drivers report "external". */
    private function queue(): string
    {
        try {
            if (Schema::hasTable('failed_jobs')
                && DB::table('failed_jobs')->where('failed_at', '>=', now()->subHour())->count() >= self::FAILED_JOBS_PER_HOUR_LIMIT) {
                return 'failing';
            }

            if (config('queue.default') !== 'database') {
                return 'external';
            }

            $table = (string) config('queue.connections.database.table', 'jobs');
            $waiting = DB::table($table)->whereNull('reserved_at')
                ->where('available_at', '<=', now()->subSeconds(self::QUEUE_WAIT_SECONDS)->getTimestamp())
                ->count();

            return $waiting >= self::QUEUE_BACKLOG_LIMIT ? 'backlogged' : 'ok';
        } catch (\Throwable $e) {
            report($e);

            return 'unknown';
        }
    }

    private function scheduler(): string
    {
        $lastBeat = Cache::get(self::HEARTBEAT_KEY);
        if ($lastBeat === null) {
            return 'not_seen';
        }

        return Carbon::createFromTimestamp((int) $lastBeat)->diffInSeconds(now()) > self::HEARTBEAT_STALE_SECONDS ? 'stale' : 'ok';
    }
}
