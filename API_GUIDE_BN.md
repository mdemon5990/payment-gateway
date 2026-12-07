# Payment Bridge Gateway v4.3.5 — API Guide

Base URL: the exact HTTPS domain shown by your Altare Docker App. Do not keep the old Render hostname after migration.

## Health
`GET /api/health`

Checks the API and reports backend/Firebase configuration status. Before Android connection, the live response should show the configuration and Firebase as healthy.

## Verify payment
`GET /api/verify?apikey=YOUR_KEY&amount=500&method=bkash&txnid=ABC12345`

The existing API contract remains `amount` + `method` + transaction identifier + API key. `amount` is numeric; `method` is one of the supported payment methods (bKash, Nagad, Rocket). POST is also supported by the backend. Use the exact key and transaction ID produced by your payment flow.

Do not put API keys in public pages, screenshots, or source control. The previous Render hostname is not the final API base after Altare deployment.
