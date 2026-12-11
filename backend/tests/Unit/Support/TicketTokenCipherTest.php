<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\TicketTokenCipher;
use Tests\TestCase;

/**
 * The admission credential's cryptography: tokens are stored only as hashes, and the deliverable ciphertext is only
 * accepted for the hash it was bound to.
 */
class TicketTokenCipherTest extends TestCase
{
    protected function tearDown(): void
    {
        TicketTokenCipher::forgetAll();

        parent::tearDown();
    }

    public function test_generated_tokens_carry_256_bits_of_randomness(): void
    {
        $first = TicketTokenCipher::generate();

        $this->assertMatchesRegularExpression('/^tok_[0-9a-f]{64}$/', $first);
        $this->assertNotSame($first, TicketTokenCipher::generate());
    }

    public function test_hash_is_the_sha256_of_the_trimmed_token(): void
    {
        $this->assertSame(hash('sha256', 'tok_abc'), TicketTokenCipher::hash('  tok_abc  '));
    }

    public function test_an_already_hashed_value_gives_its_hash_back(): void
    {
        $this->assertSame('abcdef', TicketTokenCipher::hash('sha256:ABCDEF'));
    }

    public function test_ciphertext_decrypts_to_the_token_for_its_own_hash(): void
    {
        $token = 'tok_'.str_repeat('a', 64);
        $hash = TicketTokenCipher::hash($token);

        $this->assertSame($token, TicketTokenCipher::decrypt(TicketTokenCipher::encrypt($hash, $token), $hash));
    }

    public function test_ciphertext_is_refused_for_any_other_hash(): void
    {
        $token = 'tok_'.str_repeat('a', 64);
        $ciphertext = TicketTokenCipher::encrypt(TicketTokenCipher::hash($token), $token);

        $this->assertNull(TicketTokenCipher::decrypt($ciphertext, TicketTokenCipher::hash('tok_'.str_repeat('b', 64))));
    }

    public function test_ciphertext_bound_to_a_hash_the_token_does_not_match_is_refused(): void
    {
        $victimHash = TicketTokenCipher::hash('tok_'.str_repeat('a', 64));
        $forged = TicketTokenCipher::encrypt($victimHash, 'tok_'.str_repeat('b', 64));

        $this->assertNull(TicketTokenCipher::decrypt($forged, $victimHash));
    }

    public function test_missing_or_tampered_ciphertext_is_refused(): void
    {
        $hash = TicketTokenCipher::hash('tok_abc');

        $this->assertNull(TicketTokenCipher::decrypt(null, $hash));
        $this->assertNull(TicketTokenCipher::decrypt('', $hash));
        $this->assertNull(TicketTokenCipher::decrypt('not-a-ciphertext', $hash));
    }

    public function test_hashed_values_are_never_remembered_as_raw_tokens(): void
    {
        TicketTokenCipher::remember('abc', 'sha256:abc');
        TicketTokenCipher::remember('def', 'tok_def');

        $this->assertNull(TicketTokenCipher::recall('abc'));
        $this->assertSame('tok_def', TicketTokenCipher::recall('DEF'));
    }

    public function test_redaction_removes_raw_tokens_from_log_text(): void
    {
        $token = 'tok_'.str_repeat('c', 64);

        $redacted = TicketTokenCipher::redact("Scanned {$token} at gate 2");

        $this->assertStringNotContainsString($token, $redacted);
        $this->assertSame('Scanned tok_[REDACTED:sha256:'.substr(hash('sha256', $token), 0, 12).'] at gate 2', $redacted);
    }
}
