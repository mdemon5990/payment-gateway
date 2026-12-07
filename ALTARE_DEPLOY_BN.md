# Altare Deployment — Payment Gateway Backend v4.4.7

## Existing deployment
- GitHub: `mdemon5990/payment-gateway`
- GHCR: `ghcr.io/mdemon5990/payment-gateway:latest`
- HTTPS: `https://payment-gateway.go.altare.global`
- Container port: `10000`

Upload updated Backend files to the existing GitHub repository, update `.github/workflows/publish-image.yml` if included, wait for successful Actions, then redeploy the existing Altare Docker App. Do not create a new Firebase project or delete existing production data.

## Required Altare Variables
```text
PB_FIREBASE_DATABASE_URL=https://getway-2551b-default-rtdb.firebaseio.com
PB_FIREBASE_SERVICE_ACCOUNT_JSON=PASTE_COMPLETE_SERVICE_ACCOUNT_JSON
PB_KEY_PEPPER=KEEP_THE_EXACT_EXISTING_PRODUCTION_VALUE
ADMIN_USERNAME=CHOOSE_ADMIN_USERNAME
ADMIN_PASSWORD=SET_A_LONG_UNIQUE_PASSWORD
PB_PUBLIC_BASE_URL=https://payment-gateway.go.altare.global
```

Optional: `PB_WEBHOOK_DISPATCH_SECRET` only if an external cron/service will trigger webhook retries.

Remove obsolete variables after deployment: `PB_ADMIN_USERNAME`, `PB_ADMIN_PASSWORD`, `PB_ANDROID_PACKAGE_NAME`, `PB_API_MAX_REQUESTS_PER_MINUTE`, `PB_API_DEFAULT_RATE_LIMIT_PER_MINUTE`, and `PB_APP_DEFAULT_RATE_LIMIT_PER_MINUTE`. Admin credentials now use `ADMIN_USERNAME` and `ADMIN_PASSWORD`. Package name and rate limits are source constants, not ENV.

## Fixed source configuration
- Android package: `Payment.geteway.com`.
- Hard rate-limit ceiling: 6000 requests/minute per API key.
- Default App Upload and Verification API rate limit: 6000/minute.
- Admin may configure each key from 10 to 6000/minute. A key shared across 20 phones shares one quota.

## Admin access protection
`/admin` shows only the sign-in page to unauthenticated users. Dashboard HTML/data and every POST action are protected by server-side session state and CSRF validation. Session cookie: HttpOnly, Secure on HTTPS, SameSite=Strict. Idle timeout: 30 minutes; absolute session lifetime: 12 hours. Admin ENV values are required; there is no default credential.

The PHP source remains server-side. HTML/CSS/JS that a browser must render cannot be made invisible to that authenticated browser; never place credentials, private keys, or API secrets in rendered HTML/JavaScript.

## Capacity and multi-device notes
- 24 SMS records are sent in one authenticated batch request; each item is idempotently processed and acknowledged.
- Twenty phones can share one PBU key; all devices using the same key share its rate limit. Set key limit from Admin → API & Keys.
- 6000/minute is a code-level throttle ceiling, not a measured or guaranteed Altare/Firebase throughput.
- The current file/`flock` token bucket is shared by PHP workers within one container only. If you scale to multiple replicas, a shared Redis/Valkey limiter is required for a global per-key limit.
- Roll out to 2 phones, then 5, then 10 and 20. Watch API latency, 429/5xx rate, pending queues, Firebase write latency and Altare CPU/RAM. Zero errors cannot be promised across different phone/OEM/network conditions.

## Health checks
```text
https://payment-gateway.go.altare.global/healthz
https://payment-gateway.go.altare.global/api/health
```
Expect `/api/health` to return `configured:true`, `firebase:true` and the configured public URL.
