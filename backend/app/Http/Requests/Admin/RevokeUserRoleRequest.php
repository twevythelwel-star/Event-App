<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\UserManagementController;
use App\Models\User;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Removing a role from an account. A role that cannot be granted here answers 404 before the confirmation is checked,
 * as the controller did.
 */
class RevokeUserRoleRequest extends AdminAbilityRequest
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

    public function authorize(): Response
    {
        $decision = parent::authorize();
        if ($decision->allowed()) {
            abort_unless(in_array((string) $this->route('role'), UserManagementController::GRANTABLE_ROLES, true), 404);
        }

        return $decision;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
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
