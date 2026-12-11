<?php

declare(strict_types=1);

namespace App\Traits;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * How the Settings endpoints answer: JSON for API clients; for the settings page, back to the section that was
 * saved (or to Privacy, for an account error) with the message.
 */
trait RespondsToSettingsPage
{
    /**
     * JSON for API clients; for the settings page, back to the section that was saved with a message.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function respond(Request $request, string $message, array $payload = [], string $anchor = ''): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message] + $payload);
        }

        return redirect(route('settings.show').$anchor)->with('status', $message);
    }

    protected function respondError(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['success' => false, 'error' => $message], 422);
        }

        return redirect(route('settings.show').'#privacy')->withErrors(['account' => $message]);
    }
}
