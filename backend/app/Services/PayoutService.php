<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TenantRole;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\Payout;
use App\Models\Settlement;
use App\Models\User;
use App\Notifications\SettlementStatusNotification;
use App\Services\Payments\StripeConnectService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns eligible settlements into payout runs. Payouts are generated per organizer and
 * currency on the configured cadence (daily / weekly / monthly); a payout only ever
 * completes through markCompleted()/markFailed(), which are called by a verified source
 * (provider webhook reconciliation or an administrator), never by a guess.
 */
class PayoutService
{
    public static function schedule(): string
    {
        $schedule = strtolower((string) config('payments.settlement.payout_schedule', 'weekly'));

        return in_array($schedule, Payout::SCHEDULES, true) ? $schedule : 'weekly';
    }

    public static function method(): string
    {
        return (string) config('payments.settlement.payout_method', 'bank_transfer');
    }

    /**
     * The next payout run date strictly after $from, at 00:00 UTC, for the configured cadence.
     */
    public static function nextRunDate(?\DateTimeInterface $from = null): CarbonImmutable
    {
        $base = CarbonImmutable::instance($from ?? now())->utc()->startOfDay();

        return match (self::schedule()) {
            'daily' => $base->addDay(),
            'monthly' => $base->addMonthNoOverflow()->startOfMonth(),
            default => $base->next('Monday'), // weekly: the Monday after the reference date
        };
    }

    /**
     * Batch every eligible settlement that is not yet in a payout into a new scheduled payout
     * per (organizer, currency). Safe to run repeatedly: already-batched settlements are skipped.
     *
     * @return array{created:int, settlements:int}
     */
    public function generateDue(?\DateTimeInterface $asOf = null): array
    {
        $created = 0;
        $batched = 0;

        Settlement::withoutGlobalScopes()
            ->where('status', Settlement::PROCESSING)
            ->whereNull('payout_id')
            ->chunkById(200, function ($settlements) use (&$created, &$batched) {
                $groups = $settlements->groupBy(fn (Settlement $s) => $s->organizer_id.'|'.$s->currency);
                foreach ($groups as $group) {
                    $result = $this->createPayoutFor($group->all());
                    $created += $result['payouts'];
                    $batched += $result['settlements'];
                }
            });

        return ['created' => $created, 'settlements' => $batched];
    }

    /**
     * Move scheduled payouts whose date has arrived into processing.
     *
     * @return int payouts moved
     */
    public function startDuePayouts(?\DateTimeInterface $asOf = null): int
    {
        $asOf = $asOf ?? now();
        $count = 0;

        Payout::withoutGlobalScopes()
            ->where('status', Payout::SCHEDULED)
            ->whereDate('scheduled_for', '<=', Carbon::instance($asOf)->toDateString())
            ->chunkById(100, function ($payouts) use (&$count) {
                foreach ($payouts as $payout) {
                    DB::transaction(function () use ($payout) {
                        $locked = Payout::withoutGlobalScopes()->lockForUpdate()->findOrFail($payout->id);
                        if ($locked->status !== Payout::SCHEDULED) {
                            return;
                        }
                        $locked->status = Payout::PROCESSING;
                        $locked->initiated_at = now();
                        $locked->save();
                        AuditLogService::log(
                            action: 'payout_processing',
                            targetEntity: 'payouts',
                            targetId: (string) $locked->id,
                            details: "Payout {$locked->id} for {$locked->currency} {$locked->net_minor} minor units moved to processing.",
                            organizerId: (string) $locked->organizer_id,
                        );
                    }, 3);
                    $count++;

                    // Automatic payout dispatch: when Stripe auto-payouts are enabled and the
                    // organizer has a connected account, hand the payout to Stripe; the
                    // payout.paid/payout.failed webhook completes it. Dispatch failures are
                    // recorded on the payout without breaking the batch.
                    $this->dispatchToStripe($payout->fresh());
                }
            });

        return $count;
    }

    /**
     * Best-effort Stripe Connect dispatch for a processing payout. Only fires when the
     * platform enabled auto payouts AND the organizer onboarded a connected account;
     * otherwise the payout stays in the manual ops flow.
     */
    private function dispatchToStripe(Payout $payout): void
    {
        try {
            $stripe = app(StripeConnectService::class);
            if (! $stripe->configured() || ! $stripe->autoPayoutsEnabled()) {
                return;
            }
            $organizer = Organizer::find($payout->organizer_id);
            if (! $organizer?->stripe_account_id) {
                return;
            }
            $stripe->dispatchPayout($payout);
        } catch (\Throwable $e) {
            // Stripe unreachable or the connected account can't be paid out: leave the payout
            // in processing for the ops team / reconciliation rather than failing the batch.
            Log::warning('payouts.stripe_dispatch_failed', [
                'payout_id' => $payout->id, 'exception' => $e::class,
            ]);
        }
    }

    /**
     * Record a payout as completed (verified provider confirmation or admin action) and mark
     * every settlement it carries completed.
     */
    public function markCompleted(Payout $payout, ?string $providerReference = null, ?\DateTimeInterface $completedAt = null): Payout
    {
        $didComplete = false;
        $completed = DB::transaction(function () use ($payout, $providerReference, $completedAt, &$didComplete) {
            $locked = Payout::withoutGlobalScopes()->lockForUpdate()->findOrFail($payout->id);
            if ($locked->status === Payout::COMPLETED) {
                return $locked; // idempotent: a repeated webhook must not double-notify
            }
            if (! in_array($locked->status, [Payout::SCHEDULED, Payout::PROCESSING], true)) {
                throw new \InvalidArgumentException("Payout {$locked->id} cannot be completed from status {$locked->status}.");
            }

            $locked->status = Payout::COMPLETED;
            $locked->completed_at = $completedAt ?? now();
            if ($locked->initiated_at === null) {
                $locked->initiated_at = $locked->completed_at;
            }
            if ($providerReference !== null) {
                $locked->provider_reference = $providerReference;
            }
            $locked->save();
            $didComplete = true;

            Settlement::withoutGlobalScopes()->where('payout_id', $locked->id)
                ->where('status', '!=', Settlement::CANCELLED)
                ->update(['status' => Settlement::COMPLETED, 'completed_at' => $locked->completed_at]);

            AuditLogService::log(
                action: 'payout_completed',
                targetEntity: 'payouts',
                targetId: (string) $locked->id,
                details: "Payout {$locked->id} completed: {$locked->currency} net {$locked->net_minor} minor units.",
                organizerId: (string) $locked->organizer_id,
            );

            return $locked->fresh();
        }, 3);

        // Notify only after the transaction committed, so a queued mail never points at rolled-back rows.
        if ($didComplete) {
            $this->notifyOwners($completed->organizer_id, 'payout_completed', payout: $completed);
            Settlement::withoutGlobalScopes()->where('payout_id', $completed->id)
                ->where('status', Settlement::COMPLETED)->get()
                ->each(fn (Settlement $s) => $this->notifyOwners($s->organizer_id, 'settlement_completed', settlement: $s));
        }

        return $completed;
    }

    public function markFailed(Payout $payout, string $reason): Payout
    {
        $didFail = false;
        $failed = DB::transaction(function () use ($payout, $reason, &$didFail) {
            $locked = Payout::withoutGlobalScopes()->lockForUpdate()->findOrFail($payout->id);
            if ($locked->status === Payout::FAILED) {
                return $locked;
            }
            if (! in_array($locked->status, [Payout::SCHEDULED, Payout::PROCESSING], true)) {
                throw new \InvalidArgumentException("Payout {$locked->id} cannot fail from status {$locked->status}.");
            }

            $locked->status = Payout::FAILED;
            $locked->failure_reason = substr($reason, 0, 255);
            $locked->save();
            $didFail = true;

            AuditLogService::log(
                action: 'payout_failed',
                targetEntity: 'payouts',
                targetId: (string) $locked->id,
                details: "Payout {$locked->id} failed: {$locked->failure_reason}",
                organizerId: (string) $locked->organizer_id,
            );

            return $locked->fresh();
        }, 3);

        if ($didFail) {
            $this->notifyOwners($failed->organizer_id, 'payout_failed', payout: $failed);
        }

        return $failed;
    }

    /**
     * Headline settlement figures for dashboards, grouped per currency (never mixed).
     *
     * @param  array<int, string>|null  $organizerIds  null means every organizer (system admin only);
     *                                                 an empty array means "no organizers" and matches nothing.
     * @return array<int, array{currency:string, pending_minor:int, processing_minor:int, completed_minor:int, fees_minor:int, next_payout_at:?string}>
     */
    public function summaryForOrganizers(?array $organizerIds): array
    {
        $query = Settlement::withoutGlobalScopes()
            ->whereIn('status', [Settlement::PENDING, Settlement::PROCESSING, Settlement::COMPLETED])
            ->when($organizerIds !== null, fn ($q) => $q->whereIn('organizer_id', $organizerIds));

        $rows = $query->selectRaw('currency, status, COALESCE(SUM(net_amount_minor),0) as net_minor, COALESCE(SUM(fees_minor),0) as fees_minor')
            ->groupBy('currency', 'status')->toBase()->get();

        $summary = [];
        foreach ($rows as $row) {
            $currency = (string) $row->currency;
            $summary[$currency] ??= [
                'currency' => $currency,
                'pending_minor' => 0,
                'processing_minor' => 0,
                'completed_minor' => 0,
                'fees_minor' => 0,
                'next_payout_at' => null,
            ];
            $key = match ($row->status) {
                Settlement::PENDING => 'pending_minor',
                Settlement::PROCESSING => 'processing_minor',
                default => 'completed_minor',
            };
            $summary[$currency][$key] += (int) $row->net_minor;
            if ($row->status !== Settlement::COMPLETED) {
                $summary[$currency]['fees_minor'] += (int) $row->fees_minor;
            }
        }

        foreach ($summary as &$entry) {
            $next = Payout::withoutGlobalScopes()
                ->whereIn('status', [Payout::SCHEDULED, Payout::PROCESSING])
                ->when($organizerIds !== null, fn ($q) => $q->whereIn('organizer_id', $organizerIds))
                ->where('currency', $entry['currency'])
                ->min('scheduled_for');
            $entry['next_payout_at'] = $next ? Carbon::parse($next)->toDateString() : null;
        }
        unset($entry);

        return array_values($summary);
    }

    /** @return array{payouts:int, settlements:int} */
    private function createPayoutFor(array $settlements): array
    {
        return DB::transaction(function () use ($settlements) {
            $first = $settlements[0];
            $gross = 0;
            $fees = 0;
            $net = 0;
            $ids = [];
            foreach ($settlements as $settlement) {
                // Re-check under lock: another run may have batched it already.
                $locked = Settlement::withoutGlobalScopes()->lockForUpdate()->find($settlement->id);
                if (! $locked || $locked->status !== Settlement::PROCESSING || $locked->payout_id !== null) {
                    continue;
                }
                $gross += (int) $locked->gross_amount_minor;
                $fees += (int) $locked->fees_minor;
                $net += (int) $locked->net_amount_minor;
                $ids[] = $locked->id;
            }
            if ($ids === []) {
                return ['payouts' => 0, 'settlements' => 0];
            }

            $payout = Payout::create([
                'organizer_id' => $first->organizer_id,
                'status' => Payout::SCHEDULED,
                'schedule' => self::schedule(),
                'method' => self::method(),
                'gross_minor' => $gross,
                'fees_minor' => $fees,
                'net_minor' => $net,
                'currency' => $first->currency,
                'scheduled_for' => self::nextRunDate(),
                'metadata' => ['settlement_count' => count($ids)],
            ]);

            Settlement::withoutGlobalScopes()->whereIn('id', $ids)->update(['payout_id' => $payout->id]);

            AuditLogService::log(
                action: 'payout_scheduled',
                targetEntity: 'payouts',
                targetId: (string) $payout->id,
                details: "Payout scheduled for {$payout->scheduled_for->toDateString()}: {$payout->currency} net {$payout->net_minor} minor units across ".count($ids).' settlement(s).',
                organizerId: (string) $payout->organizer_id,
            );

            return ['payouts' => 1, 'settlements' => count($ids)];
        }, 3);
    }

    /** Email every active owner of the organizer; never throws. */
    private function notifyOwners(string $organizerId, string $kind, ?Settlement $settlement = null, ?Payout $payout = null): void
    {
        try {
            $userIds = OrganizerUser::where('organizer_id', $organizerId)->where('is_active', true)
                ->where('role', TenantRole::EVENT_OWNER->value)
                ->pluck('user_id');
            if ($userIds->isEmpty()) {
                $userIds = OrganizerUser::where('organizer_id', $organizerId)->where('is_active', true)->pluck('user_id');
            }
            User::whereIn('id', $userIds)->get()
                ->each(fn (User $user) => $user->notify(new SettlementStatusNotification($kind, $settlement, $payout)));
        } catch (\Throwable $e) {
            Log::warning('settlements.notify_failed', ['kind' => $kind, 'organizer_id' => $organizerId, 'exception' => $e::class]);
        }
    }
}
