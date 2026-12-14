# Altare Deployment — Payment Gateway 4.8.7

## Environment Variables

```text
PB_FIREBASE_DATABASE_URL=https://YOUR-PROJECT-default-rtdb.firebaseio.com
PB_FIREBASE_SERVICE_ACCOUNT_JSON=YOUR_FULL_SERVICE_ACCOUNT_JSON
PB_KEY_PEPPER=KEEP_THE_EXISTING_PRODUCTION_VALUE
ADMIN_USERNAME=YOUR_ADMIN_USERNAME
ADMIN_PASSWORD=YOUR_STRONG_ADMIN_PASSWORD
PB_PUBLIC_BASE_URL=https://payment-gateway.go.altare.global
TZ=Asia/Dhaka
```

Optional: `PB_WEBHOOK_DISPATCH_SECRET` only when using the protected manual webhook retry dispatcher. Do not add old `PB_ADMIN_USERNAME` or `PB_ADMIN_PASSWORD`. Keep the exact existing `PB_KEY_PEPPER` so saved PBU/PBV/PBM keys continue to validate.

## Docker Image

```text
ghcr.io/mdemon5990/payment-gateway:v4.8.7
```

Altare Docker App internal port: `10000`. Use the existing App and Firebase project. Keep the production HTTPS domain unchanged.

## GitHub

1. Upload the files in `Backend/` to the repository's `Backend/` folder, or use the flat Backend upload pack at repository root if the current workflow detects flat layout.
2. Keep `.github/workflows/publish-image.yml` at the exact repository path.
3. Commit and wait for every PHP syntax/test and Docker publication step to succeed.
4. Redeploy the exact `v4.8.7` image in the existing Altare Docker App.

একটি shared PBM key-এর secret compromise হলে ওই key-তে assigned সব website ঝুঁকিতে পড়বে। আলাদা security boundary দরকার হলে আলাদা PBM key ব্যবহার করুন।

## Firebase Rules

Merge the indexes from `Firebase_LOCKED_RULES.json` into the existing Realtime Database rules. Preserve existing `.read:false` and `.write:false` security rules. Do not overwrite current rules without merging any app-specific paths needed by your deployment.

## Create Independent Checkout Pages for Websites

1. Admin → Checkout Pages → Create a checkout page.
2. Enter a unique name and URL slug. Add allowed website domains (recommended).
3. Configure bKash/Nagad/Rocket Personal/Agent receiving numbers, collector SIM numbers, SMS sender IDs, instructions, logo and page brand.
4. Enable the page and at least one valid payment option.
5. Admin → API & Keys → Create Merchant API Key; choose the Checkout Page.
6. Copy the PBM key and webhook secret into that website's server-side secret manager. Never place them in frontend JavaScript or Android APK.
7. Use the PBM key to call `/api/geteway/create-payment`; redirect the customer to the returned `payment_url`.

একটি PBM Merchant API Key একাধিক Checkout Page-এ assign করা যাবে। প্রতিটি website-এর জন্য আলাদা page তৈরি করুন; একই key-তে সব page নির্বাচন করুন। প্রতিটি create/test request-এ `checkout_page` হিসেবে সংশ্লিষ্ট page-এর slug পাঠান। একাধিক page assigned থাকলে selector ছাড়া request reject হবে। Page-specific order ID index আলাদা থাকে। একটি shared key compromise হলে assigned সব site প্রভাবিত হতে পারে; isolation চাইলে আলাদা key তৈরি করুন। Disable করা page নতুন payment নেয় না; existing session expiry পর্যন্ত snapshot settings-এ চলে। Number update নতুন session-এ প্রযোজ্য হবে।

## Health Checks

```text
https://payment-gateway.go.altare.global/healthz
https://payment-gateway.go.altare.global/api/health
https://payment-gateway.go.altare.global/admin
```

Expected `/api/health`: `ok:true`, `configured:true`, `firebase:true`, `backend_version:4.8.7`.

## Operational Limits

The rate limiter hard cap is 6,000 requests/minute per API key, not a throughput guarantee. The Docker image currently configures 12 Apache PHP workers. Actual throughput depends on the Altare CPU/RAM pool, request duration, Firebase latency and simultaneous apps. Do not run an unrestricted stress test against live payment routes.

## Refund Policy

Refund endpoint records a request. Actual bKash/Nagad/Rocket payout is manual; Admin records the real reference before marking it refunded. No automatic disbursement API is present.


## Previous checkout changes (4.8.6)

- Customer checkout has a responsive mobile/desktop two-column layout.
- Method and Personal/Agent account selection are separate steps.
- Copy feedback, QR zoom/save, transaction progress and paid confirmation are included.
- `GET /api/checkout/public-status?session_id=...` is a customer-safe session-only status endpoint. It is rate-limited and reveals the TxnID only after the saved status is `paid`.
- `POST /api/geteway/test-request` validates a sample Create Payment request against the assigned page without creating a checkout session or writing payment data. It still requires an active PBM Merchant API key.
- Admin Checkout Pages are numbered and the editor loads only for the selected page to reduce page size.

## Altare Docker start checks

Use Docker App port `10000` and the image tag above. Leave the image start command empty so its `apache2ctl configtest && exec apache2-foreground` command is used. The container health check uses `GET /healthz`. In the console, a line `Stop requested` followed by `exit code 0` indicates a graceful stop signal, not a PHP fatal error. Check the app power controls, deploy history and event timeline if it stops immediately after Apache starts.


## Previous update (4.8.6)

This release adds page-scoped `GET /api/geteway/transaction-history`, requires merchant `user_id` explicitly, and uses active Checkout Page sender allowlists when classifying incoming SMS. It does not add provider API calls: customer MFS transfers remain manual and Paid requires the verified incoming collector SMS.


## Previous Admin and GET Checkout Link behavior (4.8.6)

- Admin no longer performs a forced full-page refresh every 10 seconds. Use the browser refresh when a manual reload is needed.
- Checkout Pages shows a copyable GET customer URL pattern, GET redirect API pattern and HTML Pay Now anchor.
- Payment session creation remains server-to-server `POST /api/geteway/create-payment`; the returned `payment_url`/`pp_id` opens through GET. A stable page slug alone is not an order-specific payment link.
- Removed internal database/backend tagline text from the Admin layout.


## Payment URL v4.8.7 — one link for Telegram, Website and App

`POST /api/geteway/create-payment` returns a unique `payment_url`, for example `https://payment-gateway.go.altare.global/pay/{pp_id}`. Put this exact URL in a Telegram Inline Keyboard URL button, website anchor or app link. A normal GET opens the hosted checkout. The checkout page uses the same URL path internally with `X-PB-Checkout-Action: status` (GET), `verify` (POST) and `cancel` (POST). Do not create a static page link without `pp_id`: no order, user or amount exists until the server creates a payment session. `checkout_url` remains a response alias for old integrations; use `payment_url` in new integrations.

After GitHub Actions publishes the image, set Altare Docker App image to `ghcr.io/mdemon5990/payment-gateway:v4.8.7`, keep internal port `10000`, and redeploy. Confirm `/api/health` reports `backend_version:4.8.7`. If Admin still shows the old Hosted Checkout navigation and no Payment Links tab, the new image has not been deployed or the old app instance is still running.
