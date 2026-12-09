<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * An administrator form guarded by one AdminAuthorization ability. authorize() asks the same gate the controller
 * asked with Gate::authorize(), so a refusal is the same 403 (with the gate's own message) and still comes before
 * validation.
 */
abstract class AdminAbilityRequest extends FormRequest
{
    abstract protected function ability(): string;

    /**
     * Extra gate arguments, such as the record being acted on.
     *
     * @return array<int, mixed>
     */
    protected function abilityArguments(): array
    {
        return [];
    }

    public function authorize(): Response
    {
        return Gate::inspect($this->ability(), $this->abilityArguments());
    }
}
