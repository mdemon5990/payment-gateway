# Payment Bridge Backend 4.5.1

PHP 8.3 + Apache + Firebase Realtime Database। Docker image internal port `10000`। GitHub Actions PHP syntax, SMS regression, Admin session/security, rate limit এবং transaction claim tests চালিয়ে GHCR-এ image প্রকাশ করে।

প্রয়োজনীয় Altare ENV: `PB_FIREBASE_DATABASE_URL`, `PB_FIREBASE_SERVICE_ACCOUNT_JSON`, `PB_KEY_PEPPER`, `ADMIN_USERNAME`, `ADMIN_PASSWORD`, `PB_PUBLIC_BASE_URL`। পুরোনো `PB_KEY_PEPPER` পরিবর্তন করবেন না।
