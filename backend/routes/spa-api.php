<?php

use App\Http\Controllers\Admin\CulturalCatalogController as AdminCulturalCatalogController;
use App\Http\Controllers\Api\AICoPilotController;
use App\Http\Controllers\Api\AttendeeExportController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CulturalCatalogController;
use App\Http\Controllers\Api\EventReportsController;
use App\Http\Controllers\Api\HostEventsController;
use App\Http\Controllers\Api\LiveDashboardController;
use App\Http\Controllers\Api\LocationCatalogController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\OfflineDataController;
use App\Http\Controllers\Api\OfflineSyncController;
use App\Http\Controllers\Api\OrderOperationsController;
use App\Http\Controllers\Api\OrderStatusController;
use App\Http\Controllers\Api\PickupWindowController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\RewardsController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\SettlementController;
use App\Http\Controllers\Api\SupportRequestsController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventLocationController;
use App\Http\Controllers\HostComplianceController;
use App\Http\Controllers\HostDashboardController;
use App\Http\Controllers\HostIdentityVerificationController;
use App\Http\Controllers\HostPaymentSettingsController;
use App\Http\Controllers\StaffAssignmentController;
use App\Http\Middleware\EnsureAccountType;
use Illuminate\Support\Facades\Route;

/*
| Single-page app JSON API under /api/v1 (cookie session + XSRF token, served same-origin).
*/

// Single-Page App JSON API (cookie session + XSRF token, served same-origin through the Vite proxy)
Route::prefix('api/v1')->group(function () {
    Route::get('/session', [SessionController::class, 'show'])->name('api.session.show');
    Route::post('/session', [SessionController::class, 'store'])->name('api.session.store')->middleware('throttle:login');
    Route::post('/register', [SessionController::class, 'register'])->name('api.register')->middleware('throttle:10,1');
    Route::get('/events', [CatalogController::class, 'events'])->name('api.events.index');
    Route::get('/locations', [LocationCatalogController::class, 'index'])->name('api.locations.index');
    Route::get('/cultural-catalog', [CulturalCatalogController::class, 'index'])->name('api.cultural-catalog.index');

    // Uploaded images: public for published events, otherwise only for accounts that manage the event
    Route::get('/media/events/{eventId}/flyer', [MediaController::class, 'flyer'])->name('api.media.flyer');
    // Labelled artwork drawn from a published event's own details, for events with no flyer (never stock photography).
    Route::get('/media/library/{photoId}', [MediaController::class, 'libraryPhoto'])->name('api.media.library-photo')->middleware('throttle:600,1');
    Route::get('/media/events/{id}/artwork.svg', [EventController::class, 'generatedFlyer'])->name('api.media.event-artwork')->middleware('throttle:240,1');
    Route::get('/media/menu/{itemId}/photo', [MediaController::class, 'menuPhoto'])->name('api.media.menu-photo');
    Route::get('/media/event-media/{mediaId}', [MediaController::class, 'eventMedia'])->name('api.media.event-media');
    Route::get('/media/performers/{performerId}/photo', [MediaController::class, 'performerPhoto'])->name('api.media.performer-photo');
    Route::get('/media/sponsors/{sponsorId}/logo', [MediaController::class, 'sponsorLogo'])->name('api.media.sponsor-logo');
    Route::get('/media/restaurants/photos/{photoId}', [MediaController::class, 'restaurantPhoto'])->name('api.media.restaurant-photo')->middleware('throttle:600,1');
    Route::get('/media/restaurants/menu/{itemId}/photo', [MediaController::class, 'restaurantMenuPhoto'])->name('api.media.restaurant-menu-photo')->middleware('throttle:600,1');

    Route::middleware(['auth', 'active'])->group(function () {
        Route::middleware(['two-factor.enrolled', 'throttle:60,1'])->group(function () {
            Route::post('/admin/cultural-catalog/{type}', [AdminCulturalCatalogController::class, 'store'])->name('api.admin.cultural-catalog.store');
            Route::put('/admin/cultural-catalog/{type}/{id}', [AdminCulturalCatalogController::class, 'update'])->name('api.admin.cultural-catalog.update');
            Route::delete('/admin/cultural-catalog/{type}/{id}', [AdminCulturalCatalogController::class, 'deactivate'])->name('api.admin.cultural-catalog.deactivate');
        });
        Route::delete('/session', [SessionController::class, 'destroy'])->name('api.session.destroy');
        Route::put('/profile', [SessionController::class, 'updateProfile'])->name('api.profile.update');
        Route::put('/profile/password', [SessionController::class, 'updatePassword'])->name('api.profile.password')->middleware('throttle:10,1');
        Route::get('/notifications', [SessionController::class, 'notifications'])->name('api.notifications.index');
        Route::post('/notifications/read-all', [SessionController::class, 'markAllNotificationsRead'])->name('api.notifications.read-all');
        Route::post('/notifications/{id}/read', [SessionController::class, 'markNotificationRead'])->name('api.notifications.read');
        Route::post('/events/{eventSlug}/orders', [CatalogController::class, 'placeOrder'])->name('api.orders.store')->middleware(['throttle:15,1', 'event.purchasable']);
        Route::get('/orders', [CatalogController::class, 'myOrders'])->name('api.orders.index');
        Route::post('/orders/{orderId}/cancellation-requests', [CatalogController::class, 'requestCancellation'])->name('api.orders.cancellations.store')->middleware('throttle:10,1');

        // Food commerce: pickup slot availability, order status polling and pre-cutoff modifications
        Route::get('/events/{event}/pickup-windows', [PickupWindowController::class, 'index'])->name('api.pickup-windows.index');
        Route::get('/orders/{order}/status', [OrderStatusController::class, 'show'])->name('api.orders.status');
        Route::get('/orders/{order}/stream', [OrderStatusController::class, 'stream'])->name('api.orders.stream')->middleware('throttle:120,1');
        Route::patch('/orders/{order}', [OrderStatusController::class, 'modify'])->name('api.orders.modify')->middleware(['throttle:30,1', 'event.purchasable']);

        // Loyalty rewards: points, catalog, redemption (caller's own data only)
        Route::get('/rewards/points', [RewardsController::class, 'points'])->name('api.rewards.points');
        Route::get('/rewards/catalog', [RewardsController::class, 'catalog'])->name('api.rewards.catalog');
        Route::get('/rewards/redemptions', [RewardsController::class, 'redemptions'])->name('api.rewards.redemptions');
        Route::post('/rewards/redeem/{rewardId}', [RewardsController::class, 'redeem'])->name('api.rewards.redeem')->middleware('throttle:20,1');

        // Referrals: code + dashboard
        Route::get('/referrals', [ReferralController::class, 'dashboard'])->name('api.referrals.dashboard');
        Route::get('/referrals/code', [ReferralController::class, 'code'])->name('api.referrals.code');

        // Host verification & event-day scanner; access is checked per order against its organizer/event
        Route::get('/operations/orders', [OrderOperationsController::class, 'index'])->name('api.operations.orders');
        Route::post('/operations/lookup', [OrderOperationsController::class, 'lookup'])->name('api.operations.lookup')->middleware('throttle:60,1');
        Route::post('/operations/orders/{orderId}/payment', [OrderOperationsController::class, 'updatePayment'])->name('api.operations.payment')->middleware('tenant:order');
        Route::post('/operations/orders/{orderId}/fulfillment', [OrderOperationsController::class, 'updateFulfillment'])->name('api.operations.fulfillment')->middleware('tenant:order');
        Route::post('/operations/orders/{orderId}/items/{itemId}/handover', [OrderOperationsController::class, 'handover'])->name('api.operations.handover')->middleware('tenant:order');
        Route::post('/operations/orders/{orderId}/close', [OrderOperationsController::class, 'close'])->name('api.operations.close')->middleware('tenant:order');
        Route::post('/operations/orders/{orderId}/refund', [OrderOperationsController::class, 'refund'])->name('api.operations.refund')->middleware('tenant:order');
        Route::get('/operations/cancellation-requests', [OrderOperationsController::class, 'cancellationRequests'])->name('api.operations.cancellations.index');
        Route::post('/operations/cancellation-requests/{cancellationId}/review', [OrderOperationsController::class, 'reviewCancellation'])->name('api.operations.cancellations.review')->middleware(['tenant:record', 'throttle:30,1']);
        Route::get('/operations/cash', [OrderOperationsController::class, 'cashLedger'])->name('api.operations.cash.index');
        Route::post('/operations/cash', [OrderOperationsController::class, 'recordCash'])->name('api.operations.cash.store')->middleware('throttle:60,1');
        Route::post('/operations/cash/{receiptId}/reverse', [OrderOperationsController::class, 'reverseCash'])->name('api.operations.cash.reverse')->middleware('tenant:record');
        Route::get('/operations/notifications', [OrderOperationsController::class, 'notifications'])->name('api.operations.notifications');
        Route::post('/operations/notifications/{logId}/retry', [OrderOperationsController::class, 'retryNotification'])->name('api.operations.notifications.retry')->middleware(['tenant:record', 'throttle:30,1']);
        Route::post('/operations/events/{eventId}/reminders', [OrderOperationsController::class, 'sendReminders'])->name('api.operations.reminders')->middleware(['tenant', 'throttle:5,1']);

        // Offline gate scanning: signed manifest download, provisional-scan sync, queue status.
        // worker.active resolves the event from the {event} binding (download) or the event_id
        // payload field (sync); worker.permission enforces scan_qr_tickets for staff roles.
        Route::get('/events/{event}/offline-data', [OfflineDataController::class, 'data'])
            ->name('api.offline.data')
            ->middleware(['tenant', 'worker.active', 'worker.permission:scan_qr_tickets', 'throttle:30,1']);
        Route::post('/offline/sync', [OfflineSyncController::class, 'sync'])
            ->name('api.offline.sync')
            ->middleware(['worker.active', 'worker.permission:scan_qr_tickets', 'throttle:60,1']);
        Route::get('/offline/status', [OfflineSyncController::class, 'status'])
            ->name('api.offline.status')
            ->middleware('throttle:60,1');

        // Event Host editing of their own events and menus (organizer owners only; checked per event)
        Route::get('/host/dashboard', [HostDashboardController::class, 'index'])->name('api.host.dashboard')->middleware('account.type:event_host');
        Route::get('/host/compliance', [HostComplianceController::class, 'index'])->name('api.host.compliance');
        Route::post('/host/location-lookup', [EventLocationController::class, 'lookup'])->name('api.host.location-lookup')->middleware('account.type:event_host')->middleware('throttle:30,1');
        Route::get('/host/events', [HostEventsController::class, 'index'])->name('api.host.events');
        Route::post('/host/events', [HostEventsController::class, 'store'])->name('api.host.events.store')->middleware('throttle:30,1');
        Route::patch('/host/events/{eventId}', [HostEventsController::class, 'update'])->name('api.host.events.update')->middleware(['tenant', 'throttle:120,1']);
        Route::post('/host/events/{eventId}/status', [HostEventsController::class, 'setStatus'])->name('api.host.events.status')->middleware('tenant');
        Route::post('/host/events/{eventId}/menu', [HostEventsController::class, 'storeMenuItem'])->name('api.host.menu.store')->middleware('tenant');
        Route::put('/host/events/{eventId}/menu/{itemId}', [HostEventsController::class, 'updateMenuItem'])->name('api.host.menu.update')->middleware('tenant');
        Route::delete('/host/events/{eventId}/menu/{itemId}', [HostEventsController::class, 'destroyMenuItem'])->name('api.host.menu.destroy')->middleware('tenant');
        Route::post('/host/events/{eventId}/flyer', [HostEventsController::class, 'uploadFlyer'])->name('api.host.flyer.store')->middleware(['tenant', 'throttle:20,1']);
        Route::delete('/host/events/{eventId}/flyer', [HostEventsController::class, 'removeFlyer'])->name('api.host.flyer.destroy')->middleware('tenant');
        Route::post('/host/events/{eventId}/media', [HostEventsController::class, 'uploadEventMedia'])->name('api.host.event-media.store')->middleware(['tenant', 'throttle:30,1']);
        Route::delete('/host/events/{eventId}/media/{mediaId}', [HostEventsController::class, 'removeEventMedia'])->name('api.host.event-media.destroy')->middleware('tenant');
        Route::post('/host/events/{eventId}/menu/{itemId}/photo', [HostEventsController::class, 'uploadMenuPhoto'])->name('api.host.menu.photo')->middleware(['tenant', 'throttle:30,1']);

        // Event reports and analytics
        Route::get('/host/events/{eventId}/reports/financial', [EventReportsController::class, 'financialReport'])->name('api.host.events.reports.financial')->middleware('tenant');
        Route::get('/host/events/{eventId}/reports/check-in', [EventReportsController::class, 'checkInReport'])->name('api.host.events.reports.check-in')->middleware('tenant');
        Route::get('/host/events/{eventId}/reports/fulfillment', [EventReportsController::class, 'fulfillmentReport'])->name('api.host.events.reports.fulfillment')->middleware('tenant');

        // Live Event Command Center (Phase 2): real-time dashboard, staff performance, analytics, alerts, export
        Route::get('/host/live/overview', [LiveDashboardController::class, 'overview'])->name('api.host.live.overview')->middleware('account.type:event_host');
        Route::get('/host/live/alerts', [LiveDashboardController::class, 'alerts'])->name('api.host.live.alerts')->middleware('account.type:event_host');
        Route::get('/host/live/events/{eventId}', [LiveDashboardController::class, 'snapshot'])->name('api.host.live.snapshot')->middleware('tenant');
        Route::get('/host/live/events/{eventId}/staff', [LiveDashboardController::class, 'staff'])->name('api.host.live.staff')->middleware('tenant');
        Route::get('/host/live/events/{eventId}/analytics', [LiveDashboardController::class, 'analytics'])->name('api.host.live.analytics')->middleware('tenant');
        Route::get('/host/live/events/{eventId}/export', [LiveDashboardController::class, 'export'])->name('api.host.live.export')->middleware('tenant');

        // GDPR attendee/customer data export (csv, json, pdf) — ownership checked per event; rate-limited
        Route::get('/host/events/{eventId}/attendees/export', [AttendeeExportController::class, 'export'])->name('api.host.events.attendees.export')->middleware(['tenant', 'throttle:10,1']);
        Route::post('/host/live/events/{eventId}/staff/activity', [LiveDashboardController::class, 'logActivity'])->name('api.host.live.staff.activity')->middleware(['tenant', 'throttle:120,1']);

        // Host reward campaigns & catalog management (hosts only; checked per campaign)
        Route::get('/host/reward-campaigns', [RewardsController::class, 'campaigns'])->name('api.host.reward-campaigns.index');
        Route::post('/host/reward-campaigns', [RewardsController::class, 'storeCampaign'])->name('api.host.reward-campaigns.store')->middleware('account.type:event_host')->middleware('throttle:30,1');
        Route::patch('/host/reward-campaigns/{campaignId}', [RewardsController::class, 'updateCampaign'])->name('api.host.reward-campaigns.update')->middleware('throttle:60,1');
        Route::get('/host/reward-campaigns/{campaignId}/analytics', [RewardsController::class, 'campaignAnalytics'])->name('api.host.reward-campaigns.analytics');
        Route::get('/host/rewards', [RewardsController::class, 'hostRewards'])->name('api.host.rewards.index');
        Route::post('/host/rewards', [RewardsController::class, 'storeReward'])->name('api.host.rewards.store')->middleware('account.type:event_host')->middleware('throttle:30,1');

        // AI Event Co-pilot (host-facing; every route is additionally throttled and AI responses are cached)
        Route::get('/ai/status', [AICoPilotController::class, 'status'])->name('api.ai.status');
        Route::post('/ai/event-assist', [AICoPilotController::class, 'eventAssist'])->name('api.ai.event-assist')->middleware('throttle:20,1');
        Route::post('/ai/events/{eventId}/schedule', [AICoPilotController::class, 'optimizeSchedule'])->name('api.ai.schedule')->middleware(['tenant', 'throttle:20,1']);
        Route::get('/ai/events/{eventId}/performer-order', [AICoPilotController::class, 'performerOrder'])->name('api.ai.performer-order')->middleware(['tenant', 'throttle:30,1']);
        Route::get('/ai/events/{eventId}/schedule-conflicts', [AICoPilotController::class, 'scheduleConflicts'])->name('api.ai.schedule-conflicts')->middleware(['tenant', 'throttle:30,1']);
        Route::get('/ai/events/{eventId}/sales-forecast', [AICoPilotController::class, 'salesForecast'])->name('api.ai.sales-forecast')->middleware(['tenant', 'throttle:30,1']);
        Route::get('/ai/events/{eventId}/operations', [AICoPilotController::class, 'operations'])->name('api.ai.operations')->middleware(['tenant', 'throttle:30,1']);
        Route::get('/ai/events/{eventId}/report', [AICoPilotController::class, 'report'])->name('api.ai.report')->middleware(['tenant', 'throttle:20,1']);
        Route::post('/ai/events/{eventId}/marketing-copy', [AICoPilotController::class, 'marketingCopy'])->name('api.ai.marketing-copy')->middleware(['tenant', 'throttle:20,1']);

        // Host Payment Settings
        Route::get('/host/payment-settings', [HostPaymentSettingsController::class, 'index'])->name('api.host.payment-settings');
        Route::put('/host/payment-settings', [HostPaymentSettingsController::class, 'update'])->name('api.host.payment-settings.update');

        // Settlement & payout transparency (scoped to the caller's organizers)
        Route::get('/host/settlements', [SettlementController::class, 'index'])->name('api.host.settlements.index')->middleware('account.type:event_host');
        Route::get('/host/settlements/{settlementId}', [SettlementController::class, 'show'])->name('api.host.settlements.show')->middleware('account.type:event_host')->middleware('tenant:record');

        // Event Host worker assignments & staff claim code verification
        Route::get('/host/events/{event}/staff', [StaffAssignmentController::class, 'showEventStaff'])->name('api.host.events.staff')->middleware('tenant');
        Route::post('/host/events/{event}/staff/verify-code', [StaffAssignmentController::class, 'verifyClaimCode'])->name('api.host.events.staff.verify-code')->middleware(['tenant', 'throttle:20,1']);
        Route::post('/host/events/{event}/staff/assign', [StaffAssignmentController::class, 'assignStaff'])->name('api.host.events.staff.assign')->middleware('tenant');
        Route::post('/host/events/{event}/staff/{assignment}/revoke', [StaffAssignmentController::class, 'revokeAssignment'])->name('api.host.events.staff.revoke')->middleware('tenant');
        Route::post('/staff-codes/generate', [StaffAssignmentController::class, 'generateClaimCode'])->name('api.staff-codes.generate')->middleware('throttle:10,1');
        Route::post('/staff-codes/{id}/revoke', [StaffAssignmentController::class, 'revokeClaimCode'])->name('api.staff-codes.revoke');
        Route::post('/staff/assignments/{id}/accept', [StaffAssignmentController::class, 'acceptAssignment'])->name('api.staff.assignments.accept');
        Route::post('/staff/assignments/{id}/decline', [StaffAssignmentController::class, 'declineAssignment'])->name('api.staff.assignments.decline');

        // Attendee requests: Event Host applications, government ID verifications, and order disputes
        Route::get('/host-applications', [SupportRequestsController::class, 'myHostApplications'])->name('api.host-applications.mine');
        Route::post('/host-applications', [SupportRequestsController::class, 'submitHostApplication'])->name('api.host-applications.store')->middleware('throttle:5,1');
        Route::get('/host-verifications/status', [HostIdentityVerificationController::class, 'status'])->name('api.host-verifications.status');
        Route::post('/host-verifications', [HostIdentityVerificationController::class, 'store'])->name('api.host-verifications.store')->middleware('throttle:identity-verification');
        Route::get('/disputes', [SupportRequestsController::class, 'myDisputes'])->name('api.disputes.mine');
        Route::post('/disputes', [SupportRequestsController::class, 'submitDispute'])->name('api.disputes.store')->middleware('throttle:10,1');

        // Administrator review (System Administrators also pass this gate)
        Route::prefix('admin')->middleware([EnsureAccountType::class.':admin', 'two-factor.enrolled'])->group(function () {
            Route::get('/host-applications', [SupportRequestsController::class, 'adminHostApplications'])->name('api.admin.host-applications');
            Route::post('/host-applications/{id}/approve', [SupportRequestsController::class, 'approveHostApplication'])->name('api.admin.host-applications.approve');
            Route::post('/host-applications/{id}/reject', [SupportRequestsController::class, 'rejectHostApplication'])->name('api.admin.host-applications.reject');
            Route::get('/host-verifications', [HostIdentityVerificationController::class, 'indexAdmin'])->name('api.admin.host-verifications.index');
            Route::post('/host-verifications/breach-lockdown', [HostIdentityVerificationController::class, 'breachLockdown'])->name('api.admin.host-verifications.breach-lockdown')->middleware('throttle:identity-verification');
            Route::post('/host-verifications/{verification}/status', [HostIdentityVerificationController::class, 'updateStatus'])->name('api.admin.host-verifications.status')->middleware('throttle:identity-verification');
            Route::post('/host-verifications/{verification}/signed-link', [HostIdentityVerificationController::class, 'issueTemporaryLink'])->name('api.admin.host-verifications.signed-link')->middleware('throttle:identity-verification');
            Route::get('/disputes', [SupportRequestsController::class, 'adminDisputes'])->name('api.admin.disputes');
            Route::post('/disputes/{id}/status', [SupportRequestsController::class, 'updateDispute'])->name('api.admin.disputes.status');
        });
    });
});
