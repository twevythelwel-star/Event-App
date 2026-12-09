<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\TargetMarket;
use App\Models\UsState;
use App\Services\Compliance\EventComplianceService;
use App\Services\Events\HostPaymentPolicySync;
use App\Services\Events\ManageableEvents;
use App\Services\EventWizardService;
use App\Services\LocationAddressNormalizer;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The simple event-creation wizard: a guided, minimal path for first-time hosts.
 *
 * It renders events/create-simple and reports live step completion; the form itself
 * posts to the same events.store endpoint as the full studio, so validation,
 * compliance acknowledgement, drafts and publishing behave identically.
 */
class EventWizardController extends Controller
{
    public function __construct(private readonly EventWizardService $wizard) {}

    /**
     * Show the guided wizard. Requires active Event Host privileges, exactly like
     * EventController@create — the wizard is an onboarding path, not a shortcut.
     */
    public function show(Request $request): mixed
    {
        $user = $request->user();
        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Event wizard metadata',
                'data' => ['steps' => $this->wizard->steps(), 'templates' => array_keys($this->wizard->templates())],
            ]);
        }

        // Remember the host opened the guided flow: the dashboard checklist uses it.
        $firstVisit = ! $request->session()->get('host_wizard_seen');
        $request->session()->put('host_wizard_seen', true);

        $draft = null;
        if ($request->filled('draft')) {
            $draft = app(ManageableEvents::class)->find($user, (string) $request->query('draft'));
            abort_unless($draft->status === 'draft', 404);
            $draft->load(['menuItems' => fn ($query) => $query->withoutGlobalScopes()->orderBy('sort_order')]);
        }

        $organizerId = $draft->organizer_id
            ?? ($user ? app(ManageableEvents::class)->organizerForNewEvent($user, TenantContext::id()) : null);
        $paymentPolicy = app(HostPaymentPolicySync::class)->forForm($organizerId);

        return view('events.create-simple', [
            'steps' => $this->wizard->steps(),
            'templates' => $this->wizard->templates(),
            'states' => UsState::where('is_enabled', true)->orderBy('name')->get(),
            'markets' => TargetMarket::where('is_enabled', true)->orderByDesc('is_featured')->orderBy('discovery_priority')->get(),
            'timezones' => LocationAddressNormalizer::supportedTimezones(),
            'declarationGroups' => EventComplianceService::declarations(),
            'completion' => $this->wizard->completion((array) $request->query()),
            'draft' => $draft,
            'template' => $request->query('template'),
            'firstVisit' => $firstVisit,
            'paymentPolicy' => $paymentPolicy,
        ]);
    }

    /**
     * Live step-completion for the wizard's progress indicator. Accepts the same
     * field names the form posts; nothing is stored.
     */
    public function progress(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json($this->wizard->completion($request->all()));
    }
}
