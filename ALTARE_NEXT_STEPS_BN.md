# Altare next steps — v4.4.7

1. Keep Firebase database URL, Service Account JSON and existing `PB_KEY_PEPPER`.
2. In Altare Variables set `ADMIN_USERNAME`, `ADMIN_PASSWORD`, and `PB_PUBLIC_BASE_URL=https://payment-gateway.go.altare.global`.
3. Remove old `PB_ADMIN_USERNAME`, `PB_ADMIN_PASSWORD`, `PB_ANDROID_PACKAGE_NAME`, and three rate-limit ENV variables; package and limits are now code constants.
4. Deploy the updated image to the existing Altare app, port `10000`.
5. Test `/api/health` and `/admin`; the Admin page must show Login before successful authentication.
6. Login, create a new App Upload Key if needed, and set its per-key limit from 10 to 6000/minute.
7. Test Android with 2 devices, then 5, then 10 and 20. Watch the Pending Queue, error logs, 429/5xx, and Firebase latency.
8. Do not delete the old Render service until Android SMS upload and PBV verify tests pass.
