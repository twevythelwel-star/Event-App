<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\HostPaymentPolicy;
use App\Models\Organizer;
use App\Services\Organizers\OwnedOrganizer;
use App\Services\Payments\StripeConnectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Settings → Payments: Stripe Connect Express onboarding for the organizer this host owns.
 */
class StripeConnectController extends Controller
{
    /** Launch Stripe Connect Express onboarding (or refresh status if already connected). */
    public function connectStripe(Request $request, StripeConnectService $stripe): RedirectResponse
    {
        $organizerId = OwnedOrganizer::idFor($request->user());
        abort_if($organizerId === null, 403, 'Only an owner of an organizer can connect Stripe payouts.');

        $organizer = Organizer::findOrFail($organizerId);
        if (! $stripe->configured()) {
            return redirect(route('settings.show').'#payments')
                ->withErrors(['stripe' => 'Stripe credentials are not configured on this platform yet.']);
        }

        try {
            $url = $stripe->createOnboardingLink(
                $organizer,
                route('settings.host.stripe.return'),
                route('settings.show').'#payments',
            );
        } catch (\Throwable $e) {
            report($e);

            return redirect(route('settings.show').'#payments')
                ->withErrors(['stripe' => 'Could not start Stripe Connect onboarding. Please try again shortly.']);
        }

        return redirect()->away($url);
    }

    /** Return target from Stripe Connect Express onboarding: refreshes capabilities and enables card switch if ready. */
    public function returnFromStripe(Request $request, StripeConnectService $stripe): RedirectResponse
    {
        $organizerId = OwnedOrganizer::idFor($request->user());
        abort_if($organizerId === null, 403);

        $organizer = Organizer::findOrFail($organizerId);
        if ($stripe->configured() && $organizer->stripe_account_id) {
            try {
                $status = $stripe->refreshConnectStatus($organizer);
                if ($status === 'enabled') {
                    $policy = HostPaymentPolicy::firstOrNew(['organizer_id' => $organizer->id]);
                    $policy->enable_card = true;
                    $policy->save();
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return redirect(route('settings.show').'#payments')
            ->with('status', 'Stripe Connect status updated.');
    }
}
