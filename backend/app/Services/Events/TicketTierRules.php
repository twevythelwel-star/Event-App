<?php

declare(strict_types=1);

namespace App\Services\Events;

/**
 * The rules a host's ticket tiers must meet before they are saved or published: names, prices, stock,
 * per-order limits, sale windows and the ticket design choices.
 */
final class TicketTierRules
{
    public const DESIGN_STYLES = ['premium_minimal', 'vip_dark', 'festival_color', 'modern_digital', 'elegant_gold', 'concert_pass'];

    public const ACCENT_COLORS = ['indigo', 'emerald', 'coral', 'cyan', 'violet', 'gold'];

    public const BACKGROUND_STYLES = ['solid', 'gradient', 'glow'];

    /**
     * @param  array<int, mixed>  $tiers
     *
     * @throws \InvalidArgumentException naming the first tier that breaks a rule
     */
    public function assertValid(array $tiers): void
    {
        foreach ($tiers as $idx => $tier) {
            if (! is_array($tier)) {
                throw new \InvalidArgumentException("Ticket tier #{$idx} must be an object.");
            }
            $name = trim((string) ($tier['name'] ?? ''));
            if (strlen($name) < 2) {
                throw new \InvalidArgumentException('Each ticket tier requires a name of at least 2 characters.');
            }
            $priceUsd = (float) ($tier['priceUSD'] ?? $tier['price_usd'] ?? -1);
            $priceJmd = (float) ($tier['priceJMD'] ?? $tier['price_jmd'] ?? -1);
            if ($priceUsd < 0 || $priceJmd < 0) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' prices cannot be negative.");
            }
            $stock = (int) ($tier['availableStock'] ?? $tier['available_stock'] ?? 0);
            if ($stock <= 0) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' must have a positive quantity limit.");
            }
            $maxPerCustomer = (int) ($tier['maxPerCustomer'] ?? $tier['max_per_customer'] ?? 1);
            if ($maxPerCustomer < 1 || $maxPerCustomer > $stock) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' maxPerCustomer must be between 1 and availableStock ({$stock}).");
            }
            $minPerOrder = (int) ($tier['minPerOrder'] ?? $tier['min_per_order'] ?? 1);
            if ($minPerOrder < 1 || $minPerOrder > $maxPerCustomer || $minPerOrder > $stock) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' minimum per order must be between 1 and its maximum per order.");
            }
            $admissionCount = (int) ($tier['admissionCount'] ?? $tier['admission_count'] ?? 1);
            if ($admissionCount < 1 || $admissionCount > 100) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' admissions per ticket must be between 1 and 100.");
            }
            if (isset($tier['category']) && (! is_string($tier['category']) || strlen($tier['category']) > 40)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' has an invalid category.");
            }
            if (isset($tier['visibility']) && ! in_array($tier['visibility'], ['public', 'hidden'], true)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' visibility must be public or hidden.");
            }
            if (isset($tier['designStyle']) && ! in_array($tier['designStyle'], self::DESIGN_STYLES, true)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' has an unsupported design style.");
            }
            if (isset($tier['accentColor']) && ! in_array($tier['accentColor'], self::ACCENT_COLORS, true)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' has an unsupported accent color.");
            }
            if (isset($tier['backgroundStyle']) && ! in_array($tier['backgroundStyle'], self::BACKGROUND_STYLES, true)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' has an unsupported background style.");
            }
            if (isset($tier['benefits']) && (! is_array($tier['benefits']) || count($tier['benefits']) > 20)) {
                throw new \InvalidArgumentException("Ticket tier '{$name}' may have at most 20 benefits.");
            }
            $saleStart = $tier['saleStartIso'] ?? $tier['sale_start_iso'] ?? null;
            $saleEnd = $tier['saleEndIso'] ?? $tier['sale_end_iso'] ?? null;
            if (! empty($saleStart) && ! empty($saleEnd)) {
                $startTs = strtotime((string) $saleStart);
                $endTs = strtotime((string) $saleEnd);
                if ($startTs === false || $endTs === false || $startTs > $endTs) {
                    throw new \InvalidArgumentException("Ticket tier '{$name}' sale start date must be on or before sale end date.");
                }
            }
        }
    }

    /**
     * The checkout has one authoritative currency per event; each tier carries it for display.
     *
     * @param  array<int, mixed>  $tiers
     * @return array<int, mixed>
     */
    public function withCurrency(array $tiers, string $currency): array
    {
        return array_map(
            fn (mixed $tier): mixed => is_array($tier) ? array_merge($tier, ['currency' => strtoupper($currency)]) : $tier,
            $tiers,
        );
    }
}
