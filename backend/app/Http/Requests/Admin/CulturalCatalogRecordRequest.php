<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\AccountType;
use App\Models\Country;
use App\Models\Cuisine;
use App\Models\CulturalCategory;
use App\Models\CulturalRegion;
use App\Models\Dish;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new or changed cultural catalog record (category, region, country, cuisine or dish). Only system administrators
 * maintain the catalog (403 with an explanation); an unknown type, or an unknown record when updating, answers 404,
 * all before the input is validated, as the controller did. Updates validate only the fields sent.
 */
class CulturalCatalogRecordRequest extends FormRequest
{
    public const TYPES = [
        'categories' => CulturalCategory::class,
        'regions' => CulturalRegion::class,
        'countries' => Country::class,
        'cuisines' => Cuisine::class,
        'dishes' => Dish::class,
    ];

    private ?Model $existingRecord = null;

    /**
     * The model class for a catalog type, after checking the caller may maintain the catalog.
     *
     * @return class-string<Model>
     */
    public static function modelFor(?User $user, string $type): string
    {
        abort_unless($user?->hasRole(AccountType::SYSTEM_ADMIN), 403, 'Only System Administrators may maintain the cultural catalog.');
        abort_unless(isset(self::TYPES[$type]), 404);

        return self::TYPES[$type];
    }

    public function authorize(): bool
    {
        $this->modelClass();
        if ($this->updating()) {
            $this->record();
        }

        return true;
    }

    /** @return class-string<Model> */
    public function modelClass(): string
    {
        return self::modelFor($this->user(), $this->type());
    }

    public function type(): string
    {
        return (string) $this->route('type');
    }

    /** The record being changed; only for updates. */
    public function record(): Model
    {
        return $this->existingRecord ??= $this->modelClass()::query()->findOrFail((string) $this->route('id'));
    }

    private function updating(): bool
    {
        return $this->route('id') !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $updating = $this->updating();
        $required = $updating ? 'sometimes' : 'required';
        $rules = [
            'categories' => ['id' => [$updating ? 'prohibited' : 'sometimes', 'string', 'max:48'], 'name' => [$required, 'string', 'max:120'], 'sort_order' => ['sometimes', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean']],
            'regions' => ['id' => [$updating ? 'prohibited' : 'sometimes', 'string', 'max:64'], 'cultural_category_id' => [$required, 'exists:cultural_categories,id'], 'name' => [$required, 'string', 'max:120'], 'sort_order' => ['sometimes', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean']],
            'countries' => ['id' => [$updating ? 'prohibited' : 'required', 'string', 'size:2', 'regex:/^[A-Z]{2}$/'], 'name' => [$required, 'string', 'max:120'], 'flag_emoji' => ['nullable', 'string', 'max:8'], 'cuisine_image_url' => ['nullable', 'url', 'max:500'], 'region_ids' => [$required, 'array', 'min:1', 'max:20'], 'region_ids.*' => ['string', 'exists:cultural_regions,id'], 'sort_order' => ['sometimes', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean']],
            'cuisines' => ['id' => ['sometimes', 'string', 'max:80'], 'country_id' => [$required, 'exists:countries,id'], 'name' => [$required, 'string', 'max:160'], 'sort_order' => ['sometimes', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean']],
            'dishes' => ['cuisine_id' => [$required, 'exists:cuisines,id'], 'name' => [$required, 'string', 'max:160'], 'alternative_spellings' => ['sometimes', 'array', 'max:10'], 'alternative_spellings.*' => ['string', 'max:160'], 'is_fusion' => ['sometimes', 'boolean'], 'dietary_type' => ['sometimes', Rule::in(['any', 'vegetarian', 'vegan'])], 'sort_order' => ['sometimes', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean']],
        ];

        return $rules[$this->type()];
    }
}
