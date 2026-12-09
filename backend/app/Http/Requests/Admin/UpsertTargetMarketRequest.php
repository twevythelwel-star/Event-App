<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\TargetMarket;
use App\Services\LocationAddressNormalizer;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A recommended target market (new or changed). ZIP codes may arrive as one comma-separated field or several; they
 * are split and trimmed before validation, as before. Duplicate city checks stay with the controller.
 */
class UpsertTargetMarketRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::SETTINGS_MANAGE;
    }

    protected function prepareForValidation(): void
    {
        $zipCodes = $this->input('zip_codes', []);
        $zipCodes = is_array($zipCodes) ? $zipCodes : [$zipCodes];
        $zipCodes = array_values(array_filter(array_map(
            fn ($zip) => trim((string) $zip),
            array_merge(...array_map(fn ($entry) => explode(',', (string) $entry), $zipCodes)),
        )));
        $this->merge(['zip_codes' => $zipCodes]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'city' => ['required', 'string', 'max:120'],
            'state_code' => ['required', 'string', Rule::exists('us_states', 'code')->where('is_enabled', true)],
            'default_timezone' => ['required', Rule::in(LocationAddressNormalizer::supportedTimezones())],
            'zip_codes' => ['nullable', 'array', 'max:50'],
            'zip_codes.*' => ['required', 'regex:/^\d{5}(?:-\d{4})?$/'],
            'discovery_priority' => ['required', 'integer', 'min:1', 'max:65535'],
            'is_featured' => ['nullable', 'boolean'],
            'is_enabled' => [$this->market() ? 'required' : 'nullable', 'boolean'],
        ];
    }

    /** The market being changed; null when adding one. */
    public function market(): ?TargetMarket
    {
        $market = $this->route('market');

        return $market instanceof TargetMarket ? $market : null;
    }
}
