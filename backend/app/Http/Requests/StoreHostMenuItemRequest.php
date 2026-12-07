<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\MenuItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A menu item a host adds from the event editor (the host API). Separate from StoreMenuItemRequest, which serves
 * the older slug-based menu endpoints with their own, looser rules. Which events the host may change is decided by
 * EventManagementService.
 */
class StoreHostMenuItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** The presence rule for the fields every menu item has: required when creating, optional when updating. */
    protected function presence(): string
    {
        return 'required';
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $presence = $this->presence();

        return [
            'name' => [$presence, 'string', 'min:2', 'max:150'],
            'category' => [$presence, 'string', 'max:64'],
            'cuisine' => ['sometimes', 'nullable', 'string', Rule::in(array_keys((array) config('traditions', [])))],
            'country_of_origin' => ['sometimes', 'nullable', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'ingredients' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'dietary_tags' => ['sometimes', 'nullable', 'array'],
            'dietary_tags.*' => ['string', Rule::in(array_keys(MenuItem::DIETARY_TAGS))],
            'allergens' => ['sometimes', 'nullable', 'array'],
            'allergens.*' => ['string', Rule::in(array_keys(MenuItem::ALLERGENS))],
            'spice_level' => ['sometimes', 'nullable', 'in:mild,medium,hot,extra_hot'],
            'portion_sizes' => ['sometimes', 'nullable', 'array'],
            'portion_sizes.*.name' => ['required_with:portion_sizes', 'string', 'max:50'],
            'portion_sizes.*.label' => ['required_with:portion_sizes', 'string', 'max:50'],
            'portion_sizes.*.price_minor' => ['required_with:portion_sizes', 'integer', 'min:0'],
            'pricing_type' => [$presence, Rule::in(['fixed', 'customizable', 'custom_amount'])],
            'price_usd' => [$presence, 'numeric', 'min:0', 'max:10000'],
            'price_jmd' => [$presence, 'integer', 'min:0', 'max:1000000'],
            // Links only: absolute http(s) URLs or site paths; uploads go through the photo endpoint
            'image_url' => ['sometimes', 'nullable', 'string', 'max:500', 'regex:/^(https?:\/\/|\/)[^\s"\'<>]*$/i'],
            'custom_option_groups' => ['sometimes', 'nullable', 'array', 'max:10'],
            'custom_option_groups.*.id' => ['required', 'string', 'max:64'],
            'custom_option_groups.*.title' => ['required', 'string', 'max:100'],
            'custom_option_groups.*.required' => ['required', 'boolean'],
            'custom_option_groups.*.choices' => ['required', 'array', 'min:1', 'max:20'],
            'custom_option_groups.*.choices.*.label' => ['required', 'string', 'max:150'],
            'custom_option_groups.*.choices.*.extraPriceUSD' => ['required', 'numeric', 'min:0'],
            'custom_option_groups.*.choices.*.extraPriceJMD' => ['required', 'numeric', 'min:0'],
            'custom_amount_config' => ['sometimes', 'nullable', 'array'],
            'allow_special_instructions' => ['sometimes', 'boolean'],
            'guest_instructions' => ['sometimes', 'nullable', 'string', 'max:500'],
            'available_stock' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'max_per_order' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'prep_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:600'],
            'available_from' => ['sometimes', 'nullable', 'date'],
            'available_until' => ['sometimes', 'nullable', 'date', 'after:available_from'],
            'is_featured' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'item_type' => ['sometimes', Rule::in(['item', 'package'])],
            'package_config' => ['sometimes', 'nullable', 'array'],
            'package_config.components' => ['sometimes', 'array', 'max:30'],
            'package_config.choice_groups' => ['sometimes', 'array', 'max:20'],
            'package_config.add_ons' => ['sometimes', 'array', 'max:30'],
            'image_is_illustrative' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'vendor_assignment' => ['sometimes', 'nullable', 'string', 'max:100'],
            'preparation_notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
