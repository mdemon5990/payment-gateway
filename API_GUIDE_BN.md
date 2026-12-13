# Payment Gateway API Guide 4.8.3

Base URL: `https://payment-gateway.go.altare.global`

এই API আপনার নিজের Payment Gateway-এর অংশ। কোনো PayStation, Deshi Pay বা অন্য Provider account/key লাগে না। Admin → API & Keys থেকে PBM Merchant API Key তৈরি করে আপনার website/server-এ ব্যবহার করবেন। PBM key browser JavaScript, public HTML, mobile app বা GitHub-এ রাখবেন না।

## Developer Tools / Postman

এই release-এর Postman collection: `Geteway_Postman_Collection.json`। Postman → Import → File থেকে import করুন। Collection variables-এ `baseUrl` আগে থেকেই সেট করা আছে; `pbmKey`-এ Admin → API & Keys থেকে নিজের PBM key বসান। `ppId`, `orderId`, `trxId` values payment create/verify করার সময় আপনার বাস্তব test record অনুযায়ী আপডেট করুন। বাস্তব API key-সহ collection Export বা public share করবেন না।

## 1. একটি Checkout Page তৈরি ও Website যুক্ত করা

Admin → Checkout Pages → Create a checkout page থেকে প্রতিটি website বা service-এর জন্য আলাদা page তৈরি করুন। প্রতিটি page-এ আলাদাভাবে:

- Page name, URL slug এবং allowed website domains
- Page enable/disable
- Brand name, logo, payment note ও customer instructions
- bKash, Nagad, Rocket method enable/disable
- প্রতিটি method-এর Personal ও Agent receiving number
- Collector SIM number, SMS sender ID, account instruction এবং display order
- Optional static Bangla QR

এরপর Admin → API & Keys থেকে PBM Merchant API Key তৈরি করে ওই Checkout Page select করুন। একই merchant key একটি page-এর configuration ব্যবহার করবে। আলাদা website-এর জন্য আলাদা PBM key ও Checkout Page ব্যবহার করুন।

Page-এর customer URL format:

```text
https://payment-gateway.go.altare.global/checkout/{slug}/{pp_id}
```

পুরোনো/global checkout-এর জন্য `/pay/{pp_id}` compatibility route রাখা হয়েছে। `pp_id` 256-bit random secret token; এটিকে public log বা support ticket-এ সম্পূর্ণ প্রকাশ করবেন না।

Allowed domains দিলে `return_url`, `cancel_url` ও `webhook_url`-এর host ওই তালিকার exact domain-এর সঙ্গে মিলতে হবে। Website domain না দিলে এই অতিরিক্ত host allowlist প্রয়োগ হবে না; live website-এর জন্য domain যোগ করা সুপারিশ করা হচ্ছে।

একটি page Disable করলে ওই page-এর নতুন payment create বন্ধ হবে। আগে তৈরি session তার saved payment method/number snapshot অনুযায়ী expiry পর্যন্ত চলবে। Page-এর number বা instruction update করলে নতুন payment session নতুন settings পাবে; পুরোনো open session-এর তথ্য বদলাবে না।

## 2. Authentication

নিচের যেকোনো একটি ব্যবহার করুন:

```http
X-API-Key: PBM_YOUR_MERCHANT_KEY
```

অথবা:

```http
Authorization: Bearer PBM_YOUR_MERCHANT_KEY
```

Compatibility-এর জন্য JSON body-এর `apikey` field-ও গ্রহণ করা হয়, তবে production integration-এ header ব্যবহার করুন। API key শুধু merchant server-side-এ থাকবে।

## 3. Create Payment / Hosted Checkout

`POST /api/geteway/create-payment`

Headers:

```http
X-API-Key: PBM_YOUR_MERCHANT_KEY
Content-Type: application/json
Accept: application/json
```

JSON body:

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
  "metadata": {
    "cart_id": "CART-1001",
    "order_id": "ORDER-1001"
  }
}
```

Required: `order_id`, `amount`, customer name, `user_id` (omitted `user_id` defaults to `order_id`). Currency is currently BDT only. `full_name`/`customer_name`, `email_address`/`customer_email`, and `mobile_number`/`customer_mobile` aliases are accepted. Email/mobile are optional; supplied Bangladesh mobile numbers are normalized and validated. `order_id` may also be provided as `metadata.order_id`.

Merchant server must calculate the amount from its own trusted order/cart database. Never accept an amount supplied only by browser JavaScript. Do not reuse an order ID for a different amount, user, customer, page or callback configuration.

Successful response (`201`, or `200` when the same existing order is safely reused):

```json
{
  "status_code": "201",
  "status": true,
  "message": "Payment session created.",
  "invoice_number": "ORDER-1001",
  "payment_amount": "450.00",
  "pp_id": "64-character-random-payment-token",
  "payment_id": "64-character-random-payment-token",
  "checkout_url": "https://payment-gateway.go.altare.global/checkout/main-store/64-character-random-payment-token",
  "payment_url": "https://payment-gateway.go.altare.global/checkout/main-store/64-character-random-payment-token",
  "order_id": "ORDER-1001",
  "user_id": "USER-1001",
  "amount": 450.0,
  "currency": "BDT",
  "payment_status": "open",
  "reused_existing": false,
  "expires_at": 1790000000
}
```

Redirect the customer to `checkout_url`. The customer sees only the enabled methods/accounts belonging to the Checkout Page assigned to that PBM key. They submit the payment TxnID; the existing Android SMS collector and Firebase transaction matcher confirm the amount, method and TxnID before the session becomes paid.

Create errors: `401/403` invalid or non-Merchant key; `409` disabled page or conflicting reuse of `order_id`; `422` invalid fields; `429` API key rate limit; `503` backend/Firebase/payment setup failure.

## 4. Verify Payment

`POST /api/geteway/verify-payment`

```json
{"pp_id":"64-character-random-payment-token"}
```

Send the PBM header. The response is `completed` only after the existing Firebase-backed SMS verification has consumed the matching transaction. `pending` means payment is not confirmed. A browser return alone never marks the merchant order paid.

## 5. Payment Status — GET

`GET /api/geteway/status?pp_id=64-character-random-payment-token`

Send `X-API-Key`. The PBM key can read only sessions created with that same key.

## 6. Transaction Status v1 — Invoice Lookup

`POST /api/geteway/transaction-status`

```json
{"invoice_number":"ORDER-1001"}
```

`order_id` is accepted as an alias. Response uses a PayStation-style envelope:

```json
{
  "status_code": "200",
  "status": "success",
  "message": "Transaction found.",
  "data": {
    "invoice_number": "ORDER-1001",
    "trx_status": "Success",
    "trx_id": "NAGAD123456",
    "trx_amount": 450.0,
    "request_amount": "450.00",
    "payment_amount": "450.00",
    "order_date_time": "2026-12-12 14:30:00",
    "trx_date": "2026-12-12",
    "payer_mobile_no": "",
    "payment_method": "nagad",
    "reference": "",
    "checkout_items": "Order payment",
    "pp_id": "64-character-random-payment-token",
    "amount": 450.0,
    "currency": "BDT",
    "user_id": "USER-1001"
  }
}
```

## 7. Transaction Status v2 — TxnID Lookup

`POST /api/geteway/v2/transaction-status`

```json
{"trxId":"NAGAD123456"}
```

`trx_id` is accepted as an alias. TxnID must already be attached to a paid transaction indexed to the same merchant key. Cross-merchant transaction lookup is rejected.

## 8. Cancel Payment

`POST /api/geteway/cancel-payment`

```json
{"pp_id":"64-character-random-payment-token"}
```

Only an open session belonging to the authenticated PBM key can be cancelled. A paid, expired or already-cancelled session cannot be cancelled again.

## 9. Checkout Redirect

`GET /api/geteway/checkout/redirect?pp_id=64-character-random-payment-token`

Redirects the customer to the correct page-specific `/checkout/{slug}/{pp_id}` URL. Prefer the `checkout_url` returned by Create Payment.

## 10. Refund Request

`POST /api/geteway/refund-payment`

```json
{
  "pp_id": "64-character-random-payment-token",
  "reason": "Customer order cancelled"
}
```

Only full-amount refund requests are accepted. The API creates a Firebase refund record and returns `202 requested`. Current bKash/Nagad/Rocket collection does not include an automatic payout/disbursement API. Admin must send the actual refund through the relevant authorized MFS channel and then mark it complete with the real refund reference. Partial refunds and automated payouts are not supported in this release.

## 11. Merchant IPN / Signed Webhook

When a payment becomes paid, the Gateway sends one `payment.paid` POST event to the `webhook_url` attached to the PBM key/session. The webhook outbox is stored in Firebase and retries failed deliveries up to eight attempts with increasing delay.

Headers:

```http
Content-Type: application/json
X-PB-Event: payment.paid
X-PB-Delivery: dlv_...
X-PB-Timestamp: 1790000000
X-PB-Signature: t=1790000000,v1=HMAC_SHA256_HEX
```

Payload is a flat PayStation-style object with `invoice_number`, `trx_status`, `trx_id`, `trx_amount`, `request_amount`, `payment_amount`, `order_date_time`, `payment_method`, `reference` and `checkout_items`, plus a nested `data` object for additional fields.

Signature calculation:

```php
$expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $webhookSecret);
$valid = hash_equals($expected, $signature) && abs(time() - (int)$timestamp) <= 300;
```

Verify signature and timestamp, validate invoice and amount, and process `X-PB-Delivery` or event `id` idempotently. Respond with HTTP 2xx after safely accepting the event. Never credit a wallet twice for a retry. If you need a definitive result, call Verify Payment from your server as well.

## 12. PHP Integration

```php
<?php
$base = 'https://payment-gateway.go.altare.global';
$key = getenv('PAYMENT_GATEWAY_PBM_KEY');
$order = [
    'order_id' => 'ORDER-1001',
    'user_id' => 'USER-1001',
    'amount' => 450.00,
    'currency' => 'BDT',
    'full_name' => 'Customer Name',
    'email_address' => 'customer@example.com',
    'mobile_number' => '01712345678',
    'return_url' => 'https://merchant.example/payment-return',
    'cancel_url' => 'https://merchant.example/payment-cancel',
    'webhook_url' => 'https://merchant.example/payment-webhook',
    'description' => 'Order payment',
    'metadata' => ['order_id' => 'ORDER-1001']
];
$ch = curl_init($base . '/api/geteway/create-payment');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => ['X-API-Key: ' . $key, 'Content-Type: application/json', 'Accept: application/json'],
    CURLOPT_POSTFIELDS => json_encode($order, JSON_UNESCAPED_SLASHES)
]);
$raw = curl_exec($ch);
$http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
if ($raw === false) throw new RuntimeException('Gateway connection failed: ' . curl_error($ch));
curl_close($ch);
$result = json_decode($raw, true);
if ($http < 200 || $http >= 300 || empty($result['checkout_url'])) throw new RuntimeException($result['message'] ?? 'Checkout creation failed.');
header('Location: ' . $result['checkout_url'], true, 303);
exit;
```

## 13. Platform Integration Guide

- **Custom PHP / CodeIgniter:** call Create Payment from the merchant server, store `pp_id`, redirect to `checkout_url`, verify the signed webhook, then confirm with v1 Status before fulfilling.
- **WordPress / WooCommerce:** add a server-side WooCommerce payment gateway method. Use the WooCommerce order ID and total from the server-side order object; store `pp_id` in order meta; mark paid only after verified webhook/status. This release provides the API and implementation guide, not an official installable plugin package.
- **WHMCS:** create a gateway module using the invoice ID as `order_id`; implement the callback endpoint and deduplicate by delivery ID/TxnID.
- **SMM Panel:** generate a unique add-funds invoice; pass panel user ID as `user_id`; credit wallet once, only after `completed` plus signature/status verification.
- **Laravel:** call with `Http::withHeaders(['X-API-Key' => $key])->post($base.'/api/geteway/create-payment', $payload)`. Store `pp_id`; use queued jobs for webhook processing and DB transactions for wallet credit.
- **SDK / other platforms:** all integrations use HTTPS JSON. Keep the PBM key server-side and never embed it in frontend or Android source.

## 14. Response Codes and Payment Status

| HTTP / Gateway code | অর্থ | Merchant-এর করণীয় |
|---|---|---|
| `200` | Status/verify successful response | `payment_status` বা `data.trx_status` পড়ুন; শুধু `completed` / `Success` হলে fulfil করুন। |
| `201` | নতুন checkout session তৈরি | `checkout_url`-এ customer-কে redirect করুন। |
| `202` | Refund request গ্রহণ করা হয়েছে | এটি টাকা ফেরত হয়েছে বোঝায় না; Admin-এর refund processing শেষ হওয়া পর্যন্ত অপেক্ষা করুন। |
| `400` | Request body বা input malformed | JSON ও field type ঠিক করুন। |
| `401` / `403` | Key অনুপস্থিত, ভুল, inactive বা scope-এর সঙ্গে মিলছে না | Admin থেকে PBM key-এর active status ও page binding পরীক্ষা করুন। |
| `404` | Payment/order এই Merchant key-এর জন্য পাওয়া যায়নি | `pp_id`/`order_id` ও সঠিক merchant key পরীক্ষা করুন। |
| `409` | Page disabled, order ID conflict, বা state transition conflict | নতুন order ID ব্যবহার করুন অথবা existing payment status পড়ুন। |
| `422` | Field/amount/currency/URL validation failed | Response-এর `message` অনুসারে payload ঠিক করুন। |
| `429` | API key rate limit অতিক্রম | `Retry-After` থাকলে সেটি মানুন; exponential backoff ব্যবহার করুন। |
| `503` | Firebase বা backend সাময়িকভাবে unavailable | একই order ID দিয়ে idempotent retry করুন; নতুন order ID তৈরি করবেন না। |

Payment state সাধারণত `open`, `pending`, `completed`, `cancelled`, `expired`, `refund_pending`, `refunded` বা `rejected` হতে পারে। Browser return বা customer-এর দেওয়া TxnID একা `completed` status তৈরি করে না; SMS collector-এর trusted incoming transaction, exact amount, method ও globally unique TxnID match হতে হবে।

## 15. Environments and Supported Payment Methods

This deployment exposes one production HTTPS base URL. A separate isolated sandbox/test gateway is not included yet. For controlled end-to-end testing, create a dedicated disabled/limited test Checkout Page and use a low-value real MFS test payment, or wait for a separately isolated sandbox implementation. Do not treat an ordinary live payment page as a sandbox.

The hosted page supports only methods enabled by Admin on the assigned Checkout Page: bKash, Nagad, Rocket Personal/Agent and optional static Bangla QR. Bank-card acquiring (Visa/Mastercard/Amex), EMI, internet-banking acquiring and automated MFS payouts are not included in this release.

## 16. Firebase Storage

- `checkout_profiles/{profile_id}`: per-website page settings, slug, enabled state and allowed domains.
- `checkout_sessions/{session_hash}`: canonical payment session, option snapshot and payment state.
- `merchant_orders/{pbm_key_hash}/{order_hash}`: merchant-scoped idempotency index.
- `geteway_payments/{pp_id_hash}`: merchant payment status index.
- `geteway_trx_index/{trx_hash}`: verified TxnID lookup for v2.
- `geteway_refunds/{pp_id_hash}`: full refund request and Admin processing record.
- `checkout_webhooks/{session_hash}`: signed webhook outbox, retry attempts and delivery state.

No MySQL migration is needed. Keep Firebase client read/write rules locked; backend service-account calls read/write server-side.


## Preflight / Dry-run before creating payments

`POST /api/geteway/test-request` with the same PBM key validates the request fields and assigned Checkout Page without creating a payment session or payment index. Authentication still performs normal Firebase API-key and rate-limit checks, so the rate-limit counter may update. It is not a separate sandbox payment processor and does not simulate a successful MFS payment.

```http
POST /api/geteway/test-request
X-API-Key: PBM_MERCHANT_KEY
Content-Type: application/json
```

```json
{
  "order_id": "ORDER-DRYRUN-001",
  "user_id": "USER-DRYRUN-001",
  "amount": 125.00,
  "currency": "BDT",
  "full_name": "Test Customer",
  "mobile_number": "01712345678",
  "return_url": "https://merchant.example/payment-return",
  "cancel_url": "https://merchant.example/payment-cancel",
  "metadata": {"environment": "dry-run"}
}
```

A valid result returns `mode: "dry_run"`, `data.ok: true`, `would_create_payment: false`, and `payment_session_writes: 0`. Use `POST /api/geteway/create-payment` only after the preflight passes.

## Customer-safe checkout status

`GET /api/checkout/public-status?session_id=64_HEX_TOKEN` returns only a limited session status, amount, currency, expiry and (only after `paid`) verified method/TxnID. It is rate-limited per session and IP. This endpoint is for the checkout UI only. A merchant must use a PBM-authenticated status endpoint or verify the signed `payment.paid` webhook before fulfilling an order.

## Read-only API dry run

`POST /api/geteway/test-request` requires the same active PBM key as Create Payment. It validates sample fields and assigned checkout page settings but never creates a checkout session or payment index. API-key authentication still updates the normal rate-limit counter. Use it before enabling real payment creation. See `AI_CHECKOUT_INTEGRATION_CONTEXT.md` for exact examples.
