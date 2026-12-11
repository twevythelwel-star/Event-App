<?php

use App\Http\Controllers\Api\RewardsController;
use App\Http\Controllers\AttendeeDashboardController;
use App\Http\Controllers\HostDashboardController;
use App\Http\Controllers\OrganizerFollowController;
use App\Http\Controllers\SavedEventsController;
use Illuminate\Support\Facades\Route;

/*
| Attendee dashboard, saved events and loyalty rewards (with host reward campaigns).
| Registered inside web.php's auth + active group.
*/

// 1. Attendee Dashboard & Orders Wallet
Route::get('/attendee/dashboard', [AttendeeDashboardController::class, 'index'])->name('attendee.dashboard');
Route::post('/attendee/orders/{orderId}/cancellation-requests', [AttendeeDashboardController::class, 'requestCancellation'])->name('attendee.cancellations.store')->middleware('throttle:10,1');
Route::post('/attendee/retrieve-ticket', [AttendeeDashboardController::class, 'retrieveTicket'])->name('attendee.retrieve-ticket')->middleware('throttle:15,1');

// Saved events (attendee bookmarks)
Route::get('/saved', [SavedEventsController::class, 'index'])->name('saved.index');
Route::post('/events/{event}/save', [SavedEventsController::class, 'toggle'])->name('events.save.toggle')->middleware('throttle:60,1');
Route::post('/organizers/{organizer}/follow', [OrganizerFollowController::class, 'toggle'])->name('organizers.follow.toggle')->middleware('throttle:30,1');

// Loyalty rewards (attendee wallet) and host reward campaigns
Route::get('/rewards', [AttendeeDashboardController::class, 'rewards'])->name('attendee.rewards');
Route::post('/rewards/redeem/{rewardId}', [RewardsController::class, 'redeem'])->name('attendee.rewards.redeem')->middleware('throttle:20,1');
Route::get('/host/reward-campaigns', [HostDashboardController::class, 'rewardCampaigns'])->name('host.reward-campaigns')->middleware('account.type:event_host');
Route::post('/host/reward-campaigns', [RewardsController::class, 'storeCampaign'])->name('host.reward-campaigns.store')->middleware('account.type:event_host')->middleware('throttle:30,1');
Route::patch('/host/reward-campaigns/{campaignId}', [RewardsController::class, 'updateCampaign'])->name('host.reward-campaigns.update')->middleware('throttle:60,1');
