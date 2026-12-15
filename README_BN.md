# Payment Gateway Backend 4.9.4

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

Run `php -l` on all PHP files and every `*_test.php` file. The GitHub workflow runs the current PHP regression suite, Admin preview/QR validation, webhook retention, JSON validation, Android manifest checks, Android diagnostic regression and Android/PHP parser contract checks before building the image. The current package contains 20 PHP regression tests. Android source has been statically checked; an APK build still requires the Android SDK/Sketchware build environment.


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


## v4.9.4 updates

- Public hosted checkout only removes the global anti-frame header and uses a strict per-page HTTPS domain allowlist; Admin and Admin Preview remain unframeable.
- Admin preview no longer shows fake invoice, user, order amount or placeholder order data.
- Customer checkout shows the real order ID at the top and the real amount in the payment amount box.
- QR-only instructions remain hidden unless Bangla QR is the selected account.

## v4.9.2 additions
- Admin Live Preview no longer displays synthetic invoice/customer/user/payment-reference or a fake amount; the order-summary panel is hidden in design preview only.
- Fixed duplicate BDT currency symbol in customer checkout; money() already returns the ৳ symbol.
- Documented PBV legacy GET verification separately from PBM Hosted Checkout creation and warned against putting secret keys in URL paths/query strings.

## v4.9.1 additions
- Admin-only Secure Live Preview per Checkout Page. Preview uses the production checkout renderer with the selected page branding, methods, receiving accounts and instructions. It does not fabricate invoice, user, customer, amount or payment-reference data, and it never creates Firebase payment sessions or sends Verify/Cancel requests.
- Android displays backend sender allowlist verification and PHP parser outcome. PHP is the canonical trust/parser decision; Android forwards potential provider payment SMS candidates when its local strict pattern does not parse them.
- Android integration helper opens only same-gateway HTTPS `/pay` URLs in external browser.
- Checkout primary labels and status messages have Bangla text; polling interval is bounded and derived from the page's timing configuration.
- Bangla QR remains disabled by default until real provider SMS samples and live collector validation are supplied.


## Admin-only Live Preview

Admin → Payment Links / Checkout Pages → **Live Preview · Secure** opens the selected page using the actual Checkout HTML renderer and the saved brand, logo, payment methods, receiving accounts and instructions. It displays the saved checkout design without synthetic invoice/customer/user/payment-reference or a fake amount; Verify/Cancel remain disabled and no payment session is created or mutated. It is available only inside the authenticated Admin session and sends noindex/no-store headers.

## Sender trust and Android external Checkout

Android forwards supported payment-like SMS candidates when its local parser cannot safely classify them; PHP remains the authoritative parser and exact sender-allowlist verifier. The app stores and displays the latest `sender_verified` / `sender_trust_result`. The Collector app also includes a hosted-checkout URL input and opens only an HTTPS `/pay?trackingNumber=...` URL on the configured gateway host in the external browser. Existing SMS collection, permissions, notifications, boot recovery and update controls are retained.

## Bangla QR safety gate

Static Bangla QR is disabled unless its HTTPS QR image is configured and an Admin validates a real incoming QR-payment SMS sample from each of bKash, Nagad and Rocket against that Checkout Page exact SMS sender allowlist. Validation stores only a SHA-256 sample hash and parsed result, not the raw sample text. This gate is not proof of live provider/acquirer integration; provider-issued QR and actual receiving SMS must be tested before enabling QR in production.

## Retention and webhook delivery

The cleanup process removes old terminal checkout sessions and delivered/failed webhook outbox records according to the configured retention window. Pending/sending webhook retries and canonical merchant payment history are preserved. Merchant confirmation should rely on PBM-authenticated status or the signed HMAC webhook, not a browser return.

## API key security (v4.9.4)
PBV legacy GET verification uses the PBV key in the X-API-Key request header. PBM Hosted Checkout uses a separate Merchant key in the same header for POST /api/geteway/create-payment. Never put either secret key in a URL path/query, browser code or Android APK.


Checkout website iframe-এ embed করতে চাইলে Admin → Checkout Pages → Allowed website domains-এ exact HTTPS domain যোগ করুন। Telegram/App/সাধারণ website button-এ returned payment_url সরাসরি ব্যবহার করলে iframe allowlist প্রয়োজন নেই।
