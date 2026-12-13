# Payment Gateway Backend 4.8.3

PHP 8.3 + Apache + Firebase Realtime Database backend for the Android bKash/Nagad/Rocket SMS collector, PBV verification, multi-merchant hosted checkout pages, first-party Geteway APIs and signed merchant webhooks.

## Runtime Files

- `index.php`: API router, Admin panel, checkout-page management, key management and monitoring.
- `checkout.php`: hosted checkout rendering, per-page settings snapshots, merchant order idempotency and SMS/TxnID verification.
- `geteway.php`: first-party `/api/geteway/*` merchant API.
- `merchant_webhooks.php`: signed webhook delivery and retry outbox.
- `transaction_claim.php`: atomic TxnID claim and duplicate protection.
- `rate_limit.php`: per-key token-bucket rate limiting.
- `Firebase_LOCKED_RULES.json`: database query indexes and locked access rules.

## Multi-Website Checkout

Create multiple Checkout Pages in Admin → Checkout Pages. Each page has its own slug, brand, logo, allowed domains, bKash/Nagad/Rocket methods, Personal/Agent receiving numbers, collector SIM details, sender allowlist and instructions. Bind one PBM key per website/page from Admin → API & Keys. Pages can be disabled or edited independently. New sessions use the latest settings; existing sessions retain their original snapshot until expiry.

## Merchant API

- `POST /api/geteway/create-payment`
- `POST /api/geteway/verify-payment`
- `GET /api/geteway/status?pp_id=...`
- `POST /api/geteway/transaction-status` (v1 invoice lookup)
- `POST /api/geteway/v2/transaction-status` (v2 TxnID lookup)
- `POST /api/geteway/cancel-payment`
- `POST /api/geteway/refund-payment` (manual refund request)
- `GET /api/geteway/checkout/redirect?pp_id=...`
- `GET /checkout/{slug}/{pp_id}`

The merchant system redirects to `checkout_url`. Payment completion is confirmed from the existing Firebase SMS transaction match; browser return alone is not proof of payment. Webhooks use HMAC SHA-256 signatures and a retryable Firebase outbox.

## Supported Payment Methods

Only methods enabled in the assigned page are shown: bKash, Nagad, Rocket Personal/Agent and optional static Bangla QR. Card acquiring, EMI and automatic MFS payout are not part of this release. Refund requests are recorded for Admin processing.

## Tests

Run `php -l` on all runtime/test PHP files, then run the included SMS parser, rate limit, Admin security/session, Geteway, TxnID claim, checkout number, checkout profile and platform regression tests.


## Developer tools

`Geteway_Postman_Collection.json` Postman-এ Import করে health, create, verify, status v1/v2, cancel, refund ও checkout route পরীক্ষা করুন। বাস্তব PBM key শুধু Postman local/current variable-এ রাখুন; collection export করে secret প্রকাশ করবেন না.


## Customer-safe checkout status

`GET /api/checkout/public-status?session_id=64_HEX_TOKEN` returns only a limited session status, amount, currency, expiry and (only after `paid`) verified method/TxnID. It is rate-limited per session and IP. This endpoint is for the checkout UI only. A merchant must use a PBM-authenticated status endpoint or verify the signed `payment.paid` webhook before fulfilling an order.

## Read-only API dry run

`POST /api/geteway/test-request` requires the same active PBM key as Create Payment. It validates sample fields and assigned checkout page settings but never creates a checkout session or writes a payment record. Use it before enabling real payment creation. See `AI_CHECKOUT_INTEGRATION_CONTEXT.md` for exact examples.
