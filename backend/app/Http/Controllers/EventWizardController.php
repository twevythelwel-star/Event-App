<?php

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Models\HostPaymentPolicy;
use App\Models\TargetMarket;
use App\Models\UsState;
use App\Services\Compliance\EventComplianceService;
use App\Services\EventManagementService;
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
        if ($user && ! $user->hasRole(AccountType::EVENT_HOST) && ! $user->hasRole(AccountType::SYSTEM_ADMIN)) {
            if ($request->wantsJson()) {
                return response()->json(['error' => 'Forbidden: You must be an approved Event Host to create events.'], 403);
            }

            return redirect()->route('host.apply')->with('error', 'You must apply and be approved as an Event Host to create events.');
        }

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
            $draft = app(EventManagementService::class)->findEvent($user, (string) $request->query('draft'));
            abort_unless($draft->status === 'draft', 404);
            $draft->load(['menuItems' => fn ($query) => $query->withoutGlobalScopes()->orderBy('sort_order')]);
        }

        $manageable = $user ? app(EventManagementService::class)->manageableOrganizerIds($user) : null;
        $activeOrg = TenantContext::id();
        $organizerId = $draft?->organizer_id
            ?? ($activeOrg !== null && ($manageable === null || $manageable->contains($activeOrg)) ? $activeOrg : ($manageable && $manageable->count() === 1 ? (string) $manageable->first() : null));
        $paymentPolicy = $organizerId
            ? HostPaymentPolicy::firstOrNew(['organizer_id' => $organizerId])
            : new HostPaymentPolicy;
        if (! $paymentPolicy->exists) {
            $paymentPolicy->enable_cash = true;
            $paymentPolicy->require_transfer_reference = true;
            $paymentPolicy->require_sender_name = true;
        }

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
        abort_unless($user && ($user->hasRole(AccountType::EVENT_HOST) || $user->hasRole(AccountType::SYSTEM_ADMIN)), 403);

        return response()->json($this->wizard->completion($request->all()));
    }
}
