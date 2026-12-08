# Payment Gateway Backend 4.5.2

PHP 8.3 + Apache + Firebase Realtime Database backend. Internal Docker port: 10000.

Required Altare variables: `PB_FIREBASE_DATABASE_URL`, `PB_FIREBASE_SERVICE_ACCOUNT_JSON`, `PB_KEY_PEPPER`, `ADMIN_USERNAME`, `ADMIN_PASSWORD`. Recommended: `PB_PUBLIC_BASE_URL`.

Admin login requires both username and password. `/api/health` returns `backend_version` and `external_url`.
