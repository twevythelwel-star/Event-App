<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PayoutService;
use App\Services\SettlementService;
use Illuminate\Console\Command;

/**
 * Settlement pipeline run: release payments whose payout delay has elapsed, batch them into
 * scheduled payouts and start payouts whose date has arrived. Completion still requires a
 * verified provider confirmation — this command never marks money as sent by itself.
 */
class ProcessSettlementsAndPayouts extends Command
{
    protected $signature = 'settlements:process';

    protected $description = 'Release eligible settlements, generate scheduled payouts and start due payouts';

    public function handle(SettlementService $settlements, PayoutService $payouts): int
    {
        $released = $settlements->releaseEligible();
        $generated = $payouts->generateDue();
        $started = $payouts->startDuePayouts();

        $this->info("Released {$released} settlement(s); scheduled {$generated['created']} payout(s) covering {$generated['settlements']} settlement(s); started {$started} payout(s).");

        return self::SUCCESS;
    }
}
