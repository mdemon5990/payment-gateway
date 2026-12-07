# Payment Bridge Gateway v4.3.5 — Backend Upload Pack

এই folder-এর ফাইলগুলো বর্তমান `mdemon5990/payment-gateway` GitHub repository-র root-এ upload করার জন্য flat রাখা হয়েছে। GitHub-এ `BACKEND_GITHUB_UPLOAD` নামে অতিরিক্ত folder তৈরি করবেন না; এই folder-এর ভেতরের সব file select করে repository root-এ upload/commit করবেন। একই নামের পুরোনো file replace হবে।

## Included
- `index.php`, `checkout.php`, `merchant_webhooks.php`: PHP backend
- `Dockerfile`, `htaccess.conf`, `.dockerignore`: Altare Docker build
- `payment_sms_parser_test.php`: offline regression suite
- `PUBLISH_IMAGE_WORKFLOW.txt`: সম্পূর্ণ GitHub Actions YAML; existing `.github/workflows/publish-image.yml` file Edit করে এর content replace করুন। এটিকে repository root-এ upload করবেন না।
- `ALTARE_ENV_TEMPLATE.txt`: Altare variables reference; এখানে real secret নেই
- `README_BN.md`, `API_GUIDE_BN.md`, `ALTARE_DEPLOY_BN.md`, `VERSION.txt`

## Expected repository root

```text
payment-gateway/
  index.php
  checkout.php
  merchant_webhooks.php
  payment_sms_parser_test.php
  Dockerfile
  htaccess.conf
  .dockerignore
  ALTARE_ENV_TEMPLATE.txt
  VERSION.txt
  .github/workflows/publish-image.yml
```

The existing GitHub workflow file must be updated in place. Do not put `publish-image.yml` at repository root.

## API contract
- `GET /api/health`
- `GET/POST /api/verify`
- Keep existing `amount`, `method`, `txnid`/`txid` and API-key contract.
- Android app files are supplied separately in `PaymentBridge_Android_Source_v4_3_5.zip`.

## Safety
Never upload Firebase service account JSON, real `.env`, `PB_KEY_PEPPER`, `PB_ADMIN_PASSWORD`, private registry tokens or Android signing keys to GitHub.
