<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Suspending or reactivating an account, with a reason for the audit log. The administrator must be able to see the
 * account and change its status.
 */
class UpdateUserStatusRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::USER_STATUS;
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
            'status' => ['required', Rule::in(['active', 'suspended'])],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'confirm' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Give a reason. It is saved in the audit log.',
            'confirm.accepted' => 'Tick the box to confirm this change.',
        ];
    }
}
