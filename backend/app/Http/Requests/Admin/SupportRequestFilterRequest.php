<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\SupportRequest;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Filters for the administrator support inbox.
 */
class SupportRequestFilterRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::USERS_VIEW;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(SupportRequest::STATUSES)],
            'q' => ['nullable', 'string', 'max:120'],
        ];
    }
}
