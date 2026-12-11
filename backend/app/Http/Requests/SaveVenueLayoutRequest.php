<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\VenueArea;
use App\Services\Events\SeatingService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A venue layout from the seating designer: the areas, their seats or capacities and how each is sold. Whether the
 * host manages the event is SeatingService::saveLayout's check, after validation, as before this request existed.
 */
class SaveVenueLayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'areas' => ['nullable', 'array', 'max:'.SeatingService::MAX_AREAS],
            'areas.*.id' => ['nullable', 'string', 'max:64'],
            'areas.*.kind' => ['required', Rule::in(array_keys(VenueArea::KINDS))],
            'areas.*.label' => ['required', 'string', 'max:60'],
            'areas.*.x' => ['required', 'integer', 'min:0'],
            'areas.*.y' => ['required', 'integer', 'min:0'],
            'areas.*.width' => ['required', 'integer', 'min:20'],
            'areas.*.height' => ['required', 'integer', 'min:20'],
            'areas.*.ticket_tier_id' => ['nullable', 'string', 'max:64'],
            'areas.*.capacity' => ['nullable', 'integer', 'min:1', 'max:65000'],
            'areas.*.rows' => ['nullable', 'integer', 'min:1', 'max:26'],
            'areas.*.seats_per_row' => ['nullable', 'integer', 'min:1', 'max:60'],
            'areas.*.seats_per_table' => ['nullable', 'integer', 'min:1', 'max:20'],
            'areas.*.is_accessible' => ['nullable', 'boolean'],
            'areas.*.notes' => ['nullable', 'string', 'max:200'],
            'areas.*.fee_minor' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'notes' => ['nullable', 'string', 'max:500'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:65000'],
        ];
    }
}
