# Printable name badges and the self check-in kiosk

Decision record, 2026-12-09.

## Name badges

**Where to print:** Host → event → Attendees → **Print name badges** (`host.events.badges`). This opens a printable HTML sheet:
- one 3.5 × 2.25 in badge per ticket on a paid, partially refunded, confirmed or completed order;
- two badges across each row;
- up to 500 badges per sheet.

The organizer prints the sheet from the browser, or saves it as a PDF the same way. No new PDF code was needed.

**What a badge shows:**
- the event title;
- the name (the ticket holder's, otherwise the name on the order);
- the ticket type;
- a QR code.

**The badge QR is not the admission token.** It encodes a **signed** link (`badges.verify`). That link opens a card saying the badge is genuine, with the name and ticket type, and it states that the badge does not admit anyone. So a photo of a badge can never get someone through the gate, and nobody can make up a badge link without the app key.

## Self check-in kiosk

**Where to open it:** Staff terminal → **Self check-in kiosk** (`worker.kiosk`). It needs the same `scan_qr_tickets` staff permission as the gate.

**How it works:**
- The page runs full screen and keeps the cursor in the scan field, so a USB or Bluetooth barcode scanner ("keyboard wedge") or a typed code goes straight in.
- It sends each code to the **existing gate endpoint `worker.scan`**. That reuses every admission rule: idempotent scan ids, promotional-QR rejection, the supervisor-only rule for typed codes, revoked and resale-listed tickets, and the audit log. The kiosk never checks anyone in itself.
- On success it greets the guest by first name and opens their badge (`worker.kiosk.badge`) with auto-print.
- The badge page loads only after the order, or one of its tickets, has actually been checked in.
- The screen resets after 8 seconds.
- The script is plain JavaScript and carries the page's CSP nonce.

## Tests

`tests/Feature/NameBadgesAndKioskTest.php`.
