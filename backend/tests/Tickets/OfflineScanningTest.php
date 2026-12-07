<?php

namespace Tests\Tickets;

use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\OfflineScanQueue;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\User;
use App\Services\Offline\OfflineTicketValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Offline scanning coverage: manifest download, provisional-scan sync,
 * idempotent replay, conflict resolution and queue status — per
 * docs/eventbite-offline-scanning-security.md §2.
 */
class OfflineScanningTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private Organizer $organizer;

    private User $checker;

    /** @var array<string, string> order id => raw token */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = Organizer::create(['name' => 'Offline Org', 'slug' => 'offline-org']);
        $this->event = Event::allTenants()->create([
            'organizer_id' => $this->organizer->id,
            'slug' => 'offline-night',
            'title' => 'Offline Night',
            'date_str' => 'Saturday, November 28, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => 'Offline Org',
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
        ]);

        $this->checker = $this->worker('offline-checker@example.test', 'ticket_checker');
    }

    private function worker(string $email, string $role): User
    {
        $user = User::create(['name' => ucfirst(str_replace('_', ' ', $role)), 'email' => $email, 'password' => bcrypt('password'), 'status' => 'active']);
        EventWorkerAssignment::create([
            'organizer_id' => $this->organizer->id,
            'event_id' => $this->event->id,
            'user_id' => $user->id,
            'worker_role' => $role,
            'status' => 'active',
            'is_active' => true,
        ]);

        return $user;
    }

    private function order(string $status = 'paid', string $code = 'OFF-1', ?Event $event = null): Order
    {
        $event ??= $this->event;
        $token = Order::generateSecureTicketToken();

        $order = Order::allTenants()->create([
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'ticket_code' => $code,
            'order_number' => "ORD-{$code}",
            'customer_name' => 'Offline Guest',
            'customer_phone' => '+1 876 555 0199',
            'method' => 'bank',
            'subtotal' => 2000,
            'total_amount' => 2000,
            'amount_paid' => $status === 'paid' ? 2000 : 0,
            'currency' => 'JMD',
            'status' => $status,
            'secure_ticket_token' => $token,
        ]);
        $this->tokens[$order->id] = $token;

        return $order;
    }

    private function hashFor(Order $order): string
    {
        return Order::hashTicketToken($this->tokens[$order->id]);
    }

    private function manifest(): array
    {
        $response = $this->actingAs($this->checker)->getJson("/api/v1/events/{$this->event->id}/offline-data");
        $response->assertOk();
        $body = $response->json();

        return ['body' => $body, 'manifest' => json_decode($body['manifest'], true)];
    }

    private function scanPayload(Order $order, ?string $clientScanId = null): array
    {
        return [
            'client_scan_id' => $clientScanId ?? Str::uuid()->toString(),
            'token_hash' => $this->hashFor($order),
            'scanned_at' => now()->subMinutes(3)->toIso8601String(),
        ];
    }

    private function sync(array $scans, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->checker)->postJson('/api/v1/offline/sync', [
            'event_id' => $this->event->id,
            'device_id' => 'test-device-1',
            'scans' => $scans,
        ]);
    }

    // ── Manifest download ──────────────────────────────────────────────────

    public function test_manifest_requires_authentication(): void
    {
        $this->getJson("/api/v1/events/{$this->event->id}/offline-data")->assertUnauthorized();
    }

    public function test_manifest_requires_scan_permission(): void
    {
        $foodWorker = $this->worker('offline-food@example.test', 'food_station_worker');
        $this->actingAs($foodWorker)
            ->getJson("/api/v1/events/{$this->event->id}/offline-data")
            ->assertForbidden();
    }

    public function test_manifest_contains_hashes_never_raw_tokens_or_payment_pii(): void
    {
        $order = $this->order('paid', 'OFF-SEC');

        ['body' => $body, 'manifest' => $manifest] = $this->manifest();

        $this->assertSame('om-'.substr($body['version'], 3), $manifest['version']);
        $this->assertNotEmpty($body['signature']);
        $this->assertSame('HMAC-SHA256', $body['signature_algorithm']);
        $this->assertStringNotContainsString($this->tokens[$order->id], $body['manifest']);
        $this->assertStringNotContainsString('tok_', $body['manifest']);
        $this->assertStringNotContainsString('876 555 0199', $body['manifest']);
        $this->assertStringNotContainsString('customer_phone', $body['manifest']);

        $entry = collect($manifest['tickets'])->firstWhere('order_id', $order->id);
        $this->assertNotNull($entry);
        $this->assertSame($this->hashFor($order), $entry['token_sha256']);
        $this->assertTrue($entry['eligible']);
        $this->assertFalse($entry['admitted']);
        $this->assertSame('Offline Guest', $entry['customer_name']);
    }

    public function test_manifest_version_is_stable_and_unchanged_param_short_circuits(): void
    {
        $this->order('paid', 'OFF-VER');

        ['body' => $first] = $this->manifest();
        $version = $first['version'];

        // No ticket changes → identical version and a cheap unchanged response.
        $again = $this->actingAs($this->checker)
            ->getJson("/api/v1/events/{$this->event->id}/offline-data?known_version={$version}")
            ->assertOk()->json();
        $this->assertTrue($again['unchanged']);
        $this->assertSame($version, $again['version']);

        // A new ticket changes the dataset version.
        $this->order('paid', 'OFF-VER-2');
        ['body' => $second] = $this->manifest();
        $this->assertNotSame($version, $second['version']);
    }

    public function test_manifest_marks_revoked_and_admitted_tickets(): void
    {
        $revoked = $this->order('refunded', 'OFF-REV');
        $admitted = $this->order('paid', 'OFF-ADM');
        $admitted->forceFill(['checked_in_at' => now()->subHour(), 'checked_in_by' => $this->checker->id])->save();

        ['manifest' => $manifest] = $this->manifest();
        $entries = collect($manifest['tickets'])->keyBy('order_id');

        $this->assertTrue($entries[$revoked->id]['revoked']);
        $this->assertFalse($entries[$revoked->id]['eligible']);
        $this->assertTrue($entries[$admitted->id]['admitted']);
    }

    // ── Sync: apply, replay, conflicts ─────────────────────────────────────

    public function test_sync_applies_provisional_scan_and_records_queue_row(): void
    {
        $order = $this->order('paid', 'OFF-SYNC');
        $clientScanId = Str::uuid()->toString();

        $response = $this->sync([$this->scanPayload($order, $clientScanId)])->assertOk();
        $result = $response->json('results.0');

        $this->assertSame('applied', $result['status']);
        $this->assertSame('confirmed_admission', $result['resolution']);
        $this->assertSame($order->id, $result['order_id']);
        $this->assertNotNull($order->fresh()->checked_in_at);

        $this->assertDatabaseHas('offline_scan_queue', [
            'client_scan_id' => $clientScanId,
            'event_id' => $this->event->id,
            'user_id' => $this->checker->id,
            'device_id' => 'test-device-1',
            'status' => 'applied',
            'resolution' => 'confirmed_admission',
        ]);
        // Only the hash is persisted — never a raw token.
        $this->assertSame($this->hashFor($order), OfflineScanQueue::where('client_scan_id', $clientScanId)->value('token_hash'));
    }

    public function test_sync_replay_is_idempotent(): void
    {
        $order = $this->order('paid', 'OFF-REPLAY');
        $clientScanId = Str::uuid()->toString();
        $payload = $this->scanPayload($order, $clientScanId);

        $this->sync([$payload])->assertOk()->assertJsonPath('results.0.status', 'applied');
        $checkedInAt = $order->fresh()->checked_in_at;

        // Same client_scan_id re-uploaded: deduped, no second admission side effects.
        $replay = $this->sync([$payload])->assertOk()->assertJsonPath('results.0.status', 'replayed');
        $this->assertSame($checkedInAt?->toIso8601String(), $order->fresh()->checked_in_at?->toIso8601String());
        $this->assertSame(1, OfflineScanQueue::where('client_scan_id', $clientScanId)->count());
    }

    public function test_second_device_scan_of_same_ticket_is_a_duplicate_conflict(): void
    {
        $order = $this->order('paid', 'OFF-DUP');

        // Device A admits while "offline".
        $this->sync([$this->scanPayload($order)])->assertOk()->assertJsonPath('results.0.status', 'applied');

        // Device B scanned the same ticket before reconnecting → conflict, not silent admit.
        $other = $this->worker('offline-checker-b@example.test', 'ticket_checker');
        $response = $this->sync([$this->scanPayload($order)], $other)->assertOk();
        $result = $response->json('results.0');

        $this->assertSame('conflict', $result['status']);
        $this->assertSame('offline_duplicate_conflict', $result['resolution']);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'offline_duplicate_conflict']);
    }

    public function test_unknown_and_malformed_hashes_are_rejected(): void
    {
        $unknown = str_repeat('a', 64);
        $response = $this->sync([[
            'client_scan_id' => Str::uuid()->toString(),
            'token_hash' => $unknown,
            'scanned_at' => now()->toIso8601String(),
        ]])->assertOk();
        $this->assertSame('rejected', $response->json('results.0.status'));

        // Malformed payloads never reach reconciliation.
        $bad = $this->sync([['client_scan_id' => 'x', 'token_hash' => 'not-a-hash', 'scanned_at' => 'garbage']])->assertOk();
        $this->assertSame('error', $bad->json('results.0.status'));
        $this->assertSame('invalid_payload', $bad->json('results.0.resolution'));
    }

    public function test_ticket_revoked_after_manifest_is_a_revocation_conflict(): void
    {
        // Status-level revocation keeps the token hash resolvable, so sync can link
        // the provisional scan back to the revoked order and flag the conflict.
        $order = $this->order('refunded', 'OFF-LATE-REV');
        $payload = $this->scanPayload($order);

        $response = $this->sync([$payload])->assertOk();
        $result = $response->json('results.0');

        $this->assertSame('rejected', $result['status']);
        $this->assertSame('offline_revocation_conflict', $result['resolution']);
        $this->assertNull($order->fresh()->checked_in_at);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'offline_revocation_conflict']);
    }

    public function test_hard_revoked_token_is_unresolvable_and_rejected(): void
    {
        // revokeTicketToken rotates the stored hash to a sentinel: the dead QR resolves
        // to nothing at all — same fail-closed outcome as an online scan of it.
        $order = $this->order('paid', 'OFF-HARD-REV');
        $payload = $this->scanPayload($order);
        $order->revokeTicketToken($this->checker, 'Compromised QR');

        $response = $this->sync([$payload])->assertOk();
        $result = $response->json('results.0');

        $this->assertSame('rejected', $result['status']);
        $this->assertNull($order->fresh()->checked_in_at);
    }

    public function test_sync_requires_scan_permission(): void
    {
        $order = $this->order('paid', 'OFF-PERM');
        $foodWorker = $this->worker('offline-sync-food@example.test', 'food_station_worker');
        $this->sync([$this->scanPayload($order)], $foodWorker)->assertForbidden();
    }

    public function test_status_endpoint_reports_queue_state(): void
    {
        $order = $this->order('paid', 'OFF-STATUS');
        $this->sync([$this->scanPayload($order)])->assertOk();

        $status = $this->actingAs($this->checker)->getJson('/api/v1/offline/status')->assertOk()->json();
        $this->assertSame(1, $status['applied']);
        $this->assertSame(0, $status['pending']);
        $this->assertNotNull($status['last_synced_at']);
    }

    // ── Service-level rules ────────────────────────────────────────────────

    public function test_validator_evaluate_entry_mirrors_client_verdicts(): void
    {
        $validator = app(OfflineTicketValidator::class);

        $this->assertSame('admit', $validator->evaluateEntry([
            'eligible' => true, 'revoked' => false, 'admitted' => false,
        ])['result']);

        $this->assertSame('duplicate', $validator->evaluateEntry([
            'eligible' => true, 'revoked' => false, 'admitted' => true, 'admitted_at' => '2026-11-28T18:00:00+00:00',
        ])['result']);

        $this->assertSame('reject', $validator->evaluateEntry([
            'eligible' => true, 'revoked' => true, 'admitted' => false,
        ])['result']);

        $this->assertSame('reject', $validator->evaluateEntry([
            'eligible' => false, 'revoked' => false, 'admitted' => false,
        ])['result']);
    }

    public function test_retry_backoff_is_exponential_and_capped(): void
    {
        $validator = app(OfflineTicketValidator::class);
        $this->assertSame(5, $validator->nextRetryDelaySeconds(0));
        $this->assertSame(10, $validator->nextRetryDelaySeconds(1));
        $this->assertSame(20, $validator->nextRetryDelaySeconds(2));
        $this->assertSame(300, $validator->nextRetryDelaySeconds(20));
    }

    public function test_manifest_signature_verifies_and_detects_tampering(): void
    {
        $validator = app(OfflineTicketValidator::class);
        $canonical = $validator->canonicalJson(['kind' => 'test', 'version' => 'om-1']);
        $signature = $validator->signManifest($canonical);

        $this->assertTrue($validator->verifyManifestSignature($canonical, $signature));
        $this->assertFalse($validator->verifyManifestSignature($canonical.'x', $signature));
    }
}
