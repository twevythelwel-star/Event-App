<?php

use App\Http\Controllers\AppleWalletController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\EventReviewController;
use App\Http\Controllers\EventSurveyController;
use App\Http\Controllers\GoogleWalletController;
use App\Http\Controllers\GuestCheckoutController;
use App\Http\Controllers\GuestOrderController;
use App\Http\Controllers\MarketingUnsubscribeController;
use App\Http\Controllers\OnlineEventAccessController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\QuickOrderController;
use App\Http\Controllers\RefundRequestController;
use App\Http\Controllers\RestaurantReviewController;
use App\Http\Controllers\TicketCalendarController;
use App\Http\Controllers\TicketCollectionController;
use App\Http\Controllers\TicketResaleController;
use App\Http\Controllers\TicketTransferController;
use App\Http\Controllers\WalletController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
| Customer ordering flow (Blade): tickets → food → checkout → digital ticket.
| Signed-in, active accounts only; the controller checks event state and order ownership.
*/
// Guest checkout: no account needed; a private hashed-token tracking link replaces "My tickets".
// Every purchase route refuses an event that is cancelled or over (event.purchasable, decision 0014).
Route::prefix('events/{event}/order/guest')->name('guest.checkout.')->middleware('event.purchasable')->group(function () {
    Route::get('/', [GuestCheckoutController::class, 'show'])->name('show')->middleware('throttle:60,1');
    Route::post('/', [GuestCheckoutController::class, 'save'])->name('save')->middleware('throttle:30,1');
    Route::get('/review', [GuestCheckoutController::class, 'review'])->name('review')->middleware('throttle:60,1');
    Route::post('/review/code', [GuestCheckoutController::class, 'applyCode'])->name('code.apply')->middleware('throttle:20,1');
    Route::delete('/review/code', [GuestCheckoutController::class, 'removeCode'])->name('code.remove')->middleware('throttle:20,1')->withoutMiddleware('event.purchasable');
    Route::post('/place', [GuestCheckoutController::class, 'place'])->name('place')->middleware('throttle:30,1');
});

// Post-event NPS survey: the signed link in the survey message is the proof of purchase, so guests can answer too.
Route::get('/surveys/{order}', [EventSurveyController::class, 'show'])->name('surveys.show')->middleware(['signed', 'throttle:60,1']);
Route::post('/surveys/{order}', [EventSurveyController::class, 'store'])->name('surveys.store')->middleware(['signed', 'throttle:10,1']);

// Signed unsubscribe links work without an account session; GET confirms, POST changes the preference.
Route::get('/notifications/unsubscribe/{user}', [MarketingUnsubscribeController::class, 'confirm'])
    ->name('notifications.unsubscribe.confirm')->middleware(['signed', 'throttle:30,1']);
Route::post('/notifications/unsubscribe/{user}', [MarketingUnsubscribeController::class, 'unsubscribe'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('notifications.unsubscribe')->middleware(['signed', 'throttle:10,1']);

Route::prefix('guest/orders/{order}/{token}')->name('guest.orders.')->group(function () {
    Route::get('/', [GuestOrderController::class, 'show'])->name('show')->middleware('throttle:60,1');
    Route::get('/ticket', [GuestOrderController::class, 'ticket'])->name('ticket')->middleware('throttle:60,1');
    Route::get('/invoice', [GuestOrderController::class, 'invoice'])->name('invoice')->middleware('throttle:60,1');
    Route::get('/print-passes', [GuestOrderController::class, 'printPasses'])->name('print-passes')->middleware('throttle:60,1');
    Route::get('/stream', [GuestOrderController::class, 'statusStream'])->name('stream')->middleware('throttle:120,1');
    Route::get('/join', [OnlineEventAccessController::class, 'guest'])->name('join')->middleware('throttle:30,1');
    Route::post('/cancel', [GuestOrderController::class, 'cancel'])->name('cancel')->middleware('throttle:10,1');
    Route::post('/payment-reference', [GuestOrderController::class, 'submitReference'])->name('payment-reference')->middleware('throttle:10,1');
    // Guest refund requests: token-gated like every other guest order action.
    Route::get('/refund-request', [GuestOrderController::class, 'refundRequest'])->name('refund-request')->middleware('throttle:30,1');
    Route::post('/refund-request', [GuestOrderController::class, 'storeRefundRequest'])->name('refund-request.store')->middleware('throttle:10,1');
    // Guest card payment via Stripe PaymentIntent (token-gated; Stripe confirms, never the browser alone).
    Route::get('/pay/card', [GuestOrderController::class, 'payCard'])->name('pay')->middleware('throttle:30,1');
    Route::get('/payment-status', [GuestOrderController::class, 'paymentStatus'])->name('payment-status')->middleware('throttle:120,1');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::prefix('events/{event}/order')->name('checkout.')->middleware('event.purchasable')->group(function () {
        Route::get('/tickets', [CheckoutController::class, 'tickets'])->name('tickets');
        Route::post('/tickets', [CheckoutController::class, 'saveTickets'])->name('tickets.save')->middleware('throttle:60,1');
        Route::get('/food', [CheckoutController::class, 'food'])->name('food');
        Route::post('/food', [CheckoutController::class, 'saveFood'])->name('food.save')->middleware('throttle:60,1');
        Route::get('/checkout', [CheckoutController::class, 'review'])->name('review');
        Route::post('/checkout/code', [CheckoutController::class, 'applyCode'])->name('code.apply')->middleware('throttle:20,1');
        Route::delete('/checkout/code', [CheckoutController::class, 'removeCode'])->name('code.remove')->withoutMiddleware('event.purchasable');
        Route::post('/waitlist', [CheckoutController::class, 'joinWaitlist'])->name('waitlist.join')->middleware('throttle:20,1');
        Route::delete('/waitlist/{entryId}', [CheckoutController::class, 'leaveWaitlist'])->name('waitlist.leave')->withoutMiddleware('event.purchasable');
        Route::post('/checkout', [CheckoutController::class, 'place'])->name('place')->middleware('throttle:30,1');
    });

    // Restaurant reviews: one per signed-in customer per restaurant; paid orders verify the purchase.
    Route::post('/organizers/{slug}/review', [RestaurantReviewController::class, 'store'])->name('organizers.review.store')->middleware('throttle:20,1');

    // Post-purchase event reviews: one per customer per event, editable/removable by its author.
    Route::post('/events/{event}/review', [EventReviewController::class, 'store'])->name('events.review.store')->middleware('throttle:20,1');
    Route::delete('/events/{event}/review', [EventReviewController::class, 'destroy'])->name('events.review.destroy')->middleware('throttle:20,1');

    Route::get('/my-tickets', [TicketCollectionController::class, 'index'])->name('tickets.collection');
    // Universal Wallet: tickets, food orders, receipts, rewards, waitlist and past events in one place.
    Route::get('/wallet', [WalletController::class, 'index'])->name('wallet.index');
    // Lock-screen Web Push opt-in for this browser (Food ready, gate admission, ticket changes).
    Route::post('/push/subscriptions', [PushSubscriptionController::class, 'store'])->name('push.subscribe')->middleware('throttle:20,1');
    Route::delete('/push/subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push.unsubscribe')->middleware('throttle:20,1');
    // 1-tap mid-event food ordering (Apple Pay / Google Pay via Stripe), for ticket holders; table cards link here.
    Route::get('/events/{event}/quick-order', [QuickOrderController::class, 'show'])->name('events.quick-order')->middleware(['throttle:60,1', 'event.purchasable']);
    Route::post('/events/{event}/quick-order/quote', [QuickOrderController::class, 'quote'])->name('events.quick-order.quote')->middleware(['throttle:60,1', 'event.purchasable']);
    Route::post('/events/{event}/quick-order', [QuickOrderController::class, 'place'])->name('events.quick-order.place')->middleware(['throttle:10,1', 'event.purchasable']);
    // Official face-value resale to the event's waitlist (seller side).
    Route::post('/resale/tickets/{ticket}', [TicketResaleController::class, 'store'])->name('resale.store')->middleware('throttle:10,1');
    Route::delete('/resale/listings/{listing}', [TicketResaleController::class, 'destroy'])->name('resale.destroy')->middleware('throttle:20,1');
    Route::get('/calendar/my-events.ics', [CalendarFeedController::class, 'mine'])->name('calendar.mine')->middleware('throttle:30,1');
    Route::get('/tickets/{order}', [CheckoutController::class, 'ticket'])->name('tickets.show');
    Route::get('/tickets/{order}/invoice', [CheckoutController::class, 'invoice'])->name('tickets.invoice');
    Route::get('/tickets/{order}/print-passes', [CheckoutController::class, 'printPasses'])->name('tickets.print-passes');
    // Protected online/hybrid access: re-checks the ticket on every click, then redirects to the stream.
    Route::get('/tickets/{order}/stream', [CheckoutController::class, 'statusStream'])->name('tickets.stream')->middleware('throttle:120,1');
    Route::get('/tickets/{order}/join', [OnlineEventAccessController::class, 'member'])->name('tickets.join')->middleware('throttle:30,1');
    // Card payment (Stripe PaymentIntent) and its poll endpoint; wallet passes next.
    Route::get('/tickets/{order}/pay/card', [CheckoutController::class, 'payCard'])->name('tickets.pay-card');
    Route::get('/tickets/{order}/payment-status', [CheckoutController::class, 'paymentStatus'])->name('tickets.payment-status')->middleware('throttle:120,1');
    Route::get('/tickets/{order}/wallet.pkpass', [AppleWalletController::class, 'download'])->name('tickets.wallet')->middleware('throttle:20,1');
    Route::get('/tickets/{order}/wallet/google', [GoogleWalletController::class, 'saveUrl'])->name('tickets.wallet.google')->middleware('throttle:20,1');
    Route::get('/tickets/{order}/calendar.ics', [TicketCalendarController::class, 'show'])->name('tickets.calendar')->middleware('throttle:30,1');
    // Customer refund requests: request form, status list, withdraw.
    Route::get('/tickets/{order}/refund-request', [RefundRequestController::class, 'create'])->name('tickets.refund-request');
    Route::post('/tickets/{order}/refund-request', [RefundRequestController::class, 'store'])->name('tickets.refund-request.store')->middleware('throttle:10,1');
    Route::get('/refund-requests', [RefundRequestController::class, 'index'])->name('refund-requests.index');
    Route::post('/refund-requests/{refundRequest}/cancel', [RefundRequestController::class, 'cancel'])->name('refund-requests.cancel')->middleware('throttle:10,1');
    Route::post('/tickets/{order}/reissue', [CheckoutController::class, 'reissueTicket'])->name('tickets.reissue')->middleware('throttle:10,1');
    Route::post('/tickets/{order}/revoke', [CheckoutController::class, 'revokeTicket'])->name('tickets.revoke')->middleware('throttle:10,1');
    Route::post('/tickets/{order}/transfer', [TicketTransferController::class, 'start'])->name('tickets.transfer.start')->middleware('throttle:10,1');
    Route::post('/ticket-transfers/{transferId}/cancel', [TicketTransferController::class, 'cancel'])->name('tickets.transfer.cancel');
    Route::get('/ticket-transfers/accept/{token}', [TicketTransferController::class, 'show'])->name('tickets.transfer.accept');
    Route::post('/ticket-transfers/accept/{token}', [TicketTransferController::class, 'accept'])->name('tickets.transfer.confirm')->middleware('throttle:10,1');
    Route::post('/tickets/{order}/payment-reference', [CheckoutController::class, 'submitReference'])
        ->name('tickets.payment-reference')->middleware('throttle:10,1');
    Route::post('/tickets/{order}/modify', [CheckoutController::class, 'modifyOrder'])
        ->name('tickets.modify')->middleware(['throttle:20,1', 'event.purchasable']);
});
