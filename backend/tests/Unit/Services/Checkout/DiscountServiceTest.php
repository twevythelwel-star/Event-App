<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Checkout;

use App\Models\DiscountCode;
use App\Services\Checkout\DiscountService;
use Tests\TestCase;

/**
 * What a promotional code takes off a cart. Whether a code may be used at all (dates, usage limits) is checked
 * against stored codes and redemptions, and is covered by the checkout feature tests.
 */
class DiscountServiceTest extends TestCase
{
    private function code(array $attributes): DiscountCode
    {
        return new DiscountCode($attributes + ['code' => 'SUMMER', 'applies_to' => 'tickets']);
    }

    /** @return list<array<string, mixed>> */
    private function cart(): array
    {
        return [
            ['kind' => 'ticket', 'id' => 'tier-general', 'quantity' => 2, 'line_total_minor' => 4000],
            ['kind' => 'ticket', 'id' => 'tier-vip', 'quantity' => 1, 'line_total_minor' => 6000],
            ['kind' => 'food', 'id' => 'menu-jerk', 'quantity' => 2, 'line_total_minor' => 2000],
        ];
    }

    public function test_code_entry_is_normalized_to_upper_case_letters_digits_dashes_and_underscores(): void
    {
        $this->assertSame('SUMMER-10_VIP', DiscountService::normalize('  summer-10_vip! '));
    }

    public function test_percent_code_applies_to_ticket_lines_by_default(): void
    {
        $this->assertSame(2500, DiscountService::amount($this->code(['kind' => 'percent', 'amount' => 25]), $this->cart()));
    }

    public function test_percent_code_is_rounded_to_the_nearest_minor_unit(): void
    {
        $lines = [['kind' => 'ticket', 'quantity' => 1, 'line_total_minor' => 999]];

        $this->assertSame(150, DiscountService::amount($this->code(['kind' => 'percent', 'amount' => 15]), $lines));
    }

    public function test_percent_above_one_hundred_takes_off_no_more_than_the_basis(): void
    {
        $this->assertSame(10000, DiscountService::amount($this->code(['kind' => 'percent', 'amount' => 150]), $this->cart()));
    }

    public function test_fixed_code_never_exceeds_what_it_applies_to(): void
    {
        $code = $this->code(['kind' => 'fixed', 'amount' => 5000, 'applies_to' => 'food']);

        $this->assertSame(2000, DiscountService::amount($code, $this->cart()));
    }

    public function test_tier_limited_code_applies_only_to_those_tiers(): void
    {
        $code = $this->code(['kind' => 'percent', 'amount' => 10, 'ticket_tier_ids' => ['tier-vip']]);

        $this->assertSame(600, DiscountService::amount($code, $this->cart()));
    }

    public function test_whole_order_code_applies_to_tickets_and_food(): void
    {
        $code = $this->code(['kind' => 'percent', 'amount' => 10, 'applies_to' => 'all']);

        $this->assertSame(1200, DiscountService::amount($code, $this->cart()));
    }

    public function test_charge_line_carries_the_rate_basis_and_scope(): void
    {
        $code = $this->code(['kind' => 'percent', 'amount' => 25]);

        $this->assertSame([
            'kind' => 'discount', 'label' => 'Code SUMMER', 'charge_rule_id' => null,
            'method' => 'percent', 'rate_bp' => 2500,
            'basis_minor' => 10000, 'amount_minor' => 2500,
            'currency' => 'USD', 'applies_to' => 'tickets',
        ], DiscountService::chargeLine($code, $this->cart(), 'USD'));
    }
}
