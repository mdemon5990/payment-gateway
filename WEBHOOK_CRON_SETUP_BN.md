# Protected Webhook Retry Cron Setup (Bangla)

এই Gateway payment `PAID` হলে Merchant webhook queue-তে signed event রাখে। Merchant server সাময়িকভাবে unreachable হলে pending delivery retry করতে protected dispatcher চালাতে হবে। এই cron Gateway-র বাইরে থেকে চালাবেন; PBM key বা dispatch secret customer browser, Telegram message, Android APK বা public URL-এ দেবেন না।

## ১. Backend environment variables

Hosted backend-এর environment/settings-এ যোগ করুন:

- `PB_PUBLIC_BASE_URL` — Gateway-এর public HTTPS base URL, যেমন `https://pay.example.com`।
- `PB_WEBHOOK_DISPATCH_SECRET` — কমপক্ষে ৩২ অক্ষরের random secret। এটি Admin/merchant API key থেকে আলাদা রাখুন।

এই secret chat, source file, Git repository বা public log-এ রাখবেন না। Deployment environment-এ secret হিসাবে সংরক্ষণ করুন।

## ২. প্রতি ৫ মিনিটে POST request

Cron worker-এ environment variables যোগ করে নিচের command চালান:

```bash
curl --fail --silent --show-error \
  --request POST \
  --header "X-PB-Dispatch-Key: ${PB_WEBHOOK_DISPATCH_SECRET}" \
  --header "Accept: application/json" \
  "${PB_PUBLIC_BASE_URL%/}/api/webhooks/dispatch"
```

Schedule: `*/5 * * * *` (প্রতি ৫ মিনিট)। Cron provider-এ secret environment variable হিসেবে সেট করুন; command line-এ literal secret লিখবেন না। TLS/HTTPS ছাড়া endpoint call করবেন না।

সফল authentication হলে JSON response-এ `ok: true` এবং `attempted` count থাকবে। `attempted` মানে dispatcher যেসব pending delivery attempt করেছে; এটি সব webhook merchant গ্রহণ করেছে—তার নিশ্চয়তা নয়। Admin → Payment Links / Webhook status-এ delivery state দেখুন। Cron failure হলে HTTP status ও sanitized error log সংরক্ষণ করুন; secret header log করবেন না।

## ৩. Merchant webhook গ্রহণ করার নিয়ম

1. Raw HTTP body অপরিবর্তিত অবস্থায় পড়ুন।
2. `X-PB-Timestamp` এবং `X-PB-Signature: t=UNIX,v1=HEX` যাচাই করুন; signature হলো `HMAC-SHA256(timestamp + "." + raw_body, merchant_webhook_secret)`।
3. `X-PB-Delivery` বা payload event ID-কে unique করে সংরক্ষণ করুন। একই delivery আবার এলে duplicate credit করবেন না; আগের সফল response-এর মতো 2xx দিন।
4. নিজের database transaction-এর ভেতরে invoice/order, amount, currency এবং user mapping যাচাই করুন। Wallet/top-up credit-এর আগে Gateway-র PBM-authenticated transaction status endpoint থেকে server-side status `completed`/`paid` নিশ্চিত করুন।
5. Invoice ID এবং TxnID-তে unique constraint দিন; webhook retry বা race হলেও একই অর্ডার দ্বিতীয়বার credit হবে না।
6. Browser return URL, customer TrxID input বা screenshot-কে payment proof ধরবেন না।

এই Gateway manual MFS transfer এবং Android SMS-based incoming-credit matching ব্যবহার করে। কোনো সরাসরি bKash/Nagad/Rocket merchant settlement API এই package-এ নেই। Real provider SMS receipt পাওয়া না গেলে QR auto-verification চালু করবেন না।


## QR verification limitation
Static Bangla QR default disabled. Admin-এ enable করার আগে সংশ্লিষ্ট provider-এর allowlisted sender ID এবং বাস্তবে receiving collector SIM-এ পাওয়া receipt SMS sample দিয়ে parser test প্রয়োজন। শুধু QR image বা scan event payment success নয়; incoming-credit SMS-এর amount ও canonical TrxID match না হওয়া পর্যন্ত session `paid` হবে না। এই package-এ কোনো live provider settlement API নেই।
