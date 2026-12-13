<?php

use App\Http\Controllers\CertificateController;
use App\Http\Controllers\EventEditorController;
use App\Http\Controllers\EventFlyerController;
use App\Http\Controllers\EventLocationController;
use App\Http\Controllers\EventPhotosController;
use App\Http\Controllers\EventPublicationController;
use App\Http\Controllers\EventQrController;
use App\Http\Controllers\EventRequirementsController;
use App\Http\Controllers\EventSeriesController;
use App\Http\Controllers\EventWizardController;
use App\Http\Controllers\MenuController;
use App\Http\Controllers\MenuStudioController;
use App\Http\Controllers\PartnersStudioController;
use App\Http\Controllers\ScheduleStudioController;
use App\Http\Controllers\StaffAssignmentController;
use App\Http\Controllers\TicketingStudioController;
use App\Http\Controllers\VendorApplicationController;
use App\Http\Controllers\VenueDesignerController;
use Illuminate\Support\Facades\Route;

/*
| Event management for hosts: events and flyers, requirements, recurring series, QR artwork, menu studio,
| venue lookup and staff assignment. Registered inside web.php's auth + active group.
*/

// Event & Flyer Management
Route::get('/events/create', [EventEditorController::class, 'create'])->name('events.create')->middleware('account.type:event_host');
// Guided simple-setup wizard for first-time hosts; posts to the same events.store endpoint.
Route::get('/events/create/wizard', [EventWizardController::class, 'show'])->name('events.create.wizard')->middleware('account.type:event_host');
Route::post('/events/create/wizard/progress', [EventWizardController::class, 'progress'])->name('events.create.wizard.progress')->middleware('account.type:event_host')->middleware('throttle:120,1');
Route::post('/events/create/autosave', [EventEditorController::class, 'autosave'])->name('events.create.autosave')->middleware('account.type:event_host')->middleware('throttle:30,1');
// Jurisdiction-specific requirements: the live checklist, the full list and evidence for verification.
Route::post('/events/requirements-preview', [EventRequirementsController::class, 'preview'])->name('events.requirements.preview')->middleware('account.type:event_host')->middleware('throttle:120,1');
Route::get('/events/{id}/requirements', [EventRequirementsController::class, 'show'])->name('events.requirements')->middleware('tenant');
Route::post('/events/{id}/requirements/evidence', [EventRequirementsController::class, 'submit'])->name('events.requirements.evidence')->middleware(['tenant', 'throttle:compliance-sensitive']);
Route::delete('/compliance-evidence/{evidence}', [EventRequirementsController::class, 'withdraw'])->name('events.requirements.evidence.withdraw')->middleware('throttle:compliance-sensitive');
Route::get('/compliance-evidence/{evidence}/document', [EventRequirementsController::class, 'document'])->name('events.requirements.document')->middleware('throttle:compliance-sensitive');
Route::post('/events', [EventEditorController::class, 'store'])->name('events.store')->middleware('account.type:event_host');
Route::get('/events/{id}/edit', [EventEditorController::class, 'edit'])->name('events.edit')->middleware('tenant');
Route::get('/events/{id}/preview', [EventEditorController::class, 'preview'])->name('events.preview')->middleware('tenant');
Route::put('/events/{id}', [EventEditorController::class, 'update'])->name('events.update')->middleware('tenant');
Route::post('/events/{id}/flyer', [EventFlyerController::class, 'uploadFlyer'])->name('events.flyer.upload')->middleware('tenant');
Route::delete('/events/{id}/flyer', [EventFlyerController::class, 'removeFlyer'])->name('events.flyer.remove')->middleware('tenant');
Route::post('/events/{id}/flyer/review', [EventFlyerController::class, 'review'])->name('events.flyer.review')->middleware('tenant');
Route::post('/events/{id}/photos', [EventPhotosController::class, 'store'])->name('events.photos.store')->middleware(['tenant', 'throttle:30,1']);
Route::patch('/events/{id}/photos/{mediaId}', [EventPhotosController::class, 'update'])->name('events.photos.update')->middleware('tenant');
Route::delete('/events/{id}/photos/{mediaId}', [EventPhotosController::class, 'destroy'])->name('events.photos.destroy')->middleware('tenant');
Route::post('/events/{id}/photos/{mediaId}/review', [EventPhotosController::class, 'review'])->name('events.photos.review')->middleware('tenant');
Route::get('/events/{id}/review', [EventPublicationController::class, 'review'])->name('events.review')->middleware('tenant');
Route::get('/events/{event}/certificate', [CertificateController::class, 'show'])->name('events.certificate');
Route::post('/events/{id}/publish', [EventPublicationController::class, 'publish'])->name('events.publish')->middleware('tenant');
Route::post('/events/{id}/unpublish', [EventPublicationController::class, 'unpublish'])->name('events.unpublish')->middleware('tenant');
Route::post('/events/{id}/cancel', [EventPublicationController::class, 'cancel'])->name('events.cancel')->middleware(['tenant', 'throttle:10,1']);
Route::post('/events/{id}/complete', [EventPublicationController::class, 'complete'])->name('events.complete')->middleware(['tenant', 'throttle:10,1']);
Route::post('/events/{id}/duplicate', [EventPublicationController::class, 'duplicate'])->name('events.duplicate')->middleware(['tenant', 'throttle:20,1']);
Route::post('/events/{id}/toggle-ordering', [EventPublicationController::class, 'toggleOrdering'])->name('events.toggle-ordering')->middleware('tenant');

// Recurring events: one schedule generates a draft per occurrence (see docs/advanced-features.md).
Route::get('/event-series', [EventSeriesController::class, 'index'])->name('event-series.index');
Route::post('/event-series', [EventSeriesController::class, 'store'])->name('event-series.store')->middleware('throttle:20,1');
Route::get('/event-series/{series}', [EventSeriesController::class, 'show'])->name('event-series.show')->middleware('tenant:record');
Route::post('/event-series/{series}/generate', [EventSeriesController::class, 'generate'])->name('event-series.generate')->middleware(['tenant:record', 'throttle:20,1']);
Route::post('/event-series/{series}/status', [EventSeriesController::class, 'updateStatus'])->name('event-series.update-status')->middleware(['tenant:record', 'throttle:20,1']);

// Event QR artwork (only for events the user manages)
Route::get('/events/{id}/qr/{format}', [EventQrController::class, 'download'])->where('format', 'svg|png|poster')->name('events.qr.download')->middleware(['tenant', 'throttle:60,1']);
Route::get('/events/{id}/qr/preview', [EventQrController::class, 'previewArtwork'])->name('events.qr.preview')->middleware(['tenant', 'throttle:60,1']);
Route::post('/events/{id}/qr/design', [EventQrController::class, 'redesign'])->name('events.qr.redesign')->middleware(['tenant', 'throttle:20,1']);
Route::post('/events/{id}/qr/retry', [EventQrController::class, 'retry'])->name('events.qr.retry')->middleware(['tenant', 'throttle:20,1']);

// Menu studio: Menu Builder, Package Builder and Attendee Preview (events the user manages)
Route::get('/events/{id}/ticketing', [TicketingStudioController::class, 'show'])->name('events.ticketing')->middleware('tenant');
Route::post('/events/{id}/ticketing/pricing/{tierId}', [TicketingStudioController::class, 'savePricing'])->name('events.ticketing.pricing')->middleware(['tenant', 'throttle:60,1']);
Route::post('/events/{id}/ticketing/codes', [TicketingStudioController::class, 'saveCode'])->name('events.ticketing.codes.store')->middleware(['tenant', 'throttle:60,1']);
Route::put('/events/{id}/ticketing/codes/{codeId}', [TicketingStudioController::class, 'saveCode'])->name('events.ticketing.codes.update')->middleware(['tenant', 'throttle:60,1']);
Route::delete('/events/{id}/ticketing/codes/{codeId}', [TicketingStudioController::class, 'deleteCode'])->name('events.ticketing.codes.destroy')->middleware('tenant');
Route::post('/events/{id}/ticketing/promoters', [TicketingStudioController::class, 'saveAffiliate'])->name('events.ticketing.promoters.store')->middleware(['tenant', 'throttle:60,1']);
Route::put('/events/{id}/ticketing/promoters/{affiliateId}', [TicketingStudioController::class, 'saveAffiliate'])->name('events.ticketing.promoters.update')->middleware(['tenant', 'throttle:60,1']);
Route::post('/events/{id}/ticketing/complimentary', [TicketingStudioController::class, 'issueComplimentary'])->name('events.ticketing.complimentary')->middleware(['tenant', 'throttle:30,1']);
Route::post('/events/{id}/ticketing/waitlist/offer', [TicketingStudioController::class, 'offerWaitlist'])->name('events.ticketing.waitlist.offer')->middleware(['tenant', 'throttle:30,1']);
Route::post('/events/{id}/ticketing/settings', [TicketingStudioController::class, 'saveSettings'])->name('events.ticketing.settings')->middleware('tenant');
Route::get('/events/{id}/partners', [PartnersStudioController::class, 'show'])->name('events.partners')->middleware('tenant');
Route::post('/events/{id}/partners/settings', [PartnersStudioController::class, 'saveSettings'])->name('events.partners.settings')->middleware('tenant');
Route::post('/events/{id}/partners/offers', [PartnersStudioController::class, 'saveOffer'])->name('events.partners.offers.store')->middleware(['tenant', 'throttle:60,1']);
Route::put('/events/{id}/partners/offers/{offerId}', [PartnersStudioController::class, 'saveOffer'])->name('events.partners.offers.update')->middleware(['tenant', 'throttle:60,1']);
Route::delete('/events/{id}/partners/offers/{offerId}', [PartnersStudioController::class, 'deleteOffer'])->name('events.partners.offers.destroy')->middleware('tenant');
Route::post('/events/{id}/partners/applications/{applicationId}/decision', [PartnersStudioController::class, 'decide'])->name('events.partners.applications.decide')->middleware(['tenant', 'throttle:60,1']);
Route::post('/events/{id}/partners/applications/{applicationId}/fee', [PartnersStudioController::class, 'feeStatus'])->name('events.partners.applications.fee')->middleware(['tenant', 'throttle:60,1']);
Route::post('/events/{id}/partners/applications/{applicationId}/contract', [PartnersStudioController::class, 'saveContract'])->name('events.partners.applications.contract')->middleware(['tenant', 'throttle:60,1']);
Route::post('/events/{id}/partners/applications/{applicationId}/payout', [PartnersStudioController::class, 'recordPayout'])->name('events.partners.applications.payout')->middleware(['tenant', 'throttle:60,1']);
Route::post('/events/{id}/partners/applications/{applicationId}/documents', [PartnersStudioController::class, 'addDocument'])->name('events.partners.applications.documents.store')->middleware(['tenant', 'throttle:30,1']);
Route::delete('/events/{id}/partners/applications/{applicationId}/documents/{index}', [PartnersStudioController::class, 'removeDocument'])->whereNumber('index')->name('events.partners.applications.documents.destroy')->middleware(['tenant', 'throttle:30,1']);
Route::get('/events/{id}/partners/applications/{applicationId}/documents/{index}/download', [PartnersStudioController::class, 'downloadDocument'])->whereNumber('index')->name('events.partners.applications.documents.download')->middleware('tenant');
Route::post('/events/{id}/partners/applications/{applicationId}/sponsor', [PartnersStudioController::class, 'sponsorFromApplication'])->name('events.partners.applications.sponsor')->middleware('tenant');
Route::post('/events/{id}/partners/packages', [PartnersStudioController::class, 'savePackage'])->name('events.partners.packages.store')->middleware('tenant');
Route::put('/events/{id}/partners/packages/{packageId}', [PartnersStudioController::class, 'savePackage'])->name('events.partners.packages.update')->middleware('tenant');
Route::delete('/events/{id}/partners/packages/{packageId}', [PartnersStudioController::class, 'deletePackage'])->name('events.partners.packages.destroy')->middleware('tenant');
Route::post('/events/{id}/partners/sponsors', [PartnersStudioController::class, 'saveSponsor'])->name('events.partners.sponsors.store')->middleware(['tenant', 'throttle:30,1']);
Route::put('/events/{id}/partners/sponsors/{sponsorId}', [PartnersStudioController::class, 'saveSponsor'])->name('events.partners.sponsors.update')->middleware(['tenant', 'throttle:30,1']);
Route::delete('/events/{id}/partners/sponsors/{sponsorId}', [PartnersStudioController::class, 'deleteSponsor'])->name('events.partners.sponsors.destroy')->middleware('tenant');
Route::get('/events/{id}/vendors/apply', [VendorApplicationController::class, 'create'])->name('vendors.apply');
Route::post('/events/{id}/vendors/apply', [VendorApplicationController::class, 'store'])->name('vendors.apply.store')->middleware('throttle:10,1');
Route::get('/vendor-applications', [VendorApplicationController::class, 'mine'])->name('vendors.mine');
Route::post('/vendor-applications/{applicationId}/withdraw', [VendorApplicationController::class, 'withdraw'])->name('vendors.withdraw');
Route::get('/events/{id}/venue-designer', [VenueDesignerController::class, 'show'])->name('events.venue-designer')->middleware('tenant');
Route::post('/events/{id}/venue-designer', [VenueDesignerController::class, 'save'])->name('events.venue-designer.save')->middleware(['tenant', 'throttle:30,1']);
Route::get('/events/{id}/schedule-studio', [ScheduleStudioController::class, 'show'])->name('events.schedule-studio')->middleware('tenant');
Route::post('/events/{id}/schedule-studio/activities', [ScheduleStudioController::class, 'saveActivity'])->name('events.schedule-studio.activities.store')->middleware(['tenant', 'throttle:60,1']);
Route::put('/events/{id}/schedule-studio/activities/{activityId}', [ScheduleStudioController::class, 'saveActivity'])->name('events.schedule-studio.activities.update')->middleware(['tenant', 'throttle:60,1']);
Route::delete('/events/{id}/schedule-studio/activities/{activityId}', [ScheduleStudioController::class, 'deleteActivity'])->name('events.schedule-studio.activities.destroy')->middleware('tenant');
Route::post('/events/{id}/schedule-studio/performers', [ScheduleStudioController::class, 'savePerformer'])->name('events.schedule-studio.performers.store')->middleware(['tenant', 'throttle:30,1']);
Route::put('/events/{id}/schedule-studio/performers/{performerId}', [ScheduleStudioController::class, 'savePerformer'])->name('events.schedule-studio.performers.update')->middleware(['tenant', 'throttle:30,1']);
Route::delete('/events/{id}/schedule-studio/performers/{performerId}', [ScheduleStudioController::class, 'deletePerformer'])->name('events.schedule-studio.performers.destroy')->middleware('tenant');
Route::post('/events/{id}/schedule-studio/stages', [ScheduleStudioController::class, 'saveStage'])->name('events.schedule-studio.stages.store')->middleware(['tenant', 'throttle:60,1']);
Route::put('/events/{id}/schedule-studio/stages/{stageId}', [ScheduleStudioController::class, 'saveStage'])->name('events.schedule-studio.stages.update')->middleware(['tenant', 'throttle:60,1']);
Route::delete('/events/{id}/schedule-studio/stages/{stageId}', [ScheduleStudioController::class, 'deleteStage'])->name('events.schedule-studio.stages.destroy')->middleware('tenant');
Route::get('/events/{id}/menu-studio', [MenuStudioController::class, 'show'])->name('events.menu-studio')->middleware('tenant');
Route::post('/events/{id}/menu-studio/items', [MenuStudioController::class, 'storeItem'])->name('events.menu-studio.items.store')->middleware(['tenant', 'throttle:60,1']);
Route::post('/events/{id}/menu-studio/packages', [MenuStudioController::class, 'storePackage'])->name('events.menu-studio.packages.store')->middleware(['tenant', 'throttle:60,1']);
Route::post('/events/{id}/menu-studio/order', [MenuStudioController::class, 'reorder'])->name('events.menu-studio.order')->middleware(['tenant', 'throttle:120,1']);
Route::put('/events/{id}/menu-studio/{itemId}', [MenuStudioController::class, 'update'])->name('events.menu-studio.update')->middleware(['tenant', 'throttle:60,1']);
Route::delete('/events/{id}/menu-studio/{itemId}', [MenuStudioController::class, 'destroy'])->name('events.menu-studio.destroy')->middleware('tenant');
// Venue address lookup through the configured mapping service
Route::post('/events/location-lookup', [EventLocationController::class, 'lookup'])->name('events.location-lookup')->middleware('account.type:event_host')->middleware('throttle:30,1');

// Event Menu Management (Event Owners)
Route::post('/events/{eventSlug}/menu', [MenuController::class, 'store'])->name('events.menu.store')->middleware(['tenant', 'throttle:30,1']);
Route::put('/events/{eventSlug}/menu/{itemId}', [MenuController::class, 'update'])->name('events.menu.update')->middleware('tenant');
Route::delete('/events/{eventSlug}/menu/{itemId}', [MenuController::class, 'destroy'])->name('events.menu.destroy')->middleware('tenant');

// Staff Claim Codes (Account Holder Self-Service)
Route::post('/staff-codes/generate', [StaffAssignmentController::class, 'generateClaimCode'])->name('staff-codes.generate')->middleware('throttle:10,1');
Route::post('/staff-codes/{id}/revoke', [StaffAssignmentController::class, 'revokeClaimCode'])->name('staff-codes.revoke');

// Staff Assignment Offers (Recipient Response)
Route::post('/staff-assignments/{id}/accept', [StaffAssignmentController::class, 'acceptAssignment'])->name('staff-assignments.accept');
Route::post('/staff-assignments/{id}/decline', [StaffAssignmentController::class, 'declineAssignment'])->name('staff-assignments.decline');

// Event Host Staff Management & Code Validation
Route::get('/host/events/{event}/staff', [StaffAssignmentController::class, 'showEventStaff'])->name('host.events.staff')->middleware('tenant');
Route::post('/host/events/{event}/staff/verify-code', [StaffAssignmentController::class, 'verifyClaimCode'])->name('host.events.staff.verify-code')->middleware(['tenant', 'throttle:20,1']);
Route::post('/host/events/{event}/staff/assign', [StaffAssignmentController::class, 'assignStaff'])->name('host.events.staff.assign')->middleware('tenant');
Route::post('/host/events/{event}/staff/{assignment}/revoke', [StaffAssignmentController::class, 'revokeAssignment'])->name('host.events.staff.revoke')->middleware('tenant');
