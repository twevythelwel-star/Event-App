<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateFraudSettingsRequest;
use App\Models\SystemPlatformSetting;
use App\Services\AuditLogService;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class FraudPreventionController extends Controller
{
    public function index(): View
    {
        Gate::authorize(Admin::SETTINGS_MANAGE);

        $settings = SystemPlatformSetting::current();

        return view('admin.fraud.index', [
            'settings' => $settings,
        ]);
    }

    public function update(UpdateFraudSettingsRequest $request): RedirectResponse
    {

        $settings = SystemPlatformSetting::current();

        $validated = $request->validated();

        $validated['fraud_detection_enabled'] = $request->boolean('fraud_detection_enabled');

        $changes = [];
        foreach ($validated as $key => $value) {
            if ($settings->{$key} != $value) {
                $changes[] = "{$key}: {$settings->{$key}} -> {$value}";
                $settings->{$key} = $value;
            }
        }

        if ($changes === []) {
            return back()->with('success', 'No changes to save.');
        }

        $settings->save();

        AuditLogService::log(
            action: 'fraud_prevention_changed',
            targetEntity: 'system_platform_settings',
            targetId: (string) $settings->id,
            details: implode('; ', $changes),
            actor: $request->user(),
        );

        return back()->with('success', 'Fraud prevention settings saved.');
    }
}
