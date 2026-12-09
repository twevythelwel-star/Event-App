<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Event;
use App\Services\ImageModerationService;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Hiding or restoring one image a host uploaded for an event.
 */
class ModerateEventImageRequest extends AdminAbilityRequest
{
    protected function ability(): string
    {
        return Admin::EVENT_MODERATE;
    }

    private ?Event $moderatedEvent = null;

    /** The event being moderated, from any tenant; unknown ids answer 404 before the gate is asked. */
    public function record(): Event
    {
        return $this->moderatedEvent ??= Event::allTenants()->whereKey((string) $this->route('event'))->firstOrFail();
    }

    protected function abilityArguments(): array
    {
        return [$this->record()];
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(ImageModerationService::KINDS)],
            'target_id' => ['nullable', 'string', 'max:64'],
            'decision' => ['required', Rule::in(['hide', 'restore'])],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Give a reason. The host and the audit log will see it.',
        ];
    }
}
