# Payment Bridge Gateway v4.3.4 — API Guide

Base URL হবে Altare App Overview-তে পাওয়া actual HTTPS domain। নিচের path অপরিবর্তিত। পুরোনো Render hostname migration শেষে আর ব্যবহার করবেন না।

## Health

`GET /api/health`

Health response-এ app configuration ও Firebase connection status দেখুন। Live deployment-এ `configured:true` এবং `firebase:true` প্রত্যাশিত।

## Payment verification

`GET /api/verify?amount=500&method=bkash&txnid=TRANSACTION_ID`

অথবা `POST /api/verify`-এ একই field পাঠান। API key header: `X-API-Key: PBV-...`। Compatibility-এর জন্য existing accepted request format/code অপরিবর্তিত রাখা হয়েছে; আপনার ব্যবহৃত existing integration-এর field names না বদলে base URL বদলাবেন।

## Android collector

Android app-এর existing PBU key flow এবং Firebase-backed SMS upload flow অপরিবর্তিত। Altare domain পাওয়ার পর Android `BridgeConfig.java`-এর base URL পরিবর্তন করে একই Sketchware project থেকে নতুন APK build করুন।

## Merchant checkout/webhook

Generic Merchant integration এই release-এ রাখা হয়েছে; এটি Telegram-specific নয়। Existing PBM keys ও webhook config-এর সঙ্গে same Firebase database এবং same `PB_KEY_PEPPER` ব্যবহার করুন।

## Important

- `amount`, `method`, `txnid` এবং API key আগের contract অনুযায়ী ব্যবহার করুন।
- `PB_KEY_PEPPER` বদলাবেন না।
- Real API key, secrets বা Firebase Service Account JSON public chat/repository-তে দেবেন না।
