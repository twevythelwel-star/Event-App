<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\AdmissionScanned;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Str;

/**
 * Lock-screen gate alert: the moment a ticket is admitted, the buyer's subscribed browsers hear about it. For the
 * buyer it is a welcome; if they are not at the gate, it is an early warning that a copy of their ticket was used.
 * Lock-screen only (never SMS or email), and only for buyers who turned lock-screen notifications on.
 */
class SendGateAdmissionPush
{
    public function handle(AdmissionScanned $event): void
    {
        if (! $event->order->user_id) {
            return;
        }

        // Each scan is its own moment (a group admits ticket by ticket), so each gets its own idempotency suffix.
        NotificationService::notifyOrder($event->order, 'gate_admitted', [
            'gate' => $event->manual ? 'the gate (checked in by staff)' : null,
        ], 'scan-'.Str::uuid());
    }
}
