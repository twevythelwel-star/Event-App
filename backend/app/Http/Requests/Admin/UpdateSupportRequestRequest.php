<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\SupportRequest;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * An administrator's status change and reply on a support request.
 */
class UpdateSupportRequestRequest extends AdminAbilityRequest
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
            'status' => ['required', Rule::in(SupportRequest::STATUSES)],
            'admin_response' => ['nullable', 'string', 'max:4000'],
        ];
    }
}
