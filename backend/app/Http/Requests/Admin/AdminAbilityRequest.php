<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * An administrator form guarded by AdminAuthorization abilities. authorize() asks the same gates, in the same order,
 * that the controller asked with Gate::authorize(), so a refusal is the same 403 (with the gate's own message) and
 * still comes before validation.
 */
abstract class AdminAbilityRequest extends FormRequest
{
    abstract protected function ability(): string;

    /**
     * Every ability to check, in order; the last one decides. Most forms need only ability().
     *
     * @return array<int, string>
     */
    protected function abilities(): array
    {
        return [$this->ability()];
    }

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
        $abilities = $this->abilities();
        $last = array_pop($abilities);
        foreach ($abilities as $ability) {
            Gate::authorize($ability, $this->abilityArguments());
        }

        return Gate::inspect($last, $this->abilityArguments());
    }
}
