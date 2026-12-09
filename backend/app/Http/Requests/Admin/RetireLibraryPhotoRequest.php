<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Retiring a stock library photo, with the reason kept on the record.
 */
class RetireLibraryPhotoRequest extends AdminAbilityRequest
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
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }
}
