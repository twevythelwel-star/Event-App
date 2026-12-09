<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Surveys\PostEventSurveyService;
use Illuminate\Console\Command;

/**
 * Hourly: ask buyers of events that ended 2 hours to 7 days ago how likely they are to recommend it (NPS).
 * Each order is asked once (orders.survey_requested_at).
 */
class SendPostEventSurveys extends Command
{
    protected $signature = 'surveys:send-post-event';

    protected $description = 'Send the post-event NPS survey to buyers of recently ended events';

    public function handle(PostEventSurveyService $surveys): int
    {
        $this->info('Sent '.$surveys->sendDue().' post-event survey(s).');

        return self::SUCCESS;
    }
}
