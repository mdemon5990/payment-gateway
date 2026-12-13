# AI / Developer Integration Context — Payment Gateway 4.8.3

Base URL: `https://payment-gateway.go.altare.global`
Backend: PHP 8.3 + Apache, Firebase Realtime Database. Currency: BDT. Payment methods: incoming bKash, Nagad, Rocket SMS transaction matching and optional static Bangla QR. This is not a bank-card acquiring gateway and does not send automatic MFS payouts.

## Important workflow

1. Admin creates one numbered Checkout Page per website, brand or product.
2. Configure that page's logo URL, brand name, Personal/Agent receiving account numbers, optional collector SIM numbers, SMS sender IDs, instructions and QR image.
3. Create a Merchant API key in Admin → API & Keys and bind it to the correct Checkout Page.
4. The merchant's backend calculates the trusted order amount and calls `POST /api/geteway/test-request` first. This endpoint checks the request and the assigned Checkout Page without creating a payment or writing a session.
5. When the dry-run passes, the merchant backend calls `POST /api/geteway/create-payment`, stores `pp_id` and `order_id`, and redirects the customer to `checkout_url`.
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
| POST | `/api/geteway/transaction-status` | PBM | v1 status by `invoice_number` or `order_id` |
| POST | `/api/geteway/v2/transaction-status` | PBM | v2 status by verified `trxId` / `trx_id` |
| POST | `/api/geteway/cancel-payment` | PBM | Cancels an open session |
| POST | `/api/geteway/refund-payment` | PBM | Records a full refund request for Admin; no automatic payout |
| GET | `/api/geteway/checkout/redirect?pp_id=...` | 256-bit `pp_id`; optional PBM owner header | Redirects to assigned checkout |
| GET | `/checkout/{slug}/{pp_id}` | 256-bit `pp_id` | Hosted checkout page |
| POST | `/api/checkout/verify` | 256-bit session token in JSON | Customer submits account ID and TxnID |
| GET | `/api/checkout/public-status?session_id=...` | 256-bit session token | Customer-facing, limited polling response; only shows TxnID when paid |
| GET | `/healthz` | Public | Liveness/version check |
| GET | `/api/health` | Public | Firebase/config readiness |

## Dry-run request example

`POST /api/geteway/test-request`

```json
{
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

Success response contains `mode: "dry_run"`, `data.ok: true`, field-level `checks`, `would_create_payment: false` and `payment_session_writes: 0` (the normal rate-limit counter may update). No payment session or payment index is created; normal PBM authentication and rate-limit counters still run. A valid PBM key is required, and the assigned page must be enabled.

## Create-payment request example

`POST /api/geteway/create-payment`

```json
{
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

Use unique `order_id` per merchant key. Amount must be calculated from the merchant's trusted database, not from browser input. Save `pp_id` privately. Redirect the browser to the returned `checkout_url`.

## Safe merchant settlement

- Verify `payment.paid` webhook HMAC with the raw request body. Signature input is `timestamp + "." + rawBody`; header format is `X-PB-Signature: t=<timestamp>,v1=<hex_hmac_sha256>`. Use `X-PB-Timestamp`, enforce a short replay window, compare signatures in constant time, and deduplicate `X-PB-Delivery` / event `id`.
- On webhook or return, re-check status from merchant server using PBM key before crediting a wallet or fulfilling an order.
- The customer-facing `/api/checkout/public-status` is intentionally not settlement proof.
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
