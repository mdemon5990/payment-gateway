# Payment Gateway v4.9.1 — পরিবর্তন তালিকা

## Hosted Checkout
- Reference HTML-এর page structure অনুসারে top bar/home/cancel, brand/logo, Support ও Details tabs, Mobile Banking bar, provider/account cards এবং mobile fixed Pay bar তৈরি করা হয়েছে।
- Checkout profile অনুযায়ী logo, brand, home URL, merchant support phone/WhatsApp/email, payment instructions, receiver holder name/number, account type, SIM mapping এবং provider sender allowlist Admin থেকে edit করা যায়।
- প্রতিটি payment session-এ page settings ও receiver options snapshot হয়। নতুন Admin settings শুধু নতুন session-এ প্রযোজ্য হবে।
- বাংলা-প্রথম bilingual instruction, copy number/amount, QR zoom/save, TrxID validation এবং পৃথক paid/expired/cancelled view যোগ হয়েছে।
- QR enable করতে allowlisted provider sender ID ও বাস্তব incoming receipt SMS sample parser validation প্রয়োজন। অন্য unrelated Admin edit-এ আগের evidence থাকে; provider/sender/image/merchant বদলালে নতুন sample আবশ্যক। Raw sample সংরক্ষণ হয় না।
- Verify double-submit guard; method/account change-এ stale TrxID clear; final error-এর পর নতুন verify; status-only retry একই payment URL-এ রাখা হয়েছে।
- wait/poll timing এখন selected Checkout Page settings থেকে session snapshot হয়, PBM key default থেকে নয়।

## Android / PHP / Firebase
- Android Java parser-এর Bengali `পরিমাণ` amount recognition ঠিক হয়েছে। Shared 7-fixture parity test Android ও PHP-তে type, direction, amount, canonical TxnID এবং parse status মিলিয়ে দেখে।
- Android batch response থেকে `sender_verified`, `parser_status`, `transaction_saved` Dashboard-এ দেখানো হয়। Server acknowledgement-কে Firebase live connectivity বলে label করা হয় না।
- Untrusted sender-এর raw SMS body Firebase SMS record-এ redacted হয়।
- Raw SMS / duplicate detail retention default 90 দিন, minimum 30 দিন করা হয়েছে; canonical transaction history অক্ষত থাকে।

## API / Privacy / Operations
- Standard customer phone/email/WhatsApp input fields API create boundary-তে discard; paid webhook payload-এ customer contact fields বাদ। Merchant support contact শুধু Checkout Page-এর Support tab-এ থাকে। Custom metadata-তে merchant নিজে contact data ঢোকাবেন না।
- Protected webhook cron configuration এবং merchant idempotency/status confirmation নির্দেশনা `WEBHOOK_CRON_SETUP_BN.md`-এ দেওয়া হয়েছে।
- Android source version 1.1.8 / code 119; full manifest version synchronized এবং sideload updater permission declared।

## সীমাবদ্ধতা
- Live Firebase credential ও production database পরীক্ষা করা হয়নি।
- কোনো real MFS provider receipt SMS sample এই কাজের সময় সরবরাহ করা হয়নি; তাই production QR compatibility প্রমাণিত নয়। Admin-কে প্রতিটি enabled provider-এর বাস্তব receipt SMS sample দিয়ে parser test করাতে হবে। QR default off আছে।
- Android ZIP-এ পূর্ণ Gradle project নেই, এটি Sketchware source package; APK build/real device test করা হয়নি। Manifest target SDK এখনো API 34, Play release-এর আগে target SDK ও foreground-service architecture upgrade/test আবশ্যক।
