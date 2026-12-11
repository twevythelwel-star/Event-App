<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountSettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class MarketingUnsubscribeController extends Controller
{
    public function confirm(Request $request, User $user): View
    {
        return view('notifications.unsubscribe', [
            'actionUrl' => $request->fullUrl(),
        ]);
    }

    public function unsubscribe(Request $request, User $user): Response
    {
        AccountSettingsService::unsubscribeMarketing($user);

        if ($request->input('List-Unsubscribe') === 'One-Click') {
            return response()->noContent();
        }

        return response()->view('notifications.unsubscribed');
    }
}
