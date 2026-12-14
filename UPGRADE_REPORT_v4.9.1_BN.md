# Payment Gateway v4.9.1 — Upgrade ও Test Report

## কী পরিবর্তন করা হয়েছে

### Hosted Checkout
- সরবরাহ করা HTML reference-এর page structure অনুসারে responsive hosted page: home/cancel top bar, brand/logo, Support ও Details tab, Mobile Banking bar, bKash/Nagad/Rocket card, Personal/Agent account selection এবং mobile fixed Pay/Verify dock।
- Checkout Page অনুযায়ী Admin থেকে brand, logo, home URL, merchant support phone/WhatsApp/email, payment instruction, wait/poll timing, provider enable/display name, Personal/Agent receiver name/number, collector SIM, order এবং exact SMS sender allowlist সম্পাদনা করা যায়।
- প্রতিটি নতুন payment session-এ page/account configuration snapshot হয়। Admin receiver number বদলালে নতুন session-এ নতুন নম্বর যাবে; পুরোনো payment link-এর receiver মাঝপথে বদলাবে না।
- বাংলা-প্রথম bilingual copy, amount/number copy, TxnID validation, QR view controls এবং Paid/Expired/Cancelled state view যোগ/উন্নত করা হয়েছে।
- Verify double-submit guard, account/method change-এ stale TxnID clear, final error-এর পরে নতুন Verify এবং আলাদা status-only retry flow।
- Admin page timing এখন Checkout Page settings থেকে snapshot হয়; PBM key-এর default timing দিয়ে override হয় না।

### Android / PHP / SMS parsing
- Android parser-এর বাংলা `পরিমাণ` parsing সংশোধন এবং canonical TxnID rules PHP parser-এর সঙ্গে এক করা হয়েছে।
- ৭টি shared SMS fixture দিয়ে actual Java parser ও PHP parser-এর transaction type, direction, amount, TxnID ও parse status parity test যোগ করা হয়েছে।
- Android batch response থেকে sender allowlist status, server parser status, SMS save ও payment transaction create response Dashboard-এ দেখানো হয়।
- Server-এর untrusted sender raw SMS body database record-এ redact করা হয়; diagnostic sender/trust status রাখা হয়।

### API / privacy / Firebase
- Standard customer phone/email/WhatsApp aliases create-payment boundary-তে discard এবং paid webhook payload থেকে বাদ। Merchant support contacts Checkout Page settings-এ আলাদা। Custom metadata-তে customer contact data না রাখতে হবে।
- Raw SMS ও duplicate event detail-এর automatic cleanup default ৯০ দিন, minimum ৩০ দিন। Canonical payment transaction history, TxnID index ও API key cleanup target নয়। পুরোনো expired/terminal checkout session retention window অতিক্রম করলে cleanup হয়।
- Protected webhook retry dispatcher-এর জন্য প্রতি ৫ মিনিটে cron configuration, HMAC validation এবং merchant-side idempotency/status confirmation guide যোগ করা হয়েছে।
- Firebase Rules locked read/write design অপরিবর্তিত রাখা হয়েছে; backend Service Account ও live Firebase project এই source package থেকে test করা যায়নি।

### QR
- Static Bangla QR default disabled। Enable করতে allowlisted provider sender ID এবং incoming-credit + Bangla QR + amount + canonical TxnID হিসেবে parse হওয়া বাস্তব receipt SMS sample Admin-এ দিতে হয়।
- Raw sample save হয় না; hash/timestamp রাখা হয়। Unrelated Admin settings edit করলে আগের evidence থাকে; provider, sender, QR image বা merchant name বদলালে নতুন sample বাধ্যতামূলক।
- এই কাজের সময় কোনো বাস্তব MFS provider receipt sample সরবরাহ করা হয়নি। তাই production QR compatibility যাচাই করা হয়নি; Admin-এর test gate-কে production provider approval-এর বিকল্প মনে করা যাবে না।

### Website / Bot / Android client integration
- একই exact unique `payment_url` Website redirect, Telegram inline keyboard URL button এবং Android `Intent.ACTION_VIEW` দিয়ে system browser-এ খুলতে হবে।
- PBM API key merchant server-এ থাকবে; Android APK, Telegram button বা browser HTML-এ থাকবে না। Merchant client-এ আলাদা checkout form বানানো লাগবে না।

## Validation ফলাফল

- সব PHP file: `php -l` pass.
- PHP test suite: ১৬টি test file pass.
- Android bridge diagnostic source tests: ১০ assertions pass.
- Android Manifest component test: pass.
- Android/PHP parser parity: ৭টি shared fixture pass.
- Android XML manifest/resource parse: pass.
- Checkout inline JavaScript syntax: Node `--check` pass.
- ZIP archive integrity: `unzip -t` pass.

## সীমাবদ্ধতা / Production-এর আগে প্রয়োজন

1. ZIP-এ পূর্ণ Android Studio/Gradle project নেই; Android অংশ Sketchware source package। এই পরিবেশে APK/Gradle build বা বাস্তব Android device test হয়নি।
2. Android manifest target SDK এখনো 34। Google Play release-এর আগে বর্তমান Play target API requirement এবং long-running foreground service/background sync design আলাদাভাবে migrate/test করতে হবে।
3. Live Firebase credentials/database, deployed webhook cron, merchant receiving SIM এবং live payment SMS এই কাজে দেওয়া হয়নি; production payment settlement test হয়নি।
4. bKash/Nagad/Rocket direct merchant settlement API নেই। এই package manual transfer + incoming SMS matching model ব্যবহার করে।
5. Static QR disabled থাকবে যতক্ষণ না প্রতিটি ব্যবহৃত provider-এর real receipt SMS sample দিয়ে parser test করা হয় এবং live test payment সফল হয়।

## Release metadata

- Backend: 4.9.1
- Android source: 1.1.8, versionCode 119
