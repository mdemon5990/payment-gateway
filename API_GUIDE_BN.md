# Payment Gateway API v4.4.7

Base URL: `https://payment-gateway.go.altare.global`

## Health
`GET /api/health` — configured backend and Firebase check. `GET /healthz` — container liveness only.

## Android SMS batch upload
`POST /api/ingest/batch` with active PBU key and device authentication. Send 1–24 items per request. Each item requires a unique 32–64 hex `sms_key`, original `message`, `sms_sender`, and receive timestamp. Backend re-parses trusted sender IDs and does not trust client-parsed amount/TxnID. Each response result echoes its `sms_key`; client removes only that key from SQLite after `ok:true`. Same `sms_key` retry is idempotent.

## Verify
`GET|POST /api/verify` with PBV key (header `X-API-Key` or compatible parameter). Use `txnid`, `amount`, `method` (`bkash`, `nagad`, `rocket`) according to the per-key enabled rules. New integrations should use `amount`, not legacy `ammount`.

## Limits
Hard ceiling 6000 requests/minute per key. A shared key means all devices/integrations using it share the counter. The limit is not a guaranteed throughput measurement. `429` responses include `Retry-After`.
