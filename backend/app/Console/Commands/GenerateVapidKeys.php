<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Notifications\WebPush\WebPushCrypto;
use Illuminate\Console\Command;

/**
 * Prints a fresh VAPID key pair for lock-screen Web Push. Nothing is written: the keys go into the environment
 * (VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY). Replacing the pair invalidates every existing browser subscription.
 */
class GenerateVapidKeys extends Command
{
    protected $signature = 'webpush:vapid';

    protected $description = 'Generate a VAPID key pair for lock-screen Web Push notifications';

    public function handle(): int
    {
        $keys = WebPushCrypto::generateVapidKeys();

        $this->line('Add these to the environment (keep the private key secret):');
        $this->newLine();
        $this->line('VAPID_PUBLIC_KEY='.$keys['public']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['private']);
        $this->newLine();
        $this->warn('Changing an existing key pair signs every browser out of lock-screen alerts until they opt in again.');

        return self::SUCCESS;
    }
}
