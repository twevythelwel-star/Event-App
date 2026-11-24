<?php

namespace Tests\Unit;

use App\Support\Money;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Money is the only place financial arithmetic happens: exact integer minor units, text parsing,
 * half-up basis-point percentages, and hard currency isolation. These are pure unit tests — no DB.
 */
class MoneyTest extends TestCase
{
    public function test_decimal_input_is_parsed_exactly_as_text(): void
    {
        $this->assertSame(1999, Money::parse('19.99', 'USD')->minor());
        $this->assertSame(123456, Money::parse('1,234.56', 'USD')->minor());
        $this->assertSame(100000, Money::parse(1000, 'USD')->minor()); // int input is major units
        $this->assertSame(0, Money::parse(null, 'USD')->minor());
        $this->assertSame(0, Money::parse('', 'USD')->minor());
        $this->assertSame(-300, Money::parse('-3.00', 'USD')->minor());
        $this->assertSame(13, Money::parse('0.125', 'USD')->minor(), 'extra precision rounds half-up');
        $this->assertSame(12, Money::parse('0.124', 'USD')->minor());
        $this->assertSame(1500, Money::parse('J$15.00', 'JMD')->minor(), 'the currency symbol is stripped');
    }

    public function test_invalid_amounts_are_rejected(): void
    {
        foreach (['abc', '12.34.56', '--5', '1.2.3', '€9.99'] as $bad) {
            try {
                Money::parse($bad, 'USD');
                $this->fail("'{$bad}' should not parse");
            } catch (InvalidArgumentException) {
            }
        }
        // Spaces and commas are accepted as grouping separators by design.
        $this->assertSame(12300, Money::parse('1 2 3', 'USD')->minor());
    }

    public function test_arithmetic_is_exact_and_currency_isolated(): void
    {
        $a = Money::parse('19.99', 'USD');
        $b = Money::parse('0.01', 'USD');
        $this->assertSame(2000, $a->plus($b)->minor());
        $this->assertSame(1998, $a->minus($b)->minor());
        $this->assertSame(3998, $a->times(2)->minor());
        $this->assertSame(-1999, $a->negate()->minor());

        try {
            $a->plus(Money::parse('1.00', 'JMD'));
            $this->fail('USD and JMD must never be added');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Cannot combine', $e->getMessage());
        }
        try {
            $a->compareTo(Money::ofMinor(1, 'JMD'));
            $this->fail('USD and JMD must never be compared');
        } catch (InvalidArgumentException) {
        }
    }

    public function test_percentage_rounds_half_up_in_basis_points(): void
    {
        // 8.25% of $100.00 = $8.25 exactly.
        $this->assertSame(825, Money::parse('100.00', 'USD')->percentage(825)->minor());
        // 50% deposit of $19.99 = $9.995 → 1000 cents (half-up), not 999.
        $this->assertSame(1000, Money::parse('19.99', 'USD')->percentage(5000)->minor());
        // Negative amounts keep their sign through rounding.
        $this->assertSame(-1000, Money::parse('-19.99', 'USD')->percentage(5000)->minor());
        // Tiny shares can round to zero.
        $this->assertTrue(Money::parse('0.01', 'USD')->percentage(1)->isZero());
    }

    public function test_comparison_helpers_and_min_max(): void
    {
        $a = Money::ofMinor(100, 'USD');
        $b = Money::ofMinor(200, 'USD');
        $this->assertSame(-1, $a->compareTo($b));
        $this->assertTrue($a->min($b)->equals($a));
        $this->assertTrue($a->max($b)->equals($b));
        $this->assertTrue(Money::zero('USD')->isZero());
        $this->assertTrue(Money::ofMinor(-1, 'USD')->isNegative());
        $this->assertFalse(Money::ofMinor(-1, 'USD')->isPositive());
        // equals() is currency-aware: same minor units in different currencies are not equal.
        $this->assertFalse(Money::ofMinor(100, 'USD')->equals(Money::ofMinor(100, 'JMD')));
    }

    public function test_serialization_and_display_are_exact(): void
    {
        $money = Money::parse('-1234.50', 'USD');
        $this->assertSame('-1234.50', $money->toDecimalString());
        $this->assertSame(-1234.5, $money->toMajorNumber());
        $this->assertSame('-$1,234.50', $money->display());
        $this->assertSame([
            'amount_minor' => -123450,
            'currency' => 'USD',
            'amount' => '-1234.50',
            'formatted' => '-$1,234.50',
        ], $money->jsonSerialize());
        $this->assertSame('J$2,800.00', Money::formatMinor(280000, 'JMD'));
    }
}
