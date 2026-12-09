<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Controllers\Admin\EventOversightController;
use App\Models\Event;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * An administrator moderation action on an event. Whether the action fits the event's current state is checked by
 * the controller.
 */
class ModerateEventRequest extends AdminAbilityRequest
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
            'action' => ['required', Rule::in(array_keys(EventOversightController::ACTIONS))],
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
            'reason.required' => 'Give a reason. The host and the audit log will see it.',
            'confirm.accepted' => 'Tick the box to confirm this change.',
        ];
    }
}
