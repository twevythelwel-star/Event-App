<?php

use App\Http\Controllers\Api\AICoPilotController;
use App\Http\Controllers\EventPassController;
use App\Http\Controllers\EventReviewController;
use App\Http\Controllers\HostAttendeesController;
use App\Http\Controllers\HostAudienceController;
use App\Http\Controllers\HostBusinessController;
use App\Http\Controllers\HostCommunicationController;
use App\Http\Controllers\HostComplianceController;
use App\Http\Controllers\HostDashboardController;
use App\Http\Controllers\HostEmergencyController;
use App\Http\Controllers\HostEventFinancesController;
use App\Http\Controllers\HostInsightsController;
use App\Http\Controllers\HostInventoryController;
use App\Http\Controllers\HostPassController;
use App\Http\Controllers\HostRestaurantController;
use App\Http\Controllers\HostTaxSummaryController;
use App\Http\Controllers\HostTranslationsController;
use App\Http\Controllers\NameBadgeController;
use App\Http\Controllers\QuickOrderController;
use App\Http\Controllers\RefundRequestController;
use App\Http\Controllers\SafetyReportController;
use App\Http\Controllers\WidgetController;
use Illuminate\Support\Facades\Route;

/*
| Host command centre: dashboards, analytics, audience, emergency, inventory, communication, insights,
| translations, passes, finances, refunds and widgets. Registered inside web.php's auth + active group.
*/

// 2. Event Host Command Center
Route::get('/host/dashboard', [HostDashboardController::class, 'index'])->name('host.dashboard')->middleware('account.type:event_host');
Route::get('/host/ai-copilot', [AICoPilotController::class, 'page'])->name('host.ai-copilot');
Route::get('/host/live', [HostDashboardController::class, 'liveDashboard'])->name('host.live')->middleware('account.type:event_host');
Route::get('/host/live/staff', [HostDashboardController::class, 'staffPerformance'])->name('host.live.staff')->middleware('account.type:event_host');
Route::get('/host/settlements', [HostDashboardController::class, 'settlements'])->name('host.settlements')->middleware('account.type:event_host');
Route::get('/host/tax-summary', [HostTaxSummaryController::class, 'index'])->name('host.tax-summary')->middleware('account.type:event_host');
Route::get('/host/tax-summary/export', [HostTaxSummaryController::class, 'export'])->name('host.tax-summary.export')->middleware('account.type:event_host')->middleware('throttle:20,1');
// Analytics chart data (JSON) + CSV export (?format=csv) for the dashboard charts.
Route::get('/host/dashboard/chart-data', [HostDashboardController::class, 'chartData'])->name('host.dashboard.chart-data')->middleware('account.type:event_host');
// GDPR attendee data export page; downloads go through the rate-limited API endpoint.
Route::get('/host/events/{event}/attendees', [HostAttendeesController::class, 'index'])->name('host.events.attendees')->middleware('tenant');
Route::get('/host/events/{event}/attendees/export', [HostDashboardController::class, 'attendeeExport'])->name('host.events.attendees.export')->middleware('account.type:event_host')->middleware('tenant');
// Audience Intelligence: aggregate customer analytics for the host's organizers.
Route::get('/host/audience', [HostAudienceController::class, 'index'])->name('host.audience')->middleware('account.type:event_host');
Route::get('/host/audience/customers/{user}', [HostAudienceController::class, 'customer'])->name('host.audience.customer')->middleware('account.type:event_host');
// Event Emergency Command Center.
Route::get('/host/events/{event}/emergency', [HostEmergencyController::class, 'index'])->name('host.events.emergency')->middleware('tenant');
Route::post('/host/events/{event}/emergency/profile', [HostEmergencyController::class, 'saveProfile'])->name('host.events.emergency.profile')->middleware(['tenant', 'throttle:30,1']);
Route::post('/host/events/{event}/emergency/announce', [HostEmergencyController::class, 'announce'])->name('host.events.emergency.announce')->middleware(['tenant', 'throttle:20,1']);
Route::post('/host/events/{event}/emergency/incidents', [HostEmergencyController::class, 'storeIncident'])->name('host.events.emergency.incidents.store')->middleware(['tenant', 'throttle:30,1']);
Route::post('/host/events/{event}/emergency/incidents/{incident}/resolve', [HostEmergencyController::class, 'resolveIncident'])->name('host.events.emergency.incidents.resolve')->middleware(['tenant', 'throttle:60,1']);
Route::post('/host/events/{event}/emergency/lost-found', [HostEmergencyController::class, 'storeLostFound'])->name('host.events.emergency.lost-found.store')->middleware(['tenant', 'throttle:30,1']);
Route::post('/host/events/{event}/emergency/lost-found/{item}', [HostEmergencyController::class, 'updateLostFound'])->name('host.events.emergency.lost-found.update')->middleware(['tenant', 'throttle:60,1']);
// Ingredient inventory, recipes, stock movements and food-demand forecast.
Route::get('/host/events/{event}/inventory', [HostInventoryController::class, 'index'])->name('host.events.inventory')->middleware('tenant');
Route::post('/host/events/{event}/inventory/ingredients', [HostInventoryController::class, 'storeIngredient'])->name('host.events.inventory.ingredients.store')->middleware(['tenant', 'throttle:30,1']);
Route::post('/host/events/{event}/inventory/ingredients/{ingredient}/movement', [HostInventoryController::class, 'recordMovement'])->name('host.events.inventory.movement')->middleware(['tenant', 'throttle:60,1']);
Route::post('/host/events/{event}/inventory/recipes', [HostInventoryController::class, 'storeRecipe'])->name('host.events.inventory.recipes.store')->middleware(['tenant', 'throttle:30,1']);
Route::delete('/host/events/{event}/inventory/recipes/{recipe}', [HostInventoryController::class, 'deleteRecipe'])->name('host.events.inventory.recipes.delete')->middleware(['tenant', 'throttle:30,1']);
// Event Communication Center: Live Event Feed + host-to-attendee announcements.
Route::get('/host/events/{event}/communication', [HostCommunicationController::class, 'index'])->name('host.events.communication')->middleware('tenant');
Route::post('/host/events/{event}/communication/publish', [HostCommunicationController::class, 'publish'])->name('host.events.communication.publish')->middleware(['tenant', 'throttle:30,1']);
Route::post('/host/events/{event}/communication/announce', [HostCommunicationController::class, 'announce'])->name('host.events.communication.announce')->middleware(['tenant', 'throttle:10,1']);
Route::post('/host/events/{event}/communication/appreciation', [HostCommunicationController::class, 'sendAppreciation'])->name('host.events.communication.appreciation')->middleware(['tenant', 'throttle:10,1']);
Route::delete('/host/events/{event}/communication/posts/{post}', [HostCommunicationController::class, 'removePost'])->name('host.events.communication.posts.delete')->middleware(['tenant', 'throttle:30,1']);
Route::post('/host/events/{event}/communication/inquiries/{inquiry}/reply', [HostCommunicationController::class, 'replyInquiry'])->name('host.events.communication.inquiries.reply')->middleware(['tenant', 'throttle:20,1']);
Route::post('/host/events/{event}/communication/inquiries/{inquiry}/status', [HostCommunicationController::class, 'updateInquiryStatus'])->name('host.events.communication.inquiries.status')->middleware(['tenant', 'throttle:30,1']);
// Event Insights: plain-language explanations of sales, food, finances and operations.
Route::get('/host/events/{event}/insights', [HostInsightsController::class, 'index'])->name('host.events.insights')->middleware('tenant');
// Event translations for the languages declared on the event.
Route::get('/host/events/{event}/translations', [HostTranslationsController::class, 'edit'])->name('host.events.translations')->middleware('tenant');
Route::post('/host/events/{event}/translations', [HostTranslationsController::class, 'save'])->name('host.events.translations.save')->middleware(['tenant', 'throttle:30,1']);
// Business Suite: portfolio-level business management for professional organizers.
Route::get('/host/business', [HostBusinessController::class, 'index'])->name('host.business');

// Restaurant profile: the food business's own public identity — story, hours, location, ordering,
// standing menu, promotions and food photos. Scoped to organizers the host manages.
Route::get('/host/restaurant/{organizer}', [HostRestaurantController::class, 'index'])->name('host.restaurant')->middleware('account.type:event_host');
Route::post('/host/restaurant/{organizer}/profile', [HostRestaurantController::class, 'updateProfile'])->name('host.restaurant.profile')->middleware(['account.type:event_host', 'throttle:30,1']);
Route::post('/host/restaurant/{organizer}/menu', [HostRestaurantController::class, 'storeMenuItem'])->name('host.restaurant.menu.store')->middleware(['account.type:event_host', 'throttle:30,1']);
Route::post('/host/restaurant/{organizer}/menu/{item}', [HostRestaurantController::class, 'updateMenuItem'])->name('host.restaurant.menu.update')->middleware(['account.type:event_host', 'throttle:30,1']);
Route::delete('/host/restaurant/{organizer}/menu/{item}', [HostRestaurantController::class, 'destroyMenuItem'])->name('host.restaurant.menu.destroy')->middleware('account.type:event_host');
Route::post('/host/restaurant/{organizer}/promotions', [HostRestaurantController::class, 'storePromotion'])->name('host.restaurant.promotions.store')->middleware(['account.type:event_host', 'throttle:30,1']);
Route::post('/host/restaurant/{organizer}/promotions/{promotion}', [HostRestaurantController::class, 'updatePromotion'])->name('host.restaurant.promotions.update')->middleware(['account.type:event_host', 'throttle:30,1']);
Route::delete('/host/restaurant/{organizer}/promotions/{promotion}', [HostRestaurantController::class, 'destroyPromotion'])->name('host.restaurant.promotions.destroy')->middleware('account.type:event_host');
Route::post('/host/restaurant/{organizer}/photos', [HostRestaurantController::class, 'storePhoto'])->name('host.restaurant.photos.store')->middleware(['account.type:event_host', 'throttle:20,1']);
Route::delete('/host/restaurant/{organizer}/photos/{photo}', [HostRestaurantController::class, 'destroyPhoto'])->name('host.restaurant.photos.destroy')->middleware('account.type:event_host');
// Restaurant orders: the host verifies payment and moves fulfillment, same rules as event food orders.
Route::post('/host/restaurant/{organizer}/orders/{order}/payment', [HostRestaurantController::class, 'updateOrderPayment'])->name('host.restaurant.orders.payment')->middleware(['account.type:event_host', 'throttle:60,1']);
Route::post('/host/restaurant/{organizer}/orders/{order}/fulfillment', [HostRestaurantController::class, 'updateOrderFulfillment'])->name('host.restaurant.orders.fulfillment')->middleware(['account.type:event_host', 'throttle:60,1']);
// Restaurant reviews: host moderation (hide/show) and public responses.
Route::post('/host/restaurant/{organizer}/reviews/{review}/toggle', [HostRestaurantController::class, 'toggleReview'])->name('host.restaurant.reviews.toggle')->middleware(['account.type:event_host', 'throttle:30,1']);
Route::post('/host/restaurant/{organizer}/reviews/{review}/respond', [HostRestaurantController::class, 'respondReview'])->name('host.restaurant.reviews.respond')->middleware(['account.type:event_host', 'throttle:30,1']);
// Marketing studio: restaurant social posts — draft, submit for approval, schedule, delete.
Route::post('/host/restaurant/{organizer}/social-posts', [HostRestaurantController::class, 'storeSocialPost'])->name('host.restaurant.social.store')->middleware(['account.type:event_host', 'throttle:30,1']);
Route::post('/host/restaurant/{organizer}/social-posts/{post}/submit', [HostRestaurantController::class, 'submitSocialPost'])->name('host.restaurant.social.submit')->middleware(['account.type:event_host', 'throttle:30,1']);
Route::post('/host/restaurant/{organizer}/social-posts/{post}/schedule', [HostRestaurantController::class, 'scheduleSocialPost'])->name('host.restaurant.social.schedule')->middleware(['account.type:event_host', 'throttle:30,1']);
Route::delete('/host/restaurant/{organizer}/social-posts/{post}', [HostRestaurantController::class, 'destroySocialPost'])->name('host.restaurant.social.destroy')->middleware('account.type:event_host');
// Membership / season / multi-event passes: host products, issuance and revocation.
Route::get('/host/passes', [HostPassController::class, 'index'])->name('host.passes');
Route::post('/host/passes/products', [HostPassController::class, 'storeProduct'])->name('host.passes.products.store')->middleware('throttle:30,1');
Route::post('/host/passes/products/{product}/toggle', [HostPassController::class, 'toggleProduct'])->name('host.passes.products.toggle')->middleware(['tenant:record', 'throttle:60,1']);
Route::post('/host/passes/products/{product}/issue', [HostPassController::class, 'issue'])->name('host.passes.issue')->middleware(['tenant:record', 'throttle:30,1']);
Route::post('/host/passes/purchases/{purchase}/revoke', [HostPassController::class, 'revoke'])->name('host.passes.revoke')->middleware(['tenant:record', 'throttle:60,1']);
// Customer pass credential page.
Route::get('/passes/{purchase}', [EventPassController::class, 'show'])->name('passes.show');
// Any signed-in attendee/staff acknowledges an announcement; assigned staff can report incidents.
Route::post('/events/{event}/emergency/ack/{announcement}', [HostEmergencyController::class, 'acknowledge'])->name('events.emergency.ack')->middleware('throttle:60,1');
Route::post('/events/{event}/emergency/report', [HostEmergencyController::class, 'reportIncident'])->name('events.emergency.report')->middleware('throttle:30,1');
Route::get('/host/events/{event}/table-cards', [QuickOrderController::class, 'tableCards'])->name('host.events.table-cards')->middleware(['tenant', 'throttle:20,1']);
Route::get('/host/events/{event}/badges', [NameBadgeController::class, 'hostSheet'])->name('host.events.badges')->middleware(['tenant', 'throttle:20,1']);
Route::get('/host/events/{event}/reviews', [EventReviewController::class, 'hostIndex'])->name('host.events.reviews')->middleware('tenant');
Route::post('/host/events/{event}/reviews/{review}/toggle', [EventReviewController::class, 'hostToggle'])->name('host.events.reviews.toggle')->middleware(['tenant', 'throttle:30,1']);
// Per-event finances: profitability plan, expenses and P&L.
Route::get('/host/events/{event}/finances', [HostEventFinancesController::class, 'index'])->name('host.events.finances')->middleware('tenant');
Route::post('/host/events/{event}/finances/plan', [HostEventFinancesController::class, 'savePlan'])->name('host.events.finances.plan')->middleware(['tenant', 'throttle:30,1']);
Route::post('/host/events/{event}/finances/expenses', [HostEventFinancesController::class, 'storeExpense'])->name('host.events.finances.expenses.store')->middleware(['tenant', 'throttle:60,1']);
Route::delete('/host/events/{event}/finances/expenses/{expense}', [HostEventFinancesController::class, 'destroyExpense'])->name('host.events.finances.expenses.destroy')->middleware(['tenant', 'throttle:60,1']);
Route::get('/host/events/{event}/finances/export', [HostEventFinancesController::class, 'export'])->name('host.events.finances.export')->middleware('tenant');
Route::get('/host/compliance', [HostComplianceController::class, 'index'])->name('host.compliance');
Route::post('/events/{event}/safety-report', [SafetyReportController::class, 'store'])->name('events.safety-report')->middleware('throttle:5,10');
Route::post('/host/compliance/policies', [HostComplianceController::class, 'acceptPolicies'])->name('host.compliance.policies')->middleware('throttle:20,1');
Route::post('/host/cancellation-requests/{cancellationId}/review', [HostDashboardController::class, 'reviewCancellationRequest'])->name('host.cancellations.review')->middleware(['tenant:record', 'throttle:30,1']);
Route::post('/host/cancellation-requests/{cancellationId}/refund', [HostDashboardController::class, 'recordCancellationRefund'])->name('host.cancellations.refund')->middleware(['tenant:record', 'throttle:10,1']);

// Customer refund requests: organizer approve/deny review.
Route::post('/host/refund-requests/{refundRequest}/review', [RefundRequestController::class, 'review'])->name('host.refund-requests.review')->middleware(['tenant:record', 'throttle:20,1']);

// Embeddable event widgets: configure, embed snippet, analytics, host calendar file.
Route::get('/host/events/{event}/widget', [WidgetController::class, 'manage'])->name('host.events.widget')->middleware('tenant');
Route::post('/host/events/{event}/widget', [WidgetController::class, 'save'])->name('host.events.widget.save')->middleware(['tenant', 'throttle:30,1']);
Route::get('/host/events/{event}/widget/analytics', [WidgetController::class, 'analytics'])->name('host.events.widget.analytics')->middleware('tenant');
Route::get('/host/events/{event}/widget/calendar.ics', [WidgetController::class, 'calendar'])->name('host.events.widget.calendar')->middleware('tenant');
