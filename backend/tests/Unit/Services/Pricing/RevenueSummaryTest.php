<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Pricing;

use App\Models\CashPayment;
use App\Models\Order;
use App\Services\Pricing\RevenueSummary;
use Tests\TestCase;

/**
 * Dashboard revenue figures, built from unsaved orders and cash rows (no database).
 */
class RevenueSummaryTest extends TestCase
{
    private function order(string $currency, string $status, int $total, int $paid, int $refunded = 0): Order
    {
        return (new Order)->forceFill([
            'currency' => $currency, 'status' => $status,
            'total_minor' => $total, 'amount_paid_minor' => $paid, 'refunded_minor' => $refunded,
        ]);
    }

    /** @return array<string, int> each figure's minor units for one currency */
    private function figures(array $summary, string $currency): array
    {
        return array_map(fn (array $part) => $part['amount_minor'], $summary[$currency]);
    }

    public function test_figures_add_up_per_currency(): void
    {
        config(['money.default_currency' => 'USD']);

        $summary = RevenueSummary::byCurrency([
            $this->order('USD', 'paid', 5000, 5000),
            $this->order('USD', 'partially_paid', 4000, 1500),
            $this->order('USD', 'partially_refunded', 3000, 3000, 1000),
            $this->order('USD', 'cancelled', 2000, 0),
        ], [
            (new CashPayment)->forceFill(['currency' => 'USD', 'amount_minor' => 1500]),
        ]);

        $this->assertSame(
            ['gross' => 14000, 'received' => 9500, 'pending' => 2500, 'refunded' => 1000, 'net' => 8500, 'cash' => 1500],
            $this->figures($summary, 'USD'),
        );
    }

    public function test_overpaid_open_order_adds_nothing_to_pending(): void
    {
        $summary = RevenueSummary::byCurrency([$this->order('USD', 'under_verification', 2000, 2500)]);

        $this->assertSame(0, $summary['USD']['pending']['amount_minor']);
    }

    public function test_currencies_are_never_added_together_and_default_comes_first(): void
    {
        config(['money.default_currency' => 'USD']);

        $summary = RevenueSummary::byCurrency([
            $this->order('jmd', 'paid', 280000, 280000),
            $this->order('USD', 'paid', 5000, 5000),
            $this->order('', 'paid', 9999, 9999),
        ]);

        $this->assertSame(['USD', 'JMD'], array_keys($summary));
        $this->assertSame(5000, $summary['USD']['gross']['amount_minor']);
        $this->assertSame(280000, $summary['JMD']['gross']['amount_minor']);
    }

    public function test_no_orders_gives_a_zero_summary_in_the_default_currency(): void
    {
        config(['money.default_currency' => 'USD']);

        $summary = RevenueSummary::byCurrency([]);

        $this->assertSame(['USD'], array_keys($summary));
        $this->assertSame(['gross' => 0, 'received' => 0, 'pending' => 0, 'refunded' => 0, 'net' => 0, 'cash' => 0], $this->figures($summary, 'USD'));
    }
}
