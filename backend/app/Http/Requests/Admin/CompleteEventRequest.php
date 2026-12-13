<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Event;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An administrator marking a started event completed (decision 0012). The administrator must be able to view the
 * event and, through EventPolicy::complete, manage it: event management permission for an organizer in scope.
 */
class CompleteEventRequest extends AdminAbilityRequest
{
    private ?Event $completedEvent = null;

    protected function ability(): string
    {
        return 'complete';
    }

    /** @return array<int, string> */
    protected function abilities(): array
    {
        return [Admin::EVENT_VIEW, $this->ability()];
    }

    /** The event being completed, from any tenant; unknown ids answer 404 before the gate is asked. */
    public function record(): Event
    {
        return $this->completedEvent ??= Event::allTenants()->whereKey((string) $this->route('event'))->firstOrFail();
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
