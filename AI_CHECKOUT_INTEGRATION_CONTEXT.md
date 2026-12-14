# AI / Developer Integration Context — Payment Gateway 4.8.8

Base URL: `https://payment-gateway.go.altare.global`
Backend: PHP 8.3 + Apache, Firebase Realtime Database. Currency: BDT. Payment methods: incoming bKash, Nagad, Rocket SMS transaction matching and optional static Bangla QR. This is not a bank-card acquiring gateway and does not send automatic MFS payouts.

## Provider integration boundary

Gateway does not call any bKash/Nagad/Rocket provider API because provider API credentials/integration are not part of this project. The Gateway creates its own payment session, shows the merchant's configured receiving account, and verifies a customer-entered TxnID only after the Android SMS collector submits an incoming-credit SMS. The backend parses the raw SMS and matches exact method, amount, TxnID and credit direction. Only a matched server-side record can set `paid` and trigger the signed merchant webhook. No success is inferred from the browser, customer form, QR display or return URL.

## Important workflow

1. Admin creates one numbered Checkout Page per website, brand or product.
2. Configure that page's logo URL, brand name, Personal/Agent receiving account numbers, optional collector SIM numbers, SMS sender IDs, instructions and QR image.
3. Create one Merchant API key in Admin → API & Keys and assign multiple Checkout Pages to that same key. Each page has its own settings; a request selects one assigned page with `checkout_page` (the page slug).
4. The merchant's backend authenticates the user, validates the requested Add Money amount, creates a pending local order, and calls `POST /api/geteway/test-request` first with `checkout_page`. This endpoint checks the request and selected assigned page without creating a payment session or payment index.
5. When the dry-run passes, the merchant backend calls `POST /api/geteway/create-payment`, stores `pp_id` and `order_id`, and redirects the customer to `payment_url`.
6. Customer selects a payment method and then Personal or Agent, sends the exact amount, and enters the receipt TxnID. For QR, the customer also chooses the MFS app used.
7. Android SMS collectors submit incoming SMS records. The gateway matches exact amount, TxnID, method and incoming-credit direction, then atomically consumes a TxnID at most once. The checkout session becomes `paid` only after successful server-side verification.
8. The merchant marks its own order paid only after a valid `payment.paid` HMAC webhook or an authenticated server-to-server status response showing `completed`/`paid`. A browser return URL or customer-facing public status is not merchant settlement proof.

## Authentication

Use either `X-API-Key: PBM_...` or `Authorization: Bearer PBM_...`. Store PBM keys and webhook secrets in server-side environment variables. Never expose them in frontend JavaScript, HTML, APKs, query strings, logs or public repositories.

## Endpoints

| Method | Endpoint | Auth | Effect |
|---|---|---|---|
| POST | `/api/geteway/test-request` | PBM | Read-only dry-run validation; creates no payment session (normal API rate-limit counters may update) |
| POST | `/api/geteway/create-payment` | PBM | Creates session and payment index |
| POST | `/api/geteway/verify-payment` | PBM | Returns the current result for `pp_id`; does not submit a customer TxnID |
| GET | `/api/geteway/status?pp_id=...` | PBM | Authenticated status lookup |
| GET | `/api/geteway/transaction-history?checkout_page=...&limit=50` | PBM | Page-scoped merchant transaction history; paginate with `before` cursor |
| POST | `/api/geteway/transaction-status` | PBM | v1 status by `invoice_number` or `order_id`; include `checkout_page` when key is assigned to multiple pages |
| POST | `/api/geteway/v2/transaction-status` | PBM | v2 status by verified `trxId` / `trx_id` |
| POST | `/api/geteway/cancel-payment` | PBM | Cancels an open session |
| POST | `/api/geteway/refund-payment` | PBM | Records a full refund request for Admin; no automatic payout |
| GET | `/pay/{pp_id}` | 256-bit `pp_id` bearer token | The single customer Payment URL; opens hosted checkout |
| GET | `/pay/{pp_id}` + `X-PB-Checkout-Action: status` | Same URL token | Customer-safe status polling |
| POST | `/pay/{pp_id}` + `X-PB-Checkout-Action: verify` | Same URL token | Submit account ID and TxnID for verification |
| POST | `/pay/{pp_id}` + `X-PB-Checkout-Action: cancel` | Same URL token | Cancel an open session |
| POST | `/api/checkout/verify` | Legacy compatibility only; new customer checkout uses `POST /pay/{pp_id}` with `X-PB-Checkout-Action: verify` |
| GET | `/api/checkout/public-status?session_id=...` | Legacy compatibility only; new customer checkout uses `GET /pay/{pp_id}` with `X-PB-Checkout-Action: status` |
| GET | `/healthz` | Public | Liveness/version check |
| GET | `/api/health` | Public | Firebase/config readiness |

## Dry-run request example

`POST /api/geteway/test-request`

```json
{
  "checkout_page": "main-store",
  "order_id": "ORDER-TEST-001",
  "user_id": "USER-1001",
  "amount": 125.00,
  "currency": "BDT",
  "full_name": "Test Customer",
  "mobile_number": "01712345678",
  "return_url": "https://merchant.example/payment-return",
  "cancel_url": "https://merchant.example/payment-cancel",
  "webhook_url": "https://merchant.example/payment-webhook",
  "metadata": {"environment": "integration-test"}
}
```

Success response contains `mode: "dry_run"`, `data.ok: true`, field-level `checks`, `would_create_payment: false` and `payment_session_writes: 0` (the normal rate-limit counter may update). No payment session or payment index is created; normal PBM authentication and rate-limit counters still run. A valid PBM key is required, and the selected page must be assigned to that key and enabled.

## Create-payment request example

`POST /api/geteway/create-payment`

```json
{
  "checkout_page": "main-store",
  "order_id": "ORDER-1001",
  "user_id": "USER-1001",
  "amount": 450.00,
  "currency": "BDT",
  "full_name": "Customer Name",
  "email_address": "customer@example.com",
  "mobile_number": "01712345678",
  "return_url": "https://merchant.example/payment-return",
  "cancel_url": "https://merchant.example/payment-cancel",
  "webhook_url": "https://merchant.example/payment-webhook",
  "description": "Order payment",
  "metadata": {"cart_id": "CART-1001"}
}
```

Use a unique `order_id` per website/page. The gateway isolates order-idempotency paths by selected page for keys that use the multi-page assignment field. Amount must be calculated from the merchant's trusted database, not from browser input. Save `pp_id` privately. Redirect the browser to the returned `payment_url`.

## Safe merchant settlement

- Verify `payment.paid` webhook HMAC with the raw request body. Signature input is `timestamp + "." + rawBody`; header format is `X-PB-Signature: t=<timestamp>,v1=<hex_hmac_sha256>`. Use `X-PB-Timestamp`, enforce a short replay window, compare signatures in constant time, and deduplicate `X-PB-Delivery` / event `id`.
- On webhook or return, re-check status from merchant server using PBM key before crediting a wallet or fulfilling an order.
- The customer-facing same-link `GET /pay/{pp_id}` status action is intentionally not merchant settlement proof. Merchant must use the PBM-authenticated status endpoint or signed webhook.
- Treat `pending`, `processing`, `open` and `verifying` as unpaid. Only `completed` (Geteway status) / `paid` (checkout session) is paid.
- Make order credit idempotent by your own `order_id` and event delivery ID. Do not deliver twice.
- Refund endpoint only creates a manual request. Wait for Admin's actual MFS refund reference before marking refunded.

## Live checkout features

- Provider wordmarks styled in bKash/Nagad/Rocket brand colors, method selection animation and separate Personal/Agent choice.
- One-tap copy with confirmation.
- QR zoom and save image; cross-origin image hosts may block direct file download, in which case browser opens the QR so the customer can save it manually.
- Live session status polling using the session token; bounded to 60 status reads per minute per session/IP.
- Animated success state; merchant return is re-confirmed against the server's `paid` state immediately before redirect.
- Mobile single-column and desktop two-column layout.

## Test boundaries

The dry-run endpoint does not create a payment. To perform a real end-to-end payment test, use a low-value transaction on a separately assigned test checkout page and an authorized MFS receiving account. Do not generate fake paid records, consume a real TxnID, call refund against a real payment, or run load tests against production payment-write routes. The local automated suite tests source behavior, route method guards, payload validation and concurrency primitives; it cannot validate a live Firebase project or Altare resource pool.


## User-entered Add Money amount (PHP / HTML site)

- HTML renders an amount input and Add Money button only. It sends the amount to the merchant's own PHP route, not directly to the gateway.
- PHP must read the authenticated user ID/name from its own login session/database, validate the amount limits and decimals, create a unique pending order, and derive the `checkout_page` slug from server configuration for that website.
- PHP calls `POST /api/geteway/create-payment` with `checkout_page`, unique `order_id`, server-authenticated `user_id`, validated `amount`, `currency: BDT`, `full_name`, `return_url`, and `webhook_url`. PBM key is in a server secret/environment variable only.
- Redirect to the returned `payment_url`. Customer chooses bKash/Nagad/Rocket and Personal/Agent on Gateway checkout.
- Credit wallet only after validating the webhook HMAC and re-checking PBM-authenticated status (`completed`/`paid`). Use one database transaction with unique order/event constraints so retries cannot credit twice. Never credit on browser return alone.

## Shared key selection rule

`checkout_profile_ids` stores the assigned page ID list. Old `checkout_profile_id` is retained for one-page keys. When multiple pages are assigned, each create/test request MUST include `checkout_page` (slug) or `checkout_profile_id` (assigned ID). Unassigned/disabled page selectors are rejected.


## Merchant user identity

The Gateway cannot read a merchant site's login session. The merchant PHP backend obtains the authenticated user ID from its own `$_SESSION['user_id']` or database and sends it as `user_id`. The browser submits the requested amount to the merchant backend only; that backend validates the amount and uses its trusted order record. `user_id` is required and is never inferred from `order_id`.


## One customer link (v4.8.8)

Use only the `payment_url` returned by `POST /api/geteway/create-payment`. It has the form `https://payment-gateway.go.altare.global/pay/{pp_id}` and is suitable for Telegram Inline Keyboard URL buttons, website anchors and app links. Normal GET opens the hosted checkout. The checkout frontend uses the same path with `X-PB-Checkout-Action: status` (GET), `verify` (POST) and `cancel` (POST); it does not send the customer to separate verification/status URLs. `checkout_url` is a backwards-compatible alias with the same value. Do not expose PBM keys in the URL or browser.
