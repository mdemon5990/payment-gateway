# Payment Gateway API Guide 4.9.4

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

এরপর Admin → API & Keys থেকে একটি PBM Merchant API Key তৈরি করুন এবং এক বা একাধিক Checkout Page assign করুন। প্রতিটি website-এর জন্য আলাদা page থাকবে, কিন্তু সবগুলো একই PBM key ব্যবহার করতে পারবে। প্রতিটি API request-এ সংশ্লিষ্ট page slug `checkout_page` দিতে হবে।

Page-এর customer URL format:

```text
https://payment-gateway.go.altare.global/pay?trackingNumber={trackingNumber}
```

নতুন link-এর format `/pay?trackingNumber={trackingNumber}`। `trackingNumber` হলো প্রতিটি payment session-এর জন্য তৈরি 256-bit cryptographically-random bearer token; Create response-এ `pp_id`, `payment_id` ও `trackingNumber` একই token। পুরোনো `/pay/{pp_id}` path আগে তৈরি হওয়া session-এর জন্য backward-compatible। Token-টি public log/support ticket-এ সম্পূর্ণ প্রকাশ করবেন না।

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

## 2B. `/key` URL কেন ব্যবহার করবেন না

`https://payment-gateway.go.altare.global/{secret-api-key}` বা `/key?apikey=...` ধরনের URL-এ secret PBM/PBV key রাখবেন না। URL browser history, reverse-proxy/access log, analytics, screenshot এবং `Referer`-এ প্রকাশ পেতে পারে। এই Gateway-তে merchant key-কে URL path হিসেবে ব্যবহার করার নিরাপদ `/key` endpoint নেই এবং এটি যোগ করাও উচিত নয়।

Merchant-এর public পরিচয় দরকার হলে Admin-এর Checkout Page slug (যেমন `main-store`) ব্যবহার করুন; slug secret নয় এবং একা কোনো order/payment তৈরি করতে পারে না। প্রতিটি customer-এর জন্য নিরাপদ server-side Create Payment request করতে হবে। PBM key merchant server-এর `.env`/secret manager-এ থাকবে এবং শুধু `X-API-Key` header-এ Gateway-তে যাবে। Static HTML/JavaScript বা Android APK-তে PBM key রাখা যাবে না। Frontend-only app হলে নিজের protected backend/serverless function (যেমন PHP endpoint, Firebase Cloud Function বা Worker) ব্যবহার করুন।

## 2C. একই PBM Key দিয়ে একাধিক website

একটি Merchant API key-তে Admin → API & Keys → Settings থেকে একাধিক Checkout Page select করে Save করুন। Website A request-এ `"checkout_page":"site-a"`, Website B request-এ `"checkout_page":"site-b"` পাঠাবে। `checkout_page` হলো Admin-এর Checkout Page URL slug; এটি secret নয়। PBM key শুধু server header-এ থাকবে। Key-তে assign না থাকা slug ব্যবহার করে অন্য page-এর number/logo/checkout config নেওয়া যাবে না। এক page assign থাকলে backward compatibility-এর জন্য selector optional; multiple page assign থাকলে required।

## 2D. পুরোনো GET Verification API (PBV) এবং নতুন Hosted Checkout API (PBM)

দুটি API আলাদা উদ্দেশ্যে চালু আছে; একটির key অন্যটির বিকল্প নয়।

**পুরোনো GET API — PBV key:** আপনার website/bot নিজেই MFS payment গ্রহণ করে এবং payer-এর TxnID হাতে পাওয়ার পরে SMS/Firebase transaction record যাচাই করতে চাইলে ব্যবহার করুন:

```http
GET /api/verify?txnid=ABC12345&amount=500&method=bkash
X-API-Key: PBV_YOUR_VERIFICATION_KEY
```

Optional `number` parameter যোগ করা যায়। Admin → API & Keys-এর legacy Verification/PBV key ব্যবহার হবে। পুরোনো compatibility-এর জন্য `apikey` query parameter এখনো গ্রহণ করা হয়, কিন্তু production-এ তা ব্যবহার করবেন না—URL-এ key ফাঁস হতে পারে। GET request হলেও key `X-API-Key` header-এ পাঠান। এই API নিজে payment session বা checkout URL তৈরি করে না।

**নতুন Hosted Checkout API — PBM key:** Gateway-এর branded Checkout Page-এ payment করাতে চাইলে `POST /api/geteway/create-payment` ব্যবহার করুন। Admin → API & Keys থেকে Merchant/PBM key তৈরি করে `X-API-Key` header-এ দিন। এটি merchant order/user/amount bind করে 256-bit random `trackingNumber` তৈরি করে এবং `payment_url` ফেরত দেয়। Customer সেই URL খুলে payment method/account নির্বাচন করে TxnID জমা দেয়; Gateway SMS/Firebase match না পাওয়া পর্যন্ত Paid করে না।

Hosted Checkout ব্যবহার করলে একই payment আবার legacy `/api/verify` দিয়ে আলাদাভাবে verify করার প্রয়োজন নেই। Merchant server PBM key দিয়ে webhook এবং `GET /api/geteway/status?trackingNumber=...` ব্যবহার করে ফল নিশ্চিত করবে। Legacy GET verification ও Hosted Checkout—দুটি আলাদা payment flow; একই order-এর জন্য অকারণে দুইটি flow একসঙ্গে চালাবেন না।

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
  "metadata": {
    "cart_id": "CART-1001",
    "order_id": "ORDER-1001"
  }
}
```

Required: `order_id`, `amount`, customer name এবং স্পষ্ট `user_id`। `user_id` কখনো `order_id` থেকে অনুমান করা হয় না। Merchant site-এর backend-এ লগইন করা user-এর ID নিজের session/database থেকে নিতে হবে। Currency is currently BDT only. `full_name`/`customer_name`, `email_address`/`customer_email`, and `mobile_number`/`customer_mobile` aliases are accepted. Email/mobile are optional; supplied Bangladesh mobile numbers are normalized and validated. `order_id` may also be provided as `metadata.order_id`.

Merchant server must calculate the amount from its own trusted order/cart database. Never accept an amount supplied only by browser JavaScript. Do not reuse an order ID for a different amount, user, customer, page or callback configuration.

Successful response (`201`, or `200` when the same existing order is safely reused):

```json
{
  "status_code": "201",
  "status": true,
  "message": "Payment session created.",
  "invoice_number": "ORDER-1001",
  "payment_amount": "450.00",
  "pp_id": "64-character-random-tracking-token",
  "payment_id": "64-character-random-tracking-token",
  "trackingNumber": "64-character-random-tracking-token",
  "tracking_number": "64-character-random-tracking-token",
  "invoice_id": "ORDER-1001",
  "checkout_url": "https://payment-gateway.go.altare.global/pay?trackingNumber=64_CHARACTER_RANDOM_TOKEN",
  "payment_url": "https://payment-gateway.go.altare.global/pay?trackingNumber=64_CHARACTER_RANDOM_TOKEN",
  "order_id": "ORDER-1001",
  "user_id": "USER-1001",
  "amount": 450.0,
  "currency": "BDT",
  "payment_status": "open",
  "reused_existing": false,
  "expires_at": 1790000000
}
```

Use the returned `payment_url` as the one customer-facing GET link. `checkout_url` is returned with the exact same value only for backward compatibility; all new integrations should read `payment_url`. It opens the checkout page and carries the session token used by that page for status and TxnID verification. The customer sees only the enabled methods/accounts belonging to the `checkout_page` selected from the pages assigned to that PBM key. They submit the payment TxnID; the existing Android SMS collector and Firebase transaction matcher confirm the amount, method and TxnID before the session becomes paid.

Create errors: `401/403` invalid or non-Merchant key; `409` disabled page or conflicting reuse of `order_id`; `422` invalid fields; `429` API key rate limit; `503` backend/Firebase/payment setup failure.

## Add Money / Wallet top-up website flow

তোমার PHP/HTML site-এ user login করে Add Money page খুলবে। HTML form শুধু amount পাঠাবে; PBM key কখনো HTML/JavaScript-এ যাবে না। Merchant PHP backend session থেকে authenticated user ID/name নেবে, amount-এর min/max/decimal/business rules validate করবে, নিজের database-এ unique pending order তৈরি করবে এবং তারপর Gateway-তে request পাঠাবে। `amount` user লিখেছে বলে সেটি নিজে trusted নয়—merchant backend-এ যাচাই ও persist করার পরই request payload-এ যাবে।

Request body-তে অবশ্যই merchant-specific `checkout_page` slug, unique `order_id`, authenticated `user_id`, server-validated `amount`, `currency=BDT`, `full_name`, `return_url` ও `webhook_url` দিন। Gateway-এর returned `payment_url`-ই Telegram inline button, website anchor বা app-এর browser link-এ ব্যবহার করুন। User সেই URL খুললে bKash/Nagad/Rocket ও Personal/Agent বেছে payment করবে।

Gateway থেকে HMAC-valid `payment.paid` webhook পেলে merchant server raw body signature verify করবে, PBM status endpoint দিয়ে order/amount/user/status re-check করবে, webhook delivery ID এবং local order ID unique constraint ব্যবহার করে wallet amount একবারই credit করবে। Return URL-এ browser ফিরে আসা payment proof নয়। Webhook miss হলে merchant server `GET /api/geteway/status?trackingNumber=...` (also accepts `pp_id`) দিয়ে reconcile করবে। `pending/open/verifying` অবস্থায় wallet credit নয়।

## Telegram Bot / Website / Android App: one payment session per customer

প্রতিটি customer-এর Pay button চাপার সময় Merchant backend-কে আলাদা `order_id`/`invoice_id` ও authenticated `user_id` দিয়ে `POST /api/geteway/create-payment` কল করতে হবে। Gateway নিজে 32-byte `random_bytes()` থেকে 256-bit tracking token বানায়; client কোনো token পাঠাবে না। ওই token-টি merchant key, Checkout Page, invoice/order ID, user ID, amount, customer information ও metadata-সহ Firebase session-এ বাঁধা থাকে।

Request example:

```json
{
  "checkout_page": "main-store",
  "invoice_id": "INV-20261214-10001",
  "user_id": "USER-778899",
  "amount": 250.00,
  "currency": "BDT",
  "customer_name": "Customer Name",
  "customer_mobile": "01712345678",
  "description": "Wallet deposit",
  "metadata": {"source": "telegram", "chat_user_id": "778899"},
  "return_url": "https://merchant.example/payment-return",
  "webhook_url": "https://merchant.example/payment-webhook"
}
```

Create response-এর `payment_url` বা `checkout_url` একই পূর্ণ link। `trackingNumber`, `tracking_number`, `pp_id` এবং `payment_id` একই generated secret token-এর alias। নতুন URL দেখতে এমন হবে:

```text
https://payment-gateway.go.altare.global/pay?trackingNumber=64_HEX_CHARACTER_RANDOM_TOKEN
```

এই উদাহরণের token literal নয়; Create API প্রতিটি আলাদা invoice-এর জন্য নতুন random token দেবে। একই invoice, একই amount, user এবং একই request retry হলে duplicate session না বানিয়ে আগের session/link ফেরত দিতে পারে—এটি retry/idempotency সুরক্ষা। একই invoice ID-তে অন্য user বা amount পাঠালে API conflict দেবে।

- **Telegram:** bot callback handler Telegram update থেকে chat/user ID নেবে, নিজের database-এ unique invoice তৈরি করবে, server-side PBM API call করবে এবং response-এর `payment_url`-কে Inline Keyboard-এর Pay button-এ বসাবে।
- **Website:** backend authenticated login session থেকে user ID এবং database থেকে invoice/amount নেবে; browser থেকে পাঠানো amount বা user ID বিশ্বাস করবে না। Backend response-এর URL-এ redirect করবে।
- **Android App:** app নিজের authenticated merchant backend-কে payment create request পাঠাবে। Merchant backend PBM key দিয়ে Gateway-তে session তৈরি করে `payment_url` ফেরত দেবে; app সেই URL Custom Tab/WebView/browser-এ খুলবে। PBM key APK বা frontend-এ থাকবে না।

Customer একই URL-এ method/account বেছে TxnID জমা দেবে। Checkout-এর status GET, verify POST ও cancel POST একই `payment_url` এবং `trackingNumber` ব্যবহার করে। Admin → Payment Links-এ invoice, user ID, customer, amount, status, method, TxnID ও tracking hint দিয়ে recent 100 session search করা যাবে; Copy URL এবং Check/Open দিয়ে সেই নির্দিষ্ট checkout দেখা যাবে।

## 4. Verify Payment

`POST /api/geteway/verify-payment`

```json
{"pp_id":"64-character-random-tracking-token"}
```

Send the PBM header. The response is `completed` only after the existing Firebase-backed SMS verification has consumed the matching transaction. `pending` means payment is not confirmed. A browser return alone never marks the merchant order paid.

## 5. Payment Status — GET

`GET /api/geteway/status?pp_id=64-character-random-tracking-token`

Send `X-API-Key`. The PBM key can read only sessions created with that same key.

## 6. Transaction Status v1 — Invoice Lookup

`POST /api/geteway/transaction-status`

```json
{"checkout_page":"main-store","invoice_number":"ORDER-1001"}
```

`order_id` is accepted as an alias. When the PBM key is assigned to multiple Checkout Pages, `checkout_page` is required here too; it must identify an assigned page. A single-page key may omit it. Response uses a PayStation-style envelope:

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
    "pp_id": "64-character-random-tracking-token",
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
{"pp_id":"64-character-random-tracking-token"}
```

Only an open session belonging to the authenticated PBM key can be cancelled. A paid, expired or already-cancelled session cannot be cancelled again.

## 9. One Payment URL for Page, Status and Verification

Create Payment API response-এর `payment_url` হলো customer-এর জন্য একটিমাত্র reusable GET link:

```text
GET https://payment-gateway.go.altare.global/pay?trackingNumber={trackingNumber}
```

এই URL Telegram Inline Keyboard, HTML/PHP website বা mobile app-এর URL button-এ সরাসরি বসান। সাধারণ browser GET করলে branded checkout page খুলবে। Checkout page নিজেই একই URL ব্যবহার করে:

- `GET /pay?trackingNumber={trackingNumber}` with header `X-PB-Checkout-Action: status` — customer-safe live status poll.
- `POST /pay?trackingNumber={trackingNumber}` with header `X-PB-Checkout-Action: verify` and JSON `{ "account_id": "...", "txn_id": "..." }` — TxnID verification.
- `POST /pay?trackingNumber={trackingNumber}` with header `X-PB-Checkout-Action: cancel` — cancel an open session.

অর্থাৎ customer-এর জন্য আলাদা page URL, status URL বা verification URL Telegram/website-এ বসাতে হবে না। একই unique `payment_url` সব কাজের পরিচয় বহন করে। Verification ও cancel-এর জন্য POST method ব্যবহার হয়; GET request দিয়ে payment state পরিবর্তন করা হয় না।

```html
<a href="https://payment-gateway.go.altare.global/pay?trackingNumber=TRACKING_NUMBER_FROM_CREATE_RESPONSE">Pay Now</a>
```

Telegram inline button (bot backend-এ):

```php
$keyboard = [
  'inline_keyboard' => [[
    ['text' => 'Pay Now', 'url' => $payment['payment_url']]
  ]]
];
```

`pp_id` ছাড়া স্থায়ী page slug কোনো নির্দিষ্ট order, amount বা user চিহ্নিত করতে পারে না। প্রতিটি payment create response-এ আলাদা high-entropy `payment_url` আসে। PBM secret কখনো Telegram button, HTML, JavaScript বা mobile app-এ রাখবেন না। পুরোনো `/api/geteway/checkout/redirect?pp_id=...` এবং `/checkout/{slug}/{pp_id}` URL backward compatibility-এর জন্য চালু আছে; নতুন integration-এ returned `/pay?trackingNumber={trackingNumber}` URL ব্যবহার করুন।

## 10. Refund Request

`POST /api/geteway/refund-payment`

```json
{
  "pp_id": "64-character-random-tracking-token",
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
    'checkout_page' => 'main-store',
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
if ($http < 200 || $http >= 300 || empty($result['payment_url'])) throw new RuntimeException($result['message'] ?? 'Checkout creation failed.');
header('Location: ' . $result['payment_url'], true, 303);
exit;
```

## 13. Platform Integration Guide

- **Custom PHP / CodeIgniter:** call Create Payment from the merchant server, store `pp_id`, redirect to `payment_url`, verify the signed webhook, then confirm with v1 Status before fulfilling.
- **WordPress / WooCommerce:** add a server-side WooCommerce payment gateway method. Use the WooCommerce order ID and total from the server-side order object; store `pp_id` in order meta; mark paid only after verified webhook/status. This release provides the API and implementation guide, not an official installable plugin package.
- **WHMCS:** create a gateway module using the invoice ID as `order_id`; implement the callback endpoint and deduplicate by delivery ID/TxnID.
- **SMM Panel:** generate a unique add-funds invoice; pass panel user ID as `user_id`; credit wallet once, only after `completed` plus signature/status verification.
- **Laravel:** call with `Http::withHeaders(['X-API-Key' => $key])->post($base.'/api/geteway/create-payment', $payload)`. Store `pp_id`; use queued jobs for webhook processing and DB transactions for wallet credit.
- **SDK / other platforms:** all integrations use HTTPS JSON. Keep the PBM key server-side and never embed it in frontend or Android source.

## 14. Response Codes and Payment Status

| HTTP / Gateway code | অর্থ | Merchant-এর করণীয় |
|---|---|---|
| `200` | Status/verify successful response | `payment_status` বা `data.trx_status` পড়ুন; শুধু `completed` / `Success` হলে fulfil করুন। |
| `201` | নতুন checkout session তৈরি | `payment_url`-এ customer-কে redirect করুন। |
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
- `merchant_orders/{pbm_key_hash}/{profile_id}/{order_hash}`: per-Checkout-Page idempotency index for keys using modern page assignments; older unassigned/single legacy keys retain the old index path.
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
  "checkout_page": "main-store",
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

## Same-link customer status and verification

The checkout page uses the same `/pay?trackingNumber={trackingNumber}` URL for its customer-safe status read (`GET` plus `X-PB-Checkout-Action: status`) and TxnID submission (`POST` plus `X-PB-Checkout-Action: verify`). Status polling reveals only limited session details and verified method/TxnID only after `paid`. This customer-safe response is not merchant settlement proof; the merchant must use a PBM-authenticated status endpoint or verify the signed `payment.paid` webhook before fulfilling an order. The previous `/api/checkout/public-status` route remains only for old checkout clients.

## Read-only API dry run

`POST /api/geteway/test-request` requires the same active PBM key as Create Payment. It validates sample fields and assigned checkout page settings but never creates a checkout session or payment index. API-key authentication still updates the normal rate-limit counter. Use it before enabling real payment creation. See `AI_CHECKOUT_INTEGRATION_CONTEXT.md` for exact examples.


## 17. Transaction History

`GET /api/geteway/transaction-history?checkout_page=main-store&limit=50`

Header: `X-API-Key: PBM_YOUR_MERCHANT_KEY`

`checkout_page` হলো ওই key-তে assigned page-এর slug; একই key-তে একাধিক page থাকলে এটি বাধ্যতামূলক। `limit` 1–100, default 50। পরের page পেতে response-এর `next_cursor`-কে `before` query parameter হিসেবে পাঠান। History শুধু একই PBM key এবং নির্বাচিত Checkout Page-এর records ফেরত দেয়। Response item-এ `order_id`, `user_id`, amount, currency, status, payment method, TxnID এবং timestamps থাকে। এটি read-only history query; কোনো payment status পরিবর্তন করে না।

```http
GET /api/geteway/transaction-history?checkout_page=main-store&limit=50
X-API-Key: PBM_YOUR_MERCHANT_KEY
```

Paid status-এর authoritative confirmation-এর জন্য `GET /api/geteway/status` বা signed `payment.paid` webhook যাচাই করুন; history list-কে real-time settlement proof হিসেবে ব্যবহার করবেন না।


## Admin Live Checkout Preview (v4.9.4)
Admin → Payment Links → প্রতিটি Checkout Page-এর পাশে **Live Preview · Secure** চাপুন। এটি authenticated Admin session-এর মধ্যে একই Checkout renderer দিয়ে profile-এর বর্তমান logo, brand, enabled method, receiving account ও instruction দেখায়। Preview-তে কোনো কাল্পনিক invoice, user ID, customer, amount বা payment reference দেখানো হয় না; কারণ preview-তে বাস্তব order/payment session নেই। Firebase payment session তৈরি হয় না এবং Verify/Cancel request পাঠানো হয় না। বাস্তব Checkout-এ Create Payment API থেকে পাওয়া আসল order/user/amount দেখানো হবে। Preview URL অন্য কাউকে share করবেন না; Admin login ছাড়া এটি খুলবে না।

## Android server-side sender verification
Android SMS Collector সম্ভাব্য bKash/Nagad/Rocket SMS raw body-সহ backend-এ পাঠায়। Final trust ও parsing PHP backend-এর exact SMS sender allowlist এবং PHP parser নির্ধারণ করে। Batch response-এ `sender_verified`, `sender_trust_result`, `server_method`, `parser_status`, `server_parse_ok`, `transaction_saved` ও `duplicate_transaction` থাকে; Android Dashboard সর্বশেষ সার্ভার-যাচাই দেখায়।

## Android external checkout browser helper
Merchant Android integration create-payment response-এর `payment_url` ব্যবহার করবে। `BridgeApiClient.openCheckoutResponseInExternalBrowser(context, response)` শুধু configured Gateway host-এর HTTPS `/pay` URL-ই Android external browser chooser-এ খুলবে।

## Bangla QR status
Bangla QR default-এ disabled। Real bKash/Nagad/Rocket QR incoming SMS sample ও live Collector test ছাড়া QR-কে verified বা production-ready হিসেবে enable করবেন না। QR verification কেবল server parser-এর `bangla_qr_payment` transaction type এবং incoming credit record match হলে সফল হতে পারে।


## Website iframe and external-link setup

Add the exact HTTPS website host in Admin → Checkout Pages → Allowed website domains before embedding `/pay` in an iframe. The `/pay` route only allows configured domains; Admin/API routes stay non-embeddable. Telegram and Android should use the returned payment_url as a normal external URL. Set `PB_PUBLIC_BASE_URL=https://payment-gateway.go.altare.global` on the Gateway deployment.


## Checkout link ব্যবহার — Bot / Website

`https://payment-gateway.go.altare.global/pay?trackingNumber={trackingNumber}` শুধু URL pattern, এটি সরাসরি কোনো payment request তৈরি করে না। Merchant server থেকে `POST /api/geteway/create-payment`-এ PBM key দিয়ে request পাঠান এবং response-এর `payment_url` ব্যবহার করুন। Telegram-এ URL-টি `InlineKeyboardButton("Pay Now", url=payment_url)`-এ দিন। Website-এ server-side redirect বা `<a href>` দিন। iframe ব্যবহার করলে Checkout Page-এর Allowed website domains-এ exact HTTPS host যোগ করুন এবং নতুন session তৈরি করুন।
