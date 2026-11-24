<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Payout;
use App\Models\Settlement;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an organizer's owners when a settlement changes state or a payout completes/fails.
 * Queued like the other host-facing mail so a mail problem never blocks settlement processing.
 */
class SettlementStatusNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $kind, // settlement_processing, settlement_completed, payout_completed, payout_failed
        public readonly ?Settlement $settlement = null,
        public readonly ?Payout $payout = null,
    ) {
        $this->onQueue(config('queue.names.notifications', 'notifications'));
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$subject, $lines] = match ($this->kind) {
            'settlement_processing' => [
                'Settlement eligible for payout — EventBite',
                ['A payment of '.$this->money($this->settlement?->gross_amount_minor, $this->settlement?->currency)
                    .' is now eligible for payout. Expected arrival: '
                    .($this->settlement?->expected_payout_at?->toDayDateTimeString() ?? 'the next payout run').'.'],
            ],
            'settlement_completed' => [
                'Settlement paid out — EventBite',
                ['A settlement of '.$this->money($this->settlement?->net_amount_minor, $this->settlement?->currency)
                    .' has been included in a completed payout.'],
            ],
            'payout_completed' => [
                'Payout sent — EventBite',
                ['Your payout of '.$this->money($this->payout?->net_minor, $this->payout?->currency)
                    .' has been sent'.($this->payout?->completed_at ? ' on '.$this->payout->completed_at->toDayDateTimeString() : '')
                    .'. View the fee breakdown on your settlements page.'],
            ],
            'payout_failed' => [
                'Payout failed — EventBite',
                ['Your payout of '.$this->money($this->payout?->net_minor, $this->payout?->currency)
                    .' could not be completed'
                    .($this->payout?->failure_reason ? ': '.$this->payout->failure_reason : '')
                    .'. Our team has been alerted and the funds remain in your balance.'],
            ],
            default => ['EventBite settlement update', ['Your settlement status has changed.']],
        };

        $mail = (new MailMessage)->subject($subject)->greeting('Hello '.$notifiable->name.',');
        foreach ($lines as $line) {
            $mail->line($line);
        }

        return $mail->action('View settlements', url('/host/settlements'));
    }

    private function money(?int $minor, ?string $currency): string
    {
        return Money::formatMinor((int) $minor, (string) ($currency ?: 'USD'));
    }
}
