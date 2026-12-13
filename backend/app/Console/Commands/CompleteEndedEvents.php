<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Events\EventCompletion;
use Illuminate\Console\Command;

/**
 * Every five minutes: mark published events completed once their resolved end has passed (decision 0012).
 * Safe to run again at any time; an event is completed and audited once.
 */
class CompleteEndedEvents extends Command
{
    protected $signature = 'events:complete-ended';

    protected $description = 'Mark published events completed once their end date and time have passed';

    public function handle(EventCompletion $completion): int
    {
        $this->info('Completed '.$completion->completeEnded().' ended event(s).');

        return self::SUCCESS;
    }
}
