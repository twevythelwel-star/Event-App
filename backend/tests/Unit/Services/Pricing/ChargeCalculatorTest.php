<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Pricing;

use App\Models\ChargeRule;
use App\Models\Event;
use App\Services\Pricing\ChargeCalculator;
use Tests\TestCase;

/**
 * Checkout charge arithmetic with in-memory rules (no database): discounts first, then fees, then taxes, all on the
 * discounted item amounts, in integer minor units.
 */
class ChargeCalculatorTest extends TestCase
{
    private function event(array $attributes = []): Event
    {
        return (new Event)->forceFill($attributes + ['currency' => 'USD']);
    }

    private function rule(string $kind, string $method, string $appliesTo, ?int $rateBp = null, ?int $amountMinor = null, string $currency = 'USD'): ChargeRule
    {
        return (new ChargeRule)->forceFill([
            'kind' => $kind, 'label' => ucfirst($kind), 'method' => $method, 'applies_to' => $appliesTo,
            'rate_bp' => $rateBp, 'amount_minor' => $amountMinor, 'currency' => $currency,
        ]);
    }

    /** @return list<array{kind: string, line_total_minor: int, quantity: int}> */
    private function lines(int $ticketsMinor = 0, int $ticketQuantity = 0, int $foodMinor = 0, int $foodQuantity = 0): array
    {
        return array_values(array_filter([
            $ticketQuantity > 0 ? ['kind' => 'ticket', 'line_total_minor' => $ticketsMinor, 'quantity' => $ticketQuantity] : null,
            $foodQuantity > 0 ? ['kind' => 'food', 'line_total_minor' => $foodMinor, 'quantity' => $foodQuantity] : null,
        ]));
    }

    /** @return list<array{string, int, int}> kind, basis and amount of each line */
    private function summary(array $charges): array
    {
        return array_map(fn (array $c) => [$c['kind'], $c['basis_minor'], $c['amount_minor']], $charges);
    }

    public function test_fees_and_taxes_are_charged_on_the_discounted_amount(): void
    {
        $rules = [
            $this->rule('tax', 'percent', 'tickets', rateBp: 700),
            $this->rule('platform_fee', 'percent', 'all', rateBp: 500),
            $this->rule('discount', 'percent', 'tickets', rateBp: 1000),
        ];

        $charges = (new ChargeCalculator)->calculate($this->event(), $rules, $this->lines(10000, 2), 'USD');

        $this->assertSame([
            ['discount', 10000, 1000],
            ['platform_fee', 9000, 450],
            ['tax', 9000, 630],
        ], $this->summary($charges));
    }

    public function test_discount_never_exceeds_what_it_applies_to(): void
    {
        $rules = [$this->rule('discount', 'fixed_per_order', 'food', amountMinor: 5000)];

        $charges = (new ChargeCalculator)->calculate($this->event(), $rules, $this->lines(10000, 1, 3000, 2), 'USD');

        $this->assertSame([['discount', 3000, 3000]], $this->summary($charges));
    }

    public function test_whole_order_discount_is_split_between_tickets_and_food_pro_rata(): void
    {
        $rules = [
            $this->rule('discount', 'fixed_per_order', 'all', amountMinor: 1000),
            $this->rule('tax', 'percent', 'tickets', rateBp: 1000),
            $this->rule('tax', 'percent', 'food', rateBp: 1000),
        ];

        $charges = (new ChargeCalculator)->calculate($this->event(), $rules, $this->lines(6000, 1, 4000, 1), 'USD');

        $this->assertSame([
            ['discount', 10000, 1000],
            ['tax', 5400, 540],
            ['tax', 3600, 360],
        ], $this->summary($charges));
    }

    public function test_per_item_fee_is_multiplied_by_the_quantity_in_scope(): void
    {
        $rules = [$this->rule('host_fee', 'fixed_per_item', 'tickets', amountMinor: 150)];

        $charges = (new ChargeCalculator)->calculate($this->event(), $rules, $this->lines(9000, 3, 2000, 4), 'USD');

        $this->assertSame([['host_fee', 9000, 450]], $this->summary($charges));
    }

    public function test_fixed_rule_in_another_currency_is_skipped_not_converted(): void
    {
        $rules = [$this->rule('tax', 'fixed_per_order', 'all', amountMinor: 50000, currency: 'JMD')];

        $charges = (new ChargeCalculator)->calculate($this->event(), $rules, $this->lines(5000, 1), 'USD');

        $this->assertSame([], $charges);
    }

    public function test_rule_with_nothing_in_its_scope_adds_no_line(): void
    {
        $rules = [$this->rule('tax', 'percent', 'food', rateBp: 800)];

        $charges = (new ChargeCalculator)->calculate($this->event(), $rules, $this->lines(5000, 1), 'USD');

        $this->assertSame([], $charges);
    }

    public function test_event_packaging_and_service_fees_apply_only_to_orders_with_food(): void
    {
        $event = $this->event(['packaging_fee_minor' => 200, 'food_service_fee_minor' => 150]);
        $calculator = new ChargeCalculator;

        $ticketsOnly = $calculator->calculate($event, [], $this->lines(5000, 1), 'USD');
        $withFood = $calculator->calculate($event, [], $this->lines(5000, 1, 1800, 2), 'USD');

        $this->assertSame([], $ticketsOnly);
        $this->assertSame(['Packaging fee', 'Food service fee'], array_column($withFood, 'label'));
        $this->assertSame([['host_fee', 1800, 200], ['host_fee', 1800, 150]], $this->summary($withFood));
    }

    public function test_event_fees_in_another_currency_are_not_charged(): void
    {
        $event = $this->event(['currency' => 'JMD', 'packaging_fee_minor' => 20000]);

        $charges = (new ChargeCalculator)->calculate($event, [], $this->lines(0, 0, 1800, 2), 'USD');

        $this->assertSame([], $charges);
    }

    public function test_buyer_code_applies_after_host_discounts_and_only_to_what_remains(): void
    {
        $rules = [$this->rule('discount', 'fixed_per_order', 'tickets', amountMinor: 800)];
        $code = [
            'kind' => 'discount', 'label' => 'Code SUMMER', 'charge_rule_id' => null, 'method' => 'fixed_per_order',
            'rate_bp' => null, 'basis_minor' => 1000, 'amount_minor' => 500, 'currency' => 'USD', 'applies_to' => 'tickets',
        ];

        $charges = (new ChargeCalculator)->calculate($this->event(), $rules, $this->lines(1000, 1), 'USD', [$code]);

        $this->assertSame([['discount', 1000, 800], ['discount', 1000, 200]], $this->summary($charges));
        $this->assertSame('Code SUMMER', $charges[1]['label']);
        $this->assertArrayNotHasKey('applies_to', $charges[1]);
    }
}
