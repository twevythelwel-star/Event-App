<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A host's flyer upload from the event editor. The image itself (real type, size, dimensions) is checked when it
 * is stored, by MediaStorageService::storeImage(), which every upload path shares.
 */
class UploadHostFlyerRequest extends EventImageUploadRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'flyer' => ['required', 'file'],
            'alt_text' => ['sometimes', 'nullable', 'string', 'max:250'],
            ...$this->placementRules(),
        ];
    }
}
