# Post-event NPS surveys and come-back codes

Decision record, 2026-12-09.

## Flow

1. **Survey sent.** `surveys:send-post-event` runs hourly (scheduled in `routes/console.php`). It picks up events that ended between 2 hours and 7 days ago. Each order with a settled status (paid, partially refunded, confirmed or completed) gets the `post_event_survey` message once.
   - The order is claimed first (`orders.survey_requested_at`), so overlapping runs can't ask twice.
   - Pending, cancelled and refunded orders are never asked.
2. **The link.** The message carries a **temporary signed URL** (`surveys.show`), valid for 21 days. The signature is the proof of purchase, so guests can answer without an account. The form posts to a freshly signed `surveys.store` URL.
3. **The answer.** One answer per order (unique `order_id`): a 0–10 score and an optional comment of up to 1,000 characters. A repeat post doesn't overwrite the first answer.
4. **The come-back code.** If the organizer has another published event coming up, answering issues a `DiscountCode` on that event with these settings:
   - Name: `BACK` plus 6 random characters.
   - Discount: `commerce.reengagement_discount_percent` (env `REENGAGEMENT_DISCOUNT_PERCENT`, default 10, capped at 50; 0 turns it off), applied to tickets.
   - Limits: one use in total and one per customer.
   - Valid until the next event starts.

   The code is always shown on the thank-you page. The `reengagement_offer` message about it is promotional, so it goes only to accounts that opted into **News and promotions**. Guests get no promotional messages.
5. **Host view.** The event's Reviews page has a private "Post-event survey" panel. It shows:
   - the NPS (% promoters, scores 9–10, minus % detractors, scores 0–6);
   - the promoter, passive and detractor counts;
   - how many buyers were asked;
   - the latest 20 comments.

   Survey answers are never shown publicly. Public reviews are separate.

## Why

- **NPS scale.** The 0–10 NPS question is the industry standard, and organizers can compare it across events.
- **Rewarding the answer.** The code thanks people for answering and brings them back to the same organizer, without needing a separate campaign tool.

## Tests

`tests/Feature/PostEventSurveyTest.php`.
