<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The alt text and focal point of a stock library photo.
 */
class UpdateLibraryPhotoRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::PHOTO_LIBRARY_MANAGE;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'alt_text' => ['required', 'string', 'min:15', 'max:300'],
            'focal_x' => ['required', 'integer', 'between:0,100'],
            'focal_y' => ['required', 'integer', 'between:0,100'],
        ];
    }
}
