<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\UserManagementController;
use App\Models\User;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Granting an account a role. Whether this administrator may grant that particular role is asked of the assignRole
 * gate by the controller, once the role is known.
 */
class GrantUserRoleRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::ROLES_MANAGE;
    }

    protected function abilities(): array
    {
        return [Admin::USER_VIEW, $this->ability()];
    }

    protected function abilityArguments(): array
    {
        return [$this->targetUser()];
    }

    public function targetUser(): User
    {
        /** @var User */
        return $this->route('user');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'role' => ['required', Rule::in(UserManagementController::GRANTABLE_ROLES)],
            'confirm' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirm.accepted' => 'Tick the box to confirm this change.',
        ];
    }
}
