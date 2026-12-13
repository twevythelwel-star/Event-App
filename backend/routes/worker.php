<?php

use App\Http\Controllers\WorkerKioskController;
use App\Http\Controllers\WorkerTerminalController;
use Illuminate\Support\Facades\Route;

/*
| Event-worker scoped terminals (payment clerk, ticket checker, food station, supervisor).
| Registered inside web.php's auth + active group.
*/

// Event-Worker Scoped Terminals (Payment Clerk, Ticket Checker, Food Station Worker, Supervisor)
Route::prefix('worker/events/{event}')
    ->middleware(['auth', 'worker.active'])
    ->group(function () {
        Route::get('/terminal', [WorkerTerminalController::class, 'index'])->name('worker.terminal');
        // Gate throughput needs headroom: scanners legitimately run several checks per second
        // at peak entry; the cap still bounds scripted abuse.
        Route::post('/scan', [WorkerTerminalController::class, 'scanTicket'])
            ->name('worker.scan')
            ->middleware('throttle:120,1', 'worker.permission:scan_qr_tickets');
        Route::post('/cash', [WorkerTerminalController::class, 'recordCash'])
            ->name('worker.cash')
            ->middleware('throttle:60,1', 'worker.permission:record_cash_received');
        // Walk-up Box Office / Kitchen POS: sell at the desk and take cash in one audited step.
        Route::post('/walk-up', [WorkerTerminalController::class, 'walkUpSale'])
            ->name('worker.walk-up')
            ->middleware('throttle:60,1', 'worker.permission:record_cash_received', 'event.purchasable');
        // Self check-in kiosk: guests scan in through worker.scan above, then their badge prints.
        Route::get('/kiosk', [WorkerKioskController::class, 'show'])->name('worker.kiosk')->middleware('worker.permission:scan_qr_tickets');
        Route::get('/kiosk/badge/{orderNumber}', [WorkerKioskController::class, 'badge'])->name('worker.kiosk.badge')
            ->middleware('throttle:60,1', 'worker.permission:scan_qr_tickets');
        Route::get('/stats', [WorkerTerminalController::class, 'stats'])->name('worker.stats')->middleware('throttle:60,1');
        Route::get('/payments', [WorkerTerminalController::class, 'pendingPayments'])->name('worker.payments')->middleware('throttle:60,1');
        Route::post('/lookup', [WorkerTerminalController::class, 'lookupOrder'])
            ->name('worker.lookup')
            ->middleware('throttle:60,1', 'worker.permission:view_assigned_food_items');
        Route::get('/food-queue', [WorkerTerminalController::class, 'foodQueue'])
            ->name('worker.food-queue')
            ->middleware('throttle:60,1', 'worker.permission:view_assigned_food_items');
        Route::post('/collect', [WorkerTerminalController::class, 'collectFood'])
            ->name('worker.collect')
            ->middleware('throttle:60,1', 'worker.permission:mark_quantities_collected');
    });
