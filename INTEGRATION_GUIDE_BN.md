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


## One Payment URL for Telegram / Website / App

`POST /api/geteway/create-payment` returns one complete unique `payment_url`, such as `https://payment-gateway.go.altare.global/pay?trackingNumber={trackingNumber}`. The `trackingNumber` is a 256-bit random token bound server-side to the PBM merchant key, checkout page, user ID, invoice/order ID, amount and customer metadata. That exact URL is the only customer link to share. Normal GET opens the checkout page; the checkout page uses the same URL path with `X-PB-Checkout-Action: status` (GET), `verify` (POST) and `cancel` (POST). Put the returned URL into an HTML `<a href>` or Telegram inline keyboard button. The Gateway does not require a separate customer verify URL. `checkout_url` is a same-value legacy response alias only.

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

Android app নিজের authenticated merchant backend-কে invoice/amount পাঠাবে। Merchant backend user ID নিজের session থেকে নির্ধারণ করে Gateway-তে Create Payment করবে। App শুধু response-এর `payment_url` খুলবে; APK-তে PBM secret রাখা যাবে না। Customer-কে Gateway-এর hosted Checkout page-এ পাঠাতে Android-এ default browser / system handler খুলুন:

```java
Intent openCheckout = new Intent(Intent.ACTION_VIEW, Uri.parse(paymentUrl));
openCheckout.addCategory(Intent.CATEGORY_BROWSABLE);
startActivity(openCheckout);
```

`paymentUrl` অবশ্যই merchant backend থেকে HTTPS response-এ পাওয়া exact `payment_url` হবে। APK-তে static payment URL, receiving number, PBM key বা Firebase credential hardcode করবেন না। Browser-এ Gateway-এর নিজের Checkout template খুলবে; merchant app-এর ভেতরে দ্বিতীয় কোনো payment form বানাতে হবে না।

## একই hosted page সব জায়গায় ব্যবহার

Website, WordPress, SMM panel, Telegram bot, Android app বা অন্য যেকোনো client-এর জন্য আলাদা checkout HTML বানাবেন না। প্রতিবার merchant backend-এ authenticated order তৈরি করে `POST /api/geteway/create-payment` call করুন; response-এর unique `payment_url` customer-কে দিন। Website-এ `303 Location: payment_url`, Telegram-এ inline keyboard-এর URL button, Android-এ `Intent.ACTION_VIEW` ব্যবহার করুন। এই URL-এ যে page খুলবে সেটি Admin-এ selected Checkout Page-এর brand, logo, support contact, bKash/Nagad/Rocket receiver, Personal/Agent number, holder name, payment instructions এবং enabled QR option snapshot থেকে render হবে।

Admin-এ number/branding বদলালে নতুন payment session-এ নতুন তথ্য যাবে। আগে তৈরি করা payment URL-এ session snapshot অপরিবর্তিত থাকবে—এতে customer payment করার মাঝপথে receiving number বদলে যায় না। পুরোনো ভুল নম্বরের session থাকলে সেটি cancel/expire করে নতুন payment link তৈরি করুন। Static Bangla QR চালু করার আগে Admin-এ allowlisted sender ID এবং সেই collector SIM-এ পাওয়া বাস্তব receipt SMS sample দিয়ে parser test করতে হবে; শুধু QR image upload করলেই স্বয়ংক্রিয় payment verification নিশ্চিত হয় না।

Customer phone/email/WhatsApp field gateway API-তে পাঠাবেন না; legacy alias পাঠালেও API এখন সেগুলো discard করে। Merchant-এর Support tab-এ দেখানো support phone/WhatsApp/email আলাদা page setting।

## Payment lookup in Admin

Admin → Payment Links-এ সাম্প্রতিক 100টি checkout session দেখা যাবে। Invoice/Order ID, User ID, Customer, Merchant Reference, TxnID, Method, Status বা tracking token দিয়ে search করুন। `Check / Open` নির্দিষ্ট payment page খুলবে; `Copy URL` একই exact customer URL copy করবে।
