<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Events;

use App\Services\Events\TicketTierRules;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TicketTierRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function validTier(array $overrides = []): array
    {
        return array_merge([
            'name' => 'General',
            'priceUSD' => 25,
            'priceJMD' => 3900,
            'availableStock' => 10,
            'maxPerCustomer' => 4,
            'minPerOrder' => 1,
        ], $overrides);
    }

    public function test_valid_tiers_are_accepted(): void
    {
        $tiers = [
            self::validTier(),
            self::validTier(['name' => 'Free entry', 'priceUSD' => 0, 'priceJMD' => 0, 'visibility' => 'hidden']),
            ['name' => 'Snake case', 'price_usd' => 10, 'price_jmd' => 1500, 'available_stock' => 5, 'max_per_customer' => 5],
        ];

        (new TicketTierRules)->assertValid($tiers);

        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidTiers(): array
    {
        return [
            'not an object' => ['General', 'Ticket tier #0 must be an object.'],
            'short name' => [self::validTier(['name' => 'A']), 'Each ticket tier requires a name of at least 2 characters.'],
            'negative price' => [self::validTier(['priceUSD' => -1]), "Ticket tier 'General' prices cannot be negative."],
            'missing price' => [array_diff_key(self::validTier(), ['priceJMD' => true]), "Ticket tier 'General' prices cannot be negative."],
            'no stock' => [self::validTier(['availableStock' => 0]), "Ticket tier 'General' must have a positive quantity limit."],
            'per-customer limit above stock' => [self::validTier(['maxPerCustomer' => 11]), "Ticket tier 'General' maxPerCustomer must be between 1 and availableStock (10)."],
            'minimum above maximum' => [self::validTier(['minPerOrder' => 5]), "Ticket tier 'General' minimum per order must be between 1 and its maximum per order."],
            'too many admissions' => [self::validTier(['admissionCount' => 101]), "Ticket tier 'General' admissions per ticket must be between 1 and 100."],
            'unknown visibility' => [self::validTier(['visibility' => 'secret']), "Ticket tier 'General' visibility must be public or hidden."],
            'unknown design' => [self::validTier(['designStyle' => 'neon']), "Ticket tier 'General' has an unsupported design style."],
            'too many benefits' => [self::validTier(['benefits' => array_fill(0, 21, 'Perk')]), "Ticket tier 'General' may have at most 20 benefits."],
            'sale ends before it starts' => [self::validTier(['saleStartIso' => '2026-06-02T10:00:00Z', 'saleEndIso' => '2026-06-01T10:00:00Z']), "Ticket tier 'General' sale start date must be on or before sale end date."],
        ];
    }

    #[DataProvider('invalidTiers')]
    public function test_invalid_tier_is_rejected_with_the_rule_it_breaks(mixed $tier, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new TicketTierRules)->assertValid([$tier]);
    }

    public function test_with_currency_stamps_the_event_currency_on_each_tier(): void
    {
        $tiers = (new TicketTierRules)->withCurrency([self::validTier(), 'not a tier'], 'jmd');

        $this->assertSame('JMD', $tiers[0]['currency']);
        $this->assertSame('not a tier', $tiers[1]);
    }
}
