# Altare Deployment Guide — Payment Bridge Gateway v4.3.4

এই package-এ Backend files flat/root-level করা হয়েছে যাতে Android file picker থেকে একই folder-এর সব file একসঙ্গে select করা যায়। এটি PHP 8.3 + Apache Docker image। Altare-এ Docker App ব্যবহার করবেন।

## 1. GitHub upload

Repository: `https://github.com/mdemon5990/payment-gateway`

1. `GITHUB_UPLOAD_FILES` folder খুলুন।
2. এর ভেতরের সব file GitHub Upload files page-এ select করে upload করুন; outer folder upload করবেন না।
3. Commit changes করুন।
4. Root-এ `index.php`, `checkout.php`, `merchant_webhooks.php`, `Dockerfile`, `htaccess.conf` দেখা উচিত।
5. GitHub-এ `Add file` → `Create new file` খুলুন। Path লিখুন: `.github/workflows/publish-image.yml`। GitHub slash path থেকে folder নিজে তৈরি করবে।
6. Root-এ থাকা `PUBLISH_IMAGE_WORKFLOW.txt` খুলে পুরো text copy করে নতুন file-এ paste করে Commit করুন। এই workflow PHP lint/test চালিয়ে GHCR image বানাবে।

**কেন এই extra step:** GitHub web upload picker একবারে একটি directory-র files নেয়; `.github/workflows` nested path-টি Actions চালানোর জন্য বাধ্যতামূলক। তাই workflow content root-এ helper `.txt` হিসেবে রাখা হয়েছে এবং একবার GitHub-এর Create new file screen-এ সঠিক path-এ বসাতে হবে।

## 2. GHCR image

Workflow সফল হলে image: `ghcr.io/mdemon5990/payment-gateway:latest`

Private package হলে Altare-এ GHCR Private Registry login-এ `mdemon5990` এবং `read:packages` permission-সহ token দিন। Public package করলে source image layer অন্যরা pull করতে পারবে; privacy বিবেচনা করুন।

## 3. Altare Docker App

| Field | Value |
|---|---|
| Type | Docker image |
| Image | `ghcr.io/mdemon5990/payment-gateway:latest` |
| Port | `10000` |
| Start command | ফাঁকা |
| Data folder | ফাঁকা |
| Auto update | On (ঐচ্ছিক) |

অ্যাপের actual HTTPS URL Altare Overview থেকে কপি করুন; অনুমান করে domain লিখবেন না।

## 4. Required Altare Variables

| Variable | Value |
|---|---|
| `PB_FIREBASE_DATABASE_URL` | `https://getway-2551b-default-rtdb.firebaseio.com` (আগের production DB URL আলাদা হলে সেটি) |
| `PB_FIREBASE_SERVICE_ACCOUNT_JSON` | একই Firebase project-এর সম্পূর্ণ Service Account JSON, one-line content |
| `PB_KEY_PEPPER` | আগের Render/production-এর exact value |
| `PB_ADMIN_PASSWORD` | আগের Admin password বা নতুন strong password |
| `PB_PUBLIC_BASE_URL` | প্রথমে ফাঁকা; Altare `ALTARE_URL` fallback ব্যবহার হবে |
| `TZ` | `Asia/Dhaka` |
| `PB_WEBHOOK_DISPATCH_SECRET` | Optional; generic merchant webhook dispatch ব্যবহার করলে |

Firebase JSON, password, pepper, `.env` বা private key GitHub-এ upload করবেন না। `PB_KEY_PEPPER` বদলালে আগের PBU/PBV/PBM key validation fail করতে পারে। Firebase database/projectও বদলাবেন না।

## 5. Health checks

Actual Altare domain-এ পরীক্ষা করুন:

- `/healthz` — HTTP 200
- `/api/health` — `configured:true` এবং `firebase:true`
- `/admin` — Admin login page

`firebase:false` হলে database URL, Service Account JSON, project match ও Firebase permission পরীক্ষা করুন।

## 6. Android app

নতুন Sketchware project তৈরি করবেন না। আগের `com.payment.bridge` project-এ Android source-এর `BridgeConfig.java`-তে Altare-এর actual HTTPS origin বসিয়ে একই signing key ও package ID দিয়ে versionCode বাড়িয়ে নতুন APK build করুন। URL-এ `/api/health` যোগ করবেন না। Android source GitHub backend repository-তে upload করার প্রয়োজন নেই।

## 7. Render cleanup

Altare `/api/health`-এ `configured:true`, `firebase:true`, Admin login এবং Android test upload সফল হওয়ার আগে Render service delete করবেন না। Firebase database বা records delete করবেন না। Remote Render service নিজে Render Dashboard থেকে delete করতে হবে।
