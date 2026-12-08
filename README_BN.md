# Payment Gateway Backend 4.5.5

PHP 8.3 + Apache + Firebase Realtime Database backend. Internal Docker port: 10000.

Required Altare variables: `PB_FIREBASE_DATABASE_URL`, `PB_FIREBASE_SERVICE_ACCOUNT_JSON`, `PB_KEY_PEPPER`, `ADMIN_USERNAME`, `ADMIN_PASSWORD`. Recommended: `PB_PUBLIC_BASE_URL`.

Admin login requires both username and password. `/api/health` returns `backend_version` and `external_url`.

## Firebase Realtime Database query indexes

Admin-এ Firebase HTTP 400 query error এলে response-এর path ও Firebase error detail দেখুন। `Index not defined` / `orderBy` error হলে এই repository-র `Firebase_LOCKED_RULES.json`-এর `.indexOn` entries আপনার Firebase Console → Realtime Database → Rules-এ merge করে Publish করুন। সম্পূর্ণ existing rules অন্ধভাবে replace করবেন না; নিজের `.read` / `.write` policy অক্ষত রেখে প্রয়োজনীয় index যোগ করুন। প্রয়োজনীয় indexes: `payment_transactions.created_at`, `payment_transactions.received_at_ms`, `sms_messages.created_at`, `sms_messages.received_at_ms`, `duplicate_events.created_at`, `checkout_sessions.created_at`, `checkout_webhooks.created_at`, `checkout_webhooks.status`, `system_logs.created_at`।
