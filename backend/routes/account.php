<?php

use App\Http\Controllers\AccountDataExportController;
use App\Http\Controllers\AccountSecurityController;
use App\Http\Controllers\AccountSettingsController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\HostApplicationController;
use App\Http\Controllers\HostIdentityVerificationController;
use App\Http\Controllers\HostSettingsController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrganizerIntegrationsController;
use App\Http\Controllers\OrganizerTeamController;
use App\Http\Controllers\PasskeySettingsController;
use App\Http\Controllers\PolicyAcknowledgementController;
use App\Http\Controllers\ProfilePhotoController;
use App\Http\Controllers\RoleSwitchController;
use App\Http\Controllers\StripeConnectController;
use App\Http\Controllers\TwoFactorController;
use Illuminate\Support\Facades\Route;

/*
| Signed-in account: policy acknowledgements, host application, email verification, role switching and
| Settings (security, developers, linked sign-in methods). Registered inside web.php's auth + active group.
*/

// Updated and new policies to acknowledge (RequirePolicyAcknowledgement sends people here).
Route::get('/policies/acknowledge', [PolicyAcknowledgementController::class, 'show'])->name('policies.acknowledge');
Route::post('/policies/acknowledge', [PolicyAcknowledgementController::class, 'store'])->name('policies.acknowledge.store')->middleware('throttle:20,1');

// Authenticated Food Ordering & Checkout
Route::post('/events/{event}/order', [OrderController::class, 'store'])->name('orders.store')->middleware(['throttle:15,1', 'event.purchasable']);
Route::get('/orders/retrieve', [OrderController::class, 'retrieve'])->name('orders.retrieve')->middleware('throttle:30,1');

// Event Host Application & Approval Workflow
Route::get('/host/apply', [HostApplicationController::class, 'showApplyForm'])->name('host.apply');
Route::post('/host/apply', [HostApplicationController::class, 'submit'])->name('host.apply.submit')->middleware('throttle:5,1');
Route::post('/host/identity-verification', [HostIdentityVerificationController::class, 'store'])->name('host.verification.store')->middleware('throttle:identity-verification');

// Email verification
Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->name('verification.verify');
Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])->name('verification.send')->middleware('throttle:3,1');

// Context / Role switcher for dual-acting users
Route::post('/context/switch', [RoleSwitchController::class, 'switchContext'])->name('context.switch');

// Scoped Account Settings
Route::get('/settings', [AccountSettingsController::class, 'show'])->name('settings.show');
Route::post('/settings/profile', [AccountSettingsController::class, 'updateProfile'])->name('settings.profile');
Route::post('/settings/password', [AccountSecurityController::class, 'updatePassword'])->name('settings.password');
Route::post('/settings/currency', [AccountSettingsController::class, 'updateDisplayCurrency'])->name('settings.currency');
Route::post('/settings/notifications', [AccountSettingsController::class, 'updateNotifications'])->name('settings.notifications')->middleware('throttle:30,1');
Route::post('/settings/sessions/revoke-others', [AccountSecurityController::class, 'revokeOtherSessions'])->name('settings.sessions.revoke-others')->middleware('throttle:10,1');
Route::post('/settings/deactivate', [AccountSecurityController::class, 'deactivateAccount'])->name('settings.deactivate')->middleware('throttle:5,1');
Route::post('/settings/avatar', [ProfilePhotoController::class, 'uploadAvatar'])->name('settings.avatar.upload')->middleware('throttle:10,1');
Route::delete('/settings/avatar', [ProfilePhotoController::class, 'removeAvatar'])->name('settings.avatar.remove')->middleware('throttle:10,1');
Route::post('/settings/support', [AccountSettingsController::class, 'submitSupportRequest'])->name('settings.support')->middleware('throttle:10,1');
Route::get('/settings/export', [AccountDataExportController::class, 'exportAccountData'])->name('settings.export')->middleware('throttle:10,1');
Route::post('/settings/host/logo', [HostSettingsController::class, 'uploadOrganizerLogo'])->name('settings.host.logo.upload')->middleware('throttle:10,1');
Route::delete('/settings/host/logo', [HostSettingsController::class, 'removeOrganizerLogo'])->name('settings.host.logo.remove')->middleware('throttle:10,1');
Route::post('/settings/host/stripe/connect', [StripeConnectController::class, 'connectStripe'])->name('settings.host.stripe.connect')->middleware('throttle:10,1');
Route::get('/settings/host/stripe/return', [StripeConnectController::class, 'returnFromStripe'])->name('settings.host.stripe.return')->middleware('throttle:20,1');
Route::post('/settings/host/team', [OrganizerTeamController::class, 'store'])->name('settings.host.team.store')->middleware('throttle:20,1');
Route::patch('/settings/host/team/{member}', [OrganizerTeamController::class, 'update'])->name('settings.host.team.update')->middleware('throttle:30,1');
Route::delete('/settings/host/team/{member}', [OrganizerTeamController::class, 'destroy'])->name('settings.host.team.destroy')->middleware('throttle:20,1');
// Settings → Developers: organizer REST API keys and outbound webhooks (owners only).
Route::post('/settings/host/api-keys', [OrganizerIntegrationsController::class, 'storeKey'])->name('settings.host.api-keys.store')->middleware('throttle:10,1');
Route::delete('/settings/host/api-keys/{key}', [OrganizerIntegrationsController::class, 'revokeKey'])->name('settings.host.api-keys.revoke')->middleware('throttle:20,1');
Route::post('/settings/host/webhooks', [OrganizerIntegrationsController::class, 'storeWebhook'])->name('settings.host.webhooks.store')->middleware('throttle:10,1');
Route::delete('/settings/host/webhooks/{webhook}', [OrganizerIntegrationsController::class, 'destroyWebhook'])->name('settings.host.webhooks.destroy')->middleware('throttle:20,1');
Route::post('/settings/host/webhooks/{webhook}/ping', [OrganizerIntegrationsController::class, 'pingWebhook'])->name('settings.host.webhooks.ping')->middleware('throttle:10,1');
Route::post('/settings/host', [HostSettingsController::class, 'updateHostSettings'])->name('settings.host')->middleware('throttle:20,1');
// Authenticator-app two-factor enrollment (Settings -> Security).
Route::get('/settings/two-factor', [TwoFactorController::class, 'showSetup'])->name('two-factor.setup');
Route::post('/settings/two-factor', [TwoFactorController::class, 'confirmSetup'])->name('two-factor.confirm')->middleware('throttle:10,1');
Route::delete('/settings/two-factor', [TwoFactorController::class, 'disable'])->name('two-factor.disable')->middleware('throttle:10,1');
Route::post('/settings/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->name('two-factor.recovery-codes')->middleware('throttle:5,1');
// Linked sign-in methods (Settings -> Security).
Route::get('/settings/sign-in-methods/{provider}/link', [SocialAuthController::class, 'link'])->name('settings.social.link')->whereIn('provider', ['google', 'apple'])->middleware('throttle:10,1');
Route::delete('/settings/sign-in-methods/{provider}', [SocialAuthController::class, 'unlink'])->name('settings.social.unlink')->whereIn('provider', ['google', 'apple'])->middleware('throttle:10,1');
// WebAuthn Passkeys (Settings -> Security).
Route::post('/settings/passkeys/options', [PasskeySettingsController::class, 'options'])->name('settings.passkeys.options')->middleware('throttle:20,1');
Route::post('/settings/passkeys', [PasskeySettingsController::class, 'store'])->name('settings.passkeys.store')->middleware('throttle:10,1');
Route::delete('/settings/passkeys/{passkey}', [PasskeySettingsController::class, 'destroy'])->name('settings.passkeys.destroy')->middleware('throttle:10,1');
