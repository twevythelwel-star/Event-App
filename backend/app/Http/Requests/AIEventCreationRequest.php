<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Event;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the host's brief for the AI event-creation assistant. The prompt is
 * free text; the optional context fields sharpen the suggestions. Anything the
 * host does not supply is simply absent — the generator never invents facts.
 */
class AIEventCreationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'min:3', 'max:2000'],
            'title' => ['sometimes', 'nullable', 'string', 'min:3', 'max:200'],
            'tagline' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category' => ['sometimes', 'nullable', 'string', 'max:128'],
            'city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'state_code' => ['sometimes', 'nullable', 'string', 'max:10'],
            'venue_type' => ['sometimes', 'nullable', Rule::in(array_keys(Event::VENUE_TYPES))],
            'event_format' => ['sometimes', 'nullable', Rule::in(['in_person', 'virtual', 'hybrid'])],
            'expected_attendance' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'budget' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000000'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
            'languages' => ['sometimes', 'nullable', 'array', 'max:10'],
            'languages.*' => ['string', 'max:10'],
        ];
    }
}
