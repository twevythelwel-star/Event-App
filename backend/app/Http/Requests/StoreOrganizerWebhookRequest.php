<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Integrations\OrganizerWebhookService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A new outbound webhook endpoint and the events it subscribes to. Whether the address may be called (private
 * networks, the endpoint limit) is OrganizerWebhookService's decision.
 */
class StoreOrganizerWebhookRequest extends OrganizerOwnerRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'max:500', 'url:https'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', Rule::in(array_keys(OrganizerWebhookService::EVENTS))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['url.url' => 'Use a full https:// address.'];
    }
}
