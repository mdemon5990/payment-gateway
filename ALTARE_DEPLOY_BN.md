# Altare Deployment Guide — Payment Bridge Gateway v4.3.5

This is the root-level GitHub backend layout. Upload only the files in `BACKEND_GITHUB_UPLOAD` to the root of `mdemon5990/payment-gateway`. Android source is separate; it is not part of the backend Docker image.

## 1. GitHub upload
1. Open `https://github.com/mdemon5990/payment-gateway`.
2. Upload/replace all files from this folder directly into repository root. Do not create a `Backend/` nested directory.
3. Edit the existing `.github/workflows/publish-image.yml` and replace the full content with `PUBLISH_IMAGE_WORKFLOW.txt` from this pack. Do not upload the workflow as a root file.
4. Commit to branch `main`.
5. Actions → latest run. First three validation stages are: required-file check, PHP syntax, regression tests. Only if all pass does the publish job build/push GHCR image.

Expected image: `ghcr.io/mdemon5990/payment-gateway:latest` because the current repository is named `payment-gateway`.

## 2. GHCR
The workflow builds `linux/amd64` and publishes to GHCR using `GITHUB_TOKEN` and `packages: write`. The generated image name follows the actual repository owner/name. If package is Private, create a GitHub PAT classic with `read:packages` and add it to Altare Private Registry; never share the token. If package is Public, anyone can pull the image, and its application code can be inspected.

## 3. Altare Docker App
- App type: Docker image
- Image: `ghcr.io/mdemon5990/payment-gateway:latest`
- Port: `10000`
- Start command: blank
- Data folder: blank
- Platform: `linux/amd64`

If your repository name changes, use the exact lower-case `ghcr.io/owner/repository:latest` from GitHub Packages.

## 4. Variables
Add in Altare → App → Settings → Image → Variables:

- `PB_FIREBASE_DATABASE_URL` = existing RTDB URL (`https://getway-2551b-default-rtdb.firebaseio.com` only if this is still the database used by the live system)
- `PB_FIREBASE_SERVICE_ACCOUNT_JSON` = complete service-account JSON content, safely stored in Altare only
- `PB_KEY_PEPPER` = exact existing production value; do not rotate during migration
- `PB_ADMIN_PASSWORD` = current admin password or a deliberate new strong one
- `PB_PUBLIC_BASE_URL` = initially blank; backend falls back to Altare's `ALTARE_URL`
- `TZ` = `Asia/Dhaka`
- `PB_WEBHOOK_DISPATCH_SECRET` = optional secret for generic merchant webhook dispatch

No Telegram-specific ENV is required. Generic merchant webhooks remain available.

## 5. Health check and Android
After deploy, open `https://YOUR-ACTUAL-ALTARE-DOMAIN/api/health` and confirm the API and Firebase configuration report healthy. The actual domain is assigned by Altare; do not assume a guessed domain.

Android source is in the separate Android archive. In `Android/src/com/payment/bridge/BridgeConfig.java`, replace `DEFAULT_API_BASE_URL` with the exact Altare HTTPS hostname (no `/api/health` suffix), then re-import/replace source in the existing Sketchware Pro project and build a new APK. Do not create a new application/package. Keep package ID and signing key unchanged for upgrade installs.

Do not delete the old Render service or Firebase data until Altare health, Firebase, admin login and Android SMS upload are all verified.
