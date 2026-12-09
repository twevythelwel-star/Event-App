<?php

declare(strict_types=1);

namespace App\Services\Events;

use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Turns the ticket rows of the event form into the stored ticket tier format. The form uses snake_case and
 * the event's local times; tiers are stored camelCase with ISO-8601 times that carry their offset.
 */
final class TicketTierForm
{
    /**
     * Ticket types from the event form, in the stored tier format. A row with the id of an existing tier keeps
     * that tier's other keys (so nothing the form does not show is lost); new rows get a new id. Removed rows
     * are dropped.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, mixed>  $existing  the event's stored tiers
     * @return list<array<string, mixed>>
     */
    public function toTiers(array $rows, array $existing, ?string $timezone): array
    {
        // Sale times are typed in the event's own time zone and stored with their offset.
        $tz = $timezone ?: config('events.market.default_timezone', 'America/New_York');
        $byId = collect($existing)->filter(fn ($tier) => is_array($tier) && isset($tier['id']))->keyBy('id');

        return collect($rows)->values()->map(function (array $row) use ($byId, $tz) {
            $id = (string) ($row['id'] ?? '');
            $tier = $id !== '' && $byId->has($id) ? $byId->get($id) : ['id' => 'tier-'.Str::lower(Str::random(8)), 'priceJMD' => 0];
            $price = round((float) $row['price'], 2);

            $tier['name'] = trim((string) $row['name']);
            $tier['description'] = trim((string) ($row['description'] ?? ''));
            if (array_key_exists('category', $row)) {
                $tier['category'] = trim((string) $row['category']);
            }
            $tier['priceUSD'] = $price;
            if (array_key_exists('price_usd', $tier)) {
                $tier['price_usd'] = $price; // the catalog reads this key first when present
            }
            if (array_key_exists('price_minor', $tier)) {
                $tier['price_minor'] = (int) round($price * 100);
                $tier['currency'] = 'USD';
            }
            if (array_key_exists('price_jmd', $row)) {
                $tier['priceJMD'] = round((float) ($row['price_jmd'] ?: 0), 2);
            } else {
                $tier['priceJMD'] = $tier['priceJMD'] ?? 0;
            }
            // Charged instead of the regular price until the event's early-bird period ends (TicketTierCatalog).
            $tier['earlyBirdPriceUSD'] = filled($row['early_bird_price'] ?? null)
                ? round((float) $row['early_bird_price'], 2) : null;
            $tier['availableStock'] = (int) $row['available_stock'];
            $tier['maxPerCustomer'] = (int) $row['max_per_customer'];
            if (array_key_exists('min_per_order', $row)) {
                $tier['minPerOrder'] = (int) $row['min_per_order'];
            }
            if (array_key_exists('admission_count', $row)) {
                $tier['admissionCount'] = (int) $row['admission_count'];
            }
            foreach ([
                'age_restriction' => 'ageRestriction',
                'admission_privileges' => 'admissionPrivileges',
                'included_food_and_drinks' => 'includedFoodAndDrinks',
            ] as $formKey => $tierKey) {
                if (array_key_exists($formKey, $row)) {
                    $tier[$tierKey] = trim((string) $row[$formKey]);
                }
            }
            if (array_key_exists('benefits', $row)) {
                $tier['benefits'] = collect(preg_split('/\R/', (string) $row['benefits']) ?: [])
                    ->map(fn ($benefit) => trim($benefit))
                    ->filter()
                    ->take(20)
                    ->values()
                    ->all();
            }
            foreach ([
                'refund_eligible' => ['refundEligible', fn ($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN)],
                'visibility' => ['visibility', fn ($value) => (string) $value],
                'design_style' => ['designStyle', fn ($value) => (string) $value],
                'accent_color' => ['accentColor', fn ($value) => (string) $value],
                'background_style' => ['backgroundStyle', fn ($value) => (string) $value],
                'is_active' => ['isActive', fn ($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN)],
            ] as $formKey => [$tierKey, $transform]) {
                if (array_key_exists($formKey, $row)) {
                    $tier[$tierKey] = $transform($row[$formKey]);
                }
            }
            $tier['saleStartIso'] = ! empty($row['sale_start']) ? Carbon::parse($row['sale_start'], $tz)->toIso8601String() : null;
            $tier['saleEndIso'] = ! empty($row['sale_end']) ? Carbon::parse($row['sale_end'], $tz)->toIso8601String() : null;
            // Timed-entry slot, frozen onto each ticket at issuance and enforced at the gate. Only
            // touched when the form sent the fields, so forms without them keep an existing slot.
            foreach (['entry_start' => 'entryStartIso', 'entry_end' => 'entryEndIso'] as $formKey => $tierKey) {
                if (array_key_exists($formKey, $row)) {
                    $tier[$tierKey] = ! empty($row[$formKey]) ? Carbon::parse($row[$formKey], $tz)->toIso8601String() : null;
                }
            }

            return $tier;
        })->all();
    }
}
