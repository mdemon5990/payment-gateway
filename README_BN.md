# Payment Gateway Backend v4.4.7

PHP 8.3 + Apache + Firebase Realtime Database. Android package: `Payment.geteway.com`, app version `1.1.1` (versionCode 111).

- Altare HTTPS: `https://payment-gateway.go.altare.global`, container port `10000`.
- GHCR: `ghcr.io/mdemon5990/payment-gateway:latest`.
- Fixed source configuration: package name `Payment.geteway.com`; API hard ceiling `6000/minute`; default App and Verification API limits `6000/minute`. These are code constants, not hosting ENV variables.
- Admin login requires both `ADMIN_USERNAME` and `ADMIN_PASSWORD` environment variables. All `/admin` dashboard HTML/data/actions are rendered/served only after a valid server-side session. Login session uses CSRF, secure HttpOnly SameSite=Strict cookie, 30-minute idle expiry and 12-hour maximum lifetime.
- Browser-delivered HTML can always be inspected by an authenticated browser; PHP source and secrets are not sent to the browser. Admin data and actions are inaccessible without login.
- Android sends up to 24 SMS items per authenticated `POST /api/ingest/batch`; each item is independently acknowledged by `sms_key`. Duplicate retries are idempotent.
- Same PBU key shared across several phones shares the key's configured request quota. 6000/minute is an application cap, not a throughput guarantee.
- Location sharing is optional and not required for login, Connect, SMS or payment verification.

## Required routes
- `GET /healthz` — container liveness.
- `GET /api/health` — backend/Firebase configuration and reachability.
- `POST /api/app/validate` — PBU app login.
- `POST /api/heartbeat` — authenticated device heartbeat and optional location.
- `POST /api/ingest/batch` — authenticated batch SMS ingestion (1–24).
- `POST /api/ingest` — single-SMS compatibility endpoint.
- `POST /api/disconnect` — device disconnect.
- `GET|POST /api/verify` — PBV verification using `txnid`, `amount`, `method` as enabled per key.
- `/admin` — protected Admin login, dashboard, key management, monitoring and Error Logs.

## Altare ENV variables
Required: `PB_FIREBASE_DATABASE_URL`, `PB_FIREBASE_SERVICE_ACCOUNT_JSON`, existing `PB_KEY_PEPPER`, `ADMIN_USERNAME`, `ADMIN_PASSWORD`.
Optional: `PB_PUBLIC_BASE_URL`, `PB_WEBHOOK_DISPATCH_SECRET`.

Do NOT add rate-limit or package-name ENV variables. They are fixed in `Backend/index.php`. Keep Firebase project and `PB_KEY_PEPPER` unchanged. Never commit real secrets to GitHub.
