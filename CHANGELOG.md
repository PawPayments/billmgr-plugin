# Changelog

The section of each version is the text of its GitHub Release.

## 2.2.0 — 2026-12-18

- A permanent-address deposit notification is acknowledged only once the key of one of the PawPayments payment methods verifies its signature: 401 for a wrong signature, 503 while no method has a key. It was acknowledged with 200 before any check.
- A signed top-up notification whose body is not JSON is answered 400; it was a fatal error.
- Bundled PHP SDK 2.2.0.

## 2.1.2 — 2026-12-14

- The payment page opens only for the signed-in client the payment belongs to.
- New "Callback host" setting for payment notifications; by default the project's billing URL is used.
- An empty "Invoice TTL" now means 3600 seconds; before, it made every payment fail.
- A credited, cancelled or refunded payment can no longer be opened for payment again.

## 2.1.1 — 2026-10-11

- Payments that BILLmanager 6 leaves in "Initiated" are credited.
- Each PawPayments payment method uses its own API key, and a payment is marked paid only for its amount and currency.
- Balance top-ups go through Payments → Add funds; the separate top-up page is removed.

## 2.0.3 — 2026-08-28

- An underpaid invoice stays open, so the client can pay the rest.

## 2.0.1 — 2026-06-02

- Bundled PHP SDK 2.0.1.

## 2.0.0-p1 — 2026-05-21

- Bundled PHP SDK 2.0.0-p1.

## 2.0.0 — 2026-05-18

- First release: checkout on the PawPayments payment page, payment notifications, balance top-ups.
