<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Organizer;
use App\Models\RestaurantMenuItem;
use App\Models\RestaurantPhoto;
use App\Models\RestaurantProfile;
use App\Models\RestaurantPromotion;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The restaurant identity behind a food-business organizer's public profile: business details,
 * standing menu, promotions and food photography. Everything here is organizer-scoped; callers
 * authorize through EventManagementService::manageableOrganizerIds before touching a record.
 */
class RestaurantProfileService
{
    /** The organizer's restaurant profile, created on first management visit. */
    public function profileFor(Organizer $organizer): RestaurantProfile
    {
        return RestaurantProfile::firstOrCreate(['organizer_id' => $organizer->id]);
    }

    /**
     * Save the public-facing business profile. Hours arrive as {"mon":{"open","close"}|{"closed":true}};
     * only real days and HH:MM times are kept. Ordering modes are whitelisted.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateProfile(Organizer $organizer, array $data): RestaurantProfile
    {
        $profile = $this->profileFor($organizer);

        $profile->fill([
            'tagline' => $this->nullableString($data['tagline'] ?? null, 160),
            'story' => $this->nullableString($data['story'] ?? null),
            'cuisine_focus' => $this->nullableString($data['cuisine_focus'] ?? null, 120),
            'year_established' => isset($data['year_established']) && $data['year_established'] !== ''
                ? (int) $data['year_established'] : null,
            'hours' => $this->normalizeHours($data['hours'] ?? null),
            'street_address' => $this->nullableString($data['street_address'] ?? null, 190),
            'address_line2' => $this->nullableString($data['address_line2'] ?? null, 190),
            'city' => $this->nullableString($data['city'] ?? null, 80),
            'region' => $this->nullableString($data['region'] ?? null, 80),
            'postal_code' => $this->nullableString($data['postal_code'] ?? null, 20),
            'country_code' => strtoupper((string) ($data['country_code'] ?? 'US')),
            // The street address stays private unless the owner deliberately publishes it —
            // the default for every business, and the only safe default for home-based ones.
            'show_address' => (bool) ($data['show_address'] ?? false),
            'ordering_modes' => $this->normalizeOrderingModes($data['ordering_modes'] ?? null),
            'pickup_instructions' => $this->nullableString($data['pickup_instructions'] ?? null),
            'delivery_notes' => $this->nullableString($data['delivery_notes'] ?? null),
            'preorder_note' => $this->nullableString($data['preorder_note'] ?? null),
            'food_permit_reference' => $this->nullableString($data['food_permit_reference'] ?? null, 120),
            'is_published' => (bool) ($data['is_published'] ?? true),
        ])->save();

        return $profile;
    }

    /**
     * Create or update a menu item. The price arrives as a decimal in the organizer's currency and
     * is stored in minor units, like every other amount in the app.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveMenuItem(Organizer $organizer, ?RestaurantMenuItem $item, array $data, ?UploadedFile $photo = null): RestaurantMenuItem
    {
        $item ??= new RestaurantMenuItem(['organizer_id' => $organizer->id]);
        $currency = $organizer->default_currency ?: 'USD';

        $attributes = [
            'name' => trim((string) $data['name']),
            'description' => $this->nullableString($data['description'] ?? null),
            'price_minor' => Money::parse((string) $data['price'], $currency)->minor(),
            'currency' => $currency,
            'category' => $this->nullableString($data['category'] ?? null, 60) ?: 'Mains',
            'portion_size' => $this->nullableString($data['portion_size'] ?? null, 80),
            'dietary_tags' => array_values(array_intersect(
                RestaurantMenuItem::DIETARY_TAGS,
                array_filter((array) ($data['dietary_tags'] ?? []), 'is_string')
            )),
            'options' => $this->normalizeOptions($data['options'] ?? null, $currency),
            'photo_alt_text' => $this->nullableString($data['photo_alt_text'] ?? null, 190),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ];

        if ($photo !== null) {
            $this->replaceMenuItemPhoto($item, $photo, $attributes);
        }

        $item->fill($attributes + ['organizer_id' => $organizer->id])->save();

        return $item;
    }

    public function deleteMenuItem(RestaurantMenuItem $item): void
    {
        app(MediaStorageService::class)->delete($item->photo_path);
        app(MediaStorageService::class)->deleteVariants($item->photo_variants);
        $item->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function savePromotion(Organizer $organizer, ?RestaurantPromotion $promotion, array $data): RestaurantPromotion
    {
        $promotion ??= new RestaurantPromotion(['organizer_id' => $organizer->id]);
        $promotion->fill([
            'title' => trim((string) $data['title']),
            'description' => $this->nullableString($data['description'] ?? null),
            'promo_label' => $this->nullableString($data['promo_label'] ?? null, 80),
            'starts_on' => $this->nullableDate($data['starts_on'] ?? null),
            'ends_on' => $this->nullableDate($data['ends_on'] ?? null),
            'days_of_week' => $this->normalizeWeekdays($data['days_of_week'] ?? null),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ])->save();

        return $promotion;
    }

    public function deletePromotion(RestaurantPromotion $promotion): void
    {
        $promotion->delete();
    }

    /** Store a gallery photo through the shared media pipeline (private disk + responsive variants). */
    public function storePhoto(Organizer $organizer, UploadedFile $file, ?string $caption, string $kind = 'gallery'): RestaurantPhoto
    {
        $stored = app(MediaStorageService::class)->storeImage($file, (string) $organizer->id, 'restaurant');
        $variants = app(MediaStorageService::class)->createVariants($stored['path'], (string) $organizer->id, 'restaurant');

        return RestaurantPhoto::create([
            'organizer_id' => $organizer->id,
            'path' => $stored['path'],
            'variants' => $variants,
            'width' => $stored['width'],
            'height' => $stored['height'],
            'mime_type' => $stored['mime'],
            'caption' => $this->nullableString($caption, 190),
            'kind' => array_key_exists($kind, RestaurantPhoto::KINDS) ? $kind : 'gallery',
            'is_active' => true,
            'sort_order' => (int) RestaurantPhoto::where('organizer_id', $organizer->id)->max('sort_order') + 1,
        ]);
    }

    public function deletePhoto(RestaurantPhoto $photo): void
    {
        app(MediaStorageService::class)->delete($photo->path);
        app(MediaStorageService::class)->deleteVariants($photo->variants);
        $photo->delete();
    }

    /** @param array<string, mixed> $attributes filled onto the item after the photo is stored */
    private function replaceMenuItemPhoto(RestaurantMenuItem $item, UploadedFile $photo, array &$attributes): void
    {
        $stored = app(MediaStorageService::class)->storeImage($photo, (string) $item->organizer_id, 'menu');
        $attributes['photo_path'] = $stored['path'];
        $attributes['photo_variants'] = app(MediaStorageService::class)->createVariants($stored['path'], (string) $item->organizer_id, 'menu');
        $attributes['photo_width'] = $stored['width'];
        $attributes['photo_height'] = $stored['height'];
        $attributes['photo_alt_text'] = $this->nullableString($attributes['photo_alt_text'] ?? null, 190)
            ?: 'Photo of '.($attributes['name'] ?? 'menu item');

        // The previous photo's files are removed once the new row is saved.
        DB::afterCommit(function () use ($item) {
            app(MediaStorageService::class)->delete($item->getOriginal('photo_path'));
            app(MediaStorageService::class)->deleteVariants($item->getOriginal('photo_variants'));
        });
    }

    /** @return array<string, array<string, mixed>>|null */
    private function normalizeHours(mixed $hours): ?array
    {
        if (! is_array($hours)) {
            return null;
        }
        $clean = [];
        foreach (RestaurantProfile::DAYS as $day) {
            $entry = $hours[$day] ?? null;
            if (! is_array($entry)) {
                continue;
            }
            if (! empty($entry['closed'])) {
                $clean[$day] = ['closed' => true];

                continue;
            }
            $open = $entry['open'] ?? null;
            $close = $entry['close'] ?? null;
            if (is_string($open) && is_string($close)
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $open)
                && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $close)) {
                $clean[$day] = ['open' => $open, 'close' => $close];
            }
        }

        return $clean === [] ? null : $clean;
    }

    /** @return list<string> */
    private function normalizeOrderingModes(mixed $modes): array
    {
        if (! is_array($modes)) {
            return [];
        }

        return array_values(array_intersect(RestaurantProfile::ORDERING_MODES, array_filter($modes, 'is_string')));
    }

    private function nullableString(mixed $value, ?int $max = null): ?string
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return null;
        }
        if ($max !== null && mb_strlen($value) > $max) {
            $value = mb_substr($value, 0, $max);
        }

        return $value;
    }

    /** @return list<string> */
    private function normalizeWeekdays(mixed $days): array
    {
        if (! is_array($days)) {
            return [];
        }

        return array_values(array_intersect(RestaurantPromotion::WEEKDAYS, array_filter($days, 'is_string')));
    }

    /**
     * Customer-selectable extras on a dish: [{"name": "Extra jerk sauce", "price": "1.50"}].
     * Prices arrive as decimals in the organizer's currency and are frozen as minor units.
     *
     * @return list<array{name: string, price_minor: int}>
     */
    private function normalizeOptions(mixed $options, string $currency): array
    {
        if (! is_array($options)) {
            return [];
        }
        $clean = [];
        foreach ($options as $option) {
            if (! is_array($option)) {
                continue;
            }
            $name = trim((string) ($option['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            try {
                $priceMinor = Money::parse((string) ($option['price'] ?? '0'), $currency)->minor();
            } catch (\Throwable) {
                continue;
            }
            $clean[] = ['name' => mb_substr($name, 0, 80), 'price_minor' => max(0, $priceMinor)];
            if (count($clean) >= 20) {
                break;
            }
        }

        return $clean;
    }

    private function nullableDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
