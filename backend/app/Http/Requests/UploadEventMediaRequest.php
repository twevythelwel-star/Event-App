<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\EventMedia;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A photo for an event's gallery (venue, food, past event...). Alt text is required: gallery photos are content,
 * not decoration.
 */
class UploadEventMediaRequest extends EventImageUploadRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'photo' => ['required', 'file'],
            'media_type' => ['required', Rule::in(EventMedia::TYPES)],
            'alt_text' => ['required', 'string', 'min:2', 'max:250'],
            ...$this->placementRules(),
        ];
    }
}
