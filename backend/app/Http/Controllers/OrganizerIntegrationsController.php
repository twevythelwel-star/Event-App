<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\OrganizerOwnerRequest;
use App\Http\Requests\StoreOrganizerApiKeyRequest;
use App\Http\Requests\StoreOrganizerWebhookRequest;
use App\Models\OrganizerWebhook;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Integrations\OrganizerApiKeyService;
use App\Services\Integrations\OrganizerWebhookService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Settings → Developers, for organizer owners: REST API keys and outbound webhooks. Secrets are shown once (flashed)
 * and every change is audited.
 */
class OrganizerIntegrationsController extends Controller
{
    private const BACK = '#developers';

    public function storeKey(StoreOrganizerApiKeyRequest $request, OrganizerApiKeyService $keys): RedirectResponse
    {
        $organizerId = $request->organizerId();

        try {
            $issued = $keys->issue($organizerId, $request->user(), (string) $request->validated('name'));
        } catch (InvalidArgumentException $e) {
            return $this->back()->withErrors(['api_key' => $e->getMessage()]);
        }
        $this->audit($request, 'organizer_api_key_created', $organizerId, "Created API key '{$issued['key']->name}' ({$issued['key']->prefix}…).");

        return $this->back()->with('api_key_token', $issued['token'])->with('status', 'API key created. Copy it now: it will not be shown again.');
    }

    public function revokeKey(Request $request, string $key, OrganizerApiKeyService $keys): RedirectResponse
    {
        $organizerId = $this->organizerId($request->user());
        $keys->revoke($organizerId, $key);
        $this->audit($request, 'organizer_api_key_revoked', $organizerId, "Revoked API key {$key}.");

        return $this->back()->with('status', 'API key revoked. Requests using it now fail.');
    }

    public function storeWebhook(StoreOrganizerWebhookRequest $request, OrganizerWebhookService $webhooks): RedirectResponse
    {
        $organizerId = $request->organizerId();
        $data = $request->validated();

        try {
            $created = $webhooks->register($organizerId, $request->user(), (string) $data['url'], array_values($data['events']));
        } catch (InvalidArgumentException $e) {
            return $this->back()->withInput()->withErrors(['webhook_url' => $e->getMessage()]);
        }
        $this->audit($request, 'organizer_webhook_created', $organizerId, "Added webhook endpoint {$created['webhook']->url}.");

        return $this->back()->with('webhook_secret', $created['secret'])
            ->with('status', 'Webhook added. Copy its signing secret now: it will not be shown again.');
    }

    public function destroyWebhook(Request $request, string $webhook): RedirectResponse
    {
        $organizerId = $this->organizerId($request->user());
        $model = OrganizerWebhook::where('organizer_id', $organizerId)->findOrFail($webhook);
        $model->delete();
        $this->audit($request, 'organizer_webhook_deleted', $organizerId, "Removed webhook endpoint {$model->url}.");

        return $this->back()->with('status', 'Webhook removed.');
    }

    public function pingWebhook(Request $request, string $webhook, OrganizerWebhookService $webhooks): RedirectResponse
    {
        $organizerId = $this->organizerId($request->user());
        $model = OrganizerWebhook::where('organizer_id', $organizerId)->findOrFail($webhook);
        // A switched-off endpoint can be woken up by a successful test.
        if (! $model->is_active) {
            $model->forceFill(['is_active' => true, 'disabled_at' => null, 'consecutive_failures' => 0])->save();
        }
        $delivery = $webhooks->ping($model);

        return $this->back()->with('status', $delivery->fresh()?->status === 'delivered'
            ? 'Test event delivered.'
            : 'Test event sent. Check the delivery log below in a moment.');
    }

    private function organizerId(?User $user): string
    {
        return OrganizerOwnerRequest::ownedOrganizerIdOrFail($user);
    }

    private function back(): RedirectResponse
    {
        return redirect(route('settings.show').self::BACK);
    }

    private function audit(Request $request, string $action, string $organizerId, string $details): void
    {
        AuditLogService::log(action: $action, targetEntity: 'organizers', targetId: $organizerId, details: $details,
            actor: $request->user(), organizerId: $organizerId);
    }
}
