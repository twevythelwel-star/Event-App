<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organizer;
use App\Services\AuditLogService;
use App\Support\AdminAuthorization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class BusinessSuiteController extends Controller
{
    public function index(): View
    {
        Gate::authorize(AdminAuthorization::BUSINESS_SUITE_MANAGE);

        return view('admin.business-suite.index', [
            'organizers' => Organizer::query()->orderBy('name')->paginate(25),
        ]);
    }

    public function update(Request $request, string $organizerId): RedirectResponse
    {
        Gate::authorize(AdminAuthorization::BUSINESS_SUITE_MANAGE);

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
        ]);
        $organizer = Organizer::query()->findOrFail($organizerId);
        $enabled = (bool) $data['enabled'];

        DB::transaction(function () use ($organizer, $enabled, $data, $request): void {
            $organizer->forceFill([
                'business_suite_enabled' => $enabled,
                'business_suite_since' => $enabled ? ($organizer->business_suite_since ?? now()) : null,
            ])->save();

            AuditLogService::log(
                action: $enabled ? 'business_suite_entitlement_granted' : 'business_suite_entitlement_revoked',
                targetEntity: 'organizers',
                targetId: (string) $organizer->id,
                details: 'Business Suite entitlement '.($enabled ? 'granted' : 'revoked').': '.$data['reason'],
                actor: $request->user(),
                organizerId: (string) $organizer->id,
            );
        });

        return back()->with('success', 'Business Suite entitlement updated.');
    }
}
