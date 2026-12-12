# Website Integration Guide

All merchants use the Gateway's own `/api/geteway/` API and an Admin-generated PBM key. Every website gets its own Checkout Page and key. The key stays on the merchant's server.

## PHP / Custom Website

1. Create a Checkout Page for the domain.
2. Bind a PBM key to the page.
3. In the merchant server, create an order using the real server-side amount.
4. Call `POST /api/geteway/create-payment` and redirect to `checkout_url`.
5. Store `pp_id` and `order_id` in the merchant database.
6. On `payment.paid`, verify the HMAC and call the Gateway status endpoint before fulfilling.

See the complete cURL/PHP example in `API_GUIDE_BN.md`.

## WordPress / WooCommerce

Create a server-side WooCommerce payment gateway method. Use the WooCommerce order ID as `order_id`, read `get_total()` from the server-side order object, save `pp_id` in order meta and return a redirect result using `checkout_url`. The callback should validate `X-PB-Signature`, `X-PB-Timestamp` and `X-PB-Delivery`; then verify status before `payment_complete()`. The source package contains integration instructions, not a ready-to-install official WooCommerce plugin.

## WHMCS

Create a gateway module that uses the invoice ID as `order_id`, amount from the WHMCS invoice record and user ID from the local client record. Save `pp_id` against the invoice. The callback should verify the signed webhook and call invoice status before `addInvoicePayment()`. Protect against duplicate delivery IDs.

## SMM Panel / Wallet System

Create a unique add-funds invoice for each funding attempt. Pass the panel user ID as `user_id`. Do not credit the wallet on the browser return. On webhook, validate HMAC, invoice, amount, status and delivery ID, then run a database transaction with a unique TxnID/invoice constraint. Call `/api/geteway/transaction-status` for reconciliation.

## Laravel

```php
$response = Http::withHeaders([
    'X-API-Key' => config('services.payment_gateway.key'),
    'Accept' => 'application/json'
])->post('https://payment-gateway.go.altare.global/api/geteway/create-payment', $payload);

if (!$response->successful() || !$response->json('checkout_url')) {
    throw new RuntimeException($response->json('message', 'Checkout could not be created.'));
}

return redirect()->away($response->json('checkout_url'));
```

Keep the key in server `.env` or a secret manager, never in Blade/JS. Use a queued job for webhook processing.

## SDK / Other Platforms

The API is HTTPS + JSON and can be used from Node.js, Python, Java, .NET, WHMCS, custom CMS and other server environments. Keep PBM keys on the server. Use a unique order ID and idempotent webhook handling.
