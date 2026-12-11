<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccountDataExport;
use App\Services\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Settings → Privacy: the self-service (GDPR) export of the account's own data.
 */
class AccountDataExportController extends Controller
{
    public function __construct(private readonly AccountDataExport $export) {}

    /**
     * GDPR self-service export: a JSON download of everything this account owns —
     * profile, orders, settings and support history. Audited before streaming.
     */
    public function exportAccountData(Request $request): StreamedResponse|JsonResponse|RedirectResponse
    {
        $user = $request->user();

        AuditLogService::log(
            action: 'account_data_exported',
            targetEntity: 'users',
            targetId: (string) $user->id,
            details: 'User downloaded a copy of their account data.',
            actor: $user
        );

        if ($request->wantsJson()) {
            return response()->json($this->export->for($user));
        }

        $payload = json_encode($this->export->for($user), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $filename = 'eventbite-account-export-'.now()->format('Ymd-His').'.json';

        return response()->streamDownload(function () use ($payload) {
            echo $payload;
        }, $filename, ['Content-Type' => 'application/json']);
    }
}
