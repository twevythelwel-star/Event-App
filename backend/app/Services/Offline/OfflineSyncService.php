<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\Event;
use App\Models\OfflineScanQueue;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\TicketVerificationService;
use Illuminate\Support\Carbon;

/**
 * Reconciles provisional offline gate scans against authoritative server state.
 *
 * Guarantees (docs/eventbite-offline-scanning-security.md §2.5):
 * - Idempotent: each scan carries a device-generated client_scan_id; replays resolve
 *   to the same queue row and the same admission request id, so a retried sync can
 *   never double-admit.
 * - Never weaker than online: every record re-runs the full TicketVerificationService
 *   admission sequence (identity, revocation, payment state, duplicate, restrictions).
 * - Conflicts are surfaced, never silently auto-resolved: offline_duplicate_conflict
 *   and offline_revocation_conflict are written to the audit log and the queue row.
 * - Failed records stay queued with exponential backoff metadata for the next attempt.
 */
class OfflineSyncService
{
    public function __construct(
        private readonly OfflineTicketValidator $validator,
        private readonly TicketVerificationService $ticketVerification,
    ) {}

    /**
     * Process one sync batch for a single event.
     *
     * @param  array<int, array<string, mixed>>  $scans
     * @return array{event_id: string, processed: int, applied: int, conflicts: int, rejected: int, errors: int, results: array<int, array<string, mixed>>}
     */
    public function syncBatch(User $user, Event $event, array $scans, ?string $deviceId, ?string $manifestVersion): array
    {
        $results = [];
        $counts = ['applied' => 0, 'conflicts' => 0, 'rejected' => 0, 'errors' => 0];

        foreach (array_slice($scans, 0, OfflineTicketValidator::MAX_SYNC_BATCH) as $scan) {
            $outcome = $this->processScan($user, $event, is_array($scan) ? $scan : [], $deviceId, $manifestVersion);
            $results[] = $outcome;

            match ($outcome['status'] ?? 'error') {
                'applied', 'replayed' => $counts['applied']++,
                'conflict' => $counts['conflicts']++,
                'rejected' => $counts['rejected']++,
                default => $counts['errors']++,
            };
        }

        return [
            'event_id' => (string) $event->id,
            'processed' => count($results),
            'applied' => $counts['applied'],
            'conflicts' => $counts['conflicts'],
            'rejected' => $counts['rejected'],
            'errors' => $counts['errors'],
            'results' => $results,
        ];
    }

    /**
     * @param  array<string, mixed>  $scan
     * @return array<string, mixed>
     */
    private function processScan(User $user, Event $event, array $scan, ?string $deviceId, ?string $manifestVersion): array
    {
        $clientScanId = isset($scan['client_scan_id']) ? trim((string) $scan['client_scan_id']) : '';
        $tokenHash = isset($scan['token_hash']) ? strtolower(trim((string) $scan['token_hash'])) : '';
        $scannedAt = $this->parseScannedAt($scan['scanned_at'] ?? null);

        if ($clientScanId === '' || strlen($clientScanId) > 64
            || ! preg_match('/^[a-f0-9]{64}$/', $tokenHash)
            || $scannedAt === null) {
            return [
                'client_scan_id' => $clientScanId !== '' ? $clientScanId : null,
                'status' => 'error',
                'resolution' => 'invalid_payload',
                'error' => 'Each scan requires client_scan_id, a 64-char token_hash and a valid scanned_at.',
            ];
        }

        // Idempotency: a previously reconciled scan returns its stored outcome verbatim.
        $existing = OfflineScanQueue::where('client_scan_id', $clientScanId)->first();
        if ($existing !== null && $existing->synced_at !== null && $existing->status !== OfflineScanQueue::STATUS_ERROR) {
            return [
                'client_scan_id' => $clientScanId,
                'status' => 'replayed',
                'resolution' => $existing->resolution,
                'order_id' => $existing->order_id,
            ];
        }

        $queue = $existing ?? new OfflineScanQueue(['client_scan_id' => $clientScanId]);
        $queue->fill([
            'event_id' => $event->id,
            'user_id' => $user->id,
            'device_id' => $deviceId !== null ? substr($deviceId, 0, 64) : null,
            'manifest_version' => $manifestVersion !== null ? substr($manifestVersion, 0, 64) : null,
            'token_hash' => $tokenHash,
            'client_scanned_at' => $scannedAt,
            'sync_attempts' => ((int) $queue->sync_attempts) + 1,
            'last_error' => null,
            'next_retry_at' => null,
        ]);

        try {
            $order = $this->findOrderByHash($event, $tokenHash);
            $queue->order_id = $order?->id;
            $queue->status = OfflineScanQueue::STATUS_PENDING;
            $queue->save();

            $verification = $this->ticketVerification->verifyTicketByHash(
                $tokenHash,
                $event,
                $user,
                // The request id doubles as the admission idempotency key inside
                // TicketVerificationService (check_in_request_id replay detection).
                $clientScanId
            );

            return $this->recordOutcome($queue, $verification, $order, $event, $user, $scannedAt, $deviceId);
        } catch (\Throwable $e) {
            $queue->status = OfflineScanQueue::STATUS_ERROR;
            $queue->last_error = substr($e->getMessage(), 0, 1000);
            $queue->next_retry_at = now()->addSeconds(
                $this->validator->nextRetryDelaySeconds((int) $queue->sync_attempts)
            );
            $queue->save();

            return [
                'client_scan_id' => $clientScanId,
                'status' => 'error',
                'resolution' => 'sync_error',
                'error' => 'Reconciliation failed; the scan remains queued for retry.',
            ];
        }
    }

    /**
     * Map a TicketVerificationService outcome onto the queue row and audit trail.
     *
     * @param  array<string, mixed>  $verification
     * @return array<string, mixed>
     */
    private function recordOutcome(
        OfflineScanQueue $queue,
        array $verification,
        ?Order $order,
        Event $event,
        User $user,
        Carbon $scannedAt,
        ?string $deviceId
    ): array {
        $reason = $verification['rejection_reason'] ?? null;

        if (! empty($verification['replayed'])) {
            $queue->status = OfflineScanQueue::STATUS_REPLAYED;
            $queue->resolution = 'idempotent_replay';
        } elseif (! empty($verification['success'])) {
            $queue->status = OfflineScanQueue::STATUS_APPLIED;
            $queue->resolution = 'confirmed_admission';
        } elseif (! empty($verification['already_admitted'])) {
            // The ticket was admitted — possibly by another device while this one was
            // offline. Preserve both events; supervisors reconcile, nothing is silent.
            $queue->status = OfflineScanQueue::STATUS_CONFLICT;
            $queue->resolution = 'offline_duplicate_conflict';
            $queue->rejection_reason = $reason;
        } else {
            $queue->status = OfflineScanQueue::STATUS_REJECTED;
            // A ticket revoked after manifest issuance is the classic offline conflict.
            $queue->resolution = $order !== null && $order->isTicketRevoked()
                ? 'offline_revocation_conflict'
                : 'rejected';
            $queue->rejection_reason = $reason;
        }

        $queue->synced_at = now();
        $queue->save();

        AuditLogService::log(
            action: 'offline_scan_synced',
            targetEntity: 'orders',
            targetId: (string) ($queue->order_id ?? $event->id),
            details: sprintf(
                'Offline scan %s reconciled for event %s by %s (device %s, scanned_at %s): status=%s resolution=%s%s',
                $queue->client_scan_id,
                $event->id,
                $user->email,
                $deviceId ?? 'unknown',
                $scannedAt->toIso8601String(),
                $queue->status,
                $queue->resolution ?? '-',
                $reason ? " reason: {$reason}" : ''
            ),
            actor: $user,
            organizerId: (string) $event->organizer_id,
            eventId: (string) $event->id,
            outcome: in_array($queue->status, [OfflineScanQueue::STATUS_APPLIED, OfflineScanQueue::STATUS_REPLAYED], true) ? 'success' : 'failure'
        );

        if ($queue->resolution === 'offline_duplicate_conflict' || $queue->resolution === 'offline_revocation_conflict') {
            AuditLogService::log(
                action: $queue->resolution,
                targetEntity: 'orders',
                targetId: (string) ($queue->order_id ?? $event->id),
                details: sprintf(
                    'Offline conflict: provisional admit on device %s at %s conflicts with server state. Scan %s, manifest %s.',
                    $deviceId ?? 'unknown',
                    $scannedAt->toIso8601String(),
                    $queue->client_scan_id,
                    $queue->manifest_version ?? 'unknown'
                ),
                actor: $user,
                organizerId: (string) $event->organizer_id,
                eventId: (string) $event->id,
                outcome: 'failure'
            );
        }

        return [
            'client_scan_id' => $queue->client_scan_id,
            'status' => $queue->status === OfflineScanQueue::STATUS_REPLAYED ? 'replayed' : $queue->status,
            'resolution' => $queue->resolution,
            'order_id' => $queue->order_id,
            'rejection_reason' => $queue->rejection_reason,
        ];
    }

    private function findOrderByHash(Event $event, string $tokenHash): ?Order
    {
        return Order::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('event_id', $event->id)
            ->where(function ($q) use ($tokenHash) {
                $q->where('secure_ticket_token_hash', $tokenHash)
                    ->orWhere('secure_ticket_token', 'sha256:'.$tokenHash);
            })
            ->first();
    }

    private function parseScannedAt(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Aggregate sync status for the offline status endpoint.
     *
     * @return array<string, mixed>
     */
    public function statusForUser(User $user, ?string $eventId = null): array
    {
        $base = OfflineScanQueue::where('user_id', $user->id);
        if ($eventId !== null) {
            $base->where('event_id', $eventId);
        }

        $byStatus = (clone $base)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($n) => (int) $n)
            ->all();

        return [
            'pending' => (int) (($byStatus[OfflineScanQueue::STATUS_PENDING] ?? 0) + ($byStatus[OfflineScanQueue::STATUS_ERROR] ?? 0)),
            'applied' => (int) ($byStatus[OfflineScanQueue::STATUS_APPLIED] ?? 0),
            'replayed' => (int) ($byStatus[OfflineScanQueue::STATUS_REPLAYED] ?? 0),
            'conflicts' => (int) ($byStatus[OfflineScanQueue::STATUS_CONFLICT] ?? 0),
            'rejected' => (int) ($byStatus[OfflineScanQueue::STATUS_REJECTED] ?? 0),
            'errors' => (int) ($byStatus[OfflineScanQueue::STATUS_ERROR] ?? 0),
            'by_status' => $byStatus,
            'last_synced_at' => OfflineScanQueue::where('user_id', $user->id)->whereNotNull('synced_at')->max('synced_at'),
            'next_retry_after_seconds' => $this->validator->nextRetryDelaySeconds(0),
        ];
    }
}
