# Website Integration Guide

All merchants use the Gateway's own `/api/geteway/` API and an Admin-generated PBM key. Every website gets its own Checkout Page and separate logo/numbers/settings. One PBM key can be assigned to multiple pages; each request selects its site using the `checkout_page` slug. The key stays on the merchant's server.

## Merchant user identity and Add Money

Gateway merchant website-এর login session access করে না। Merchant PHP backend logged-in user's ID নিজের `$_SESSION['user_id']` অথবা database থেকে সংগ্রহ করবে। Browser থেকে কেবল user-entered amount নিতে পারে; server সেটি validate করে নিজের database-এ pending order বানাবে এবং trusted amount, order ID ও authenticated user ID Gateway-তে পাঠাবে। Gateway-এর `user_id` field-এ merchant website-এর user ID থাকে, Gateway-এর নিজস্ব user ID নয়। `user_id` না পাঠালে payment create reject হবে; order ID থেকে user ID বানানো হয় না। PBM key কখনো browser-এ যাবে না।

## Payment initiation and verification boundary

এই project-এ bKash, Nagad বা Rocket-এর কোনো provider payment API নেই। Gateway payment session তৈরি করে এবং Hosted Checkout-এ configured receiving number ও Personal/Agent নির্দেশনা দেখায়। Customer নিজে MFS app থেকে টাকা পাঠায় ও TxnID দেয়। Android SMS collector-এর incoming SMS Firebase-এ sync হলে backend raw SMS থেকে credit direction, method, amount ও TxnID verify করে। এই matching সফল হলেই payment `paid` হবে এবং HMAC-signed merchant webhook পাঠানো হবে। Customer-এর TxnID input, browser return বা QR display success proof নয়।

## PHP / Custom Website

1. Create a Checkout Page for the domain and configure that page's numbers/logo/methods.
2. Assign the existing shared PBM key to this page (repeat for other pages; do not create a different key unless isolation is required).
3. In the merchant server, authenticate the user, validate the amount the user entered, create a pending local order and use the trusted order amount.
4. Call `POST /api/geteway/create-payment` with `checkout_page: 'your-page-slug'` and redirect to `payment_url`. The same PBM key may be assigned to multiple pages; the page slug is required on each create/preflight request, and on v1 invoice lookup when multiple pages are assigned.
5. Store `pp_id` and `order_id` in the merchant database.
6. On `payment.paid`, verify the HMAC and call the Gateway status endpoint before fulfilling.

See the complete cURL/PHP example in `API_GUIDE_BN.md`.

## WordPress / WooCommerce

Create a server-side WooCommerce payment gateway method. Use the WooCommerce order ID as `order_id`, read `get_total()` from the server-side order object, save `pp_id` in order meta and return a redirect result using `payment_url`. The callback should validate `X-PB-Signature`, `X-PB-Timestamp` and `X-PB-Delivery`; then verify status before `payment_complete()`. The source package contains integration instructions, not a ready-to-install official WooCommerce plugin.

## WHMCS

Create a gateway module that uses the invoice ID as `order_id`, amount from the WHMCS invoice record and user ID from the local client record. Save `pp_id` against the invoice. The callback should verify the signed webhook and call invoice status before `addInvoicePayment()`. Protect against duplicate delivery IDs.

## SMM Panel / Wallet System

Create a unique add-funds invoice for each funding attempt. Validate the user-entered amount on your server, use the authenticated panel user ID as `user_id`, and pass the website's assigned page slug as `checkout_page`. Do not credit the wallet on the browser return. On webhook, validate HMAC, invoice, amount, status and delivery ID, then run a database transaction with a unique TxnID/invoice constraint. Call `/api/geteway/transaction-status` for reconciliation.

## Laravel

```php
$response = Http::withHeaders([
    'X-API-Key' => config('services.payment_gateway.key'),
    'Accept' => 'application/json'
])->post('https://payment-gateway.go.altare.global/api/geteway/create-payment', $payload);

if (!$response->successful() || !$response->json('payment_url')) {
    throw new RuntimeException($response->json('message', 'Checkout could not be created.'));
}

return redirect()->away($response->json('payment_url'));
```

Keep the key in server `.env` or a secret manager, never in Blade/JS. Use a queued job for webhook processing.

## SDK / Other Platforms

The API is HTTPS + JSON and can be used from Node.js, Python, Java, .NET, WHMCS, custom CMS and other server environments. Keep PBM keys on the server. Use a unique order ID and idempotent webhook handling.


## Transaction History API

`GET /api/geteway/transaction-history?checkout_page=your-page-slug&limit=50` with `X-API-Key: PBM_...` returns only that key's selected Checkout Page transactions. Use `next_cursor` as `before` to fetch the next page. Keep the same `checkout_page` selector for every page of results.


## Embed Checkout in a Website (iframe)

The public gateway root currently uses `X-Frame-Options: DENY` for Admin and other routes. The hosted payment page now removes that global header only for `/pay` and sends a strict CSP `frame-ancestors` allowlist built from the selected Checkout Page's `allowed_domains`. Add only the merchant website host (for example `shop.example.com`, without `https://` or a path) in Admin → Checkout Pages → Edit → Allowed website domains for embedded checkout. Redeploy after saving. A domain not in that list cannot embed the checkout.

For Telegram bots and Android apps, do not use an iframe: use the returned `payment_url` as an external URL button/browser link. For a normal website, the safest and simplest option is a top-level redirect or `<a href>` link; iframe embedding is optional. If a website shows “refused to connect”, check whether it uses an iframe and register that exact HTTPS host in Allowed website domains.

Set Altare `PB_PUBLIC_BASE_URL` to `https://payment-gateway.go.altare.global` so new API responses use the public HTTPS domain.

## One Payment URL for Telegram / Website / App

`POST /api/geteway/create-payment` returns one complete unique `payment_url`, such as `https://payment-gateway.go.altare.global/pay?trackingNumber={trackingNumber}`. The `trackingNumber` is a 256-bit random token bound server-side to the PBM merchant key, checkout page, user ID, invoice/order ID, amount and customer metadata. That exact URL is the only customer link to share. Normal GET opens the checkout page; the checkout page uses the same URL path with `X-PB-Checkout-Action: status` (GET), `verify` (POST) and `cancel` (POST). Put the returned URL into an HTML `<a href>` or Telegram inline keyboard button. The Gateway does not require a separate customer verify URL. `checkout_url` is a same-value legacy response alias only.

একটি স্থির `/pay?trackingNumber={trackingNumber}` pattern কপি করে সরাসরি ব্যবহার করলে কোনো order session তৈরি হয় না; `trackingNumber` Gateway-এর Create Payment response থেকে নিতে হবে।

A fixed URL without a `pp_id` cannot identify a particular customer, order or amount. The merchant's server must create the order-bound payment session first and then share the returned `payment_url`. The PBM secret never goes in the customer link.


## Telegram Bot (Python)

Telegram update-এর authenticated `from.id` থেকে user ID নিন। Bot backend-এ invoice তৈরি করে Gateway-তে server-to-server Create Payment কল করবে; API key bot message বা Inline Keyboard-এ যাবে না।

```python
import requests
from telegram import InlineKeyboardButton, InlineKeyboardMarkup

GATEWAY_BASE = "https://payment-gateway.go.altare.global"
PBM_KEY = "READ_FROM_SERVER_ENV"

def create_user_payment(update, context, invoice_id, amount):
    telegram_user_id = str(update.effective_user.id)
    payload = {
        "checkout_page": "main-store",
        "invoice_id": invoice_id,
        "user_id": telegram_user_id,
        "amount": amount,
        "currency": "BDT",
        "customer_name": update.effective_user.full_name or "Telegram Customer",
        "description": "Telegram wallet deposit",
        "metadata": {"source": "telegram", "telegram_user_id": telegram_user_id}
    }
    response = requests.post(
        GATEWAY_BASE + "/api/geteway/create-payment",
        headers={"X-API-Key": PBM_KEY, "Content-Type": "application/json"},
        json=payload,
        timeout=20
    )
    response.raise_for_status()
    payment = response.json()
    if not payment.get("status") or not payment.get("payment_url"):
        raise RuntimeError(payment.get("message", "Payment session creation failed"))
    keyboard = InlineKeyboardMarkup([[InlineKeyboardButton("Pay Now", url=payment["payment_url"])]] )
    update.effective_message.reply_text("Your payment page is ready.", reply_markup=keyboard)
    return payment
```

`invoice_id` প্রতিটি deposit-এর জন্য merchant database-এ unique হতে হবে। একই invoice এবং একই payload retry করলে API আগের session ফেরাতে পারে; অন্য user/amount দিয়ে একই invoice reuse করলে conflict দেবে.

## Website

Website backend login session/database থেকে `user_id`, invoice ID ও verified amount নেবে, Gateway Create Payment API call করবে এবং response-এর `payment_url`-এ `303` redirect করবে। Browser JavaScript-এ PBM key রাখা যাবে না.

## Android App

Android app নিজের authenticated merchant backend-কে invoice/amount পাঠাবে। Merchant backend user ID নিজের session থেকে নির্ধারণ করে Gateway-তে Create Payment করবে। App শুধু response-এর `payment_url` খুলবে; APK-তে PBM secret রাখা যাবে না.

## Payment lookup in Admin

Admin → Payment Links-এ সাম্প্রতিক 100টি checkout session দেখা যাবে। Invoice/Order ID, User ID, Customer, Merchant Reference, TxnID, Method, Status বা tracking token দিয়ে search করুন। `Check / Open` নির্দিষ্ট payment page খুলবে; `Copy URL` একই exact customer URL copy করবে।


## Android থেকে বাইরের Browser-এ Hosted Checkout
Payment create করার কাজ Merchant backend-এ করুন। API response-এর `payment_url` Android-এ দিলে `BridgeApiClient.openCheckoutResponseInExternalBrowser(context, response)` ব্যবহার করুন। Helper কেবল configured Gateway host, HTTPS protocol ও `/pay` path গ্রহণ করে। Frontend/API key Android app-এ hardcode করবেন না।


## নিরাপদ API Key ব্যবহার (v4.9.4)
PBM Merchant API Key কখনো `https://gateway/{key}` URL, query string, Browser JavaScript বা Android APK-তে রাখবেন না। Merchant server থেকে `X-API-Key` header-এ `POST /api/geteway/create-payment` call করুন। `/api/verify`-এর পুরোনো GET flow PBV key দিয়ে সরাসরি TxnID যাচাই করে; এটি Hosted Checkout link তৈরি করে না। Hosted Checkout-এর জন্য returned `payment_url`-ই customer-এর একমাত্র link।


## Checkout Page Link Bot-এ যুক্ত করার ধাপ

1. Admin → Checkout Pages-এ Checkout Page তৈরি ও enable করুন।
2. Admin → API & Keys-এ PBM Merchant API key তৈরি করে ওই Checkout Page assign করুন।
3. Bot backend environment-এ `PAYMENT_GATEWAY_BASE_URL`, `PAYMENT_GATEWAY_PBM_KEY` এবং `PAYMENT_GATEWAY_CHECKOUT_PAGE` রাখুন।
4. Telegram-এর `from.id` থেকে user ID নিন; নিজের database-এ unique invoice/order ID তৈরি করুন।
5. Bot backend থেকে `POST /api/geteway/create-payment`-এ `X-API-Key` header দিয়ে `checkout_page`, `order_id`, `user_id`, `amount` পাঠান।
6. Response-এর `payment_url` নিয়ে Telegram Inline URL Button তৈরি করুন: `InlineKeyboardButton("Pay Now", url=payment["payment_url"])`।
7. Bot message বা button-এ PBM key নয়, শুধু returned `payment_url` যাবে। একই URL-এ customer Checkout খুলবে; আলাদা verify URL বানাতে হবে না।

সাধারণ Telegram button, Website link/redirect এবং Android external browser-এর জন্য Allowed Domains সেট করার দরকার নেই। শুধু website-এর ভিতরে iframe ব্যবহার করলে Admin → Checkout Pages → Edit-এ নিজের HTTPS host (যেমন `shop.example.com`) Allowed website domains-এ দিন।


## “Refused to connect” সমাধান

Telegram Inline URL Button, সাধারণ `<a href>` এবং top-level browser redirect-এ Checkout খুলুন; iframe ব্যবহার করবেন না। iframe প্রয়োজন হলে Admin → Checkout Pages → Edit-এ customer page যে exact hostname থেকে embed হবে সেটি Allowed website domains-এ যোগ করুন (যেমন `shop.example.com`, `www.shop.example.com` আলাদা hostname)। Save করার পরে নতুন payment session তৈরি করে নতুন `payment_url` ব্যবহার করুন, কারণ পুরোনো session তার আগের Checkout settings snapshot ধরে রাখে। Admin ও Admin Preview ইচ্ছাকৃতভাবেই iframe-এ খোলা যাবে না।
