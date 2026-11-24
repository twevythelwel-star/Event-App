<?php

use App\Services\HostIdentityVerificationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('queue:prune-failed --hours=336')->dailyAt('03:20')->withoutOverlapping()->onOneServer();
Schedule::command('commerce:expire-reservations --batch=200')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('payments:reconcile-stripe --limit=100 --stale-minutes=5')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
// Settlement pipeline: release eligible funds, batch payouts and start due payout runs.
Schedule::command('settlements:process')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('tickets:offer-waitlist')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
// "Your event is tomorrow" reminders for paid/authorized ticket holders (opt-out honored).
Schedule::command('tickets:send-event-reminders')->hourly()->withoutOverlapping()->onOneServer();

Artisan::command('compliance:purge-expired-id-documents', function () {
    $result = HostIdentityVerificationService::enforceRetentionAndExpirationPolicy();
    $this->info("Purged {$result['purged_files']} expired identity document blob(s); marked {$result['marked_expired']} verification(s) expired.");
})->purpose('Enforce legally reviewed retention and deletion schedule for host government ID documents');

Schedule::command('compliance:purge-expired-id-documents')->dailyAt('02:45')->withoutOverlapping()->onOneServer();
// Verified compliance-database records past their next review date need checking again (ComplianceReviewWorkflow).
Schedule::command('compliance:flag-due-reviews')->dailyAt('03:15')->withoutOverlapping()->onOneServer();
// Queued reminders for verified permits, licences and host IDs expiring in 30 or 7 days, or expired yesterday.
Schedule::command('compliance:notify-expiring')->dailyAt('07:30')->withoutOverlapping()->onOneServer();

// Apple Wallet: warn ahead of the pass certificate expiring (docs/eventbite-apple-wallet.md).
Schedule::command('wallet:check --warn-days=30')->weeklyOn(1, '08:00')
    ->when(fn () => (bool) config('wallet.apple.enabled'))->withoutOverlapping()->onOneServer();
