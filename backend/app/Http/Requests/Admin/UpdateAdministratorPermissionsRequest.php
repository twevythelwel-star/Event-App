<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\AccountType;
use App\Http\Controllers\Admin\RoleController;
use App\Models\User;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * A delegated administrator's scope, organizers and capabilities. Only delegated administrators have editable
 * permissions: for anyone else the page is sent back with that explanation before the input is validated, as the
 * controller did.
 */
class UpdateAdministratorPermissionsRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::ROLES_MANAGE;
    }

    protected function abilityArguments(): array
    {
        return [$this->administrator()];
    }

    public function authorize(): Response
    {
        $decision = parent::authorize();
        $administrator = $this->administrator();
        if ($decision->allowed() && (! $administrator->hasRole(AccountType::ADMINISTRATOR) || $administrator->hasRole(AccountType::SYSTEM_ADMIN))) {
            throw new HttpResponseException(back()->with('error', 'Only delegated administrators have editable permissions.'));
        }

        return $decision;
    }

    public function administrator(): User
    {
        /** @var User */
        return $this->route('user');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'scope' => ['required', Rule::in(['all', 'assigned_events'])],
            'organizer_ids' => ['nullable', 'array'],
            'organizer_ids.*' => ['string', Rule::exists('organizers', 'id')],
            'confirm' => ['accepted'],
        ];
        foreach (array_keys(RoleController::CAPABILITIES) as $flag) {
            $rules[$flag] = ['nullable', 'boolean'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirm.accepted' => 'Tick the box to confirm these permission changes.',
        ];
    }
}
