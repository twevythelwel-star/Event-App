<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EventWorkerRole;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\HandoverAuditLog;
use App\Models\Order;
use App\Models\SecurityAuditLog;
use App\Models\StaffActivityLog;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Staff performance metrics for the Live Event Command Center: scan throughput,
 * accuracy proxies, coverage and a leaderboard, plus an activity log every
 * event-day action feeds into.
 */
class StaffPerformanceService
{
    /** Actions the activity log accepts from staff-facing endpoints. */
    public const LOGGABLE_ACTIONS = [
        'ticket_scan',
        'manual_check_in',
        'food_handover',
        'station_status',
        'cash_recorded',
        'note',
    ];

    /**
     * Record a staff activity entry. Never throws into the caller's critical path:
     * logging must not break a gate scan or a handover.
     *
     * @param  array<string, mixed>  $meta
     */
    public function recordActivity(User $user, ?Event $event, string $action, array $meta = []): ?StaffActivityLog
    {
        try {
            $log = StaffActivityLog::create([
                'organizer_id' => $event?->organizer_id,
                'event_id' => $event?->id,
                'user_id' => $user->id,
                'action' => $action,
                'meta' => $meta === [] ? null : $meta,
            ]);

            // Keep the assignment heartbeat fresh so coverage metrics stay accurate.
            if ($event) {
                EventWorkerAssignment::withoutGlobalScopes()
                    ->where('event_id', $event->id)
                    ->where('user_id', $user->id)
                    ->where('is_active', true)
                    ->update(['last_active_at' => now()]);
            }

            return $log;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Per-event staff performance: assignments joined with scan/handover/activity aggregates.
     *
     * @return array<string, mixed>
     */
    public function performanceForEvent(Event $event): array
    {
        $assignments = EventWorkerAssignment::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->with('user:id,name,email')
            ->get();

        // Scans per staff member (orders.checked_in_by stores the verifier's user id).
        $scanStats = Order::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->whereNull('deleted_at')
            ->whereNotNull('checked_in_at')
            ->whereNotNull('checked_in_by')
            ->select('checked_in_by', DB::raw('COUNT(*) as scans'), DB::raw('MIN(checked_in_at) as first_scan'), DB::raw('MAX(checked_in_at) as last_scan'))
            ->groupBy('checked_in_by')
            ->toBase()->get()
            ->keyBy('checked_in_by');

        // Duplicate/invalid attempts are recorded as rejected audit entries; count them per actor.
        $rejectedAttempts = SecurityAuditLog::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('action', 'ticket_redemption_rejected')
            ->select('user_id', DB::raw('COUNT(*) as rejected'))
            ->groupBy('user_id')
            ->pluck('rejected', 'user_id');

        $handoverStats = HandoverAuditLog::withoutGlobalScopes()
            ->where('order_id', 'in', function ($q) use ($event) {
                $q->select('id')->from('orders')->where('event_id', $event->id)->whereNull('deleted_at');
            })
            ->select('staff_name', DB::raw('COUNT(*) as handovers'), DB::raw('SUM(quantity_collected) as portions'))
            ->groupBy('staff_name')
            ->get();

        $activityStats = StaffActivityLog::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->select('user_id', 'action', DB::raw('COUNT(*) as total'))
            ->groupBy('user_id', 'action')
            ->get()
            ->groupBy('user_id');

        $staff = [];
        foreach ($assignments as $assignment) {
            $userId = $assignment->user_id;
            $scans = $scanStats->get($userId);
            $scanCount = (int) ($scans->scans ?? 0);
            $rejected = (int) ($rejectedAttempts[$userId] ?? 0);

            $first = $scans?->first_scan ? Carbon::parse($scans->first_scan) : null;
            $last = $scans?->last_scan ? Carbon::parse($scans->last_scan) : null;
            $activeMinutes = ($first && $last) ? max(1, (int) $first->diffInMinutes($last)) : 0;

            $handoverRow = $handoverStats->firstWhere('staff_name', $assignment->user?->name);
            $userActivity = $activityStats->get($userId, collect());

            $staff[] = [
                'assignment_id' => $assignment->id,
                'user_id' => $userId,
                'name' => $assignment->user->name ?? ($assignment->invite_email ?? 'Pending invite'),
                'email' => $assignment->user?->email,
                'role' => $assignment->worker_role instanceof EventWorkerRole
                    ? $assignment->worker_role->value
                    : (string) $assignment->worker_role,
                'station' => $assignment->station_assignment,
                'status' => $assignment->status,
                'is_active' => (bool) $assignment->is_active && $assignment->isCurrentlyActive(),
                'scans' => $scanCount,
                'rejected_attempts' => $rejected,
                // Accuracy proxy: successful scans vs rejected attempts at the gate.
                'accuracy_rate' => ($scanCount + $rejected) > 0
                    ? round($scanCount / ($scanCount + $rejected) * 100, 1)
                    : null,
                'scans_per_hour' => $activeMinutes > 0 ? round($scanCount / ($activeMinutes / 60), 1) : ($scanCount > 0 ? $scanCount : 0),
                'handovers' => (int) ($handoverRow->handovers ?? 0),
                'portions_handed_over' => (int) ($handoverRow->portions ?? 0),
                'activity_counts' => $userActivity->pluck('total', 'action')->all(),
                'last_active_at' => $assignment->last_active_at?->toIso8601String(),
            ];
        }

        // Host/owner members also scan; include anyone with scans but no worker assignment.
        $assignedUserIds = $assignments->pluck('user_id')->filter()->all();
        $extraScanners = $scanStats->keys()->diff($assignedUserIds);
        foreach ($extraScanners as $userId) {
            $scans = $scanStats->get($userId);
            $user = User::find($userId);
            $scanCount = (int) $scans->scans;
            $staff[] = [
                'assignment_id' => null,
                'user_id' => $userId,
                'name' => $user->name ?? 'Staff #'.$userId,
                'email' => $user?->email,
                'role' => 'organizer_member',
                'station' => null,
                'status' => 'active',
                'is_active' => true,
                'scans' => $scanCount,
                'rejected_attempts' => (int) ($rejectedAttempts[$userId] ?? 0),
                'accuracy_rate' => null,
                'scans_per_hour' => 0,
                'handovers' => 0,
                'portions_handed_over' => 0,
                'activity_counts' => [],
                'last_active_at' => $scans->last_scan,
            ];
        }

        // Leaderboard: throughput first, then accuracy.
        usort($staff, function (array $a, array $b) {
            $byThroughput = ($b['scans'] + $b['portions_handed_over']) <=> ($a['scans'] + $a['portions_handed_over']);
            if ($byThroughput !== 0) {
                return $byThroughput;
            }

            return ($b['accuracy_rate'] ?? -1) <=> ($a['accuracy_rate'] ?? -1);
        });

        foreach ($staff as $i => &$row) {
            $row['rank'] = $i + 1;
        }
        unset($row);

        return [
            'event_id' => $event->id,
            'generated_at' => now()->toIso8601String(),
            'staff' => $staff,
        ];
    }
}
