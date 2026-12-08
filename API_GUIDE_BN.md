# Payment Gateway API 4.5.1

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
