<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\OrderCharge;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A host's sales and tax summary for one calendar year, across all of their
 * events: month by month, per currency, from settled orders (by order date)
 * and the fee/tax lines frozen on each order at checkout. Refunds are counted
 * in the month they were issued. Tax is also broken down by the label and
 * rate shown to buyers, which is what a filing needs. Nothing is estimated.
 */
final class HostTaxSummary
{
    public const SETTLED = ['paid', 'partially_refunded', 'confirmed'];

    /**
     * @param  list<string>|null  $organizerIds  null means every organizer (system administrators).
     * @return array{
     *     year: int,
     *     currencies: array<string, array{
     *         months: array<int, array{month: string, orders: int, gross: int, tax: int, fees: int, refunds: int, net: int}>,
     *         total: array{orders: int, gross: int, tax: int, fees: int, refunds: int, net: int},
     *         tax_lines: list<array{label: string, rate_bp: int|null, basis: int, amount: int}>
     *     }>
     * }
     */
    public function forYear(?array $organizerIds, int $year): array
    {
        $start = Carbon::create($year, 1, 1)->startOfDay();
        $end = $start->copy()->addYear();

        $orders = Order::withoutGlobalScopes()
            ->when($organizerIds !== null, fn ($query) => $query->whereIn('organizer_id', $organizerIds))
            ->whereIn('status', self::SETTLED)
            ->whereNull('deleted_at')
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->get(['id', 'currency', 'total_minor', 'created_at']);

        $charges = $orders->isEmpty() ? collect() : OrderCharge::whereIn('order_id', $orders->pluck('id'))
            ->whereIn('kind', ['tax', 'platform_fee', 'host_fee'])
            ->get(['order_id', 'kind', 'label', 'rate_bp', 'basis_minor', 'amount_minor']);

        $refunds = OrderAdjustment::query()
            ->where('type', 'refund')
            ->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end)
            ->whereHas('order', fn ($query) => $query->withoutGlobalScopes()
                ->when($organizerIds !== null, fn ($q) => $q->whereIn('organizer_id', $organizerIds)))
            ->get(['currency', 'amount_minor', 'occurred_at']);

        $ordersById = $orders->keyBy('id');
        $currencies = $orders->pluck('currency')->merge($refunds->pluck('currency'))->filter()->unique()->sort()->values();

        $report = [];
        foreach ($currencies as $currency) {
            $months = [];
            for ($month = 1; $month <= 12; $month++) {
                $months[$month] = ['month' => Carbon::create($year, $month, 1)->format('F'), 'orders' => 0, 'gross' => 0, 'tax' => 0, 'fees' => 0, 'refunds' => 0, 'net' => 0];
            }

            foreach ($orders->where('currency', $currency) as $order) {
                $month = (int) $order->created_at->month;
                $months[$month]['orders']++;
                $months[$month]['gross'] += (int) $order->total_minor;
            }

            $currencyCharges = $charges->filter(fn (OrderCharge $charge) => ($ordersById[$charge->order_id]->currency ?? null) === $currency);
            foreach ($currencyCharges as $charge) {
                $month = (int) $ordersById[$charge->order_id]->created_at->month;
                $months[$month][$charge->kind === 'tax' ? 'tax' : 'fees'] += (int) $charge->amount_minor;
            }

            foreach ($refunds->where('currency', $currency) as $refund) {
                $months[(int) $refund->occurred_at->month]['refunds'] += (int) $refund->amount_minor;
            }

            foreach ($months as $month => $row) {
                $months[$month]['net'] = $row['gross'] - $row['tax'] - $row['fees'] - $row['refunds'];
            }

            $total = ['orders' => 0, 'gross' => 0, 'tax' => 0, 'fees' => 0, 'refunds' => 0, 'net' => 0];
            foreach ($months as $row) {
                foreach (array_keys($total) as $key) {
                    $total[$key] += $row[$key];
                }
            }

            $report[$currency] = [
                'months' => $months,
                'total' => $total,
                'tax_lines' => $this->taxLines($currencyCharges->where('kind', 'tax')),
            ];
        }

        return ['year' => $year, 'currencies' => $report];
    }

    /**
     * @param  Collection<int, OrderCharge>  $taxCharges
     * @return list<array{label: string, rate_bp: int|null, basis: int, amount: int}>
     */
    private function taxLines(Collection $taxCharges): array
    {
        return $taxCharges
            ->groupBy(fn (OrderCharge $charge) => $charge->label.'|'.($charge->rate_bp ?? ''))
            ->map(fn (Collection $group) => [
                'label' => (string) $group->first()->label,
                'rate_bp' => $group->first()->rate_bp,
                'basis' => (int) $group->sum('basis_minor'),
                'amount' => (int) $group->sum('amount_minor'),
            ])
            ->sortByDesc('amount')
            ->values()
            ->all();
    }
}
