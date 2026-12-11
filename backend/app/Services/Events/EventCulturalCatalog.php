<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Models\Country;
use App\Models\Dish;
use App\Models\Event;
use App\Models\EventDish;

/**
 * An event's cultural identities, countries and dishes: the rules that tie them together, and saving them.
 */
final class EventCulturalCatalog
{
    /**
     * Each country must belong to a selected cultural identity, and each dish to a selected country.
     *
     * @param  array<string, mixed>  $data  request input: cultural_category_ids, country_ids, dish_ids, custom_dishes
     *
     * @throws \InvalidArgumentException
     */
    public function assertValid(?Event $event, array $data): void
    {
        $countryIds = array_values($data['country_ids'] ?? $event?->countries()->pluck('countries.id')->all() ?? []);
        $categoryIds = array_values($data['cultural_category_ids'] ?? $event?->culturalCategories()->pluck('cultural_categories.id')->all() ?? []);
        if ($countryIds !== [] && $categoryIds !== []) {
            $matchingCountries = Country::query()
                ->whereIn('countries.id', $countryIds)
                ->join('cultural_region_countries', 'cultural_region_countries.country_id', '=', 'countries.id')
                ->join('cultural_regions', 'cultural_regions.id', '=', 'cultural_region_countries.cultural_region_id')
                ->whereIn('cultural_regions.cultural_category_id', $categoryIds)
                ->distinct()
                ->pluck('countries.id');
            if ($matchingCountries->count() !== count(array_unique($countryIds))) {
                throw new \InvalidArgumentException('Each selected country must belong to one of the selected cultural identities.');
            }
        }
        foreach ($data['custom_dishes'] ?? [] as $dish) {
            if (! in_array($dish['country_id'], $countryIds, true)) {
                throw new \InvalidArgumentException('Custom dishes must belong to a country selected for this event.');
            }
        }
        if (array_key_exists('dish_ids', $data)) {
            $dishCountries = Dish::query()
                ->whereIn('dishes.id', $data['dish_ids'] ?? [])
                ->join('cuisines', 'cuisines.id', '=', 'dishes.cuisine_id')
                ->pluck('cuisines.country_id');
            if ($dishCountries->diff($countryIds)->isNotEmpty()) {
                throw new \InvalidArgumentException('Selected dishes must belong to a country selected for this event.');
            }
        }
    }

    /** The request keys this catalog stores itself, as links and dish rows rather than event columns. */
    public const INPUT_KEYS = ['cultural_category_ids', 'country_ids', 'dish_ids', 'custom_dishes'];

    /**
     * Saves the selections present in the input; a key that is absent leaves that selection as it was.
     *
     * @param  array<string, mixed>  $data  request input, already checked by assertValid()
     */
    public function sync(Event $event, array $data): void
    {
        if (array_key_exists('cultural_category_ids', $data)) {
            $event->culturalCategories()->sync($data['cultural_category_ids'] ?? []);
        }
        if (array_key_exists('country_ids', $data)) {
            $event->countries()->sync($data['country_ids'] ?? []);
        }
        if (array_key_exists('dish_ids', $data)) {
            $selectedDishIds = $data['dish_ids'] ?? [];
            EventDish::where('event_id', $event->id)
                ->whereNotNull('dish_id')
                ->whereNotIn('dish_id', $selectedDishIds ?: [''])
                ->delete();
            foreach ($selectedDishIds as $dishId) {
                EventDish::updateOrCreate(
                    ['event_id' => $event->id, 'dish_id' => $dishId],
                    ['custom_name' => null, 'alternative_spellings' => [], 'is_fusion' => false, 'dietary_type' => 'any']
                );
            }
        }
        if (array_key_exists('custom_dishes', $data)) {
            $event->customDishes()->delete();
            foreach ($data['custom_dishes'] ?? [] as $dish) {
                $event->customDishes()->create([
                    'country_id' => $dish['country_id'],
                    'dish_id' => null,
                    'custom_name' => $dish['name'],
                    'alternative_spellings' => $dish['alternative_spellings'] ?? [],
                    'is_fusion' => $dish['is_fusion'] ?? false,
                    'dietary_type' => $dish['dietary_type'] ?? 'any',
                ]);
            }
        }
    }
}
