# Payment Bridge Gateway v4.3.4 — GitHub Upload Pack

এই upload pack-টি GitHub web Upload files পেজে Android ফোন থেকে সব ফাইল একসঙ্গে select করার জন্য flat করে সাজানো হয়েছে। এখানে Backend-এর runtime PHP files repository root-এ থাকবে; Android app source এই repository upload-এর অংশ নয়।

## Repository

https://github.com/mdemon5990/payment-gateway

## Root files

- `index.php` — API routes, Admin, SMS ingestion, `/api/health` এবং `/api/verify`
- `checkout.php` — hosted checkout
- `merchant_webhooks.php` — generic merchant webhook (Telegram নয়)
- `Dockerfile` — PHP 8.3 Apache image, port `10000`
- `htaccess.conf` — Docker build-এর সময় `/var/www/html/.htaccess` হিসেবে কপি হবে
- `payment_sms_parser_test.php` — offline regression test
- `VERSION.txt` — release version
- `API_GUIDE_BN.md` — API usage
- `ALTARE_DEPLOY_BN.md` — GitHub/GHCR/Altare/Firebase setup
- `ALTARE_ENV_TEMPLATE.txt` — Altare Variables-এর blank template
- `PUBLISH_IMAGE_WORKFLOW.txt` — GitHub Actions workflow-এর content; এটি পরে GitHub-এ `.github/workflows/publish-image.yml` নামে তৈরি করতে হবে

## Upload steps

1. GitHub repository খুলুন: `https://github.com/mdemon5990/payment-gateway/upload`
2. এই folder-এর ভেতরের সব file select করে upload করুন; folder নিজে upload করবেন না। সব runtime file root-এ যাবে।
3. Commit changes করুন।
4. Repository → Add file → Create new file চাপুন। Filename/path লিখুন: `.github/workflows/publish-image.yml`
5. Repository root-এ upload হওয়া `PUBLISH_IMAGE_WORKFLOW.txt` খুলুন, Edit/Raw থেকে সম্পূর্ণ content copy করে নতুন workflow file-এ paste করুন।
6. Commit new file করুন। GitHub Actions workflow চলবে।

## Expected image

`ghcr.io/mdemon5990/payment-gateway:latest`

## Important

- `PUBLISH_IMAGE_WORKFLOW.txt` helper file; `.github/workflows/publish-image.yml`-এর বিকল্প নয়। Workflow path আলাদাভাবে তৈরি করতেই হবে।
- Android directory এই backend repository-তে upload করতে হবে না। Android project আগের Sketchware Pro project-এ আলাদাভাবে update হবে।
- Firebase Service Account JSON, `.env`, `PB_KEY_PEPPER`, Admin password বা কোনো private key GitHub-এ upload করবেন না। এগুলো Altare App Variables-এ দেবেন।
- পুরোনো `PB_KEY_PEPPER` exact value রাখতে হবে, নইলে আগের PBU/PBV/PBM key validation নষ্ট হতে পারে।
