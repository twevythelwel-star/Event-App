<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Pricing;

use App\Services\Pricing\OrderTotals;
use Tests\TestCase;

class OrderTotalsTest extends TestCase
{
    public function test_total_is_subtotal_less_discounts_plus_fees_and_tax(): void
    {
        $totals = OrderTotals::from('USD', [
            ['line_total_minor' => 6000],
            ['line_total_minor' => 4000],
        ], [
            ['kind' => 'discount', 'amount_minor' => 1000],
            ['kind' => 'platform_fee', 'amount_minor' => 450],
            ['kind' => 'host_fee', 'amount_minor' => 200],
            ['kind' => 'tax', 'amount_minor' => 630],
            ['kind' => 'tax', 'amount_minor' => 70],
        ]);

        $this->assertSame([
            'currency' => 'USD',
            'subtotal_minor' => 10000,
            'discount_minor' => 1000,
            'fees_minor' => 650,
            'tax_minor' => 700,
            'total_minor' => 10350,
        ], $totals->orderAttributes());
    }

    public function test_order_with_no_charges_totals_its_lines(): void
    {
        $totals = OrderTotals::from('JMD', [['line_total_minor' => 280000]], []);

        $this->assertSame(280000, $totals->totalMinor());
        $this->assertSame('J$2,800.00', $totals->toArray()['total']['formatted']);
    }
}
