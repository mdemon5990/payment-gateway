# Altare Deployment — Payment Gateway 4.8.1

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
ghcr.io/mdemon5990/payment-gateway:v4.8.1
```

Altare Docker App internal port: `10000`. Use the existing App and Firebase project. Keep the production HTTPS domain unchanged.

## GitHub

1. Upload the files in `Backend/` to the repository's `Backend/` folder, or use the flat Backend upload pack at repository root if the current workflow detects flat layout.
2. Keep `.github/workflows/publish-image.yml` at the exact repository path.
3. Commit and wait for every PHP syntax/test and Docker publication step to succeed.
4. Redeploy the exact `v4.8.1` image in the existing Altare Docker App.

## Firebase Rules

Merge the indexes from `Firebase_LOCKED_RULES.json` into the existing Realtime Database rules. Preserve existing `.read:false` and `.write:false` security rules. Do not overwrite current rules without merging any app-specific paths needed by your deployment.

## Create Independent Checkout Pages for Websites

1. Admin → Checkout Pages → Create a checkout page.
2. Enter a unique name and URL slug. Add allowed website domains (recommended).
3. Configure bKash/Nagad/Rocket Personal/Agent receiving numbers, collector SIM numbers, SMS sender IDs, instructions, logo and page brand.
4. Enable the page and at least one valid payment option.
5. Admin → API & Keys → Create Merchant API Key; choose the Checkout Page.
6. Copy the PBM key and webhook secret into that website's server-side secret manager. Never place them in frontend JavaScript or Android APK.
7. Use the PBM key to call `/api/geteway/create-payment`; redirect the customer to the returned `checkout_url`.

Create one page/key pair per independent website. Disable a page to stop new payment sessions; existing sessions keep their settings snapshot until expiry. Updating a number affects new sessions, not already-open sessions.

## Health Checks

```text
https://payment-gateway.go.altare.global/healthz
https://payment-gateway.go.altare.global/api/health
https://payment-gateway.go.altare.global/admin
```

Expected `/api/health`: `ok:true`, `configured:true`, `firebase:true`, `backend_version:4.8.1`.

## Operational Limits

The rate limiter hard cap is 6,000 requests/minute per API key, not a throughput guarantee. The Docker image currently configures 12 Apache PHP workers. Actual throughput depends on the Altare CPU/RAM pool, request duration, Firebase latency and simultaneous apps. Do not run an unrestricted stress test against live payment routes.

## Refund Policy

Refund endpoint records a request. Actual bKash/Nagad/Rocket payout is manual; Admin records the real reference before marking it refunded. No automatic disbursement API is present.
