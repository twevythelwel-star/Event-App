<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'encrypted_qr_payload')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->text('encrypted_qr_payload')->nullable()->after('secure_ticket_token_hash');
            });
        }

        // Backfill any tokens stored in the legacy single-host file vault, then remove the file
        // so Laravel Cloud multi-replica deployments rely exclusively on the database column.
        $legacyVaultPath = storage_path('app/private/qr_delivery_vault.enc');
        if (is_file($legacyVaultPath)) {
            $map = $this->loadLegacyVault($legacyVaultPath);
            foreach ($map as $hash => $rawToken) {
                if (! is_string($hash) || ! is_string($rawToken) || $hash === '' || $rawToken === '' || str_starts_with($rawToken, 'sha256:')) {
                    continue;
                }
                $normalizedHash = strtolower(trim($hash));
                if (hash('sha256', trim($rawToken)) !== $normalizedHash) {
                    continue;
                }
                $ciphertext = Crypt::encryptString(json_encode([
                    'h' => $normalizedHash,
                    't' => trim($rawToken),
                ], JSON_THROW_ON_ERROR));

                DB::table('orders')
                    ->where('secure_ticket_token_hash', $normalizedHash)
                    ->whereNull('token_revoked_at')
                    ->whereNull('encrypted_qr_payload')
                    ->update(['encrypted_qr_payload' => $ciphertext]);
            }

            @unlink($legacyVaultPath);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('orders', 'encrypted_qr_payload')) {
            Schema::table('orders', function (Blueprint $table): void {
                $table->dropColumn('encrypted_qr_payload');
            });
        }
    }

    /**
     * @return array<string, string>
     */
    private function loadLegacyVault(string $path): array
    {
        $raw = @file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $key = hash('sha256', (string) config('app.key', 'eventbite-qr-vault-key'), true);
        $decoded = base64_decode($raw, true);
        if (! is_string($decoded) || strlen($decoded) < 48) {
            return [];
        }
        $iv = substr($decoded, 0, 16);
        $mac = substr($decoded, 16, 32);
        $cipher = substr($decoded, 48);
        if (! hash_equals($mac, hash_hmac('sha256', $iv.$cipher, $key, true))) {
            return [];
        }
        $plain = openssl_decrypt($cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if (! is_string($plain)) {
            return [];
        }
        $data = json_decode($plain, true);

        return is_array($data) ? $data : [];
    }
};
