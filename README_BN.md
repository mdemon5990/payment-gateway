# Payment Gateway Backend 4.9.1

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

Create multiple Checkout Pages in Admin → Checkout Pages. Each page has its own slug, brand, logo, allowed domains, bKash/Nagad/Rocket methods, Personal/Agent receiving numbers, collector SIM details, sender allowlist and instructions. Assign one PBM key to one or more pages from Admin → API & Keys. Each create-payment request selects its page using the `checkout_page` slug; a multi-page key without a selector is rejected. Pages can be disabled or edited independently. New sessions use the latest settings; existing sessions retain their original snapshot until expiry.

## Merchant API

- `POST /api/geteway/create-payment`
- `GET /api/geteway/transaction-history?checkout_page=...&limit=50`
- `POST /api/geteway/verify-payment`
- `GET /api/geteway/status?pp_id=...`
- `POST /api/geteway/transaction-status` (v1 invoice lookup)
- `POST /api/geteway/v2/transaction-status` (v2 TxnID lookup)
- `POST /api/geteway/cancel-payment`
- `POST /api/geteway/refund-payment` (manual refund request)
- `GET /pay?trackingNumber={trackingNumber}` (one random tracking token per invoice/session; same URL handles internal status/verify/cancel actions)

The merchant system redirects to the returned `payment_url` (the `checkout_url` alias has the same value for backwards compatibility). Payment completion is confirmed from the existing Firebase SMS transaction match; browser return alone is not proof of payment. Webhooks use HMAC SHA-256 signatures and a retryable Firebase outbox.

## Supported Payment Methods

Only methods enabled in the assigned page are shown: bKash, Nagad, Rocket Personal/Agent and optional static Bangla QR. Card acquiring, EMI and automatic MFS payout are not part of this release. Refund requests are recorded for Admin processing.

## Tests

Run `php -l` on all runtime/test PHP files, then run the included SMS parser, rate limit, Admin security/session, Geteway, TxnID claim, checkout number, checkout profile platform regression tests and `geteway_transaction_history_test.php`.


## Developer tools

`Geteway_Postman_Collection.json` Postman-এ Import করে health, create, verify, status v1/v2, cancel, refund ও checkout route পরীক্ষা করুন। বাস্তব PBM key শুধু Postman local/current variable-এ রাখুন; collection export করে secret প্রকাশ করবেন না.


## Customer status on the single Payment URL

The customer checkout polls `GET /pay?trackingNumber={trackingNumber}` with `X-PB-Checkout-Action: status` and submits TxnID to `POST /pay?trackingNumber={trackingNumber}` with `X-PB-Checkout-Action: verify`. These are internal actions on the same exact Payment URL that opened the page. They expose only customer-safe session details; merchants must use PBM-authenticated status or the signed `payment.paid` webhook before fulfilling an order. The old `/api/checkout/public-status` remains only for backward compatibility.

## Read-only API dry run

`POST /api/geteway/test-request` requires the same active PBM key as Create Payment. It validates sample fields and the explicitly selected, assigned checkout page but never creates a checkout session or writes a payment record. Use it before enabling real payment creation. See `AI_CHECKOUT_INTEGRATION_CONTEXT.md` for exact examples.

## Multi-site Merchant API Key

একটি PBM Merchant API key একাধিক Checkout Page-এ assign করা যায়। প্রতিটি create/test request এবং invoice status v1 lookup-এ `checkout_page` slug পাঠাতে হবে, যদি key-তে একাধিক page assigned থাকে। প্রতিটি page-এর configuration এবং modern page-assigned key-এর order idempotency index আলাদা থাকে।


## Merchant user identity and payment flow

Gateway merchant website-এর logged-in account নিজে শনাক্ত করতে পারে না। Merchant backend নিজের session/database থেকে authenticated `user_id` নেবে এবং server-validated amount/order পাঠাবে। `user_id` বাধ্যতামূলক; এটি `order_id` থেকে তৈরি হয় না।

এই project-এ bKash/Nagad/Rocket provider API বা provider payment-initiation integration নেই। Customer Checkout-এ receiving number দেখে নিজে transfer করে TxnID পাঠায়। Android SMS collector-এর incoming-credit SMS থেকে backend raw SMS parse করে exact amount, method, TxnID ও credit direction মিলিয়ে Firebase-এ status `paid` করে। Browser return বা customer input একা Paid proof নয়।

Merchant history: `GET /api/geteway/transaction-history?checkout_page=your-page&limit=50` (PBM key; cursor pagination via `before`).

## Single customer Payment URL

`POST /api/geteway/create-payment` returns one full, unique `payment_url` (`/pay?trackingNumber={trackingNumber}`). Use this exact link in Telegram Inline Keyboard, website or app. GET opens the page. The checkout page polls status and submits TxnID verification through the same URL path using `X-PB-Checkout-Action`; no separate customer verification URL is required. A static page URL without a payment token cannot represent an individual order or amount.

### v4.9.1 Checkout notes
- একই unique `payment_url` Website redirect, Telegram URL button এবং Android `Intent.ACTION_VIEW` দিয়ে default browser-এ খুলুন; client-এ আলাদা checkout form বা PBM key রাখবেন না।
- Admin-এর প্রতিটি Checkout Page-এ আলাদা logo, Support contact, provider/account number, holder name, instruction, sender allowlist এবং timing সেট করা যায়। Existing payment session পুরোনো settings snapshot রাখে; নতুন settings নতুন link-এ প্রযোজ্য।
- Static Bangla QR default disabled। Enable করতে allowlisted sender ID এবং actual incoming receipt SMS parser test লাগবে। এই release-এ কোনো live provider sample দিয়ে production QR compatibility নিশ্চিত করা হয়নি।
- Standard customer phone/email fields API থেকে discard হয়; merchant support contact আলাদা। Custom metadata-তে customer contact data দেবেন না।
