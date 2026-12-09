<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\UserManagementController;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Filters for the administrator user list.
 */
class UserFilterRequest extends AdminAbilityRequest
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
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::in(['system_admin', 'admin', 'event_host', 'staff', 'attendee'])],
            'status' => ['nullable', Rule::in(UserManagementController::STATUSES)],
        ];
    }
}
