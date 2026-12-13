<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\ImageReportController;
use App\Http\Controllers\NameBadgeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes - EventBite Enterprise Ticketing & Authentication
|--------------------------------------------------------------------------
| Each domain has its own file. They are required in this order on purpose: the order is the matching order,
| and /events/{id} (below) must come after every static /events/... path.
*/

require __DIR__.'/public.php';
require __DIR__.'/auth.php';

// Authenticated Routes
Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Reporting an image on an event page hides it until an administrator reviews the report.
    Route::post('/events/{event}/images/report', [ImageReportController::class, 'store'])
        ->name('events.images.report')->middleware('throttle:10,1');

    require __DIR__.'/account.php';
    require __DIR__.'/host-events.php';
    require __DIR__.'/attendee.php';
    require __DIR__.'/host-operations.php';
    require __DIR__.'/operations-desk.php';
    require __DIR__.'/worker.php';
});

require __DIR__.'/spa-api.php';

// Public Event Detail - registered last so the {id} wildcard cannot shadow static paths such as /events/create
Route::get('/events/{id}', [EventController::class, 'show'])->name('events.show');
// A name badge's QR: signed, shows the name and ticket type only, never admits anyone.
Route::get('/badges/{ticket}', [NameBadgeController::class, 'verify'])->name('badges.verify')->middleware(['signed', 'throttle:60,1']);

// Administration console (permission-scoped platform oversight)
require __DIR__.'/admin.php';

// Customer ordering flow (tickets, food, checkout, digital ticket)
require __DIR__.'/customer.php';
