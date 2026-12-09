<?php

use App\Http\Controllers\Api\OrganizerApiController;
use App\Http\Middleware\AuthenticateOrganizerApiKey;
use Illuminate\Support\Facades\Route;

/*
| Organizer REST API v1 (read-only). Called by organizers' own systems, not browsers: no session, cookies or CSRF.
| Authenticate with an API key from Settings → Developers ("Authorization: Bearer ebk_..."). See docs/organizer-integrations.md.
*/
Route::prefix('api/organizer/v1')
    ->middleware([AuthenticateOrganizerApiKey::class, 'throttle:organizer-api'])
    ->group(function () {
        Route::get('/events', [OrganizerApiController::class, 'events'])->name('organizer-api.events');
        Route::get('/events/{event}', [OrganizerApiController::class, 'event'])->name('organizer-api.event');
        Route::get('/events/{event}/orders', [OrganizerApiController::class, 'orders'])->name('organizer-api.orders');
        Route::get('/events/{event}/attendees', [OrganizerApiController::class, 'attendees'])->name('organizer-api.attendees');
        Route::get('/orders/{order}', [OrganizerApiController::class, 'order'])->name('organizer-api.order');
    });
