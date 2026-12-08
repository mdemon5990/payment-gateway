# Altare Deployment — Payment Gateway Backend 4.5.5

## Existing service
- GitHub: `mdemon5990/payment-gateway`
- GHCR: `ghcr.io/mdemon5990/payment-gateway:latest`
- HTTPS: `https://payment-gateway.go.altare.global`
- Container port: `10000`

Upload the Backend source to the existing GitHub repository, keep `.github/workflows/publish-image.yml` at that exact path, commit, wait for successful Actions, then redeploy the existing Altare Docker App. Do not create a new Firebase project or delete production data.

## Required Altare Variables

```text
PB_FIREBASE_DATABASE_URL=https://getway-2551b-default-rtdb.firebaseio.com
PB_FIREBASE_SERVICE_ACCOUNT_JSON=PASTE_COMPLETE_SERVICE_ACCOUNT_JSON
PB_KEY_PEPPER=KEEP_THE_EXACT_EXISTING_PRODUCTION_VALUE
ADMIN_USERNAME=CHOOSE_ADMIN_USERNAME
ADMIN_PASSWORD=SET_A_LONG_UNIQUE_PASSWORD
PB_PUBLIC_BASE_URL=https://payment-gateway.go.altare.global
```

Optional: `PB_WEBHOOK_DISPATCH_SECRET` only when an external dispatcher will invoke the merchant webhook retry route. Keep the existing Firebase Service Account and `PB_KEY_PEPPER`. Never put any secret in GitHub or the Android APK.

Remove obsolete ENV names if still present: `PB_ADMIN_USERNAME`, `PB_ADMIN_PASSWORD`, `PB_ANDROID_PACKAGE_NAME`, `PB_API_MAX_REQUESTS_PER_MINUTE`, `PB_API_DEFAULT_RATE_LIMIT_PER_MINUTE`, and `PB_APP_DEFAULT_RATE_LIMIT_PER_MINUTE`. Admin credentials use `ADMIN_USERNAME` and `ADMIN_PASSWORD`. Package name and rate limits are code constants.

## Fixed source configuration
- Android package: `Payment.geteway.com`.
- Android version: `1.1.3`; version code `114`.
- Hard rate limit: 6000 requests/minute per API key.
- Default App Upload and Verification key limit: 6000/minute.
- Admin may set individual key limits from 10 to 6000/minute.
- Devices sharing one API key share that key's quota.

## Admin protection
`/admin` returns only the sign-in page to unauthenticated visitors. Dashboard HTML/data and POST actions require server-side session authentication and CSRF validation. Session cookies are HttpOnly, Secure over HTTPS and SameSite Strict. Idle expiry is 30 minutes; maximum session lifetime is 12 hours. No default credentials exist.

The PHP implementation stays server-side. HTML/CSS/JavaScript necessary to render the authenticated Admin page is visible to that authenticated browser; do not place server credentials, private keys or API secrets in rendered code.

## Multi-device SMS processing
- Android stores each received SMS in its local SQLite queue before upload.
- Up to 24 messages are sent in one authenticated batch request.
- Every item has a stable idempotency key and is acknowledged individually.
- Only acknowledged items are removed from the local queue.
- Network failures use retry with exponential backoff.
- Twenty phones may share one PBU key; all share that key's limit.
- 6000/minute is a software rate-limit ceiling, not measured or guaranteed real-world throughput.
- The current `flock` token bucket is shared by PHP workers inside one container. Multiple app replicas require shared Redis/Valkey for a global rate limit.
- Roll out to 2 phones, then 5, 10 and 20. Monitor p95 latency, 429/5xx rate, pending queue, Firebase write latency and Altare CPU/RAM.

## Atomic TxnID use
A method-independent Firebase create-only claim is used for each normalized TxnID. Concurrent requests compete for one claim; only its winner can consume the payment. Admin release is audited and uses ETag compare-and-swap. Releasing an already consumed payment can cause duplicate credit in an external merchant system; only release after manual reconciliation.

## Health checks

```text
https://payment-gateway.go.altare.global/healthz
https://payment-gateway.go.altare.global/api/health
```

Expected live configuration: `/api/health` returns `configured:true`, `firebase:true`, and the configured public URL.

## Firebase Realtime Database query indexes

Admin-এ Firebase HTTP 400 query error এলে response-এর path ও Firebase error detail দেখুন। `Index not defined` / `orderBy` error হলে এই repository-র `Firebase_LOCKED_RULES.json`-এর `.indexOn` entries আপনার Firebase Console → Realtime Database → Rules-এ merge করে Publish করুন। সম্পূর্ণ existing rules অন্ধভাবে replace করবেন না; নিজের `.read` / `.write` policy অক্ষত রেখে প্রয়োজনীয় index যোগ করুন। প্রয়োজনীয় indexes: `payment_transactions.created_at`, `payment_transactions.received_at_ms`, `sms_messages.created_at`, `sms_messages.received_at_ms`, `duplicate_events.created_at`, `checkout_sessions.created_at`, `checkout_webhooks.created_at`, `checkout_webhooks.status`, `system_logs.created_at`।
