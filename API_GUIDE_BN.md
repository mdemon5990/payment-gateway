# Payment Gateway API 4.5.5

Base URL: `https://payment-gateway.go.altare.global`

## Health
- `GET /healthz` — container liveness.
- `GET /api/health` — backend configuration and Firebase reachability.

## Android SMS batch upload
`POST /api/ingest/batch` requires an active PBU key and device authentication. Send 1–24 messages per request. Each item requires a unique `sms_key`, original `message`, `sms_sender` and receive timestamp. The backend parses the original message and does not trust client-supplied amount or TxnID. Each result echoes `sms_key`; Android removes only acknowledged items from SQLite. Repeating the same `sms_key` is idempotent.

## Payment verification
`GET` or `POST /api/verify` accepts a PBV key via `X-API-Key` or the compatible key parameter. Use `txnid`, `amount` and `method` (`bkash`, `nagad`, `rocket`) according to the rules enabled for that key. New integrations should use `amount`; the legacy spelling `ammount` remains accepted for compatibility.

## Limits
The hard limit is 6000 requests/minute per API key. Clients sharing a key share its quota. A configured limit is not a throughput guarantee. A `429` response includes `Retry-After`.

## Concurrent TxnID handling
A global create-only Firebase claim is stored at `verification_txn_claims/<sha256(UPPERCASE_TXNID)>`. The first request to atomically create the claim may consume the payment. Concurrent requests using the same TxnID, even from another method or API key, return duplicate. Admin release is audited, compare-and-swap protected and should only be used after manual payment reconciliation.

## Firebase Realtime Database query indexes

Admin-এ Firebase HTTP 400 query error এলে response-এর path ও Firebase error detail দেখুন। `Index not defined` / `orderBy` error হলে এই repository-র `Firebase_LOCKED_RULES.json`-এর `.indexOn` entries আপনার Firebase Console → Realtime Database → Rules-এ merge করে Publish করুন। সম্পূর্ণ existing rules অন্ধভাবে replace করবেন না; নিজের `.read` / `.write` policy অক্ষত রেখে প্রয়োজনীয় index যোগ করুন। প্রয়োজনীয় indexes: `payment_transactions.created_at`, `payment_transactions.received_at_ms`, `sms_messages.created_at`, `sms_messages.received_at_ms`, `duplicate_events.created_at`, `checkout_sessions.created_at`, `checkout_webhooks.created_at`, `checkout_webhooks.status`, `system_logs.created_at`।
