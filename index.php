<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Dhaka');
require_once __DIR__ . '/rate_limit.php';
require_once __DIR__ . '/transaction_claim.php';


const APP_BACKEND_VERSION = '4.9.4';
const APP_PACKAGE_NAME = 'Payment.geteway.com';
const API_RATE_LIMIT_HARD_MAX_PER_MINUTE = 6000;
const API_RATE_LIMIT_DEFAULT_PER_MINUTE = 6000;
const APP_RATE_LIMIT_DEFAULT_PER_MINUTE = 6000;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(self)');
header('X-Robots-Tag: noindex, nofollow, noarchive');

function envv(string $name, string $default = ''): string {
    $value = getenv($name);
    return $value === false ? $default : trim((string)$value);
}
function pb_android_package_name(): string { return APP_PACKAGE_NAME; }
function secret_pepper(): string {
    return envv('PB_KEY_PEPPER', envv('PB_LICENSE_PEPPER'));
}
function pb_admin_username(): string { return envv('ADMIN_USERNAME'); }
function pb_admin_password(): string { return envv('ADMIN_PASSWORD'); }
function pb_admin_credential_fingerprint(): string { return hash_hmac('sha256', pb_admin_username() . "\0" . pb_admin_password(), secret_pepper()); }
function pb_rate_limit_ceiling(): int { return API_RATE_LIMIT_HARD_MAX_PER_MINUTE; }
function pb_app_rate_limit_default(): int { return APP_RATE_LIMIT_DEFAULT_PER_MINUTE; }
function config_ready(): bool {
    return envv('PB_FIREBASE_DATABASE_URL') !== ''
        && envv('PB_FIREBASE_SERVICE_ACCOUNT_JSON') !== ''
        && secret_pepper() !== ''
        && pb_admin_username() !== ''
        && pb_admin_password() !== '';
}
function pb_admin_log(string $level, string $category, string $message, array $context = []): void {
    if (!config_ready() || !function_exists('fb_create_only')) { error_log('[PB_' . strtoupper($category) . '] ' . $message); return; }
    $safeMessage = preg_replace('/[\r\n\t]+/', ' ', trim($message));
    $safeMessage = preg_replace('/\b(PBU|PBV|PBM)-[A-Z0-9]{24,}\b/i', '$1-[REDACTED]', $safeMessage);
    $safeMessage = preg_replace('/Bearer\s+\S+/i', 'Bearer [REDACTED]', $safeMessage);
    $safeMessage = preg_replace('/-----BEGIN PRIVATE KEY-----.+?-----END PRIVATE KEY-----/s', '[PRIVATE KEY REDACTED]', $safeMessage);
    if (strlen($safeMessage) > 240) $safeMessage = substr($safeMessage, 0, 240);
    $route = current_route();
    $row = [
        'created_at' => time(), 'level' => in_array($level, ['warning','error','critical'], true) ? $level : 'info',
        'category' => preg_replace('/[^a-z0-9_.-]/i', '', $category),
        'message' => $safeMessage, 'route' => $route,
        'http_method' => strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')),
        'http_status' => (int)($context['http_status'] ?? http_response_code()),
        'device_hint' => isset($context['device_id']) ? substr(hash('sha256', (string)$context['device_id']), 0, 12) : '',
        'txn_hint' => isset($context['txn_id']) ? substr(hash('sha256', strtoupper((string)$context['txn_id'])), 0, 12) : '',
    ];
    try { fb_create_only('system_logs/' . date('Ymd') . '_' . bin2hex(random_bytes(8)), $row); }
    catch (Throwable $e) { error_log('[PB_LOG_WRITE] ' . get_class($e)); }
}
function json_out(int $status, array $data): void {
    if ($status >= 400) {
        $msg = (string)($data['message'] ?? $data['error'] ?? 'Request failed.');
        pb_admin_log($status >= 500 ? 'error' : 'warning', 'api_error', $msg, ['http_status'=>$status]);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}
function h(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function enforce_key_rate_limit(string $scope, string $keyHash, int $requestedLimit, int $defaultLimit, string $label): void {
    $rate = pb_token_bucket_rate_limit($scope, $keyHash, $requestedLimit, $defaultLimit, pb_rate_limit_ceiling());
    if (empty($rate['available'])) {
        header('Retry-After: 3');
        json_out(503, ['ok'=>false, 'result'=>'rate_limiter_unavailable', 'message'=>'Rate limiter is temporarily unavailable. Retry shortly.']);
    }
    header('X-RateLimit-Limit: ' . (int)$rate['limit']);
    header('X-RateLimit-Remaining: ' . (int)$rate['remaining']);
    header('X-RateLimit-Policy: per-key-token-bucket');
    if (empty($rate['allowed'])) {
        $retry = max(1, (int)$rate['retry_after']);
        header('Retry-After: ' . $retry);
        pb_admin_log('warning', 'api_rate_limited', $label . ' API key reached its configured per-minute limit.');
        json_out(429, ['ok'=>false, 'result'=>'rate_limited', 'message'=>'API key rate limit reached. Retry after the indicated time.', 'limit_per_minute'=>(int)$rate['limit'], 'remaining'=>0, 'retry_after_seconds'=>$retry]);
    }
}

function u_substr(string $value, int $start, int $length): string {
    if (function_exists('mb_substr')) return mb_substr($value, $start, $length, 'UTF-8');
    if (preg_match_all('/./us', $value, $chars)) return implode('', array_slice($chars[0], $start, $length));
    return substr($value, $start, $length);
}
function u_lower(string $value): string { return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value); }
function base64url(string $data): string { return rtrim(strtr(base64_encode($data), '+/', '-_'), '='); }
function current_route(): string {
    $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
    if (preg_match('#^/api/([a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*)/?$#', $path, $m)) return 'api/' . strtolower($m[1]);
    if (preg_match('#^/apikey=([^/]+)$#', $path, $m)) {
        $part = []; parse_str('apikey=' . $m[1], $part); $_GET = array_merge($_GET, $part); return 'api/verify';
    }
    if ($path === '/' && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET'
        && isset($_GET['apikey']) && (isset($_GET['txnid']) || isset($_GET['txn_id']))) return 'api/verify';
    if (preg_match('#^/checkout/([a-z0-9][a-z0-9-]{1,47})/([a-f0-9]{64})/?$#', $path, $m)) {
        $GLOBALS['PB_CHECKOUT_REQUEST_SLUG'] = strtolower($m[1]);
        $GLOBALS['PB_CHECKOUT_ROUTE_TOKEN'] = $m[2];
        return 'checkout/page/' . $m[2];
    }
    if ($path === '/pay' || $path === '/pay/') {
        $trackingToken = strtolower(trim((string)($_GET['trackingNumber'] ?? ($_GET['tracking_number'] ?? ($_GET['pp_id'] ?? '')))));
        if (preg_match('/^[a-f0-9]{64}$/', $trackingToken)) {
            $GLOBALS['PB_CHECKOUT_ROUTE_TOKEN'] = $trackingToken;
            return 'checkout/page/' . $trackingToken;
        }
        return 'checkout/page/invalid';
    }
    if (preg_match('#^/pay/([a-f0-9]{64})/?$#', $path, $m)) { $GLOBALS['PB_CHECKOUT_ROUTE_TOKEN'] = $m[1]; return 'checkout/page/' . $m[1]; }
    if ($path === '/admin' || $path === '/admin/') return 'admin';
    if ($path === '/healthz' || $path === '/healthz/') return 'healthz';
    if ($path === '/health' || $path === '/health/') return 'api/health';
    return '';
}
function firebase_slot_enabled(int $slot): bool { return false; }
function service_account(int $slot = 1): array {
    $sa = json_decode(envv('PB_FIREBASE_SERVICE_ACCOUNT_JSON'), true);
    if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key']) || empty($sa['token_uri'])) {
        throw new RuntimeException('Primary Firebase service account configuration is invalid.');
    }
    $sa['private_key'] = str_replace('\\n', "\n", (string)$sa['private_key']);
    return $sa;
}
function firebase_token(int $slot = 1): string {
    static $token = '';
    static $expiry = 0;
    if ($token !== '' && $expiry > time() + 90) return $token;
    $sa = service_account(1);
    $cacheFile = sys_get_temp_dir() . '/pb_oauth_primary_' . preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($sa['project_id'] ?? 'project')) . '.json';
    if (is_file($cacheFile)) {
        $cached = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($cached) && !empty($cached['access_token']) && (int)($cached['expires_at'] ?? 0) > time() + 90) {
            $token = (string)$cached['access_token']; $expiry = (int)$cached['expires_at']; return $token;
        }
    }
    $now = time();
    $head = base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claim = base64url(json_encode([
        'iss' => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/firebase.database',
        'aud' => $sa['token_uri'], 'iat' => $now, 'exp' => $now + 3500
    ]));
    $unsigned = $head . '.' . $claim;
    $private = openssl_pkey_get_private($sa['private_key']);
    if ($private === false) throw new RuntimeException('Firebase private key cannot be loaded.');
    $sig = '';
    if (!openssl_sign($unsigned, $sig, $private, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Firebase OAuth signing failed.');
    $tokenBody = http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned . '.' . base64url($sig)]);
    $tokenDeadline = microtime(true) + 10.0;
    $data = null; $code = 0; $err = '';
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $remaining = $tokenDeadline - microtime(true);
        if ($remaining < 0.5) break;
        $timeoutMs = max(500, min(4000, (int)floor(($remaining / (3 - $attempt)) * 1000)));
        $ch = curl_init((string)$sa['token_uri']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $tokenBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => min(2500, $timeoutMs), CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2
        ]);
        $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = (int)curl_errno($ch); $err = curl_error($ch); curl_close($ch);
        $data = json_decode((string)$body, true);
        if ($body !== false && $code >= 200 && $code < 300 && is_array($data) && !empty($data['access_token'])) break;
        $retryable = in_array($code, [408,425,429,500,502,503,504], true) || in_array($errno, [5,6,7,18,28,35,52,55,56], true);
        if (!$retryable || $attempt >= 2) break;
        $backoff = min(150000 * ($attempt + 1), max(0, (int)(($tokenDeadline - microtime(true)) * 1000000)));
        if ($backoff > 0) usleep($backoff);
    }
    if (!is_array($data) || empty($data['access_token'])) {
        throw new RuntimeException('Firebase server authentication failed (HTTP ' . $code . '). ' . $err);
    }
    $token = (string)$data['access_token']; $expiry = $now + (int)($data['expires_in'] ?? 3500);
    @file_put_contents($cacheFile, json_encode(['access_token' => $token, 'expires_at' => $expiry]), LOCK_EX);
    @chmod($cacheFile, 0600);
    return $token;
}
function fb_request_target(int $slot, string $method, string $path, $payload = null, array $extraHeaders = [], array $query = [], float $timeoutSeconds = 12.0): array {
    $base = rtrim(envv('PB_FIREBASE_DATABASE_URL'), '/');
    if ($base === '') throw new RuntimeException('Primary Firebase database URL is not configured.');
    $segments = array_map('rawurlencode', array_filter(explode('/', trim($path, '/')), 'strlen'));
    $url = $base . '/' . implode('/', $segments) . '.json';
    if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $headers = array_merge(['Authorization: Bearer ' . firebase_token(1), 'Accept: application/json'], $extraHeaders);
    if ($payload !== null) $headers[] = 'Content-Type: application/json';

    $method = strtoupper($method);
    $budget = max(0.15, min(180.0, $timeoutSeconds));
    $deadline = microtime(true) + $budget;
    
    
    $retrySafe = in_array($method, ['GET', 'PATCH'], true);
    $maxAttempts = $retrySafe ? 4 : 1;
    $lastError = '';
    $lastCode = 0;
    $retryHttpCodes = [408, 425, 429, 500, 502, 503, 504];

    for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
        $remaining = $deadline - microtime(true);
        if ($remaining < 0.12) break;
        $attemptsLeft = max(1, $maxAttempts - $attempt);
        $attemptTimeoutMs = max(150, min(180000, (int)floor(($remaining / $attemptsLeft) * 1000)));
        $connectTimeoutMs = max(100, min(5000, $attemptTimeoutMs));
        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
            CURLOPT_TIMEOUT_MS => $attemptTimeoutMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$responseHeaders) {
                $len = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                return $len;
            }
        ]);
        if ($payload !== null) {
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            if ($encoded === false) { curl_close($ch); throw new RuntimeException('Could not encode Firebase JSON payload.'); }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded);
        }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = (int)curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body !== false) {
            $lastCode = $code;
            if (!($retrySafe && in_array($code, $retryHttpCodes, true) && $attempt + 1 < $maxAttempts && microtime(true) < $deadline)) {
                return ['code' => $code, 'body' => (string)$body, 'json' => json_decode((string)$body, true), 'headers' => $responseHeaders];
            }
            $lastError = 'Firebase HTTP ' . $code;
        } else {
            $lastError = $error !== '' ? $error : ('cURL error ' . $errno);
            $retryableCurl = in_array($errno, [5, 6, 7, 18, 28, 35, 52, 55, 56], true);
            if (!$retrySafe || !$retryableCurl || $attempt + 1 >= $maxAttempts || microtime(true) >= $deadline) break;
        }

        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.03) break;
        $backoffUs = min((int)(50000 * ($attempt + 1)), (int)floor($remaining * 1000000));
        if ($backoffUs > 0) usleep($backoffUs);
    }
    throw new RuntimeException('Firebase request failed within ' . number_format($budget, 2) . 's (HTTP ' . $lastCode . '): ' . $lastError);
}
function fb_request(string $method, string $path, $payload = null, array $extraHeaders = [], array $query = [], float $timeoutSeconds = 12.0): array {
    return fb_request_target(1, $method, $path, $payload, $extraHeaders, $query, $timeoutSeconds);
}
function fb_get(string $path): array {
    $r = fb_request('GET', $path);
    if ($r['code'] < 200 || $r['code'] >= 300) throw new RuntimeException('Firebase read failed at ' . $path . ' (HTTP ' . $r['code'] . ').');
    return is_array($r['json']) ? $r['json'] : [];
}
function fb_query(string $path, array $query): array {
    $r = fb_request('GET', $path, null, [], $query);
    if ($r['code'] < 200 || $r['code'] >= 300) {
        $detail = '';
        if (is_array($r['json'] ?? null)) {
            $detail = trim((string)($r['json']['error'] ?? $r['json']['message'] ?? ''));
        }
        if ($detail === '') $detail = trim(strip_tags((string)($r['body'] ?? '')));
        $detail = preg_replace('/[\r\n\t]+/', ' ', $detail);
        if ($detail === '') $detail = 'No error details returned by Firebase.';
        $detail = substr($detail, 0, 260);
        $hint = stripos($detail, 'index') !== false
            ? ' Publish or merge the included Firebase_LOCKED_RULES.json in Firebase Console → Realtime Database → Rules.'
            : '';
        throw new RuntimeException('Firebase query failed at ' . $path . ' (HTTP ' . $r['code'] . '): ' . $detail . $hint);
    }
    return is_array($r['json']) ? $r['json'] : [];
}
function fb_write(string $method, string $path, $data, float $timeoutSeconds = 12.0): void {
    $r = fb_request_target(1, $method, $path, $data, [], [], $timeoutSeconds);
    if ($r['code'] < 200 || $r['code'] >= 300) throw new RuntimeException('Firebase write failed at ' . $path . ' (HTTP ' . $r['code'] . ').');
}
function fb_delete(string $path): void {
    $r = fb_request_target(1, 'DELETE', $path);
    if ($r['code'] < 200 || $r['code'] >= 300) throw new RuntimeException('Firebase delete failed at ' . $path . ' (HTTP ' . $r['code'] . ').');
}
function fb_create_only_target(int $slot, string $path, array $data): bool {
    
    
    
    $write = fb_request_target($slot, 'PUT', $path, $data, ['If-Match: null_etag'], ['print' => 'silent'], 8.0);
    if ($write['code'] === 412) return false;
    if ($write['code'] >= 200 && $write['code'] < 300) return true;
    
    
    if ($write['code'] !== 400 && $write['code'] !== 405) {
        throw new RuntimeException('Firebase atomic create failed (HTTP ' . $write['code'] . ').');
    }
    $read = fb_request_target($slot, 'GET', $path, null, ['X-Firebase-ETag: true'], [], 5.0);
    if ($read['code'] < 200 || $read['code'] >= 300) throw new RuntimeException('Firebase duplicate lookup failed (HTTP ' . $read['code'] . ').');
    if (trim($read['body']) !== '' && trim($read['body']) !== 'null') return false;
    $etag = (string)($read['headers']['etag'] ?? '');
    if ($etag === '') throw new RuntimeException('Firebase did not provide an ETag.');
    $fallbackWrite = fb_request_target($slot, 'PUT', $path, $data, ['If-Match: ' . $etag], [], 5.0);
    if ($fallbackWrite['code'] === 412) return false;
    if ($fallbackWrite['code'] < 200 || $fallbackWrite['code'] >= 300) throw new RuntimeException('Firebase conditional create failed (HTTP ' . $fallbackWrite['code'] . ').');
    return true;
}
function fb_create_only(string $path, array $data): bool {
    return fb_create_only_target(1, $path, $data);
}
function fb_atomic_add_target(int $slot, string $path, array $delta, int $retries = 8, float $timeoutSeconds = 12.0): void {
    for ($i = 0; $i < $retries; $i++) {
        $r = fb_request_target($slot, 'GET', $path, null, ['X-Firebase-ETag: true'], [], $timeoutSeconds);
        if ($r['code'] < 200 || $r['code'] >= 300) throw new RuntimeException('Firebase aggregate read failed.');
        $current = is_array($r['json']) ? $r['json'] : [];
        foreach ($delta as $field => $value) $current[$field] = (float)($current[$field] ?? 0) + (float)$value;
        $etag = (string)($r['headers']['etag'] ?? '');
        if ($etag === '') throw new RuntimeException('Firebase aggregate ETag missing.');
        $w = fb_request_target($slot, 'PUT', $path, $current, ['If-Match: ' . $etag], [], $timeoutSeconds);
        if ($w['code'] >= 200 && $w['code'] < 300) return;
        if ($w['code'] !== 412) throw new RuntimeException('Firebase aggregate write failed (HTTP ' . $w['code'] . ').');
        usleep(20000 * ($i + 1));
    }
    throw new RuntimeException('Firebase aggregate contention; retry later.');
}
function fb_atomic_add(string $path, array $delta, int $retries = 8, float $timeoutSeconds = 12.0): void {
    fb_atomic_add_target(1, $path, $delta, $retries, $timeoutSeconds);
}
function add_sharded_totals(string $root, array $delta, float $timeoutSeconds = 12.0): void {
    $shard = sprintf('%02d', random_int(0, 31));
    fb_atomic_add($root . '/shards/' . $shard, $delta, 2, $timeoutSeconds);
}
function add_sharded_totals_single(string $root, array $delta, float $timeoutSeconds = 0.8): void {
    
    
    $base = rtrim(envv('PB_FIREBASE_DATABASE_URL'), '/');
    if ($base === '') throw new RuntimeException('Primary Firebase database URL is not configured.');
    $shard = sprintf('%02d', random_int(0, 31));
    $updates = [];
    foreach ($delta as $field => $value) {
        $field = (string)$field;
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $field) || !is_numeric($value) || !is_finite((float)$value)) {
            throw new RuntimeException('Invalid aggregate increment field.');
        }
        $updates[trim($root, '/') . '/shards/' . $shard . '/' . $field] = ['.sv' => ['increment' => (float)$value]];
    }
    if (!$updates) return;
    $encoded = json_encode($updates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    if ($encoded === false) throw new RuntimeException('Could not encode metric increment patch.');
    $token = firebase_token(1);
    $url = $base . '.json?print=silent';
    $timeoutMs = max(200, min(2000, (int)ceil(max(0.2, $timeoutSeconds) * 1000)));
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'PATCH', CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => min(1000, $timeoutMs), CURLOPT_TIMEOUT_MS => $timeoutMs,
        CURLOPT_NOSIGNAL => true, CURLOPT_POSTFIELDS => $encoded,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json', 'Content-Type: application/json', 'Connection: keep-alive'],
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2
    ]);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = (int)curl_errno($ch); $error = curl_error($ch); curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300) {
        throw new RuntimeException('Atomic metric increment failed (HTTP ' . $code . ', cURL ' . $errno . '): ' . $error);
    }
}
function add_sharded_totals_pair(string $firstRoot, string $secondRoot, array $delta, float $timeoutSeconds = 1.5): void {
    
    
    
    $base = rtrim(envv('PB_FIREBASE_DATABASE_URL'), '/');
    if ($base === '') throw new RuntimeException('Primary Firebase database URL is not configured.');
    $updates = [];
    foreach ([$firstRoot, $secondRoot] as $root) {
        $shard = sprintf('%02d', random_int(0, 31));
        foreach ($delta as $field => $value) {
            $field = (string)$field;
            if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $field) || !is_numeric($value) || !is_finite((float)$value)) {
                throw new RuntimeException('Invalid aggregate increment field.');
            }
            $path = trim($root, '/') . '/shards/' . $shard . '/' . $field;
            $updates[$path] = ['.sv' => ['increment' => (float)$value]];
        }
    }
    if (!$updates) return;
    $encoded = json_encode($updates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    if ($encoded === false) throw new RuntimeException('Could not encode report increment patch.');
    $token = firebase_token(1);
    $url = $base . '.json?print=silent';
    $timeoutMs = max(250, min(5000, (int)ceil(max(0.25, $timeoutSeconds) * 1000)));
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'PATCH', CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => min(2000, $timeoutMs), CURLOPT_TIMEOUT_MS => $timeoutMs,
        CURLOPT_NOSIGNAL => true, CURLOPT_POSTFIELDS => $encoded,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json', 'Content-Type: application/json', 'Connection: keep-alive'],
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2
    ]);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = (int)curl_errno($ch); $error = curl_error($ch); curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300) {
        
        
        throw new RuntimeException('Atomic report increment failed (HTTP ' . $code . ', cURL ' . $errno . '): ' . $error);
    }
}
function key_hash(string $key): string { return hash_hmac('sha256', strtoupper(trim($key)), secret_pepper()); }
function encrypt_admin_key(string $plain): array {
    $encKey = hash('sha256', 'payment-bridge-admin-key-reveal|' . secret_pepper(), true);
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $encKey, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) throw new RuntimeException('Could not encrypt the new key for Admin copy access.');
    return ['secret_cipher' => base64_encode($cipher), 'secret_iv' => base64_encode($iv), 'secret_tag' => base64_encode($tag), 'secret_version' => 1];
}
function decrypt_admin_key(array $record): string {
    if (empty($record['secret_cipher']) || empty($record['secret_iv']) || empty($record['secret_tag'])) return '';
    $cipher = base64_decode((string)$record['secret_cipher'], true);
    $iv = base64_decode((string)$record['secret_iv'], true);
    $tag = base64_decode((string)$record['secret_tag'], true);
    if ($cipher === false || $iv === false || $tag === false || strlen($iv) !== 12 || strlen($tag) !== 16) return '';
    $encKey = hash('sha256', 'payment-bridge-admin-key-reveal|' . secret_pepper(), true);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $encKey, OPENSSL_RAW_DATA, $iv, $tag);
    return is_string($plain) ? $plain : '';
}
function request_json(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 120000) json_out(413, ['ok' => false, 'message' => 'Request too large.']);
    $value = json_decode($raw, true);
    if (!is_array($value)) return $_POST;
    return $value;
}
function header_value(string $name): string {
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    $value = trim((string)($_SERVER[$serverKey] ?? ''));
    if ($value === '' && strcasecmp($name, 'Authorization') === 0) {
        $value = trim((string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ($_SERVER['HTTP_REDIRECT_HTTP_AUTHORIZATION'] ?? '')));
    }
    return $value;
}
function app_key_record(string $rawKey): array {
    if ($rawKey === '' || strlen($rawKey) < 24 || strlen($rawKey) > 256) json_out(401, ['ok' => false, 'message' => 'App upload key is required.']);
    $hash = key_hash($rawKey);
    $record = fb_get('settings/app_upload_keys/' . $hash);
    if (empty($record['active'])) json_out(401, ['ok' => false, 'message' => 'App upload key is invalid or revoked.']);
    $configuredLimit = (int)($record['rate_limit_per_min'] ?? pb_app_rate_limit_default());
    enforce_key_rate_limit('app-upload', $hash, $configuredLimit, pb_app_rate_limit_default(), 'App Upload');
    return ['hash' => $hash, 'record' => $record];
}
function verification_key_record(string $rawKey): array {
    if ($rawKey === '' || strlen($rawKey) < 24 || strlen($rawKey) > 256) json_out(401, ['status' => false, 'result' => 'unauthorized', 'message' => 'API key is required.']);
    $hash = key_hash($rawKey);
    $record = fb_get('settings/verification_api_keys/' . $hash);
    if (empty($record['active'])) json_out(401, ['status' => false, 'result' => 'unauthorized', 'message' => 'API key is invalid or revoked.']);
    return ['hash' => $hash, 'record' => $record];
}
function verification_rate_limit(string $keyHash, int $requestedLimit = 0, int $configuredDefault = 6000): array {
    return pb_token_bucket_rate_limit('verification', $keyHash, $requestedLimit, $configuredDefault, pb_rate_limit_ceiling());
}

function valid_device_id(string $id): bool { return preg_match('/^[A-Za-z0-9_-]{8,80}$/', $id) === 1; }
function authenticate_app(array $body): array {
    $key = header_value('X-App-Key');
    if ($key === '') $key = (string)($body['app_key'] ?? '');
    $app = app_key_record($key);
    $submittedPackage = trim((string)($body['package_name'] ?? header_value('X-App-Package')));
    $expectedPackage = pb_android_package_name();
    if ($submittedPackage === '' || !hash_equals($expectedPackage, $submittedPackage)) {
        json_out(403, ['ok' => false, 'message' => 'This app package is not authorized. Install the official Payment Gateway app and login.']);
    }
    $deviceId = trim((string)($body['device_id'] ?? ''));
    if (!valid_device_id($deviceId)) json_out(422, ['ok' => false, 'message' => 'Invalid installation ID.']);
    $device = fb_get('devices/' . $deviceId);
    if (!empty($device['blocked'])) json_out(403, ['ok' => false, 'message' => 'This installation is disabled by administrator.']);
    return ['key' => $app, 'device_id' => $deviceId, 'device' => $device];
}
function require_app_download_auth(): void {
    $submittedPackage = trim(header_value('X-App-Package'));
    if ($submittedPackage === '' || !hash_equals(pb_android_package_name(), $submittedPackage)) {
        json_out(403, ['ok'=>false, 'message'=>'This app package is not authorized.']);
    }
    app_key_record(header_value('X-App-Key'));
}
function update_device_seen(string $deviceId, array $body, string $keyHash, string $state = 'active', ?array $oldRecord = null): void {
    $path = 'devices/' . $deviceId;
    $old = is_array($oldRecord) ? $oldRecord : fb_get($path);
    $now = time();
    $record = [
        'device_id' => $deviceId,
        'package_name' => pb_android_package_name(),
        'label' => u_substr(trim((string)($body['device_label'] ?? ($old['label'] ?? ''))), 0, 80),
        'location_sharing_enabled' => !empty($body['location_sharing_enabled']),
        'model' => u_substr(trim((string)($body['model'] ?? ($old['model'] ?? 'Unknown'))), 0, 100),
        'app_version' => u_substr(trim((string)($body['app_version'] ?? ($old['app_version'] ?? ''))), 0, 32),
        'app_key_hash' => $keyHash,
        'active' => true,
        'blocked' => false,
        'connection_state' => $state,
        'permission_sms' => !empty($body['permission_sms']),
        'permission_notifications' => !empty($body['permission_notifications']),
        'permission_battery_exempt' => !empty($body['permission_battery_exempt']),
        'background_restricted' => !empty($body['background_restricted']),
        'network_connected' => !empty($body['network_connected']),
        'pending_queue_count' => max(0, min(50000, (int)($body['pending_queue_count'] ?? ($old['pending_queue_count'] ?? 0)))),
        'last_sms_received_at' => max(0, (int)($body['last_sms_received_at'] ?? ($old['last_sms_received_at'] ?? 0))),
        'last_sms_synced_at' => max(0, (int)($body['last_sms_synced_at'] ?? ($old['last_sms_synced_at'] ?? 0))),
        'last_sync_error' => u_substr(trim((string)($body['last_sync_error'] ?? ($old['last_sync_error'] ?? ''))), 0, 220),
        'android_sdk' => max(0, min(100, (int)($body['android_sdk'] ?? 0))),
        'permission_sim_info' => !empty($body['permission_sim_info']),
        'sim_count' => max(0, min(8, (int)($body['sim_count'] ?? ($old['sim_count'] ?? 0)))),
        'sim_info' => is_array($body['sim_info'] ?? null) ? array_slice(array_map(function($item) { if (!is_array($item)) return []; return ['slot'=>u_substr(trim((string)($item['slot'] ?? 'unknown')),0,12),'label'=>u_substr(trim((string)($item['label'] ?? '')),0,48),'carrier'=>u_substr(trim((string)($item['carrier'] ?? '')),0,64)]; }, $body['sim_info']),0,8) : ($old['sim_info'] ?? []),
        'first_seen' => (int)($old['first_seen'] ?? $now),
        'last_seen' => $now,
        'last_login_at' => $state === 'logged_in' ? $now : (int)($old['last_login_at'] ?? 0),
        'last_connect_at' => ($state === 'active' && (string)($old['connection_state'] ?? '') !== 'active') ? $now : (int)($old['last_connect_at'] ?? 0),
        'last_heartbeat_at' => $state === 'active' ? $now : (int)($old['last_heartbeat_at'] ?? 0)
    ];
    if (empty($body['location_sharing_enabled'])) {
        
        $record['location_latitude'] = null;
        $record['location_longitude'] = null;
        $record['location_accuracy_m'] = null;
        $record['location_updated_at'] = null;
        $record['location_provider'] = null;
    } else {
        $lat = $body['location_latitude'] ?? null;
        $lng = $body['location_longitude'] ?? null;
        $locTime = (int)($body['location_updated_at'] ?? 0);
        $accuracy = (float)($body['location_accuracy_m'] ?? 0);
        $validFix = is_numeric($lat) && is_numeric($lng)
            && (float)$lat >= -90 && (float)$lat <= 90
            && (float)$lng >= -180 && (float)$lng <= 180
            && $accuracy >= 0 && $accuracy <= 50000
            && $locTime > 0 && $locTime <= (int)(microtime(true) * 1000) + 300000
            && $locTime >= (int)(microtime(true) * 1000) - 86400000;
        if ($validFix) {
            $record['location_latitude'] = round((float)$lat, 6);
            $record['location_longitude'] = round((float)$lng, 6);
            $record['location_accuracy_m'] = round($accuracy, 1);
            $record['location_updated_at'] = $locTime;
            $provider = trim((string)($body['location_provider'] ?? ''));
            $record['location_provider'] = in_array($provider, ['gps','network','passive','fused'], true) ? $provider : 'unknown';
        }
    }
    fb_write('PATCH', $path, $record);
}
function api_app_validate(array $body): void {
    $auth = authenticate_app($body);
    update_device_seen($auth['device_id'], $body, $auth['key']['hash'], 'logged_in');
    json_out(200, ['ok' => true, 'status' => 'active', 'device_id' => $auth['device_id'], 'message' => 'App key accepted. This key can be used on multiple devices.']);
}
function api_heartbeat(array $body): void {
    $auth = authenticate_app($body);
    update_device_seen($auth['device_id'], $body, $auth['key']['hash'], 'active');
    json_out(200, ['ok' => true, 'status' => 'active', 'server_time' => time()]);
}
function api_disconnect(array $body): void {
    $auth = authenticate_app($body);
    fb_write('PATCH', 'devices/' . $auth['device_id'], ['last_seen' => time(), 'last_disconnect_at' => time(), 'connection_state' => 'disconnected']);
    json_out(200, ['ok' => true, 'status' => 'disconnected']);
}
function lookup_attempt_path(string $txnId): string {
    return 'verification_lookup_attempts/' . hash('sha256', strtoupper(trim($txnId)));
}
function add_lookup_attempt(string $txnId, int $retries = 2, float $timeoutSeconds = 0.8): void {
    $path = lookup_attempt_path($txnId);
    for ($i = 0; $i < max(1, min(3, $retries)); $i++) {
        $r = fb_request('GET', $path, null, ['X-Firebase-ETag: true'], [], $timeoutSeconds);
        if ($r['code'] < 200 || $r['code'] >= 300) throw new RuntimeException('Could not read verification attempt counter.');
        $current = is_array($r['json']) ? $r['json'] : [];
        $current['attempt_count'] = (int)($current['attempt_count'] ?? 0) + 1;
        $current['last_attempt_at'] = time();
        $etag = (string)($r['headers']['etag'] ?? '');
        if ($etag === '') throw new RuntimeException('Verification attempt counter ETag missing.');
        $w = fb_request('PUT', $path, $current, ['If-Match: ' . $etag], [], $timeoutSeconds);
        if ($w['code'] >= 200 && $w['code'] < 300) return;
        if ($w['code'] !== 412) throw new RuntimeException('Could not save verification attempt counter.');
        usleep(15000 * ($i + 1));
    }
    throw new RuntimeException('Verification attempt counter busy.');
}
function parse_month_ms(array $item): string {
    $ms = (int)($item['transaction_at_ms'] ?? 0);
    if ($ms <= 0) $ms = (int)($item['received_at_ms'] ?? 0);
    $ts = $ms > 0 ? (int)floor($ms / 1000) : time();
    return date('Y-m', $ts);
}
function process_ingest_item(array $auth, array $item, array $body): array {
    $smsKey = strtolower(trim((string)($item['sms_key'] ?? '')));
    $reportedMethod = strtolower(trim((string)($item['method'] ?? '')));
    $smsSender = trim((string)($item['sms_sender'] ?? ''));
    $rawSmsBody = (string)($item['message'] ?? '');
    if (!preg_match('/^[a-f0-9]{32,64}$/', $smsKey)) throw new InvalidArgumentException('Invalid SMS idempotency key.');
    
    
    $trustedMethod = function_exists('pb_checkout_sender_method') ? pb_checkout_sender_method($smsSender) : '';
    $senderVerified = $trustedMethod !== '';
    $method = $senderVerified ? $trustedMethod : $reportedMethod;
    if (!in_array($method, ['bkash', 'nagad', 'rocket'], true)) throw new InvalidArgumentException('Unsupported payment method.');
    $serverParsed = $senderVerified && function_exists('pb_gateway_parse_sms') ? pb_gateway_parse_sms($rawSmsBody) : [];
    $txnId = $senderVerified ? strtoupper(trim((string)($serverParsed['txn_id'] ?? ''))) : '';
    $amount = $senderVerified ? (float)($serverParsed['amount'] ?? 0) : 0.0;
    if ($amount < 0 || $amount > 100000000) throw new InvalidArgumentException('Invalid amount.');
    if ($txnId !== '' && !preg_match('/^[A-Z0-9_-]{4,100}$/', $txnId)) throw new InvalidArgumentException('Invalid transaction id.');
    $counterparty = $senderVerified ? trim((string)($serverParsed['counterparty_number'] ?? '')) : '';
    $receivedMs = (int)($item['received_at_ms'] ?? 0);
    if ($receivedMs <= 0) $receivedMs = (int)(microtime(true) * 1000);
    $transactionMs = (int)($item['transaction_at_ms'] ?? 0);
    $eventMs = $transactionMs > 0 ? $transactionMs : $receivedMs;
    $createdAt = (int)floor($eventMs / 1000);
    $storedAt = time();
    $deviceId = $auth['device_id'];
    $month = parse_month_ms($item);
    $day = date('Y-m-d', $createdAt);
    $simSlot = trim((string)($item['sim_slot'] ?? 'unknown'));
    $simLabel = u_substr(trim((string)($item['sim_label'] ?? '')), 0, 80);
    $simNumber = normalize_number((string)($item['sim_number'] ?? ''));
    $simCarrier = u_substr(trim((string)($item['sim_carrier'] ?? '')), 0, 80);
    $simIdentity = $simNumber !== '' ? 'number:' . $simNumber : ('device:' . $deviceId . '|slot:' . $simSlot . '|carrier:' . u_lower($simCarrier));
    $simKey = hash('sha256', $simIdentity);
    if ($simLabel === '') $simLabel = $simCarrier !== '' ? $simCarrier . ' · ' . ($simSlot === 'unknown' ? 'SIM' : 'SIM ' . $simSlot) : ($simSlot === 'unknown' ? 'SIM unknown' : 'SIM ' . $simSlot);
    $lookupAttempts = [];
    if ($txnId !== '') {
        try { $lookupAttempts = fb_get(lookup_attempt_path($txnId)); }
        catch (Throwable $lookupCounterError) { error_log('[PB_INGEST] verification attempt metadata read skipped: ' . get_class($lookupCounterError)); }
    }
    $priorVerifyAttempts = (int)($lookupAttempts['attempt_count'] ?? 0);
    $record = [
        'amount' => $amount,
        'sender' => $counterparty,
        'txn_id' => $txnId,
        'method' => $method,
        'payment_medium' => $method,
        'client_reported_method' => $reportedMethod,
        'transaction_type' => (string)($serverParsed['transaction_type'] ?? 'unparsed'),
        'transaction_type_source' => $senderVerified ? 'server_parser_after_sender_allowlist' : 'blocked_untrusted_sender',
        'direction' => (string)($serverParsed['direction'] ?? 'unknown'),
        'counterparty_role' => $counterparty !== '' ? 'sender' : '',
        'parse_status' => (string)($serverParsed['parse_status'] ?? ($senderVerified ? 'unparsed' : 'untrusted_sender')),
        'sender_verified' => $senderVerified,
        'sender_trust_result' => $senderVerified ? 'allowlisted_exact_match' : 'sender_not_allowlisted',
        'reference' => (string)($serverParsed['reference'] ?? ''),
        'fee_amount' => (float)($serverParsed['fee_amount'] ?? 0),
        'balance' => (float)($serverParsed['balance'] ?? 0),
        'sms_sender' => u_substr($smsSender, 0, 120),
        'counterparty_name' => '',
        'message' => u_substr($rawSmsBody, 0, 3000),
        'transaction_at' => (string)($item['transaction_at'] ?? ''),
        'transaction_at_ms' => $transactionMs,
        'received_at' => (string)($item['received_at'] ?? date('Y-m-d H:i:s', (int)floor($receivedMs / 1000))),
        'received_at_ms' => $receivedMs,
        'created_at' => $createdAt,
        'day' => $day,
        'sim_key' => $simKey,
        'sim_slot' => $simSlot,
        'sim_label' => $simLabel,
        'sim_number' => $simNumber,
        'sim_carrier' => $simCarrier,
        'sim_subscription_id' => (int)($item['sim_subscription_id'] ?? -1),
        'stored_at' => $storedAt,
        'currency' => 'BDT',
        'status' => !$senderVerified ? 'untrusted_sender' : (!empty($serverParsed['ok']) ? 'unused' : 'parse_review'),
        'verify_attempt_count' => $priorVerifyAttempts,
        'last_verify_attempt_at' => (int)($lookupAttempts['last_attempt_at'] ?? 0),
        'device_id' => $auth['device_id']
    ];
    $smsSaved = fb_create_only('sms_messages/' . $smsKey, $record);
    if ($smsSaved && !$senderVerified) {
        pb_admin_log('warning', 'sms_untrusted_sender', 'SMS was stored for review but its sender ID is not allowlisted.', ['device_id'=>$deviceId]);
    } elseif ($smsSaved && empty($serverParsed['ok'])) {
        pb_admin_log('warning', 'sms_parse_review', 'SMS was stored for review because the server could not safely parse a payment transaction.', ['device_id'=>$deviceId]);
    }
    $txnSaved = false; $txnAlreadySaved = false; $txnDuplicate = false; $txnKey = '';
    $duplicateEventSaved = false;
    $reportTotals = [];
    if ($senderVerified && !empty($serverParsed['ok']) && $txnId !== '' && $amount > 0 && in_array(strtolower((string)($serverParsed['direction'] ?? '')), ['credit', 'debit'], true)) {
        $txnKey = hash('sha256', $method . '|' . $txnId);
        $record['sms_id'] = $smsKey;
        $record['month'] = $month;
        $txnSaved = fb_create_only('payment_transactions/' . $txnKey, $record);
        $txnDuplicate = false;
        if (!$txnSaved) {
            $existing = fb_get('payment_transactions/' . $txnKey);
            $sameSmsRetry = (string)($existing['sms_id'] ?? '') === $smsKey;
            $txnAlreadySaved = $sameSmsRetry;
            $txnDuplicate = !$sameSmsRetry;
            if ($txnDuplicate) {
                $duplicateEventKey = hash('sha256', $method . '|' . $txnId . '|' . $smsKey);
                $duplicateEvent = [
                    'method' => $method, 'txn_id' => $txnId, 'amount' => $amount,
                    'sms_id' => $smsKey, 'device_id' => $deviceId,
                    'created_at' => $createdAt, 'stored_at' => $storedAt
                ];
                try {
                    if (fb_create_only('duplicate_events/' . $duplicateEventKey, $duplicateEvent)) {
                        $duplicateEventSaved = true;
                        pb_admin_log('warning', 'duplicate_transaction_sms', 'A second SMS with an existing payment TxnID was stored as a duplicate event and not added as a new payment.', ['device_id'=>$deviceId,'txn_id'=>$txnId]);
                    }
                } catch (Throwable $ignored) {}
            }
        }
        if ($txnSaved) {
            $direction = strtolower((string)$record['direction']);
            $totals = ['payment_count' => 1];
            $simPrefix = 'sim_' . substr($simKey, 0, 24) . '_';
            $totals[$simPrefix . 'payment_count'] = 1;
            if ($direction === 'credit') {
                $totals['incoming_count'] = 1; $totals['incoming_amount'] = $amount;
                $totals[$simPrefix . 'incoming_count'] = 1; $totals[$simPrefix . 'incoming_amount'] = $amount;
            } elseif ($direction === 'debit') {
                $totals['outgoing_count'] = 1; $totals['outgoing_amount'] = $amount;
                $totals[$simPrefix . 'outgoing_count'] = 1; $totals[$simPrefix . 'outgoing_amount'] = $amount;
            }
            $reportTotals = $totals;
            try {
                fb_create_only('reports/sim_registry/' . $simKey, [
                    'sim_key' => $simKey, 'label' => $simLabel, 'number' => $simNumber,
                    'carrier' => $simCarrier, 'slot' => $simSlot, 'device_id' => $deviceId,
                    'created_at' => $storedAt
                ]);
            } catch (Throwable $ignored) {}
        } else {
            $reportTotals = [];
        }
    }
    
    if ($smsSaved) $reportTotals['sms_count'] = 1;
    if ($duplicateEventSaved) $reportTotals['duplicate_txn_count'] = 1;
    if ($reportTotals) {
        try { add_sharded_totals_pair('reports/monthly/' . $month, 'reports/daily/' . $day, $reportTotals, 1.5); }
        catch (Throwable $reportError) { error_log('[PB_INGEST] aggregate update skipped: ' . get_class($reportError)); }
    }
    return [
        'ok' => true, 'sms_key' => $smsKey, 'sms_saved' => $smsSaved, 'transaction_saved' => ($txnSaved || $txnAlreadySaved),
        'duplicate_transaction' => $txnDuplicate, 'transaction_key' => $txnKey,
        'sender_verified' => $senderVerified,
        'sender_trust_result' => $senderVerified ? 'allowlisted_exact_match' : 'sender_not_allowlisted',
        'server_method' => $senderVerified ? $trustedMethod : '',
        'server_direction' => (string)($serverParsed['direction'] ?? 'unknown'),
        'server_parse_ok' => !empty($serverParsed['ok']),
        'parser_status' => (string)($serverParsed['parse_status'] ?? ($senderVerified ? 'unparsed' : 'untrusted_sender')),
        'message' => !$senderVerified
            ? 'SMS saved for Admin review, but sender ID is not allowlisted and cannot be used for payment verification.'
            : (empty($serverParsed['ok'])
                ? 'SMS sender matched, but the server parser could not safely extract a valid TxnID, amount and direction. Saved for Admin review; it cannot verify a payment.'
                : ($txnDuplicate ? 'SMS stored; transaction already exists.' : (($txnSaved || $txnAlreadySaved) ? 'Payment transaction parsed and stored.' : 'SMS saved; transaction record was not created.'))) 

    ];
}
function refresh_ingest_device_once(array $auth, array $body): void {
    $lastSeen = (int)($auth['device']['last_seen'] ?? 0);
    if (time() - $lastSeen < 15) return;
    try {
        update_device_seen((string)$auth['device_id'], $body, (string)$auth['key']['hash'], 'active', $auth['device']);
    } catch (Throwable $deviceUpdateError) {
        error_log('[PB_INGEST] device metadata refresh skipped: ' . get_class($deviceUpdateError));
        pb_admin_log('warning', 'device_metadata_update', 'Device metadata refresh failed after SMS ingestion.', ['device_id'=>$auth['device_id']]);
    }
}

function api_ingest(array $body): void {
    $auth = authenticate_app($body);
    $item = $body['item'] ?? null;
    if (!is_array($item)) json_out(422, ['ok'=>false, 'message'=>'Payment item is missing.']);
    try {
        $result = process_ingest_item($auth, $item, $body);
        refresh_ingest_device_once($auth, $body);
        json_out(200, $result);
    } catch (InvalidArgumentException $e) {
        json_out(422, ['ok'=>false, 'sms_key'=>(string)($item['sms_key'] ?? ''), 'message'=>$e->getMessage()]);
    }
}
function api_ingest_batch(array $body): void {
    $auth = authenticate_app($body);
    $items = $body['items'] ?? null;
    if (!is_array($items) || !$items || count($items) > 24) json_out(422, ['ok'=>false, 'message'=>'Batch must contain between 1 and 24 SMS items.']);
    $results = [];
    foreach ($items as $item) {
        if (!is_array($item)) { $results[] = ['ok'=>false, 'sms_key'=>'', 'message'=>'Invalid SMS item.']; continue; }
        try { $results[] = process_ingest_item($auth, $item, $body); }
        catch (InvalidArgumentException $e) { $results[] = ['ok'=>false, 'sms_key'=>(string)($item['sms_key'] ?? ''), 'message'=>$e->getMessage()]; }
        catch (Throwable $e) {
            pb_admin_log('error', 'sms_batch_item_error', get_class($e) . ': ' . $e->getMessage(), ['device_id'=>$auth['device_id']]);
            $results[] = ['ok'=>false, 'sms_key'=>(string)($item['sms_key'] ?? ''), 'message'=>'SMS item storage failed. It remains queued for retry.'];
        }
    }
    $accepted = 0;
    foreach ($results as $result) if (!empty($result['ok'])) $accepted++;
    if ($accepted > 0) refresh_ingest_device_once($auth, $body);
    json_out(200, ['ok'=>$accepted === count($results), 'partial'=>$accepted > 0 && $accepted < count($results), 'accepted'=>$accepted, 'failed'=>count($results)-$accepted, 'results'=>$results]);
}

function normalize_number(string $value): string {
    $digitsMap = ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'];
    $translated = strtr($value, $digitsMap);
    $digits = preg_replace('/[^0-9]+/', '', $translated) ?? '';
    if (strpos($digits, '00880') === 0 && strlen($digits) >= 15) $digits = '0' . substr($digits, 5);
    elseif (strpos($digits, '880') === 0 && strlen($digits) >= 13) $digits = '0' . substr($digits, 3);
    return $digits;
}
function update_verify_inflight(string $action, string $token = '', string $keyHash = ''): array {
    $file = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'pb_verify_inflight.json';
    $fp = @fopen($file, 'c+');
    if (!$fp) return [];
    if (!@flock($fp, LOCK_EX)) { fclose($fp); return []; }
    $raw = stream_get_contents($fp);
    $state = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($state)) $state = [];
    $now = microtime(true);
    foreach ($state as $id => $entry) {
        if (!is_array($entry) || !is_numeric($entry['at'] ?? null) || (float)$entry['at'] < $now - 120.0) unset($state[$id]);
    }
    if ($action === 'add' && $token !== '' && preg_match('/^[a-f0-9]{32}$/', $token)) {
        $state[$token] = ['at'=>$now, 'key_hash'=>preg_match('/^[a-f0-9]{64}$/i', $keyHash) ? strtolower($keyHash) : ''];
    } elseif ($action === 'remove' && $token !== '') {
        unset($state[$token]);
    }
    rewind($fp); ftruncate($fp, 0); fwrite($fp, json_encode($state, JSON_UNESCAPED_SLASHES)); fflush($fp);
    @flock($fp, LOCK_UN); fclose($fp);
    return $state;
}
function current_verify_inflight(): array {
    return update_verify_inflight('list');
}
function add_api_metric(string $result, string $keyHash = ''): void {
    $month = date('Y-m'); $day = date('Y-m-d');
    $delta = ['requests' => 1];
    $field = 'result_' . preg_replace('/[^a-z_]/', '', $result);
    $delta[$field] = 1;
    if (preg_match('/^[a-f0-9]{64}$/i', $keyHash)) {
        $prefix = 'key_' . substr(strtolower($keyHash), 0, 24) . '_';
        $delta[$prefix . 'requests'] = 1;
        $delta[$prefix . $field] = 1;
    }
    
    
    try { add_sharded_totals_single('metrics/api_daily/' . $day, $delta, 0.8); } catch (Throwable $ignored) {}
}
function purge_api_key_metrics(string $keyHash): void {
    if (!preg_match('/^[a-f0-9]{64}$/i', $keyHash)) throw new RuntimeException('Invalid API key hash for metric cleanup.');
    $prefix = 'key_' . substr(strtolower($keyHash), 0, 24) . '_';
    $days = fb_get('metrics/api_daily');
    foreach ($days as $day => $dayNode) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$day) || !is_array($dayNode)) continue;
        $shards = is_array($dayNode['shards'] ?? null) ? $dayNode['shards'] : [];
        foreach ($shards as $shard => $row) {
            if (!is_array($row)) continue;
            $remove = [];
            foreach ($row as $field => $_value) {
                if (strpos((string)$field, $prefix) === 0) $remove[(string)$field] = null;
            }
            if ($remove) fb_write('PATCH', 'metrics/api_daily/' . $day . '/shards/' . rawurlencode((string)$shard), $remove);
        }
    }
}

function period_api_metrics(int $start, int $end): array {
    $startDay = date('Y-m-d', $start);
    $endDay = date('Y-m-d', $end);
    $days = fb_query('metrics/api_daily', [
        'orderBy' => '"$key"',
        'startAt' => '"' . $startDay . '"',
        'endAt' => '"' . $endDay . '"'
    ]);
    $sum = [];
    foreach ($days as $dayNode) {
        if (!is_array($dayNode)) continue;
        $shards = is_array($dayNode['shards'] ?? null) ? $dayNode['shards'] : [];
        foreach ($shards as $row) {
            if (!is_array($row)) continue;
            foreach ($row as $field => $value) {
                if (is_numeric($value)) $sum[$field] = (float)($sum[$field] ?? 0) + (float)$value;
            }
        }
    }
    return $sum;
}
function verify_response(bool $ok, string $result, string $message, ?array $record = null, array $extra = []): void {
    if (function_exists('pb_checkout_finish_context')) {
        try { pb_checkout_finish_context($ok && $result === 'success', $result, $record, $message); }
        catch (Throwable $checkoutFinalizeError) { error_log('[PB_CHECKOUT] verification finalization error: ' . get_class($checkoutFinalizeError)); }
    }
    $inflightToken = (string)($GLOBALS['PB_VERIFY_INFLIGHT_TOKEN'] ?? '');
    if ($inflightToken !== '') {
        try { update_verify_inflight('remove', $inflightToken); }
        catch (Throwable $cleanupError) { error_log('[PB_VERIFY_CLEANUP] ' . get_class($cleanupError)); }
        unset($GLOBALS['PB_VERIFY_INFLIGHT_TOKEN']);
    }
    try { add_api_metric($result, (string)($GLOBALS['PB_CURRENT_VERIFY_KEY_HASH'] ?? '')); }
    catch (Throwable $metricError) { error_log('[PB_VERIFY_METRIC] ' . get_class($metricError)); }
    if (!$ok) pb_admin_log(in_array($result, ['not_found','pending','duplicate','rate_limited'], true) ? 'warning' : 'error', 'verification_' . $result, $message, ['txn_id'=>(string)($GLOBALS['PB_LAST_VERIFY_TXN_ID'] ?? '')]);
    $out = ['status' => $ok, 'result' => $result, 'message' => $message];
    if ($record !== null) {
        $out = array_merge($out, [
            'amount' => isset($record['amount']) ? (float)$record['amount'] : null,
            'sender' => (string)($record['sender'] ?? ''),
            'sender_role' => (string)($record['counterparty_role'] ?? ''),
            'counterparty_name' => (string)($record['counterparty_name'] ?? ''),
            'txn_id' => (string)($record['txn_id'] ?? ''),
            'method' => (string)($record['method'] ?? ''),
            'payment_medium' => (string)($record['payment_medium'] ?? ($record['method'] ?? '')),
            'transaction_type' => (string)($record['transaction_type'] ?? ''),
            'transaction_type_source' => (string)($record['transaction_type_source'] ?? ''),
            'direction' => (string)($record['direction'] ?? 'unknown'),
            'sms_sender' => (string)($record['sms_sender'] ?? ''),
            'reference' => (string)($record['reference'] ?? ''),
            'fee_amount' => isset($record['fee_amount']) ? (float)$record['fee_amount'] : null,
            'balance' => isset($record['balance']) ? (float)$record['balance'] : null,
            'currency' => (string)($record['currency'] ?? 'BDT'),
            'transaction_at' => (string)($record['transaction_at'] ?? ''),
            'received_at' => (string)($record['received_at'] ?? ''),
            'sim_slot' => (string)($record['sim_slot'] ?? 'unknown'),
            'sim_label' => (string)($record['sim_label'] ?? ''),
            'sim_number' => (string)($record['sim_number'] ?? ''),
            'sim_carrier' => (string)($record['sim_carrier'] ?? ''),
            'sim_subscription_id' => (int)($record['sim_subscription_id'] ?? -1),
            'payment_status' => (string)($record['status'] ?? 'unused'),
            'transaction_status' => (string)($record['status'] ?? 'unused')
        ]);
    }
    json_out(200, array_merge($out, $extra));
}
function update_verify_attempt(string $path): array {
    for ($i = 0; $i < 5; $i++) {
        $r = fb_request('GET', $path, null, ['X-Firebase-ETag: true']);
        if ($r['code'] < 200 || $r['code'] >= 300 || !is_array($r['json'])) throw new RuntimeException('Could not update transaction verification state.');
        $record = $r['json'];
        if (!empty($record['verification_consumed']) || in_array(strtolower((string)($record['status'] ?? '')), ['used','success','verified','refunded'], true)) return $record;
        $record['verify_attempt_count'] = (int)($record['verify_attempt_count'] ?? 0) + 1;
        $record['last_verify_attempt_at'] = time();
        $etag = (string)($r['headers']['etag'] ?? '');
        $w = fb_request('PUT', $path, $record, ['If-Match: ' . $etag]);
        if ($w['code'] >= 200 && $w['code'] < 300) { return $record; }
        if ($w['code'] !== 412) throw new RuntimeException('Could not save verification attempt.');
    }
    throw new RuntimeException('Verification update busy.');
}
function query_candidate(string $method, string $txnId, float $timeoutSeconds = 3.0): ?array {
    $key = hash('sha256', $method . '|' . $txnId);
    $path = 'payment_transactions/' . $key;
    $r = fb_request('GET', $path, null, ['X-Firebase-ETag: true'], [], $timeoutSeconds);
    if ($r['code'] < 200 || $r['code'] >= 300) throw new RuntimeException('Payment lookup failed (HTTP ' . $r['code'] . ').');
    if (!is_array($r['json'])) return null;
    return ['path' => $path, 'key' => $key, 'record' => $r['json'], 'etag' => (string)($r['headers']['etag'] ?? '')];
}
function firebase_transaction_read_wave(string $base, string $token, string $txnId, array $methods, float $timeoutSeconds): array {
    if (!function_exists('curl_multi_init') || !function_exists('curl_multi_exec')) {
        throw new RuntimeException('PHP cURL multi support is required for parallel Firebase transaction lookup.');
    }
    $mh = curl_multi_init();
    if ($mh === false) throw new RuntimeException('Could not initialize parallel Firebase lookup.');
    $handles = []; $headersByMethod = [];
    $timeoutMs = max(250, min(10000, (int)floor(max(0.25, $timeoutSeconds) * 1000)));
    foreach ($methods as $method) {
        $method = strtolower((string)$method);
        if (!in_array($method, ['bkash', 'nagad', 'rocket'], true)) continue;
        $key = hash('sha256', $method . '|' . $txnId);
        $path = 'payment_transactions/' . $key;
        $segments = array_map('rawurlencode', array_filter(explode('/', trim($path, '/')), 'strlen'));
        $url = $base . '/' . implode('/', $segments) . '.json';
        $headersByMethod[$method] = [];
        $ch = curl_init($url);
        if ($ch === false) { curl_multi_close($mh); throw new RuntimeException('Could not initialize Firebase lookup request.'); }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'GET', CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => min(4000, $timeoutMs), CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json', 'X-Firebase-ETag: true', 'Connection: keep-alive'],
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$headersByMethod, $method) {
                $len = strlen($line); $parts = explode(':', $line, 2);
                if (count($parts) === 2) $headersByMethod[$method][strtolower(trim($parts[0]))] = trim($parts[1]);
                return $len;
            }
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$method] = ['handle'=>$ch, 'path'=>$path, 'key'=>$key];
    }
    $running = null; $done = [];
    do {
        $multiCode = curl_multi_exec($mh, $running);
        while (($info = curl_multi_info_read($mh)) !== false) {
            if (($info['msg'] ?? 0) === CURLMSG_DONE && isset($info['handle'])) $done[] = $info['handle'];
        }
        if ($multiCode !== CURLM_OK) break;
        if ($running > 0) {
            $selected = curl_multi_select($mh, 0.05);
            if ($selected === -1) usleep(10000);
        }
    } while ($running > 0);
    while (($info = curl_multi_info_read($mh)) !== false) {
        if (($info['msg'] ?? 0) === CURLMSG_DONE && isset($info['handle'])) $done[] = $info['handle'];
    }
    $results = []; $errors = []; $retry = [];
    foreach ($handles as $method => $info) {
        $ch = $info['handle']; $body = curl_multi_getcontent($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $errno = (int)curl_errno($ch); $error = curl_error($ch);
        $completed = in_array($ch, $done, true);
        $retryable = in_array($code, [408,425,429,500,502,503,504], true) || in_array($errno, [5,6,7,18,28,35,52,55,56], true) || !$completed;
        if ($body === false || $errno !== 0 || !$completed || $code < 200 || $code >= 300) {
            $errors[$method] = $method . ': ' . (!$completed ? 'lookup timeout' : ($error !== '' ? $error : ('HTTP ' . $code . ' / cURL ' . $errno)));
            if ($retryable) $retry[] = $method;
        } else {
            $decoded = json_decode((string)$body, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $errors[$method] = $method . ': invalid Firebase JSON'; $retry[] = $method;
            } elseif ($decoded === null) {
                $results[$method] = null;
            } elseif (!is_array($decoded)) {
                $errors[$method] = $method . ': unexpected transaction record type';
            } else {
                $recordTxn = strtoupper(trim((string)($decoded['txn_id'] ?? '')));
                $recordMethod = strtolower(trim((string)($decoded['method'] ?? '')));
                $etag = (string)($headersByMethod[$method]['etag'] ?? '');
                if ($recordTxn !== $txnId || $recordMethod !== $method) $errors[$method] = $method . ': transaction record identity mismatch';
                elseif ($etag === '') { $errors[$method] = $method . ': Firebase ETag missing'; $retry[] = $method; }
                else $results[$method] = ['path'=>$info['path'], 'key'=>$info['key'], 'record'=>$decoded, 'etag'=>$etag];
            }
        }
        curl_multi_remove_handle($mh, $ch); curl_close($ch);
    }
    curl_multi_close($mh);
    return [$results, $errors, array_values(array_unique($retry))];
}
function query_candidates_direct(string $txnId, float $timeoutSeconds = 2.5): array {
    $base = rtrim(envv('PB_FIREBASE_DATABASE_URL'), '/');
    if ($base === '') throw new RuntimeException('Primary Firebase database URL is not configured.');
    $token = firebase_token(1);
    $methods = ['bkash', 'nagad', 'rocket'];
    $budget = max(0.25, min(8.0, $timeoutSeconds));
    $deadline = microtime(true) + $budget;
    $firstBudget = max(0.25, $budget * 0.62);
    [$results, $errors, $retryMethods] = firebase_transaction_read_wave($base, $token, $txnId, $methods, $firstBudget);
    if ($errors && $retryMethods) {
        $remaining = $deadline - microtime(true);
        if ($remaining >= 0.25) {
            
            
            [$retryResults, $retryErrors] = firebase_transaction_read_wave($base, $token, $txnId, $retryMethods, $remaining);
            foreach ($retryResults as $method => $result) { $results[$method] = $result; unset($errors[$method]); }
            foreach ($retryErrors as $method => $error) $errors[$method] = $error;
        }
    }
    
    
    if ($errors || count($results) !== 3) {
        throw new RuntimeException('Authoritative transaction lookup incomplete: ' . implode('; ', $errors));
    }
    $candidates = [];
    foreach ($results as $candidate) if (is_array($candidate)) $candidates[] = $candidate;
    return $candidates;
}
function query_candidates_for_txn(string $txnId, float $timeoutSeconds, bool $allowLegacyFallback = true): array {
    
    
    
    return query_candidates_direct($txnId, $timeoutSeconds);
}
function api_verify(array $input): void {
    $apiKey = trim(header_value('X-API-Key'));
    if ($apiKey === '') $apiKey = trim((string)($input['apikey'] ?? ''));
    $key = verification_key_record($apiKey);
    $GLOBALS['PB_CURRENT_VERIFY_KEY_HASH'] = (string)$key['hash'];
    $keyRecord = is_array($key['record'] ?? null) ? $key['record'] : [];
    $settings = [
        'verify_number' => false, 'verify_amount' => true, 'verify_txn_id' => true,
        'verify_method' => true, 'wait_seconds' => 10, 'poll_interval_ms' => 250,
        'default_rate_limit_per_min' => API_RATE_LIMIT_DEFAULT_PER_MINUTE
    ];
    $needsLegacyDefaults = false;
    foreach (['verify_number','verify_amount','verify_txn_id','verify_method','wait_seconds','poll_interval_ms'] as $field) {
        if (!array_key_exists($field, $keyRecord)) { $needsLegacyDefaults = true; break; }
    }
    if ($needsLegacyDefaults) $settings = array_merge($settings, fb_get('settings/verification'));
    $settings = array_merge($settings, $keyRecord);
    $rate = verification_rate_limit((string)$key['hash'], (int)($keyRecord['rate_limit_per_min'] ?? 0), (int)$settings['default_rate_limit_per_min']);
    if (empty($rate['available'])) json_out(503, ['status'=>false, 'result'=>'rate_limiter_unavailable', 'message'=>'Rate limiter is temporarily unavailable. Retry shortly.']);
    header('X-RateLimit-Limit: ' . (int)$rate['limit']);
    header('X-RateLimit-Remaining: ' . (int)$rate['remaining']);
    header('X-RateLimit-Policy: per-key-token-bucket');
    if (empty($rate['allowed'])) {
        header('Retry-After: ' . max(1, (int)$rate['retry_after']));
        add_api_metric('rate_limited', (string)$key['hash']);
        json_out(429, ['status'=>false, 'result'=>'rate_limited', 'message'=>'Verification API rate limit reached. Retry after the indicated time.', 'limit_per_minute'=>$rate['limit'], 'remaining'=>0, 'retry_after_seconds'=>$rate['retry_after']]);
    }
    $settings['wait_seconds'] = max(0, min(60, (int)($keyRecord['wait_seconds'] ?? $settings['wait_seconds'])));
    $settings['poll_interval_ms'] = max(150, min(3000, (int)($keyRecord['poll_interval_ms'] ?? $settings['poll_interval_ms'])));
    
    
    $checks = [
        'number' => !empty($keyRecord['verify_number'] ?? $settings['verify_number']),
        'amount' => !empty($keyRecord['verify_amount'] ?? $settings['verify_amount']),
        'txn_id' => !empty($keyRecord['verify_txn_id'] ?? $settings['verify_txn_id']),
        'method' => !empty($keyRecord['verify_method'] ?? $settings['verify_method'])
    ];
    $isHostedCheckout = !empty($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']) && is_array($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']);
    if (!empty($keyRecord['merchant_api_enabled']) && !$isHostedCheckout) {
        json_out(403, ['status'=>false, 'result'=>'wrong_key_type', 'message'=>'PBM Merchant keys are restricted to Hosted Checkout APIs.']);
    }
    if ($isHostedCheckout) {
        
        $checks = ['number' => !empty($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']['verify_number']), 'amount' => true, 'txn_id' => true, 'method' => true];
        $settings['wait_seconds'] = (int)($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']['wait_seconds'] ?? $settings['wait_seconds']);
        $settings['poll_interval_ms'] = (int)($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']['poll_interval_ms'] ?? $settings['poll_interval_ms']);
    }
    if (!in_array(true, $checks, true)) json_out(422, ['status'=>false, 'result'=>'invalid_rules', 'message'=>'Enable at least one verification rule. Transaction ID lookup is always required.']);
    $txnId = strtoupper(trim((string)($input['txnid'] ?? $input['txn_id'] ?? '')));
    $GLOBALS['PB_LAST_VERIFY_TXN_ID'] = $txnId;
    $method = strtolower(trim((string)($input['method'] ?? '')));
    $number = normalize_number((string)($input['number'] ?? ''));
    $amountRaw = $input['amount'] ?? $input['ammount'] ?? null;
    $amountPresent = $amountRaw !== null && is_numeric($amountRaw);
    $amount = $amountPresent ? (float)$amountRaw : null;
    if ($txnId === '' || strlen($txnId) > 100 || !preg_match('/^[A-Z0-9_-]+$/', $txnId)) json_out(422, ['status' => false, 'result' => 'invalid_request', 'message' => 'A valid txnid is required for lookup.']);
    if ($checks['amount'] && $amountPresent && ($amount < 0 || $amount > 100000000)) json_out(422, ['status' => false, 'result' => 'invalid_request', 'message' => 'Invalid amount.']);
    if ($checks['method'] && !in_array($method, ['bkash', 'nagad', 'rocket'], true)) json_out(422, ['status' => false, 'result' => 'invalid_request', 'message' => 'A valid method is required.']);
    
    if (!$checks['amount']) { $amountPresent = false; $amount = null; }
    if (!$checks['method']) $method = '';
    if (!$checks['number']) $number = '';
    $missing = [];
    if ($checks['number'] && $number === '') $missing[] = 'number';
    if ($checks['amount'] && !$amountPresent) $missing[] = 'amount';
    if ($checks['method'] && $method === '') $missing[] = 'method';
    if ($missing) verify_response(false, 'invalid_request', 'Required verification values are missing.', null, ['missing' => $missing]);

    if ($isHostedCheckout && function_exists('pb_checkout_lock_context')) {
        $GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']['txn_id'] = $txnId;
        $GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']['method'] = $method;
        $checkoutLockError = pb_checkout_lock_context();
        if ($checkoutLockError !== '') {
            $checkoutMessages = [
                'processing' => 'This checkout is already being verified. Refresh this page in a moment.',
                'duplicate' => 'This checkout has already been paid.',
                'expired' => 'This checkout session has expired.',
                'cancelled' => 'This checkout session was cancelled.',
                'service_unavailable' => 'Checkout is temporarily unavailable. Retry safely.',
                'invalid_request' => 'Checkout session is invalid.'
            ];
            verify_response(false, $checkoutLockError, $checkoutMessages[$checkoutLockError] ?? 'Checkout session is not available.');
        }
    }

    $inflightToken = bin2hex(random_bytes(16));
    $GLOBALS['PB_VERIFY_INFLIGHT_TOKEN'] = $inflightToken;
    update_verify_inflight('add', $inflightToken, (string)$key['hash']);
    $wait = max(0, min(60, (int)$settings['wait_seconds']));
    $poll = max(500, min(3000, (int)$settings['poll_interval_ms']));
    $startedAt = microtime(true);
    $deadline = $startedAt + $wait;
    $lookupFailures = 0;
    $successfulLookups = 0;
    $lastLookupSucceeded = false;
    $legacyFallbackAvailable = true;
    $lastLookupError = '';
    do {
        $remaining = $deadline - microtime(true);
        $lookupBudget = $wait === 0 ? 1.25 : max(0.25, min(2.5, $remaining));
        try {
            $allowLegacyFallback = $legacyFallbackAvailable;
            $legacyFallbackAvailable = false;
            $candidates = query_candidates_for_txn($txnId, $lookupBudget, $allowLegacyFallback);
            $successfulLookups++;
            $lastLookupSucceeded = true;
        } catch (Throwable $lookupError) {
            $lookupFailures++;
            $lastLookupSucceeded = false;
            $lastLookupError = get_class($lookupError) . ': ' . substr($lookupError->getMessage(), 0, 240);
            error_log('[PB_VERIFY_LOOKUP] transaction lookup failed: ' . $lastLookupError);
            $candidates = [];
        }
        if (count($candidates) === 1 && empty($candidates[0]['etag'])) {
            $lookupFailures++;
            $lastLookupSucceeded = false;
            $lastLookupError = 'Firebase ETag missing on authoritative candidate.';
            error_log('[PB_VERIFY_LOOKUP] ' . $lastLookupError);
            $candidates = [];
        }
        $allTxnCandidates = $candidates;
        if (count($candidates) > 1) {
            if ($checks['method']) {
                $methodCandidates = array_values(array_filter($candidates, function ($candidate) use ($method) {
                    return strtolower((string)($candidate['record']['method'] ?? '')) === $method;
                }));
                if (count($methodCandidates) === 1) $candidates = $methodCandidates;
                elseif (count($methodCandidates) === 0) verify_response(false, 'mismatch', 'Transaction ID exists, but the payment method does not match.', null, ['checks'=>['method'=>false]]);
                else verify_response(false, 'ambiguous', 'More than one transaction matches this Txn ID and payment method.');
            } else {
                verify_response(false, 'ambiguous', 'More than one transaction uses this Txn ID across payment methods. Supply the method or enable Payment method comparison.');
            }
        }
        if (count($candidates) === 1) {
            $candidate = $candidates[0]; $record = $candidate['record'];
            if (strtoupper((string)($record['txn_id'] ?? '')) !== $txnId) {
                verify_response(false, 'not_found', 'Transaction ID not found.', null, ['code'=>'TXNID_NOT_FOUND']);
            }
            if (pb_verification_claim_consumed($record)) {
                verify_response(false, 'duplicate', 'Transaction already consumed by a successful verification. This TxnID cannot be used again.', $record);
            }
            foreach ($allTxnCandidates as $otherCandidate) {
                if ((string)($otherCandidate['key'] ?? '') === (string)($candidate['key'] ?? '')) continue;
                $otherRecord = is_array($otherCandidate['record'] ?? null) ? $otherCandidate['record'] : [];
                if (pb_verification_claim_consumed($otherRecord)) {
                    verify_response(false, 'duplicate', 'This TxnID was already consumed by an earlier verification under another payment method.', $otherRecord);
                }
            }
            if ($isHostedCheckout && strtolower((string)($record['direction'] ?? '')) !== 'credit') {
                verify_response(false, 'mismatch', 'The transaction is not an incoming payment. Only received payments can complete hosted checkout.', $record, ['checks'=>['direction'=>false]]);
            }
            if ($isHostedCheckout) {
                $isQrTransaction = strtolower((string)($record['transaction_type'] ?? '')) === 'bangla_qr_payment';
                $selectedQr = !empty($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']['require_qr']);
                if ($selectedQr !== $isQrTransaction) {
                    verify_response(false, 'mismatch', $selectedQr
                        ? 'This TxnID is not recognised as a Bangla QR payment SMS. Select the correct payment option or provide the QR receipt TxnID.'
                        : 'This transaction was received through Bangla QR. Select the Bangla QR payment option to verify it.',
                        $record, ['checks'=>['bangla_qr'=>false]]);
                }
            }
            if ($isHostedCheckout && !empty($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']['verify_recipient_sim'])) {
                $expectedRecipient = normalize_number((string)($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']['recipient_number'] ?? ''));
                $receivedOnSim = normalize_number((string)($record['sim_number'] ?? ''));
                if ($expectedRecipient === '' || $receivedOnSim === '' || $expectedRecipient !== $receivedOnSim) {
                    verify_response(false, 'mismatch', 'The payment SMS did not arrive on the configured recipient SIM number. Check the account-to-SIM mapping in Admin.', $record, ['checks'=>['recipient_sim'=>false]]);
                }
            }
            $matches = [];
            if ($checks['txn_id']) $matches['txn_id'] = strtoupper((string)($record['txn_id'] ?? '')) === $txnId;
            if ($checks['number']) $matches['number'] = normalize_number((string)($record['sender'] ?? '')) === $number;
            if ($checks['amount']) $matches['amount'] = abs((float)($record['amount'] ?? -999999) - (float)$amount) < 0.005;
            if ($checks['method']) $matches['method'] = strtolower((string)($record['method'] ?? '')) === $method;
            $all = true; foreach ($matches as $matched) if (!$matched) $all = false;
            if (!$all) {
                try { $record = update_verify_attempt($candidate['path']); } catch (Throwable $ignored) {}
                if (!empty($record['verification_consumed']) || in_array(strtolower((string)($record['status'] ?? '')), ['used','success','verified','refunded'], true)) verify_response(false, 'duplicate', 'Transaction already consumed by a successful verification.', $record);
                verify_response(false, 'mismatch', 'Transaction found, but one or more enabled values do not match.', $record, ['checks' => $matches]);
            }
            $claimRequestId = bin2hex(random_bytes(16));
            try {
                $globalClaim = pb_verification_claim_acquire($txnId, $candidate, $claimRequestId);
            } catch (Throwable $claimError) {
                error_log('[PB_VERIFY_CLAIM] ' . get_class($claimError) . ': ' . substr($claimError->getMessage(), 0, 200));
                verify_response(false, 'service_unavailable', 'Could not reserve this TxnID safely. Retry shortly.', $record);
            }
            if (empty($globalClaim['acquired'])) {
                verify_response(false, 'duplicate', 'This TxnID is already being verified or was consumed by an earlier request.', $record, ['claim_status'=>(string)($globalClaim['claim']['status'] ?? 'processing')]);
            }
            $claimPath = (string)$globalClaim['path'];
            $record['status'] = 'used';
            $record['verification_consumed'] = true;
            $record['verification_consumed_at'] = time();
            $record['verified_at'] = time();
            $record['verification_source'] = $isHostedCheckout ? 'hosted_checkout' : 'api';
            if ($isHostedCheckout) $record['checkout_session_hash'] = (string)($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']['token_hash'] ?? '');
            $record['verification_key_hint'] = (string)($key['record']['key_hint'] ?? '');
            $record['verification_claim_id'] = $claimRequestId;
            $record['verify_attempt_count'] = (int)($record['verify_attempt_count'] ?? 0) + 1;
            $record['last_verify_attempt_at'] = time();
            $writeSucceeded = false;
            $writeRecord = $record;
            for ($writeAttempt = 0; $writeAttempt < 4; $writeAttempt++) {
                $write = fb_request('PUT', $candidate['path'], $writeRecord, ['If-Match: ' . $candidate['etag']], [], 3.0);
                if ($write['code'] >= 200 && $write['code'] < 300) {
                    $writeSucceeded = true;
                    break;
                }
                if ($write['code'] === 412 && $writeAttempt < 3) {
                    $fresh = fb_request('GET', $candidate['path'], null, ['X-Firebase-ETag: true'], [], 2.0);
                    if ($fresh['code'] < 200 || $fresh['code'] >= 300 || !is_array($fresh['json'])) break;
                    $freshRecord = $fresh['json'];
                    if (pb_verification_claim_consumed($freshRecord)) {
                        if (hash_equals((string)($freshRecord['verification_claim_id'] ?? ''), $claimRequestId)) {
                            $writeRecord = $freshRecord;
                            $writeSucceeded = true;
                        }
                        if (!$writeSucceeded) verify_response(false, 'duplicate', 'Transaction was consumed by an earlier successful request.', $freshRecord);
                        break;
                    }
                    if (strtoupper((string)($freshRecord['txn_id'] ?? '')) !== $txnId
                        || strtolower((string)($freshRecord['method'] ?? '')) !== strtolower((string)($record['method'] ?? ''))
                        || abs((float)($freshRecord['amount'] ?? -1) - (float)($record['amount'] ?? -2)) >= 0.005) {
                        pb_verification_claim_release_owned($claimPath, $claimRequestId);
                        verify_response(false, 'conflict', 'Transaction details changed while verification was in progress. Retry safely.');
                    }
                    $freshRecord['status'] = 'used';
                    $freshRecord['verification_consumed'] = true;
                    $freshRecord['verification_consumed_at'] = time();
                    $freshRecord['verified_at'] = time();
                    $freshRecord['verification_source'] = $isHostedCheckout ? 'hosted_checkout' : 'api';
                    if ($isHostedCheckout) $freshRecord['checkout_session_hash'] = (string)($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']['token_hash'] ?? '');
                    $freshRecord['verification_key_hint'] = (string)($key['record']['key_hint'] ?? '');
                    $freshRecord['verification_claim_id'] = $claimRequestId;
                    $freshRecord['verify_attempt_count'] = (int)($freshRecord['verify_attempt_count'] ?? 0) + 1;
                    $freshRecord['last_verify_attempt_at'] = time();
                    $candidate['etag'] = (string)($fresh['headers']['etag'] ?? '');
                    if ($candidate['etag'] === '') break;
                    $writeRecord = $freshRecord;
                    continue;
                }
                $readBack = fb_request('GET', $candidate['path'], null, ['X-Firebase-ETag: true'], [], 2.0);
                if ($readBack['code'] >= 200 && $readBack['code'] < 300 && is_array($readBack['json'])
                    && hash_equals((string)($readBack['json']['verification_claim_id'] ?? ''), $claimRequestId)
                    && pb_verification_claim_consumed($readBack['json'])) {
                    $writeRecord = $readBack['json'];
                    $writeSucceeded = true;
                } elseif ($readBack['code'] >= 200 && $readBack['code'] < 300 && is_array($readBack['json'])
                    && !pb_verification_claim_consumed($readBack['json'])) {
                    pb_verification_claim_release_owned($claimPath, $claimRequestId);
                }
                break;
            }
            if (!$writeSucceeded) verify_response(false, 'service_unavailable', 'The TxnID was reserved safely, but Firebase did not confirm the payment update. Retry after checking the transaction status.', $record, ['retry_after_seconds'=>2]);
            $record = $writeRecord;
            try { pb_verification_claim_finalize($claimPath, $claimRequestId); }
            catch (Throwable $claimFinalizeError) { error_log('[PB_VERIFY_CLAIM_FINALIZE] ' . get_class($claimFinalizeError)); }
            if (!empty($record['day'])) {
                try { add_sharded_totals_pair('reports/monthly/' . (string)($record['month'] ?? date('Y-m')), 'reports/daily/' . (string)$record['day'], ['used_count' => 1], 1.5); }
                catch (Throwable $reportError) { error_log('[PB_VERIFY_METRIC] report increment skipped: ' . get_class($reportError)); }
            }
            verify_response(true, 'success', 'Payment verified. Only enabled verification rules for this API key were applied.', $record, ['checks' => $matches]);
        }
        if ($wait === 0 || microtime(true) >= $deadline) break;
        $remaining = max(0.0, $deadline - microtime(true));
        if ($remaining <= 0) break;
        usleep((int)(min($poll / 1000.0, $remaining) * 1000000));
    } while (microtime(true) < $deadline);

    $elapsed = max(0.0, microtime(true) - $startedAt);
    if ($lookupFailures > 0 && ($successfulLookups === 0 || !$lastLookupSucceeded)) {
        $inflightToken = (string)($GLOBALS['PB_VERIFY_INFLIGHT_TOKEN'] ?? '');
        if ($inflightToken !== '') { update_verify_inflight('remove', $inflightToken); unset($GLOBALS['PB_VERIFY_INFLIGHT_TOKEN']); }
        try { add_api_metric('service_error', (string)($GLOBALS['PB_CURRENT_VERIFY_KEY_HASH'] ?? '')); } catch (Throwable $ignored) {}
        if ($isHostedCheckout && function_exists('pb_checkout_finish_context')) pb_checkout_finish_context(false, 'service_unavailable', null, 'Transaction lookup service is temporarily busy.');
        json_out(503, ['status'=>false, 'result'=>'service_unavailable', 'message'=>'Transaction lookup service is temporarily busy. Please retry.', 'retry_after_seconds'=>2, 'waited_seconds'=>round($elapsed,2), 'failure_stage'=>'firebase_transaction_lookup']);
    }
    try { add_lookup_attempt($txnId, 1, 0.15); } catch (Throwable $ignored) {}
    verify_response(false, 'not_found', 'Transaction ID not found within the configured wait period.', null, ['code'=>'TXNID_NOT_FOUND', 'retry_after_seconds'=>2, 'waited_seconds'=>round($elapsed,2)]);
}
function acquire_app_download_slot(int $limit = 4): string {
    $file = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'pb_apk_download_slots.json';
    $fp = @fopen($file, 'c+');
    if (!$fp || !@flock($fp, LOCK_EX)) { if ($fp) fclose($fp); return ''; }
    $raw = stream_get_contents($fp);
    $state = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($state)) $state = [];
    $now = time();
    foreach ($state as $id => $created) if (!is_numeric($created) || (int)$created < $now - 600) unset($state[$id]);
    if (count($state) >= max(1, min(8, $limit))) {
        rewind($fp); ftruncate($fp, 0); fwrite($fp, json_encode($state)); fflush($fp);
        @flock($fp, LOCK_UN); fclose($fp); return '';
    }
    $token = bin2hex(random_bytes(16));
    $state[$token] = $now;
    rewind($fp); ftruncate($fp, 0); fwrite($fp, json_encode($state)); fflush($fp);
    @flock($fp, LOCK_UN); fclose($fp);
    return $token;
}
function release_app_download_slot(string $token): void {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) return;
    $file = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'pb_apk_download_slots.json';
    $fp = @fopen($file, 'c+');
    if (!$fp || !@flock($fp, LOCK_EX)) { if ($fp) fclose($fp); return; }
    $raw = stream_get_contents($fp);
    $state = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($state)) $state = [];
    unset($state[$token]);
    rewind($fp); ftruncate($fp, 0); fwrite($fp, json_encode($state)); fflush($fp);
    @flock($fp, LOCK_UN); fclose($fp);
}
function handle_api(): void {
    $route = current_route(); $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($route === 'healthz' && $method === 'GET') json_out(200, ['ok' => true, 'service' => 'Payment Gateway', 'backend_version' => APP_BACKEND_VERSION, 'time' => time()]);
    if ($route === 'api/app/latest' && $method === 'GET') {
        require_app_download_auth();
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        try {
            $release = fb_get('app_release/current');
            if (!is_array($release) || empty($release['version_code']) || (array_key_exists('enabled', $release) && empty($release['enabled']))) {
                json_out(200, ['ok'=>true,'available'=>false,'version_code'=>0,'message'=>'No app update is currently published.']);
            }
            json_out(200, [
                'ok'=>true,'available'=>true,'version_code'=>(int)$release['version_code'],
                'version_name'=>(string)($release['version_name'] ?? ''),
                'release_notes'=>(string)($release['release_notes'] ?? ''),
                'min_supported_version'=>(int)($release['min_supported_version'] ?? 0),
                'size_bytes'=>(int)($release['size_bytes'] ?? 0),
                'sha256'=>(string)($release['sha256'] ?? ''),
                'download_url'=>'/api/app/apk'
            ]);
        } catch (Throwable $e) { json_out(503, ['ok'=>false,'available'=>false,'message'=>'Update information is temporarily unavailable.']); }
    }
    if ($route === 'api/app/apk' && $method === 'GET') {
        require_app_download_auth();
        $downloadSlot = acquire_app_download_slot(4);
        if ($downloadSlot === '') {
            header('Retry-After: 5');
            json_out(503, ['ok'=>false,'message'=>'App update download capacity is currently busy. Retry shortly.','retry_after_seconds'=>5]);
        }
        $tempPath = '';
        $out = null;
        try {
            $release = fb_get('app_release/current');
            if (empty($release['version_code']) || (array_key_exists('enabled', $release) && empty($release['enabled']))) throw new RuntimeException('No APK is currently published.');
            $versionCode = (int)$release['version_code'];
            $expectedSize = (int)($release['size_bytes'] ?? 0);
            $expectedSha = strtolower((string)($release['sha256'] ?? ''));
            if ($expectedSize < 1000 || !preg_match('/^[a-f0-9]{64}$/', $expectedSha)) throw new RuntimeException('Published APK metadata is invalid.');
            $tempPath = tempnam(sys_get_temp_dir(), 'pb-apk-');
            if (!is_string($tempPath)) throw new RuntimeException('Cannot create temporary APK download file.');
            $out = fopen($tempPath, 'wb');
            if (!$out) { @unlink($tempPath); throw new RuntimeException('Cannot open temporary APK download file.'); }
            $digest = hash_init('sha256');
            $totalBytes = 0;
            $chunkCount = (int)($release['chunk_count'] ?? 0);
            $storagePath = (string)($release['storage_path'] ?? ('app_release/apk/' . $versionCode));
            if (!preg_match('#^app_release/apk/[A-Za-z0-9_-]+$#', $storagePath)) throw new RuntimeException('Published APK storage path is invalid.');
            if ($chunkCount > 0) {
                if ($chunkCount > 512) throw new RuntimeException('Published APK chunk metadata is invalid.');
                for ($chunkNo = 0; $chunkNo < $chunkCount; $chunkNo++) {
                    $chunkResponse = fb_request('GET', $storagePath . '/chunks/' . $chunkNo, null, [], [], 45.0);
                    if ($chunkResponse['code'] < 200 || $chunkResponse['code'] >= 300 || !is_string($chunkResponse['json'])) throw new RuntimeException('Published APK chunk ' . $chunkNo . ' is unavailable.');
                    $piece = base64_decode($chunkResponse['json'], true);
                    if (!is_string($piece) || strlen($piece) < 1) throw new RuntimeException('Published APK chunk ' . $chunkNo . ' is invalid.');
                    hash_update($digest, $piece);
                    $written = fwrite($out, $piece);
                    if ($written !== strlen($piece)) throw new RuntimeException('Temporary APK write failed.');
                    $totalBytes += strlen($piece);
                    unset($piece, $chunkResponse);
                }
            } else {
                
                $legacyResponse = fb_request('GET', $storagePath . '/apk_base64', null, [], [], 90.0);
                if ($legacyResponse['code'] < 200 || $legacyResponse['code'] >= 300 || !is_string($legacyResponse['json'])) throw new RuntimeException('Published APK data is unavailable.');
                $legacyBytes = base64_decode($legacyResponse['json'], true);
                if (!is_string($legacyBytes)) throw new RuntimeException('Published APK data is invalid.');
                hash_update($digest, $legacyBytes);
                $written = fwrite($out, $legacyBytes);
                if ($written !== strlen($legacyBytes)) throw new RuntimeException('Temporary APK write failed.');
                $totalBytes = strlen($legacyBytes);
                unset($legacyBytes, $legacyResponse);
            }
            fflush($out); fclose($out); $out = null;
            $actualSha = hash_final($digest);
            if ($totalBytes !== $expectedSize || !hash_equals($expectedSha, $actualSha)) {
                @unlink($tempPath);
                throw new RuntimeException('Published APK integrity check failed.');
            }
            header('Content-Type: application/vnd.android.package-archive');
            header('Content-Disposition: attachment; filename="Payment-Gateway-' . preg_replace('/[^A-Za-z0-9._-]/','',(string)($release['version_name'] ?? 'update')) . '.apk"');
            header('Content-Length: ' . $totalBytes);
            header('X-APK-SHA256: ' . $actualSha);
            header('Cache-Control: private, no-store');
            readfile($tempPath);
            @unlink($tempPath); $tempPath = '';
            release_app_download_slot($downloadSlot);
            exit;
        } catch (Throwable $e) {
            if (is_resource($out)) @fclose($out);
            if ($tempPath !== '') @unlink($tempPath);
            release_app_download_slot($downloadSlot);
            json_out(503, ['ok'=>false,'message'=>'APK download/integrity check failed. Ask Admin to re-upload the APK.']);
        }
    }
    if ($route === 'api/health' && $method === 'GET') {
        $publicUrl = pb_checkout_public_base_url();
        $paymentUrlReady = $publicUrl !== '';
        if (!config_ready()) json_out(200, ['ok' => true, 'configured' => false, 'firebase' => false, 'payment_url_ready' => $paymentUrlReady, 'service' => 'Payment Gateway', 'backend_version' => APP_BACKEND_VERSION, 'external_url' => $publicUrl, 'message' => 'Backend environment is incomplete. Check Firebase, PB_KEY_PEPPER, ADMIN_USERNAME and ADMIN_PASSWORD variables.', 'time' => time()]);
        try {
            fb_get('settings/verification');
            json_out(200, ['ok' => true, 'configured' => true, 'firebase' => true, 'payment_url_ready' => $paymentUrlReady, 'service' => 'Payment Gateway', 'backend_version' => APP_BACKEND_VERSION, 'external_url' => $publicUrl, 'message' => $paymentUrlReady ? 'Backend, Firebase and customer Payment URL configuration are ready.' : 'Firebase is reachable, but customer Payment URL creation is disabled until PB_PUBLIC_BASE_URL or ALTARE_URL is set to the public HTTPS gateway domain.', 'time' => time()]);
        } catch (Throwable $healthError) {
            pb_admin_log('error', 'health_firebase_error', get_class($healthError) . ': ' . $healthError->getMessage());
            json_out(503, ['ok' => false, 'configured' => true, 'firebase' => false, 'payment_url_ready' => $paymentUrlReady, 'service' => 'Payment Gateway', 'backend_version' => APP_BACKEND_VERSION, 'external_url' => $publicUrl, 'message' => 'Primary Firebase connection failed. Check the app variables and Firebase service-account/database access.', 'time' => time()]);
        }
    }
    if (!config_ready()) json_out(503, ['ok' => false, 'message' => 'Backend environment is not configured.']);
    if ($route === 'api/webhooks/dispatch') {
        try { pb_api_webhook_dispatch(); }
        catch (Throwable $e) { pb_admin_log('error', 'webhook_dispatch_exception', get_class($e) . ': ' . $e->getMessage()); pb_checkout_json(503, ['ok'=>false,'message'=>'Webhook dispatcher temporarily unavailable.']); }
    }
    if (strpos($route, 'api/geteway/') === 0) {
        try { geteway_handle_route($route, $method); }
        catch (InvalidArgumentException $e) {
            pb_checkout_json(422, ['status'=>false, 'result'=>'invalid_request', 'message'=>$e->getMessage()]);
        }
        catch (DomainException $e) {
            pb_checkout_json(409, ['status'=>false, 'result'=>'checkout_page_unavailable', 'message'=>$e->getMessage()]);
        }
        catch (Throwable $e) {
            pb_admin_log('error', 'geteway_api_exception', get_class($e) . ': ' . $e->getMessage());
            pb_checkout_json(503, ['status'=>false, 'result'=>'service_unavailable', 'message'=>'Geteway service is temporarily unavailable.']);
        }
    }
    if ($route === 'api/verify') {
        try {
            if ($method === 'GET') api_verify($_GET);
            if ($method === 'POST') api_verify(array_merge($_GET, request_json()));
            json_out(405, ['status' => false, 'result' => 'method_not_allowed', 'message' => 'Use GET or POST.']);
        } catch (Throwable $e) {
            pb_admin_log('error', 'verification_exception', get_class($e) . ': ' . $e->getMessage());
            $inflightToken = (string)($GLOBALS['PB_VERIFY_INFLIGHT_TOKEN'] ?? '');
            if ($inflightToken !== '') { update_verify_inflight('remove', $inflightToken); unset($GLOBALS['PB_VERIFY_INFLIGHT_TOKEN']); }
            if (!empty($GLOBALS['PB_CURRENT_VERIFY_KEY_HASH'])) {
                try { add_api_metric('service_error', (string)$GLOBALS['PB_CURRENT_VERIFY_KEY_HASH']); } catch (Throwable $ignored) {}
            }
            json_out(503, ['status' => false, 'result' => 'service_error', 'message' => 'Verification temporarily unavailable.']);
        }
    }
    if ($route === 'api/checkout/create') {
        try { pb_api_checkout_create(); }
        catch (Throwable $e) { pb_admin_log('error', 'checkout_create_exception', get_class($e) . ': ' . $e->getMessage()); pb_checkout_json(503, ['ok'=>false,'message'=>'Checkout service is temporarily unavailable.']); }
    }
    if ($route === 'api/checkout/status') {
        try { pb_api_checkout_status(); }
        catch (Throwable $e) { pb_admin_log('error', 'checkout_status_exception', get_class($e) . ': ' . $e->getMessage()); pb_checkout_json(503, ['ok'=>false,'message'=>'Checkout status is temporarily unavailable.']); }
    }
    if ($route === 'api/checkout/public-status') {
        try { pb_api_checkout_public_status(); }
        catch (Throwable $e) { pb_admin_log('error', 'checkout_public_status_exception', get_class($e) . ': ' . $e->getMessage()); pb_checkout_json(503, ['ok'=>false,'message'=>'Checkout status is temporarily unavailable.']); }
    }
    if ($route === 'api/checkout/cancel') {
        try { pb_api_checkout_cancel(); }
        catch (Throwable $e) { pb_admin_log('error', 'checkout_cancel_exception', get_class($e) . ': ' . $e->getMessage()); pb_checkout_json(503, ['ok'=>false,'message'=>'Checkout cancellation is temporarily unavailable.']); }
    }
    if ($route === 'api/checkout/verify') {
        try { pb_api_checkout_verify(); }
        catch (Throwable $e) {
            if (function_exists('pb_checkout_finish_context')) pb_checkout_finish_context(false, 'service_unavailable', null, 'Checkout verification was interrupted.');
            pb_admin_log('error', 'checkout_verification_exception', get_class($e) . ': ' . $e->getMessage());
            pb_checkout_json(503, ['status'=>false, 'result'=>'service_unavailable', 'message'=>'Payment verification is temporarily unavailable. Please retry.']);
        }
    }
    if ($method !== 'POST') json_out(405, ['ok' => false, 'message' => 'POST required.']);
    $body = request_json();
    try {
        if ($route === 'api/app/validate') api_app_validate($body);
        if ($route === 'api/heartbeat') api_heartbeat($body);
        if ($route === 'api/disconnect') api_disconnect($body);
        if ($route === 'api/ingest/batch') api_ingest_batch($body);
        if ($route === 'api/ingest') api_ingest($body);
        json_out(404, ['ok' => false, 'message' => 'API route not found.']);
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        pb_admin_log('error', 'backend_api_exception', get_class($e) . ': ' . $msg);
        $status = strpos($msg, 'App upload key') !== false ? 401 : (strpos($msg, 'disabled') !== false ? 403 : 500);
        json_out($status, ['ok' => false, 'message' => $status === 500 ? 'Backend request failed. Check Firebase service configuration.' : $msg]);
    }
}
function start_admin_session(): void {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('X-Frame-Options: DENY');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', '43200');
    session_name('PBADMIN');
    session_set_cookie_params(['httponly' => true, 'secure' => $https, 'samesite' => 'Strict', 'path' => '/', 'lifetime' => 0]);
    session_start();
    $now = time();
    if (!empty($_SESSION['admin'])) {
        $created = (int)($_SESSION['admin_auth_at'] ?? $now);
        $lastSeen = (int)($_SESSION['admin_last_activity'] ?? $now);
        $savedFingerprint = (string)($_SESSION['admin_credential_fingerprint'] ?? '');
        $currentFingerprint = pb_admin_credential_fingerprint();
        $credentialsConfigured = pb_admin_username() !== '' && pb_admin_password() !== '';
        $credentialsChanged = !$credentialsConfigured || $savedFingerprint === '' || !hash_equals($currentFingerprint, $savedFingerprint);
        if ($credentialsChanged || ($now - $lastSeen) > 1800 || ($now - $created) > 43200) {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['flash'] = $credentialsChanged ? 'Admin credentials changed. Sign in again.' : 'Your Admin session expired. Please sign in again.';
        } else {
            $_SESSION['admin_auth_at'] = $created;
            $_SESSION['admin_last_activity'] = $now;
        }
    }
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
function redirect_admin(): void { header('Location: /admin'); exit; }
function month_range(string $month): array {
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
    $start = strtotime($month . '-01 00:00:00');
    if ($start === false || date('Y-m', $start) !== $month) { $month = date('Y-m'); $start = strtotime($month . '-01'); }
    return [$month, $start, strtotime('+1 month', $start) - 1];
}
function month_transactions(string $month, int $limit = 5000): array {
    [$m, $start, $end] = month_range($month);
    return fb_query('payment_transactions', ['orderBy' => '"created_at"', 'startAt' => (string)$start, 'endAt' => (string)$end, 'limitToLast' => (string)$limit]);
}
function monthly_shards(string $root, string $month): array {
    $data = fb_get($root . '/' . $month . '/shards'); $sum = [];
    foreach ($data as $row) if (is_array($row)) foreach ($row as $k => $v) $sum[$k] = ($sum[$k] ?? 0) + (float)$v;
    return $sum;
}
function range_transactions(int $start, int $end, int $limit = 12000): array {
    $limit = max(100, min(20000, $limit));
    return fb_query('payment_transactions', ['orderBy' => '"created_at"', 'startAt' => (string)$start, 'endAt' => (string)$end, 'limitToLast' => (string)$limit]);
}
function sum_shards_at(string $path): array {
    $data = fb_get($path . '/shards'); $sum = [];
    foreach ($data as $row) if (is_array($row)) foreach ($row as $key => $value) $sum[$key] = ($sum[$key] ?? 0) + (float)$value;
    return $sum;
}
function period_shards(string $monthlyRoot, string $dailyRoot, string $period, string $month, int $year, int $start, int $end): array {
    $sum = [];
    $paths = [];
    if (in_array($period, ['7d','day'], true)) {
        for ($day = strtotime(date('Y-m-d 00:00:00', $start)); $day <= $end; $day = strtotime('+1 day', $day)) $paths[] = [$dailyRoot, date('Y-m-d', $day)];
    } elseif ($period === 'range') {
        $cursor = strtotime(date('Y-m-01 00:00:00', $start));
        $endDay = strtotime(date('Y-m-d 00:00:00', $end));
        $cursor = strtotime(date('Y-m-d 00:00:00', $start));
        while ($cursor <= $endDay) {
            $monthStart = strtotime(date('Y-m-01 00:00:00', $cursor));
            $monthEnd = strtotime(date('Y-m-t 23:59:59', $cursor));
            if ($cursor === $monthStart && $monthEnd <= $end) {
                $paths[] = [$monthlyRoot, date('Y-m', $cursor)];
                $cursor = strtotime('+1 day', strtotime(date('Y-m-t 00:00:00', $cursor)));
            } else {
                $paths[] = [$dailyRoot, date('Y-m-d', $cursor)];
                $cursor = strtotime('+1 day', $cursor);
            }
        }
    } elseif ($period === 'year') {
        for ($m = 1; $m <= 12; $m++) $paths[] = [$monthlyRoot, sprintf('%04d-%02d', $year, $m)];
    } else $paths[] = [$monthlyRoot, $month];
    foreach ($paths as [$root, $key]) {
        $part = sum_shards_at($root . '/' . $key);
        foreach ($part as $field => $value) $sum[$field] = ($sum[$field] ?? 0) + (float)$value;
    }
    return $sum;
}
function money(float $amount): string { return '৳' . number_format($amount, 2); }
function run_data_cleanup(int $retentionDays = 365, int $perNodeLimit = 100): array {
    $retentionDays = max(90, min(3650, $retentionDays));
    $cutoff = time() - ($retentionDays * 86400);
    $limits = max(1, min(250, $perNodeLimit));
    $removed = ['sms_messages'=>0, 'duplicate_events'=>0, 'checkout_sessions'=>0, 'checkout_webhooks'=>0];
    foreach (['sms_messages'=>'created_at', 'duplicate_events'=>'created_at'] as $node=>$field) {
        $rows = fb_query($node, ['orderBy'=>'"' . $field . '"', 'endAt'=>(string)$cutoff, 'limitToFirst'=>(string)$limits]);
        if (!$rows) continue;
        $patch = [];
        foreach ($rows as $id=>$row) {
            if (!preg_match('/^[A-Za-z0-9_-]{8,128}$/', (string)$id)) continue;
            if (is_array($row) && (int)($row[$field] ?? 0) > 0 && (int)$row[$field] <= $cutoff) $patch[(string)$id] = null;
        }
        if ($patch) { fb_write('PATCH', $node, $patch); $removed[$node] = count($patch); }
    }
    
    
    try {
        $oldSessions = fb_query('checkout_sessions', ['orderBy'=>'"created_at"', 'endAt'=>(string)$cutoff, 'limitToFirst'=>(string)$limits]);
        $sessionPatch = [];
        foreach ($oldSessions as $sessionHash=>$sessionRecord) {
            if (!preg_match('/^[a-f0-9]{64}$/', (string)$sessionHash) || !is_array($sessionRecord)) continue;
            $sessionStatus = strtolower((string)($sessionRecord['status'] ?? 'unknown'));
            $expired = (int)($sessionRecord['expires_at'] ?? 0) <= time();
            if ($sessionStatus !== 'open' && $sessionStatus !== 'verifying' || $expired) $sessionPatch[(string)$sessionHash] = null;
        }
        if ($sessionPatch) { fb_write('PATCH', 'checkout_sessions', $sessionPatch); $removed['checkout_sessions'] = count($sessionPatch); }
    } catch (Throwable $checkoutCleanupError) { error_log('[PB_CLEANUP] checkout sessions skipped: ' . get_class($checkoutCleanupError)); }

    try {
        $oldWebhooks = fb_query('checkout_webhooks', ['orderBy'=>'"created_at"', 'endAt'=>(string)$cutoff, 'limitToFirst'=>(string)$limits]);
        $webhookPatch = [];
        foreach ($oldWebhooks as $sessionHash=>$webhookRecord) {
            if (!preg_match('/^[a-f0-9]{64}$/', (string)$sessionHash) || !is_array($webhookRecord)) continue;
            $webhookStatus = strtolower((string)($webhookRecord['status'] ?? 'pending'));
            $createdAt = (int)($webhookRecord['created_at'] ?? 0);
            if ($createdAt > 0 && $createdAt <= $cutoff && in_array($webhookStatus, ['delivered','failed'], true)) {
                $webhookPatch[(string)$sessionHash] = null;
            }
        }
        if ($webhookPatch) { fb_write('PATCH', 'checkout_webhooks', $webhookPatch); $removed['checkout_webhooks'] = count($webhookPatch); }
    } catch (Throwable $webhookCleanupError) { error_log('[PB_CLEANUP] terminal webhook retention skipped: ' . get_class($webhookCleanupError)); }
    return $removed;
}
function maybe_run_data_cleanup(): void {
    $marker = sys_get_temp_dir() . '/pb_cleanup_last_run.json';
    $lock = @fopen($marker . '.lock', 'c+');
    if (!$lock || !@flock($lock, LOCK_EX | LOCK_NB)) { if ($lock) fclose($lock); return; }
    try {
        $last = 0;
        if (is_file($marker)) { $data = json_decode((string)@file_get_contents($marker), true); $last = (int)($data['at'] ?? 0); }
        if ($last > 0 && time() - $last < 86400) return;
        $settings = fb_get('settings/maintenance');
        if (array_key_exists('automatic_cleanup', $settings) && empty($settings['automatic_cleanup'])) return;
        $days = max(90, min(3650, (int)($settings['cleanup_retention_days'] ?? 365)));
        $result = run_data_cleanup($days, 250);
        @file_put_contents($marker, json_encode(['at'=>time(),'removed'=>$result]), LOCK_EX);
    } catch (Throwable $e) {
        @file_put_contents($marker, json_encode(['at'=>time(),'error'=>true]), LOCK_EX);
    } finally {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
}


function apk_u16(string $data, int $offset): int {
    if ($offset < 0 || $offset + 2 > strlen($data)) throw new RuntimeException('APK manifest contains a truncated 16-bit field.');
    return (int)unpack('v', substr($data, $offset, 2))[1];
}
function apk_u32(string $data, int $offset): int {
    if ($offset < 0 || $offset + 4 > strlen($data)) throw new RuntimeException('APK manifest contains a truncated 32-bit field.');
    return (int)unpack('V', substr($data, $offset, 4))[1];
}
function apk_length8(string $data, int &$offset): int {
    if ($offset >= strlen($data)) throw new RuntimeException('APK manifest string length is truncated.');
    $first = ord($data[$offset++]);
    if (($first & 0x80) === 0) return $first;
    if ($offset >= strlen($data)) throw new RuntimeException('APK manifest string length is truncated.');
    return (($first & 0x7f) << 8) | ord($data[$offset++]);
}
function apk_length16(string $data, int &$offset): int {
    $first = apk_u16($data, $offset); $offset += 2;
    if (($first & 0x8000) === 0) return $first;
    $second = apk_u16($data, $offset); $offset += 2;
    return (($first & 0x7fff) << 16) | $second;
}
function apk_manifest_strings(string $xml, int $chunkOffset, int $headerSize, int $chunkSize): array {
    $count = apk_u32($xml, $chunkOffset + 8);
    $flags = apk_u32($xml, $chunkOffset + 16);
    $stringsStart = apk_u32($xml, $chunkOffset + 20);
    if ($count > 20000 || $headerSize < 28 || $chunkSize < $headerSize || $stringsStart >= $chunkSize) throw new RuntimeException('APK manifest string table is invalid.');
    $utf8 = (($flags & 0x100) !== 0);
    $strings = [];
    for ($i = 0; $i < $count; $i++) {
        $relative = apk_u32($xml, $chunkOffset + $headerSize + ($i * 4));
        $pos = $chunkOffset + $stringsStart + $relative;
        if ($pos < $chunkOffset || $pos >= $chunkOffset + $chunkSize) throw new RuntimeException('APK manifest string offset is invalid.');
        if ($utf8) {
            apk_length8($xml, $pos); 
            $byteLength = apk_length8($xml, $pos);
            if ($pos + $byteLength > $chunkOffset + $chunkSize) throw new RuntimeException('APK manifest UTF-8 string is truncated.');
            $value = substr($xml, $pos, $byteLength);
        } else {
            $unitLength = apk_length16($xml, $pos);
            $byteLength = $unitLength * 2;
            if ($pos + $byteLength > $chunkOffset + $chunkSize) throw new RuntimeException('APK manifest UTF-16 string is truncated.');
            $raw = substr($xml, $pos, $byteLength);
            $value = function_exists('mb_convert_encoding') ? mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : (iconv('UTF-16LE', 'UTF-8//IGNORE', $raw) ?: '');
        }
        $strings[$i] = $value;
    }
    return $strings;
}
function apk_manifest_info(string $apkPath): array {
    if (!class_exists('ZipArchive')) throw new RuntimeException('PHP ZIP extension is not enabled on the server.');
    $zip = new ZipArchive();
    if ($zip->open($apkPath) !== true) throw new RuntimeException('Uploaded file is not a valid APK/ZIP archive.');
    try {
        $xml = $zip->getFromName('AndroidManifest.xml');
    } finally { $zip->close(); }
    if (!is_string($xml) || strlen($xml) < 8) throw new RuntimeException('APK AndroidManifest.xml is missing or invalid.');
    if (substr($xml, 0, 2) === '<?') {
        if (!preg_match('/<manifest\\b([^>]*)>/s', $xml, $root)) throw new RuntimeException('APK manifest root element is invalid.');
        $attrs = $root[1];
        preg_match('/\\bpackage\\s*=\\s*["\\\']([^"\\\']+)["\\\']/', $attrs, $pkg);
        preg_match('/\\bandroid:versionCode\\s*=\\s*["\\\']([0-9]+)["\\\']/', $attrs, $vc);
        preg_match('/\\bandroid:versionName\\s*=\\s*["\\\']([^"\\\']*)["\\\']/', $attrs, $vn);
        return ['package'=>(string)($pkg[1]??''),'version_code'=>(int)($vc[1]??0),'version_name'=>(string)($vn[1]??'')];
    }
    $xmlType = apk_u16($xml, 0);
    if ($xmlType !== 0x0003) throw new RuntimeException('APK binary Android manifest header is invalid.');
    $total = apk_u32($xml, 4);
    if ($total > strlen($xml) || $total < 8) throw new RuntimeException('APK Android manifest size is invalid.');
    $strings = []; $info = ['package'=>'','version_code'=>0,'version_code_major'=>0,'version_name'=>''];
    $offset = 8;
    while ($offset + 8 <= $total) {
        $type = apk_u16($xml, $offset); $headerSize = apk_u16($xml, $offset + 2); $chunkSize = apk_u32($xml, $offset + 4);
        if ($chunkSize < 8 || $offset + $chunkSize > $total) throw new RuntimeException('APK Android manifest chunk is malformed.');
        if ($type === 0x0001) {
            $strings = apk_manifest_strings($xml, $offset, $headerSize, $chunkSize);
        } elseif ($type === 0x0102 && count($strings) > 0 && $headerSize >= 16) {
            $ext = $offset + $headerSize;
            if ($ext + 20 <= $offset + $chunkSize) {
                $nameIndex = apk_u32($xml, $ext + 4);
                $tagName = $strings[$nameIndex] ?? '';
                if ($tagName === 'manifest') {
                    $attributeStart = apk_u16($xml, $ext + 8);
                    $attributeSize = apk_u16($xml, $ext + 10);
                    $attributeCount = apk_u16($xml, $ext + 12);
                    if ($attributeSize < 20 || $attributeCount > 256) throw new RuntimeException('APK manifest attribute table is invalid.');
                    $attrOffset = $ext + $attributeStart;
                    for ($i=0; $i<$attributeCount; $i++) {
                        $a = $attrOffset + ($i * $attributeSize);
                        if ($a + 20 > $offset + $chunkSize) break;
                        $attrNameIndex = apk_u32($xml, $a + 4);
                        $attrName = $strings[$attrNameIndex] ?? '';
                        $rawIndex = apk_u32($xml, $a + 8);
                        $dataType = ord($xml[$a + 15]);
                        $data = apk_u32($xml, $a + 16);
                        $rawValue = $rawIndex === 0xffffffff ? null : ($strings[$rawIndex] ?? null);
                        $value = $rawValue;
                        if ($value === null && $dataType === 0x03) $value = $strings[$data] ?? '';
                        if ($attrName === 'package') $info['package'] = (string)$value;
                        elseif ($attrName === 'versionCode') $info['version_code'] = $dataType === 0x10 || $dataType === 0x11 ? $data : (int)$value;
                        elseif ($attrName === 'versionCodeMajor') $info['version_code_major'] = $dataType === 0x10 || $dataType === 0x11 ? $data : (int)$value;
                        elseif ($attrName === 'versionName') $info['version_name'] = (string)($value ?? '');
                    }
                }
            }
        }
        $offset += $chunkSize;
    }
    $code = (int)$info['version_code'];
    $major = (int)$info['version_code_major'];
    if ($major > 0) $code = ($major * 4294967296) + $code;
    $info['version_code'] = $code;
    if ($info['package'] === '' || $code < 1) throw new RuntimeException('Could not read package name and Version Code from APK AndroidManifest.xml.');
    return $info;
}


function app_upload_owner_hash(): string { return hash('sha256', session_id()); }
function app_upload_session(string $uploadId): array {
    if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) throw new RuntimeException('Invalid upload session.');
    $meta = fb_get('app_release/upload_sessions/' . $uploadId);
    if (!$meta || !hash_equals((string)($meta['owner_hash'] ?? ''), app_upload_owner_hash())) throw new RuntimeException('Upload session not found or expired. Start the upload again.');
    $expectedStorage = 'app_release/apk/u_' . $uploadId;
    if (!hash_equals($expectedStorage, (string)($meta['storage_path'] ?? ''))) throw new RuntimeException('Upload session storage path is invalid. Start a new upload.');
    if ((int)($meta['expires_at'] ?? 0) < time()) {
        try { fb_delete('app_release/upload_sessions/' . $uploadId); } catch (Throwable $ignored) {}
        $expiredStorage = (string)($meta['storage_path'] ?? '');
        if (preg_match('#^app_release/apk/u_[a-f0-9]{32}$#', $expiredStorage)) {
            try { fb_delete($expiredStorage); } catch (Throwable $ignored) {}
        }
        throw new RuntimeException('Upload session expired. Start the upload again.');
    }
    return $meta;
}
function admin_app_upload_begin(): void {
    $size = filter_var($_POST['file_size'] ?? null, FILTER_VALIDATE_INT);
    if ($size === false || $size < 1000 || $size > 128 * 1024 * 1024) throw new RuntimeException('APK must be between 1 KB and 128 MB.');
    $chunkSize = 256 * 1024; 
    $chunkCount = (int)ceil($size / $chunkSize);
    if ($chunkCount < 1 || $chunkCount > 512) throw new RuntimeException('APK upload has too many chunks.');
    $uploadId = bin2hex(random_bytes(16));
    $storagePath = 'app_release/apk/u_' . $uploadId;
    $meta = [
        'upload_id'=>$uploadId, 'owner_hash'=>app_upload_owner_hash(),
        'file_name'=>preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($_POST['file_name'] ?? 'app.apk')),
        'size_bytes'=>(int)$size, 'chunk_size'=>$chunkSize, 'chunk_count'=>$chunkCount,
        'storage_path'=>$storagePath, 'created_at'=>time(), 'expires_at'=>time()+7200,
        'status'=>'uploading'
    ];
    fb_write('PUT', 'app_release/upload_sessions/' . $uploadId, $meta);
    json_out(200, ['ok'=>true, 'upload_id'=>$uploadId, 'chunk_size'=>$chunkSize, 'chunk_count'=>$chunkCount, 'message'=>'Secure chunk upload started.']);
}
function admin_app_upload_chunk(): void {
    $uploadId = (string)($_POST['upload_id'] ?? '');
    $meta = app_upload_session($uploadId);
    $chunkNo = filter_var($_POST['chunk_no'] ?? null, FILTER_VALIDATE_INT);
    if ($chunkNo === false || $chunkNo < 0 || $chunkNo >= (int)$meta['chunk_count']) throw new RuntimeException('Invalid APK chunk number.');
    if (!isset($_FILES['chunk']) || !is_array($_FILES['chunk'])) throw new RuntimeException('APK chunk is missing.');
    $file = $_FILES['chunk'];
    if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Small APK part upload failed. Retry this part; the whole APK does not need to be sent again.');
    $tmp = (string)($file['tmp_name'] ?? '');
    $size = (int)($file['size'] ?? 0);
    $offset = $chunkNo * (int)$meta['chunk_size'];
    $expected = min((int)$meta['chunk_size'], (int)$meta['size_bytes'] - $offset);
    if ($size !== $expected || $size < 1 || $size > 256 * 1024 || !is_uploaded_file($tmp)) throw new RuntimeException('APK part size is invalid. Please retry this part.');
    $bytes = file_get_contents($tmp);
    if (!is_string($bytes) || strlen($bytes) !== $expected) throw new RuntimeException('Could not read the uploaded APK part.');
    $path = (string)$meta['storage_path'] . '/chunks/' . $chunkNo;
    $encoded = base64_encode($bytes);
    fb_write('PUT', $path, $encoded, 45.0);
    $check = fb_request('GET', $path, null, [], [], 30.0);
    $saved = ($check['code'] >= 200 && $check['code'] < 300 && is_string($check['json'])) ? base64_decode($check['json'], true) : false;
    if (!is_string($saved) || strlen($saved) !== $expected || !hash_equals(hash('sha256', $bytes), hash('sha256', $saved))) throw new RuntimeException('Firebase did not confirm APK part ' . ($chunkNo + 1) . '. Retry this part.');
    json_out(200, ['ok'=>true, 'chunk_no'=>$chunkNo, 'bytes'=>$expected, 'sha256'=>hash('sha256', $saved), 'message'=>'APK part stored and verified.']);
}
function admin_app_upload_finish(): void {
    $uploadId = (string)($_POST['upload_id'] ?? '');
    $meta = app_upload_session($uploadId);
    $storagePath = (string)$meta['storage_path'];
    $tmpPath = tempnam(sys_get_temp_dir(), 'pb-apk-assembled-');
    if (!is_string($tmpPath)) throw new RuntimeException('Could not create temporary APK file.');
    $out = fopen($tmpPath, 'wb');
    if (!$out) { @unlink($tmpPath); throw new RuntimeException('Could not prepare the APK for validation.'); }
    $digest = hash_init('sha256'); $total = 0;
    try {
        for ($i=0; $i<(int)$meta['chunk_count']; $i++) {
            $r = fb_request('GET', $storagePath . '/chunks/' . $i, null, [], [], 45.0);
            if ($r['code'] < 200 || $r['code'] >= 300 || !is_string($r['json'])) throw new RuntimeException('APK part ' . ($i+1) . ' is missing. Retry the upload before publishing.');
            $piece = base64_decode($r['json'], true);
            $expected = min((int)$meta['chunk_size'], (int)$meta['size_bytes'] - ($i * (int)$meta['chunk_size']));
            if (!is_string($piece) || strlen($piece) !== $expected) throw new RuntimeException('APK part ' . ($i+1) . ' failed size verification. Retry the upload.');
            hash_update($digest, $piece);
            if (fwrite($out, $piece) !== strlen($piece)) throw new RuntimeException('Could not assemble the APK file.');
            $total += strlen($piece); unset($piece, $r);
        }
        fflush($out); fclose($out); $out = null;
        $sha = hash_final($digest);
        if ($total !== (int)$meta['size_bytes']) throw new RuntimeException('APK size verification failed.');
        $apkInfo = apk_manifest_info($tmpPath);
        if (strtolower((string)$apkInfo['package']) !== strtolower(pb_android_package_name())) {
            try { fb_delete($storagePath); } catch (Throwable $ignored) {}
            try { fb_delete('app_release/upload_sessions/' . $uploadId); } catch (Throwable $ignored) {}
            throw new RuntimeException('Wrong package name. Only ' . pb_android_package_name() . ' APK files can be published.');
        }
        $versionCode = (int)$apkInfo['version_code'];
        if ($versionCode < 1) throw new RuntimeException('The APK manifest does not contain a readable Android Version Code.');
        $versionName = trim((string)($_POST['version_name'] ?? ''));
        if ($versionName === '') $versionName = trim((string)($apkInfo['version_name'] ?? ''));
        if ($versionName === '') $versionName = 'Version ' . $versionCode;
        if (strlen($versionName) > 32) throw new RuntimeException('Version Name is limited to 32 characters.');
        $notes = trim((string)($_POST['release_notes'] ?? ''));
        if (strlen($notes) > 1200) throw new RuntimeException('Release notes are limited to 1,200 characters.');
        $minSupported = max(0, (int)($_POST['min_supported_version'] ?? 0));
        $highest = (int)(fb_get('app_release/highest_version_code')['value'] ?? 0);
        $currentRelease = fb_get('app_release/current');
        $highest = max($highest, (int)($currentRelease['version_code'] ?? 0));
        $previousRelease = fb_get('app_release/releases/' . $versionCode);
        $previousStoragePath = is_array($previousRelease) ? (string)($previousRelease['storage_path'] ?? '') : '';
        $release = [
            'version_code'=>$versionCode, 'version_name'=>$versionName, 'release_notes'=>$notes,
            'min_supported_version'=>$minSupported, 'size_bytes'=>$total, 'sha256'=>$sha,
            'chunk_size'=>(int)$meta['chunk_size'], 'chunk_count'=>(int)$meta['chunk_count'],
            'storage_path'=>$storagePath, 'published_at'=>time(), 'published_by'=>'admin', 'enabled'=>true
        ];
        fb_write('PUT', $storagePath . '/meta', ['version_code'=>$versionCode,'sha256'=>$sha,'size_bytes'=>$total,'chunk_size'=>(int)$meta['chunk_size'],'chunk_count'=>(int)$meta['chunk_count']]);
        fb_write('PUT', 'app_release/releases/' . $versionCode, $release);
        fb_write('PUT', 'app_release/highest_version_code', ['value'=>max($highest, $versionCode)]);
        fb_write('PUT', 'app_release/current', $release);
        if ($previousStoragePath !== '' && $previousStoragePath !== $storagePath && preg_match('#^app_release/apk/[A-Za-z0-9_-]+$#', $previousStoragePath)) { try { fb_delete($previousStoragePath); } catch (Throwable $ignored) {} }
        fb_delete('app_release/upload_sessions/' . $uploadId);
        $_SESSION['flash'] = 'APK upload completed in small parts. Package ' . pb_android_package_name() . ' and Firebase chunks, SHA-256 and size were verified. The latest uploaded APK is now published.';
        json_out(200, ['ok'=>true, 'version_code'=>$versionCode, 'version_name'=>$versionName, 'size_bytes'=>$total, 'sha256'=>$sha, 'message'=>'APK published successfully.']);
    } finally {
        if (is_resource($out)) fclose($out);
        @unlink($tmpPath);
    }
}


function admin_checkout_page_form(string $csrf, string $action, array $profile = []): void {
    $settings = array_replace_recursive(pb_checkout_defaults(), is_array($profile['settings'] ?? null) ? $profile['settings'] : []);
    $profileId = (string)($profile['id'] ?? '');
    $domainText = implode("\n", is_array($profile['allowed_domains'] ?? null) ? $profile['allowed_domains'] : []);
    ?>
    <form method="post" class="page-editor">
      <input type="hidden" name="csrf" value="<?=h($csrf)?>">
      <input type="hidden" name="action" value="<?=h($action)?>">
      <?php if ($profileId !== ''): ?><input type="hidden" name="profile_id" value="<?=h($profileId)?>"><?php endif; ?>
      <div class="grid2">
        <div><label>Page / Website name</label><input name="page_name" maxlength="80" required value="<?=h((string)($profile['name'] ?? ''))?>" placeholder="Main Store"></div>
        <div><label>Checkout URL slug</label><input name="page_slug" maxlength="48" pattern="[a-z0-9][a-z0-9-]{1,47}" required value="<?=h((string)($profile['slug'] ?? ''))?>" placeholder="main-store"></div>
      </div>
      <label>Allowed website domains for embedded checkout (optional, one per line)</label>
      <p class="muted">সাধারণ Pay button / Telegram / Android Browser-এর জন্য এটি দরকার নেই। Website-এর ভিতরে iframe দিয়ে Checkout দেখাতে চাইলে শুধু নিজের HTTPS domain দিন; অন্য domain থেকে embedding নিরাপত্তার কারণে বন্ধ থাকবে।</p>
      <textarea name="allowed_domains" rows="2" maxlength="2500" placeholder="example.com\nshop.example.com"><?=h($domainText)?></textarea>
      <div class="checkgrid">
        <div class="checkitem"><label><input type="checkbox" name="page_enabled" <?=!empty($profile['enabled'])?'checked':''?>>Enable this checkout page for new payments</label></div>
        <div class="checkitem"><label><input type="checkbox" name="checkout_enabled" <?=!empty($settings['enabled'])?'checked':''?>>Enable hosted checkout methods</label></div>
      </div>
      <div class="grid2">
        <div><label>Checkout brand name</label><input name="brand_name" maxlength="80" value="<?=h((string)$settings['brand_name'])?>" required></div>
        <div><label>Logo URL (HTTPS)</label><input name="logo_url" type="url" value="<?=h((string)$settings['logo_url'])?>" placeholder="https://example.com/logo.png"></div>
      </div>
      <label>Customer payment instructions</label><textarea name="payment_note" rows="2" maxlength="500"><?=h((string)$settings['payment_note'])?></textarea>
      <div class="grid3">
        <div><label>SMS wait seconds</label><input type="number" name="wait_seconds" min="0" max="60" value="<?=h((string)$settings['wait_seconds'])?>"></div>
        <div><label>Polling interval ms</label><input type="number" name="poll_interval_ms" min="500" max="3000" value="<?=h((string)$settings['poll_interval_ms'])?>"></div>
        <div><label>QR sort order</label><input type="number" name="qr_sort_order" min="1" max="999" value="<?=h((string)$settings['bangla_qr']['sort_order'])?>"></div>
      </div>
      <div class="grid3">
      <?php foreach (['bkash'=>'bKash','nagad'=>'Nagad','rocket'=>'Rocket'] as $method=>$methodLabel): $methodRow=$settings['methods'][$method]; ?>
        <details class="checkout-provider" style="margin:0;padding:13px;border:1px solid #263a55;border-radius:14px;background:#0b1728;min-width:0">
          <summary style="cursor:pointer;display:flex;align-items:center;justify-content:space-between;gap:10px;list-style-position:inside"><strong><?=h($methodLabel)?></strong><span class="badge <?=!empty($methodRow['enabled'])?'good':''?>"><?=!empty($methodRow['enabled'])?'CONFIGURED':'SETUP'?></span></summary>
          <div style="padding-top:12px">
          <div class="checkitem"><label><input type="checkbox" name="<?=h($method)?>_enabled" <?=!empty($methodRow['enabled'])?'checked':''?>>Enable method</label></div>
          <label>Display name</label><input name="<?=h($method)?>_display_name" maxlength="40" value="<?=h((string)$methodRow['display_name'])?>">
          <?php foreach (['personal'=>'Personal','agent'=>'Agent'] as $accountType=>$accountLabel): $account=$methodRow['accounts'][$accountType]; ?>
            <div class="checkitem" style="margin-top:10px"><label><input type="checkbox" name="<?=h($method)?>_<?=h($accountType)?>_enabled" <?=!empty($account['enabled'])?'checked':''?>>Enable <?=h($accountLabel)?> account</label></div>
            <label><?=h($accountLabel)?> receiving number</label><input name="<?=h($method)?>_<?=h($accountType)?>_number" value="<?=h((string)$account['number'])?>" placeholder="01XXXXXXXXX">
            <label>Collector SIM number (optional)</label><input name="<?=h($method)?>_<?=h($accountType)?>_collector_sim_number" value="<?=h((string)$account['collector_sim_number'])?>" placeholder="01XXXXXXXXX or +88017XXXXXXXX"><small class="muted">Optional. Invalid or empty SIM text is ignored; it will not block checkout page creation.</small>
            <label>Customer instruction (optional)</label><input name="<?=h($method)?>_<?=h($accountType)?>_instructions" value="<?=h((string)$account['instructions'])?>" maxlength="500">
            <label>Display order</label><input type="number" name="<?=h($method)?>_<?=h($accountType)?>_order" min="1" max="999" value="<?=h((string)$account['sort_order'])?>">
          <?php endforeach; ?>
          <label>SMS sender IDs (comma separated)</label><input name="<?=h($method)?>_sms_senders" value="<?=h(implode(',', $settings['sms_sender_allowlist'][$method] ?? []))?>">
          </div>
        </details>
      <?php endforeach; ?>
      </div>
      <details style="margin:12px 0 0;padding:13px;border:1px solid #263a55;border-radius:14px;background:#0b1728">
        <summary style="cursor:pointer;font-weight:700">Static Bangla QR settings · Optional</summary>
        <div style="padding-top:12px">
          <div class="checkitem"><label><input type="checkbox" name="qr_enabled" <?=!empty($settings['bangla_qr']['enabled'])?'checked':''?>>Enable static Bangla QR option</label></div>
          <label>QR Image URL</label><input type="url" name="qr_image_url" value="<?=h((string)$settings['bangla_qr']['image_url'])?>" placeholder="https://example.com/qr.png">
          <label>QR Merchant name</label><input name="qr_merchant_name" maxlength="80" value="<?=h((string)$settings['bangla_qr']['merchant_name'])?>">
          <label>QR instructions</label><textarea name="qr_instructions" rows="2" maxlength="500"><?=h((string)$settings['bangla_qr']['instructions'])?></textarea>
        </div>
      </details>
      <div class="row" style="justify-content:flex-end;margin-top:14px"><button type="submit"><?= $profileId === '' ? 'Create checkout page' : 'Save page settings' ?></button></div>
    </form>
    <?php if ($profileId !== ''): ?>
      <section class="card" style="margin-top:16px;padding:16px">
        <h3>Bangla QR · Real SMS validation</h3>
        <p class="muted">নিরাপত্তার জন্য bKash, Nagad ও Rocket—তিনটির প্রতিটিতে বাস্তব incoming QR payment SMS যাচাই না হওয়া পর্যন্ত Checkout-এ Bangla QR দেখাবে না। SMS-এর raw text সংরক্ষণ করা হয় না; শুধু hash ও validation result রাখা হয়।</p>
        <?php foreach (['bkash'=>'bKash','nagad'=>'Nagad','rocket'=>'Rocket'] as $qrProvider=>$qrProviderName): $qrValidation = is_array($settings['bangla_qr']['provider_sms_validation'][$qrProvider] ?? null) ? $settings['bangla_qr']['provider_sms_validation'][$qrProvider] : []; ?>
          <form method="post" style="border:1px solid #263a55;border-radius:12px;padding:12px;margin-top:10px">
            <input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="validate_qr_sms_sample"><input type="hidden" name="profile_id" value="<?=h($profileId)?>"><input type="hidden" name="provider" value="<?=h($qrProvider)?>">
            <div class="row" style="justify-content:space-between;align-items:center"><strong><?=h($qrProviderName)?> QR SMS</strong><span class="badge <?=!empty($qrValidation['verified'])?'good':''?>"><?=!empty($qrValidation['verified'])?'VALIDATED':'NOT VALIDATED'?></span></div>
            <label>Exact SMS sender ID</label><input name="sms_sender" maxlength="40" required placeholder="যেমন bKash sender ID">
            <label>Real incoming QR payment SMS</label><textarea name="sms_body" rows="3" maxlength="3000" required placeholder="প্রকৃত QR payment receive SMS এখানে paste করুন"></textarea>
            <button type="submit" class="secondary small">Validate <?=h($qrProviderName)?> QR SMS</button>
            <?php if (!empty($qrValidation['validated_at'])): ?><small class="muted">Last validated: <?=h(date('d M Y H:i', (int)$qrValidation['validated_at']))?> · Sender <?=h((string)($qrValidation['sender_id'] ?? ''))?></small><?php endif; ?>
          </form>
        <?php endforeach; ?>
      </section>
    <?php endif; ?>
    <?php
}


function pb_admin_checkout_selected_profile_ids(array $post, bool $allowLegacyFallback = false): array {
    $mode = strtolower(trim((string)($post['checkout_binding_mode'] ?? '')));
    if ($mode === 'legacy') return [];
    $rawIds = $post['checkout_profile_ids'] ?? null;
    if (!is_array($rawIds)) {
        $single = trim((string)($post['checkout_profile_id'] ?? ''));
        $rawIds = $single === '' ? [] : [$single];
    }
    $profiles = fb_get('checkout_profiles');
    if (!is_array($profiles)) $profiles = [];
    $selected = [];
    foreach ($rawIds as $rawId) {
        $id = strtolower(trim((string)$rawId));
        if ($id === '') continue;
        if (!preg_match('/^[a-z0-9_-]{8,48}$/', $id)) throw new InvalidArgumentException('Invalid Checkout Page selection.');
        if (isset($selected[$id])) continue;
        $profile = $profiles[$id] ?? null;
        if (!is_array($profile) || empty($profile['enabled'])) throw new InvalidArgumentException('Every assigned Checkout Page must exist and be enabled.');
        $selected[$id] = $id;
    }
    if (!$selected && ($mode === 'pages' || !$allowLegacyFallback)) throw new InvalidArgumentException('Select at least one enabled Checkout Page, or explicitly choose Legacy global checkout.');
    if (count($selected) > 100) throw new InvalidArgumentException('A Merchant API key may be assigned to a maximum of 100 Checkout Pages.');
    return array_values($selected);
}

function admin_checkout_page_binding_fields(array $checkoutProfiles, array $selectedIds = [], string $fieldPrefix = 'checkout', bool $legacySelected = false): void {
    $selectedMap = array_fill_keys(array_map('strval', $selectedIds), true);
    ?>
    <div class="checkout-binding-box">
      <label>Where can this Merchant API key create payments?</label>
      <div class="checkgrid">
        <div class="checkitem"><label><input type="radio" name="checkout_binding_mode" value="pages" <?=!$legacySelected?'checked':''?>> One or more Checkout Pages</label></div>
        <div class="checkitem"><label><input type="radio" name="checkout_binding_mode" value="legacy" <?=$legacySelected?'checked':''?>> Legacy global checkout (old integrations only)</label></div>
      </div>
      <div class="checkgrid checkout-page-assignment" data-prefix="<?=h($fieldPrefix)?>">
        <?php $hasPages=false; foreach ($checkoutProfiles as $profileId=>$profileRow): if (!is_array($profileRow) || empty($profileRow['enabled'])) continue; $hasPages=true; ?>
          <div class="checkitem"><label><input type="checkbox" name="checkout_profile_ids[]" value="<?=h((string)$profileId)?>" <?=isset($selectedMap[(string)$profileId])?'checked':''?>> #<?=h(substr((string)$profileId,0,6))?> · <?=h((string)($profileRow['name']??$profileId))?> <small class="muted">/checkout/<?=h((string)($profileRow['slug']??''))?></small></label></div>
        <?php endforeach; ?>
        <?php if (!$hasPages): ?><p class="muted">No enabled Checkout Pages yet. Create a page in Admin → Checkout Pages first.</p><?php endif; ?>
      </div>
      <small class="muted">একই PBM key একাধিক website-এ ব্যবহার করা যাবে। একাধিক page assign থাকলে প্রতিটি API request-এ <code>checkout_page</code> হিসেবে page slug পাঠাতে হবে।</small>
    </div>
    <?php
}

function admin_page(): void {
    start_admin_session();
    $flash = (string)($_SESSION['flash'] ?? ''); $newAppKey = (string)($_SESSION['new_app_key'] ?? ''); $newVerifyKey = (string)($_SESSION['new_verify_key'] ?? '');
    $newMerchantKey = (string)($_SESSION['new_merchant_key'] ?? ''); $newMerchantWebhookSecret = (string)($_SESSION['new_merchant_webhook_secret'] ?? '');
    unset($_SESSION['flash'], $_SESSION['new_app_key'], $_SESSION['new_verify_key'], $_SESSION['new_merchant_key'], $_SESSION['new_merchant_webhook_secret']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'login') {
            $remote = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
            $loginRate = pb_token_bucket_rate_limit('admin-login', hash('sha256', $remote), 10, 10, 6000);
            $loginCsrfOk = hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''));
            $usernameOk = pb_admin_username() !== '' && hash_equals(pb_admin_username(), trim((string)($_POST['username'] ?? '')));
            $passwordOk = pb_admin_password() !== '' && hash_equals(pb_admin_password(), (string)($_POST['password'] ?? ''));
            $loginAllowed = !empty($loginRate['available']) && !empty($loginRate['allowed']);
            if ($loginCsrfOk && $loginAllowed && $usernameOk && $passwordOk) {
                session_regenerate_id(true);
                $_SESSION = ['admin'=>true, 'admin_auth_at'=>time(), 'admin_last_activity'=>time(), 'admin_credential_fingerprint'=>pb_admin_credential_fingerprint(), 'csrf'=>bin2hex(random_bytes(32)), 'flash'=>'Signed in.'];
                pb_admin_log('info', 'admin_login_success', 'Admin login succeeded.');
            } else {
                $_SESSION['flash'] = empty($loginRate['available']) ? 'Admin sign-in is temporarily unavailable.' : (empty($loginRate['allowed']) ? 'Too many login attempts. Try again shortly.' : 'Incorrect username/password or expired sign-in form.');
                pb_admin_log('warning', 'admin_login_failed', 'Admin login attempt failed.');
            }
            redirect_admin();
        }
        if ($action === 'logout') {
            if (empty($_SESSION['admin']) || !hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Forbidden'); }
            $_SESSION = []; session_destroy(); redirect_admin();
        }
        if (empty($_SESSION['admin']) || !hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Forbidden'); }
        if (in_array($action, ['begin_app_upload','upload_app_chunk','finish_app_upload'], true)) {
            try {
                if ($action === 'begin_app_upload') admin_app_upload_begin();
                if ($action === 'upload_app_chunk') admin_app_upload_chunk();
                if ($action === 'finish_app_upload') admin_app_upload_finish();
                json_out(400, ['ok'=>false,'message'=>'Unknown APK upload action.']);
            } catch (Throwable $uploadError) {
                json_out(422, ['ok'=>false,'message'=>$uploadError->getMessage()]);
            }
        }
        try {
            if ($action === 'create_checkout_page' || $action === 'update_checkout_page') {
                $pageId = strtolower(trim((string)($_POST['profile_id'] ?? '')));
                $existingProfile = [];
                if ($action === 'update_checkout_page') {
                    if (!preg_match('/^[a-z0-9_-]{8,48}$/', $pageId)) throw new InvalidArgumentException('Invalid checkout page identifier.');
                    $existingProfile = fb_get('checkout_profiles/' . $pageId);
                    if (!is_array($existingProfile) || !$existingProfile) throw new RuntimeException('Checkout page was not found.');
                } else {
                    $pageId = bin2hex(random_bytes(10));
                }
                $pageName = u_substr(trim((string)($_POST['page_name'] ?? '')), 0, 80);
                $slug = strtolower(trim((string)($_POST['page_slug'] ?? '')));
                if ($pageName === '' || !preg_match('/^[a-z0-9][a-z0-9-]{1,47}$/', $slug)) throw new InvalidArgumentException('Enter a page name and a URL slug (2–48 characters, lowercase letters, numbers and hyphens).');
                $allProfiles = fb_get('checkout_profiles');
                if (!is_array($allProfiles)) $allProfiles = [];
                foreach ($allProfiles as $otherId => $otherProfile) {
                    if ((string)$otherId !== $pageId && strtolower((string)($otherProfile['slug'] ?? '')) === $slug) throw new InvalidArgumentException('This checkout URL slug is already used by another page.');
                }
                $domainsRaw = trim((string)($_POST['allowed_domains'] ?? ''));
                $domains = [];
                foreach (preg_split('/[,;\r\n]+/', $domainsRaw) ?: [] as $domain) {
                    $domain = strtolower(rtrim(trim((string)$domain), '.'));
                    if ($domain === '') continue;
                    if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))+$/', $domain)) throw new InvalidArgumentException('Allowed domain is invalid: ' . $domain);
                    $domains[$domain] = $domain;
                }
                if (count($domains) > 50) throw new InvalidArgumentException('Maximum 50 allowed domains per checkout page.');
                $pageSettings = pb_checkout_save_from_post($_POST, is_array($existingProfile['settings'] ?? null) ? $existingProfile['settings'] : []);
                $enabled = isset($_POST['page_enabled']) && !empty($pageSettings['enabled']);
                $profileRecord = [
                    'id'=>$pageId,
                    'name'=>$pageName,
                    'slug'=>$slug,
                    'enabled'=>$enabled,
                    'status'=>$enabled ? 'active' : 'disabled',
                    'allowed_domains'=>array_values($domains),
                    'settings'=>$pageSettings,
                    'created_at'=>(int)($existingProfile['created_at'] ?? time()),
                    'updated_at'=>time()
                ];
                fb_write('PUT', 'checkout_profiles/' . $pageId, $profileRecord);
                pb_admin_log('info', 'checkout_page_saved', 'Admin saved a merchant checkout page.');
                $_SESSION['flash'] = $action === 'create_checkout_page' ? 'Checkout page created. Assign a Merchant API key to this page.' : 'Checkout page updated. Existing payment links keep their original settings snapshot.';
            } elseif ($action === 'toggle_checkout_page') {
                $pageId = strtolower(trim((string)($_POST['profile_id'] ?? '')));
                if (!preg_match('/^[a-z0-9_-]{8,48}$/', $pageId)) throw new InvalidArgumentException('Invalid checkout page identifier.');
                $profile = fb_get('checkout_profiles/' . $pageId);
                if (!is_array($profile) || !$profile) throw new RuntimeException('Checkout page was not found.');
                $enabled = empty($profile['enabled']);
                fb_write('PATCH', 'checkout_profiles/' . $pageId, ['enabled'=>$enabled,'status'=>$enabled?'active':'disabled','updated_at'=>time()]);
                $_SESSION['flash'] = $enabled ? 'New checkout sessions are enabled for this page.' : 'Checkout page disabled. Existing sessions remain available until expiry; new sessions are blocked.';
            } elseif ($action === 'bind_merchant_key_page') {
                $hash = strtolower(preg_replace('/[^a-f0-9]/', '', (string)($_POST['hash'] ?? '')));
                if (strlen($hash) !== 64) throw new InvalidArgumentException('Invalid Merchant API key.');
                $keyPath = 'settings/verification_api_keys/' . $hash;
                $merchantKey = fb_get($keyPath);
                if (empty($merchantKey['active']) || empty($merchantKey['merchant_api_enabled'])) throw new RuntimeException('Active Merchant API key not found.');
                $profileIds = pb_admin_checkout_selected_profile_ids($_POST, true);
                $singleProfileId = count($profileIds) === 1 ? $profileIds[0] : '';
                fb_write('PATCH', $keyPath, ['checkout_profile_ids'=>$profileIds,'checkout_profile_id'=>$singleProfileId,'checkout_profile_updated_at'=>time()]);
                $_SESSION['flash'] = !$profileIds ? 'Merchant API key now uses the legacy global checkout settings.' : 'Merchant API key assigned to ' . count($profileIds) . ' Checkout Page(s).';
            } elseif ($action === 'save_hosted_checkout') {
                $hostedConfig = pb_checkout_save_from_post($_POST, (array)fb_get('settings/hosted_checkout'));
                fb_write('PUT', 'settings/hosted_checkout', $hostedConfig);
                $_SESSION['flash'] = 'Hosted Checkout settings saved. New sessions will use the Admin brand, ordered Personal/Agent accounts and payment instructions.';
            } elseif ($action === 'validate_qr_sms_sample') {
                $pageId = strtolower(trim((string)($_POST['profile_id'] ?? '')));
                $provider = strtolower(trim((string)($_POST['provider'] ?? '')));
                $senderId = u_lower(trim((string)($_POST['sms_sender'] ?? '')));
                $smsBody = trim((string)($_POST['sms_body'] ?? ''));
                if (!preg_match('/^[a-z0-9_-]{8,48}$/', $pageId)) throw new InvalidArgumentException('Invalid checkout page identifier.');
                if (!in_array($provider, ['bkash','nagad','rocket'], true)) throw new InvalidArgumentException('Select bKash, Nagad or Rocket.');
                if ($smsBody === '' || strlen($smsBody) > 3000) throw new InvalidArgumentException('Paste one real incoming QR payment SMS (maximum 3000 characters).');
                $profile = fb_get('checkout_profiles/' . $pageId);
                if (!is_array($profile) || !$profile) throw new RuntimeException('Checkout page was not found.');
                $settings = pb_checkout_settings($pageId);
                $allowedSenders = is_array($settings['sms_sender_allowlist'][$provider] ?? null) ? $settings['sms_sender_allowlist'][$provider] : [];
                if ($senderId === '' || !in_array($senderId, $allowedSenders, true)) throw new RuntimeException('SMS sender ID is not in this checkout page exact ' . strtoupper($provider) . ' sender allowlist. Save the exact sender ID first.');
                $parsed = pb_gateway_parse_sms($smsBody);
                if (empty($parsed['ok']) || ($parsed['transaction_type'] ?? '') !== 'bangla_qr_payment' || ($parsed['direction'] ?? '') !== 'credit') throw new RuntimeException('This sample did not safely parse as a received Bangla QR payment. It has not been approved.');
                $validation = [
                    'verified'=>true, 'sender_id'=>$senderId, 'parser_version'=>'sms-v1',
                    'sample_hash'=>hash('sha256', $smsBody), 'transaction_type'=>'bangla_qr_payment',
                    'direction'=>'credit', 'amount'=>(float)$parsed['amount'], 'validated_at'=>time(),
                    'validated_by'=>'admin'
                ];
                fb_write('PUT', 'checkout_profiles/' . $pageId . '/settings/bangla_qr/provider_sms_validation/' . $provider, $validation);
                pb_admin_log('info', 'bangla_qr_sms_sample_validated', 'Admin validated an incoming QR SMS parser sample.', ['checkout_page_id'=>$pageId, 'provider'=>$provider, 'sender_id'=>$senderId, 'sample_hash'=>$validation['sample_hash']]);
                $_SESSION['flash'] = strtoupper($provider) . ' QR SMS sample validated by the server parser. Validate all three providers before enabling Bangla QR.';
            } elseif ($action === 'geteway_refund_update') {
                $refundHash = strtolower(trim((string)($_POST['refund_hash'] ?? '')));
                $refundStatus = strtolower(trim((string)($_POST['refund_status'] ?? '')));
                $refundReference = trim((string)($_POST['refund_reference'] ?? ''));
                $refundNote = trim((string)($_POST['refund_note'] ?? ''));
                if (!preg_match('/^[a-f0-9]{64}$/', $refundHash) || !in_array($refundStatus, ['refunded','rejected'], true)) throw new InvalidArgumentException('Invalid refund update.');
                if ($refundStatus === 'refunded' && ($refundReference === '' || strlen($refundReference) > 100)) throw new InvalidArgumentException('Enter the actual MFS refund transaction/reference ID.');
                if ($refundNote === '' || strlen($refundNote) > 300) throw new InvalidArgumentException('A short audit note is required.');
                $refundPath = 'geteway_refunds/' . $refundHash;
                $refundRead = fb_request('GET', $refundPath, null, ['X-Firebase-ETag: true'], [], 4.0);
                if ($refundRead['code'] < 200 || $refundRead['code'] >= 300 || !is_array($refundRead['json'])) throw new RuntimeException('Refund request was not found.');
                $refundRecord = $refundRead['json'];
                $refundEtag = trim((string)($refundRead['headers']['etag'] ?? ''));
                if ($refundEtag === '' || ($refundRecord['status'] ?? '') !== 'requested') throw new RuntimeException('Refund request has already been processed or changed.');
                $refundRecord['status'] = $refundStatus;
                $refundRecord['admin_note'] = $refundNote;
                $refundRecord['refund_reference'] = $refundStatus === 'refunded' ? $refundReference : '';
                $refundRecord['processed_at'] = time();
                $refundRecord['processed_by'] = 'admin';
                $refundRecord['updated_at'] = time();
                $refundWrite = fb_request('PUT', $refundPath, $refundRecord, ['If-Match: ' . $refundEtag], [], 4.0);
                if (!in_array($refundWrite['code'], [200,204], true)) throw new RuntimeException('Refund request changed while saving. Refresh and try again.');
                $paymentPath = 'geteway_payments/' . (string)($refundRecord['pp_id_hash'] ?? '');
                if ($refundStatus === 'refunded') fb_write('PATCH', $paymentPath, ['refund_status'=>'refunded','refunded_at'=>time(),'refund_reference'=>$refundReference]);
                else fb_write('PATCH', $paymentPath, ['refund_status'=>'rejected','refund_rejected_at'=>time()]);
                pb_admin_log('warning', 'geteway_refund_' . $refundStatus, 'Admin updated a Geteway refund request.', ['txn_id'=>(string)($refundRecord['order_id'] ?? '')]);
                $_SESSION['flash'] = $refundStatus === 'refunded' ? 'Refund marked as completed after manual transfer.' : 'Refund request rejected.';
            } elseif ($action === 'checkout_cancel_admin') {
                $sessionHash = strtolower(preg_replace('/[^a-f0-9]/', '', (string)($_POST['session_hash'] ?? '')));
                if (strlen($sessionHash) !== 64) throw new RuntimeException('Invalid checkout session.');
                $cancelResult = pb_checkout_cancel_session($sessionHash, true);
                if (empty($cancelResult['ok'])) throw new RuntimeException((string)($cancelResult['message'] ?? 'Could not cancel checkout session.'));
                $_SESSION['flash'] = 'Checkout session cancelled.';
            } elseif ($action === 'publish_app_update') {
                throw new RuntimeException('The chunked APK uploader did not start. Reload Admin → App Updates in a JavaScript-enabled browser and upload again. Full-file PHP uploads are disabled to avoid upload_max_filesize failures.');
            } elseif ($action === 'delete_app_release') {
                $versionCode = filter_var($_POST['version_code'] ?? null, FILTER_VALIDATE_INT);
                if (!$versionCode || $versionCode < 1) throw new RuntimeException('Invalid app release version.');
                $current = fb_get('app_release/current');
                $meta = fb_get('app_release/releases/' . (int)$versionCode);
                $meta['enabled'] = false; $meta['deleted_at'] = time();
                if ((int)($current['version_code'] ?? 0) === (int)$versionCode) {
                    fb_write('PATCH', 'app_release/current', ['enabled'=>false,'disabled_at'=>time()]);
                }
                fb_write('PUT', 'app_release/releases/' . (int)$versionCode, $meta);
                $deletePath = (string)($meta['storage_path'] ?? ('app_release/apk/' . (int)$versionCode));
                if (preg_match('#^app_release/apk/[A-Za-z0-9_-]+$#', $deletePath)) fb_delete($deletePath);
                $_SESSION['flash'] = 'Version Code ' . (int)$versionCode . ' APK deleted from Firebase. You can upload another release when ready. ';
            } elseif ($action === 'run_cleanup') {
                $retention = max(90, min(3650, (int)($_POST['retention_days'] ?? 365)));
                $removed = run_data_cleanup($retention, 250);
                fb_write('PATCH', 'settings/maintenance', ['automatic_cleanup'=>isset($_POST['automatic_cleanup']), 'cleanup_retention_days'=>$retention, 'cleanup_updated_at'=>time()]);
                $_SESSION['flash'] = 'Cleanup done: ' . $removed['sms_messages'] . ' old SMS rows, ' . $removed['duplicate_events'] . ' duplicate event rows, ' . (int)($removed['checkout_sessions'] ?? 0) . ' old checkout sessions and ' . (int)($removed['checkout_webhooks'] ?? 0) . ' delivered/failed webhook outbox rows removed. Pending/sending webhooks and payment transaction history were kept.';
            } elseif ($action === 'create_merchant_key') {
                $rawKey = 'PBM-' . strtoupper(bin2hex(random_bytes(24)));
                $webhookSecret = 'PBWH-' . strtoupper(bin2hex(random_bytes(32)));
                $hash = key_hash($rawKey);
                $selectedProfileIds = pb_admin_checkout_selected_profile_ids($_POST, false);
                $selectedProfileId = count($selectedProfileIds) === 1 ? $selectedProfileIds[0] : '';
                $record = [
                    'active' => true, 'merchant_api_enabled' => true,
                    'checkout_profile_id' => $selectedProfileId,
                    'checkout_profile_ids' => $selectedProfileIds,
                    'label' => u_substr(trim((string)($_POST['label'] ?? '')), 0, 80),
                    'key_hint' => substr($rawKey, 0, 9) . '…' . substr($rawKey, -6),
                    'created_at' => time(), 'last_used_at' => 0, 'usage_count' => 0,
                    'wait_seconds' => max(0, min(60, (int)($_POST['wait_seconds'] ?? 10))),
                    'poll_interval_ms' => max(500, min(3000, (int)($_POST['poll_interval_ms'] ?? 500))),
                    'rate_limit_per_min' => max(10, min(6000, (int)($_POST['rate_limit_per_min'] ?? 6000))),
                    'verify_number' => false, 'verify_amount' => true, 'verify_txn_id' => true, 'verify_method' => true
                ];
                $record = array_merge($record, encrypt_admin_key($rawKey));
                $webhookEnc = encrypt_admin_key($webhookSecret);
                $record['webhook_secret_cipher'] = $webhookEnc['secret_cipher'];
                $record['webhook_secret_iv'] = $webhookEnc['secret_iv'];
                $record['webhook_secret_tag'] = $webhookEnc['secret_tag'];
                if (!fb_create_only('settings/verification_api_keys/' . $hash, $record)) throw new RuntimeException('Merchant key collision; try again.');
                $_SESSION['new_merchant_key'] = $rawKey;
                $_SESSION['new_merchant_webhook_secret'] = $webhookSecret;
                $_SESSION['flash'] = 'Merchant API key and webhook signing secret created. Copy both now; keep them server-side.';
            } elseif ($action === 'create_app_key' || $action === 'create_verify_key') {
                $isApp = $action === 'create_app_key';
                $prefix = $isApp ? 'PBU-' : 'PBV-';
                $rawKey = $prefix . strtoupper(bin2hex(random_bytes(24)));
                $hash = key_hash($rawKey);
                $path = $isApp ? 'settings/app_upload_keys/' . $hash : 'settings/verification_api_keys/' . $hash;
                $record = ['active' => true, 'label' => u_substr(trim((string)($_POST['label'] ?? '')), 0, 80), 'key_hint' => substr($rawKey, 0, 9) . '…' . substr($rawKey, -6), 'created_at' => time(), 'last_used_at' => 0, 'usage_count' => 0, 'multi_device' => true, 'rate_limit_per_min' => max(10, min(6000, (int)($_POST['rate_limit_per_min'] ?? pb_app_rate_limit_default())))];
                if (!$isApp) {
                    $record['wait_seconds'] = max(0, min(60, (int)($_POST['wait_seconds'] ?? 10)));
                    $record['poll_interval_ms'] = max(150, min(3000, (int)($_POST['poll_interval_ms'] ?? 250)));
                    $apiDefaults = fb_get('settings/verification');
                    $record['rate_limit_per_min'] = max(10, min(6000, (int)($_POST['rate_limit_per_min'] ?? 6000)));
                    if (isset($_POST['verify_rules_present'])) {
                        $record['verify_number'] = isset($_POST['verify_number']);
                        $record['verify_amount'] = isset($_POST['verify_amount']);
                        $record['verify_txn_id'] = isset($_POST['verify_txn_id']);
                        $record['verify_method'] = isset($_POST['verify_method']);
                    } else {
                        foreach (['verify_number','verify_amount','verify_txn_id','verify_method'] as $rule) $record[$rule] = !empty($apiDefaults[$rule]);
                    }
                }
                $record = array_merge($record, encrypt_admin_key($rawKey));
                if (!fb_create_only($path, $record)) throw new RuntimeException('Key collision; try again.');
                if ($isApp) $_SESSION['new_app_key'] = $rawKey; else $_SESSION['new_verify_key'] = $rawKey;
                $_SESSION['flash'] = $isApp ? 'App upload key created. The same key works on multiple phones.' : 'Verification API key created. It can be used by multiple websites and bots.';
            } elseif ($action === 'update_merchant_key_limit') {
                $hash = strtolower(preg_replace('/[^a-f0-9]/', '', (string)($_POST['hash'] ?? '')));
                if (strlen($hash) !== 64) throw new RuntimeException('Invalid Merchant API Key.');
                $path = 'settings/verification_api_keys/' . $hash;
                $existing = fb_get($path);
                if (empty($existing['active']) || empty($existing['merchant_api_enabled'])) throw new RuntimeException('Merchant API Key is inactive.');
                $limit = max(10, min(6000, (int)($_POST['rate_limit_per_min'] ?? 6000)));
                fb_write('PATCH', $path, ['rate_limit_per_min'=>$limit, 'rate_limit_updated_at'=>time()]);
                $_SESSION['flash'] = 'Merchant API key limit saved: ' . $limit . ' requests/minute.';
            } elseif ($action === 'update_app_key_limit') {
                $hash = strtolower(preg_replace('/[^a-f0-9]/', '', (string)($_POST['hash'] ?? '')));
                if (strlen($hash) !== 64) throw new RuntimeException('Invalid App Upload Key.');
                $path = 'settings/app_upload_keys/' . $hash;
                $existing = fb_get($path);
                if (empty($existing['active'])) throw new RuntimeException('App Upload Key is inactive.');
                $limit = max(10, min(6000, (int)($_POST['rate_limit_per_min'] ?? 6000)));
                fb_write('PATCH', $path, ['rate_limit_per_min'=>$limit, 'rate_limit_updated_at'=>time()]);
                $_SESSION['flash'] = 'App Upload Key limit saved: ' . $limit . ' requests/minute.';
            } elseif ($action === 'update_verify_key_timing') {
                $hash = strtolower(preg_replace('/[^a-f0-9]/', '', (string)($_POST['hash'] ?? '')));
                if (strlen($hash) !== 64) throw new RuntimeException('Invalid verification API key.');
                $path = 'settings/verification_api_keys/' . $hash;
                $existing = fb_get($path);
                if (empty($existing['active'])) throw new RuntimeException('Verification API key is inactive.');
                $keyUpdate = [
                    'wait_seconds' => max(0, min(60, (int)($_POST['wait_seconds'] ?? 10))),
                    'poll_interval_ms' => max(150, min(3000, (int)($_POST['poll_interval_ms'] ?? 250))),
                    'rate_limit_per_min' => max(10, min(6000, (int)($_POST['rate_limit_per_min'] ?? 6000))),
                    'timing_updated_at' => time()
                ];
                if (isset($_POST['verify_rules_present'])) {
                    $keyUpdate['verify_number'] = isset($_POST['verify_number']);
                    $keyUpdate['verify_amount'] = isset($_POST['verify_amount']);
                    $keyUpdate['verify_txn_id'] = isset($_POST['verify_txn_id']);
                    $keyUpdate['verify_method'] = isset($_POST['verify_method']);
                }
                fb_write('PATCH', $path, $keyUpdate);
                $_SESSION['flash'] = 'API key verification rules, wait, polling and rate limit updated.';
            } elseif (in_array($action, ['revoke_app_key','revoke_verify_key','delete_app_key','delete_verify_key'], true)) {
                $hash = strtolower(preg_replace('/[^a-f0-9]/', '', (string)($_POST['hash'] ?? '')));
                if (strlen($hash) !== 64) throw new RuntimeException('Invalid key.');
                $isAppKey = ($action === 'revoke_app_key' || $action === 'delete_app_key');
                $path = ($isAppKey ? 'settings/app_upload_keys/' : 'settings/verification_api_keys/') . $hash;
                if (strpos($action, 'delete_') === 0) {
                    if ($isAppKey) {
                        $allDevices = fb_get('devices');
                        foreach ($allDevices as $deviceId => $deviceRecord) {
                            if (!is_array($deviceRecord) || !hash_equals($hash, (string)($deviceRecord['app_key_hash'] ?? ''))) continue;
                            fb_write('PATCH', 'devices/' . (string)$deviceId, [
                                'active' => false,
                                'connection_state' => 'key_deleted',
                                'key_deleted_at' => time(),
                                'app_key_hash' => ''
                            ]);
                        }
                    }
                    if (!$isAppKey) purge_api_key_metrics($hash);
                    fb_delete($path);
                    $_SESSION['flash'] = $isAppKey ? 'App upload key permanently deleted; linked devices marked inactive.' : 'Verification API key and its per-key historical metric entries permanently deleted.';
                } else {
                    fb_write('PATCH', $path, ['active' => false, 'revoked_at' => time()]);
                    $_SESSION['flash'] = 'Key revoked.';
                }
            } elseif ($action === 'save_verification') {
                $checks = ['verify_number' => isset($_POST['verify_number']), 'verify_amount' => isset($_POST['verify_amount']), 'verify_txn_id' => isset($_POST['verify_txn_id']), 'verify_method' => isset($_POST['verify_method'])];
                fb_write('PATCH', 'settings/verification', array_merge($checks, [
                    'wait_seconds' => max(0, min(60, (int)($_POST['wait_seconds'] ?? 10))),
                    'poll_interval_ms' => max(150, min(3000, (int)($_POST['poll_interval_ms'] ?? 250))),
                    'default_rate_limit_per_min' => max(10, min(6000, (int)($_POST['default_rate_limit_per_min'] ?? 6000)))
                ]));
                $_SESSION['flash'] = 'Verification rules and default API limits saved.';
            } elseif ($action === 'release_txn') {
                $key = strtolower(preg_replace('/[^a-f0-9]/', '', (string)($_POST['txn_key'] ?? '')));
                $reason = u_substr(trim((string)($_POST['reason'] ?? '')), 0, 240);
                if (strlen($key) !== 64 || strlen($reason) < 12) throw new RuntimeException('TxnID key or release reason is invalid. Give a clear reason (at least 12 characters).');
                $txnPath = 'payment_transactions/' . $key;
                $read = fb_request('GET', $txnPath, null, ['X-Firebase-ETag: true']);
                if ($read['code'] < 200 || $read['code'] >= 300 || !is_array($read['json'])) throw new RuntimeException('Could not load this transaction for a safe release.');
                $record = $read['json']; $oldStatus = strtolower((string)($record['status'] ?? 'unused'));
                if ($oldStatus === 'refunded') throw new RuntimeException('Refunded transactions cannot be released for reuse.');
                $isConsumed = pb_verification_claim_consumed($record);
                $globalClaimPath = pb_verification_claim_path((string)($record['txn_id'] ?? ''));
                $claimRead = fb_request('GET', $globalClaimPath, null, ['X-Firebase-ETag: true']);
                if ($claimRead['code'] < 200 || $claimRead['code'] >= 300) throw new RuntimeException('Could not inspect the global TxnID lock.');
                $claimRecord = is_array($claimRead['json']) ? $claimRead['json'] : [];
                $claimPending = strtolower((string)($claimRecord['status'] ?? '')) === 'admin_release_pending';
                if (!$isConsumed && !$claimPending) throw new RuntimeException('This transaction is not currently marked as consumed.');
                $etag = (string)($read['headers']['etag'] ?? '');
                if ($isConsumed && $etag === '') throw new RuntimeException('Firebase did not provide a transaction revision.');
                $auditId = date('YmdHis') . '_' . bin2hex(random_bytes(5));
                $auditPath = 'transaction_admin_audit/' . $key . '/' . $auditId;
                $auditRow = [
                    'action'=>'release_for_reverification', 'status'=>'pending', 'txn_key'=>$key,
                    'method'=>(string)($record['method'] ?? ''), 'txn_id'=>(string)($record['txn_id'] ?? ''),
                    'reason'=>$reason, 'admin_at'=>time(), 'previous_status'=>$oldStatus
                ];
                if (!fb_create_only($auditPath, $auditRow)) throw new RuntimeException('Could not create a unique audit record. Reload and try again.');
                if ($claimRecord) {
                    if (!$claimPending) {
                        $claimEtag = (string)($claimRead['headers']['etag'] ?? '');
                        if ($claimEtag === '') throw new RuntimeException('Firebase did not provide the global TxnID lock revision.');
                        $claimRecord['status'] = 'admin_release_pending';
                        $claimRecord['admin_release_requested_at'] = time();
                        $claimRecord['admin_release_reason'] = $reason;
                        $claimWrite = fb_request('PUT', $globalClaimPath, $claimRecord, ['If-Match: ' . $claimEtag]);
                        if ($claimWrite['code'] < 200 || $claimWrite['code'] >= 300) throw new RuntimeException('Could not reserve the global TxnID lock for an audited Admin release.');
                    }
                }
                if ($isConsumed) {
                    $record['status'] = 'unused';
                    $record['verification_consumed'] = false;
                    $record['verification_consumed_at'] = null;
                    $record['verification_claim_id'] = null;
                    $record['verification_released_at'] = time();
                    $record['verification_release_reason'] = $reason;
                    $record['verification_release_count'] = (int)($record['verification_release_count'] ?? 0) + 1;
                    $record['admin_updated_at'] = time();
                    $write = fb_request('PUT', $txnPath, $record, ['If-Match: ' . $etag]);
                    if ($write['code'] === 412) {
                        try { fb_write('PATCH', $auditPath, ['status'=>'failed','failure'=>'transaction_changed','completed_at'=>time()]); } catch (Throwable $ignored) {}
                        throw new RuntimeException('Transaction changed during release. Reload and confirm the latest status.');
                    }
                    if ($write['code'] < 200 || $write['code'] >= 300) {
                        try { fb_write('PATCH', $auditPath, ['status'=>'failed','failure'=>'transaction_update_rejected','completed_at'=>time()]); } catch (Throwable $ignored) {}
                        throw new RuntimeException('Firebase rejected the transaction release.');
                    }
                }
                if ($claimRecord) {
                    $claimFresh = fb_request('GET', $globalClaimPath, null, ['X-Firebase-ETag: true']);
                    if ($claimFresh['code'] < 200 || $claimFresh['code'] >= 300 || !is_array($claimFresh['json'])) throw new RuntimeException('TxnID was released but its global lock cleanup is still pending. Retry this audited action.');
                    $claimFreshRecord = $claimFresh['json'];
                    if (strtolower((string)($claimFreshRecord['status'] ?? '')) !== 'admin_release_pending') throw new RuntimeException('Global TxnID lock changed during Admin release.');
                    $claimFreshEtag = (string)($claimFresh['headers']['etag'] ?? '');
                    if ($claimFreshEtag === '') throw new RuntimeException('Global TxnID lock ETag is missing.');
                    $claimDelete = fb_request('DELETE', $globalClaimPath, null, ['If-Match: ' . $claimFreshEtag]);
                    if ($claimDelete['code'] < 200 || $claimDelete['code'] >= 300) {
                        try { fb_write('PATCH', $auditPath, ['status'=>'pending_claim_cleanup','completed_at'=>time()]); } catch (Throwable $ignored) {}
                        throw new RuntimeException('Transaction was released, but its global TxnID lock is still pending cleanup. Retry the Admin release action before allowing another verification.');
                    }
                }
                try { fb_write('PATCH', $auditPath, ['status'=>'completed','completed_at'=>time()]); }
                catch (Throwable $auditFinalizeError) { error_log('[PB_ADMIN_AUDIT] release finalization pending: ' . get_class($auditFinalizeError)); }
                if ($isConsumed) {
                    $monthKey = (string)($record['month'] ?? date('Y-m')); $dayKey = (string)($record['day'] ?? date('Y-m-d'));
                    try { add_sharded_totals('reports/monthly/' . $monthKey, ['used_count' => -1]); } catch (Throwable $ignored) {}
                    try { add_sharded_totals('reports/daily/' . $dayKey, ['used_count' => -1]); } catch (Throwable $ignored) {}
                }
                pb_admin_log('warning','admin_txn_release','Admin released a previously consumed TxnID for one more verification attempt.', ['txn_id'=>(string)($record['txn_id'] ?? '')]);
                $_SESSION['flash'] = 'TxnID released. It can be verified again; audit reason was saved. Check with the customer before reusing payment credit.';
            } elseif ($action === 'status_update') {
                $key = strtolower(preg_replace('/[^a-f0-9]/', '', (string)($_POST['txn_key'] ?? '')));
                $status = strtolower((string)($_POST['status'] ?? ''));
                if (strlen($key) !== 64 || !in_array($status, ['unused', 'used', 'pending', 'failed', 'refunded'], true)) throw new RuntimeException('Invalid transaction update.');
                $oldRecord = fb_get('payment_transactions/' . $key);
                $oldStatus = strtolower((string)($oldRecord['status'] ?? 'unused'));
                $wasConsumed = !empty($oldRecord['verification_consumed']) || in_array($oldStatus, ['used','success','verified','refunded'], true);
                if ($wasConsumed && !in_array($status, ['used','refunded'], true)) {
                    throw new RuntimeException('This TxnID has already been consumed. Use the separate audited Release for re-verification action, with a reason.');
                }
                $statusPatch = ['status' => $status, 'admin_updated_at' => time()];
                if ($wasConsumed || in_array($status, ['used','success','verified','refunded'], true)) {
                    $statusPatch['verification_consumed'] = true;
                    if (empty($oldRecord['verification_consumed_at'])) $statusPatch['verification_consumed_at'] = time();
                }
                fb_write('PATCH', 'payment_transactions/' . $key, $statusPatch);
                $wasUsed = in_array($oldStatus, ['used','success','verified','refunded'], true);
                $isUsed = in_array($status, ['used','success','verified','refunded'], true);
                if ($wasUsed !== $isUsed) {
                    $monthForStatus = (string)($oldRecord['month'] ?? date('Y-m'));
                    try { add_sharded_totals('reports/monthly/' . $monthForStatus, ['used_count' => $isUsed ? 1 : -1]); } catch (Throwable $ignored) {}
                    $dayForStatus = (string)($oldRecord['day'] ?? date('Y-m-d'));
                    try { add_sharded_totals('reports/daily/' . $dayForStatus, ['used_count' => $isUsed ? 1 : -1]); } catch (Throwable $ignored) {}
                }
                $_SESSION['flash'] = 'Transaction status updated.';
            } elseif ($action === 'device_toggle') {
                $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['device_id'] ?? ''));
                if (!valid_device_id($id)) throw new RuntimeException('Invalid installation ID.');
                $blocked = (string)($_POST['blocked'] ?? '') === '1';
                fb_write('PATCH', 'devices/' . $id, ['blocked' => $blocked, 'active' => !$blocked, 'connection_state' => $blocked ? 'blocked' : 'enabled']);
                $_SESSION['flash'] = $blocked ? 'Device blocked.' : 'Device enabled.';
            }
        } catch (Throwable $e) { pb_admin_log('error', 'admin_action_exception', get_class($e) . ': ' . $e->getMessage()); $_SESSION['flash'] = 'Action failed: ' . $e->getMessage(); }
        redirect_admin();
    }

    $loggedIn = !empty($_SESSION['admin']);
    if (!$loggedIn) {
        ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#080e19"><title>Admin Login</title><style>
        *{box-sizing:border-box}html,body{min-height:100%;margin:0}body{min-height:100vh;display:grid;place-items:center;padding:22px;overflow:hidden;background:#080e19;color:#eef5ff;font:15px system-ui,-apple-system,"Segoe UI",sans-serif}.ambient{position:fixed;inset:-20%;pointer-events:none;background:radial-gradient(ellipse at 20% 25%,rgba(20,190,155,.18),transparent 34%),radial-gradient(ellipse at 82% 75%,rgba(42,112,220,.2),transparent 37%);animation:ambient 12s ease-in-out infinite alternate}.grid{position:fixed;inset:0;pointer-events:none;opacity:.15;background-image:linear-gradient(rgba(129,170,204,.08) 1px,transparent 1px),linear-gradient(90deg,rgba(129,170,204,.08) 1px,transparent 1px);background-size:44px 44px;mask-image:radial-gradient(ellipse at center,#000 10%,transparent 78%)}.login{position:relative;width:min(420px,100%);padding:30px;border:1px solid rgba(117,159,194,.25);border-radius:25px;background:linear-gradient(155deg,rgba(19,34,53,.97),rgba(9,17,30,.985));box-shadow:0 30px 100px rgba(0,0,0,.48),inset 0 1px rgba(255,255,255,.045);backdrop-filter:blur(20px);animation:enter .65s cubic-bezier(.2,.8,.2,1) both}.mark{width:48px;height:48px;display:grid;place-items:center;border-radius:15px;background:linear-gradient(145deg,#35e0b2,#168db8);color:#03251e;font-size:17px;font-weight:900;box-shadow:0 0 36px rgba(29,217,174,.22);animation:glow 3.6s ease-in-out infinite}.title{margin:23px 0 23px;font-size:26px;font-weight:750;letter-spacing:-.6px}.field{display:block;margin-top:16px;color:#afc1d5;font-size:11px;font-weight:750;letter-spacing:1.2px}.inputwrap{position:relative;margin-top:8px}.field input{display:block;width:100%;height:52px;padding:0 15px;border:1px solid #2a4058;border-radius:13px;outline:none;background:#081423;color:#f4f8ff;font:15px system-ui,sans-serif;transition:border-color .2s,box-shadow .2s,background .2s}.field input:focus{border-color:#2bd3a8;background:#0a1927;box-shadow:0 0 0 4px rgba(43,211,168,.12)}.field input::placeholder{color:#60758b}.reveal{position:absolute;right:9px;top:7px;height:38px;min-width:43px;border:0;border-radius:9px;background:#14263a;color:#a9bfd3;font-size:11px;font-weight:700;cursor:pointer}.submit{width:100%;height:52px;margin-top:24px;border:0;border-radius:13px;background:linear-gradient(100deg,#29d9a8,#159db7);color:#03251e;font-weight:850;font-size:13px;letter-spacing:1px;cursor:pointer;box-shadow:0 12px 32px rgba(22,185,155,.2);transition:transform .2s,filter .2s}.submit:hover{filter:brightness(1.07);transform:translateY(-1px)}.submit:disabled{opacity:.7;cursor:wait;transform:none}.message,.config{margin:0 0 16px;padding:11px 12px;border:1px solid #754c43;border-radius:11px;background:#38251f;color:#ffd4c5;font-size:12px;line-height:1.5}.version{position:relative;margin-top:15px;text-align:center;color:#647c96;font-size:10px;letter-spacing:1px}@keyframes enter{from{opacity:0;transform:translateY(20px) scale(.985)}to{opacity:1;transform:translateY(0) scale(1)}}@keyframes ambient{from{transform:translate3d(-1.5%,0,0) scale(.98)}to{transform:translate3d(1.5%,1%,0) scale(1.04)}}@keyframes glow{0%,100%{box-shadow:0 0 22px rgba(29,217,174,.16)}50%{box-shadow:0 0 42px rgba(29,217,174,.32)}}@media(prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}}
        .checkout-create-panel>summary{color:#34c7a2}.checkout-binding-box{grid-column:1/-1;border:1px solid var(--line);background:#0b1728;border-radius:13px;padding:12px}.checkout-binding-box>.checkgrid{margin:8px 0}.checkout-binding-box .checkout-page-assignment{max-height:190px;overflow:auto;padding:4px}.checkout-binding-box .checkitem{padding:9px}.checkout-binding-box small.muted{font-size:10px}.checkout-page-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;align-items:start}.checkout-page-grid .checkout-page-card{margin:0}.checkout-page-card{transition:border-color .15s,transform .15s}.checkout-page-card:hover{border-color:#385274}.checkout-page-card[hidden]{display:none!important}
</style></head><body><div class="ambient"></div><div class="grid"></div><form class="login" method="post" autocomplete="on"><div class="mark" aria-hidden="true">PG</div><h1 class="title">Admin Login</h1><?php if($flash!==''):?><div class="message" role="alert"><?=h($flash)?></div><?php endif;?><?php if(pb_admin_username()==='' || pb_admin_password()===''):?><div class="config" role="alert">Admin credentials are not configured.</div><?php endif;?><input type="hidden" name="action" value="login"><input type="hidden" name="csrf" value="<?=h((string)($_SESSION['csrf']??''))?>"><label class="field" for="admin-username">USERNAME<input id="admin-username" type="text" name="username" placeholder="Enter username" required autocomplete="username" autocapitalize="none" spellcheck="false"></label><label class="field" for="admin-password">PASSWORD<div class="inputwrap"><input id="admin-password" type="password" name="password" placeholder="Enter password" required autocomplete="current-password"><button class="reveal" type="button" id="password-toggle" aria-label="Show password">SHOW</button></div></label><button class="submit" type="submit" id="login-submit">SIGN IN</button><div class="version">v<?=h(APP_BACKEND_VERSION)?></div></form><script>const p=document.getElementById('admin-password');const t=document.getElementById('password-toggle');t.addEventListener('click',()=>{const show=p.type==='password';p.type=show?'text':'password';t.textContent=show?'HIDE':'SHOW';t.setAttribute('aria-label',show?'Hide password':'Show password')});document.querySelector('.login').addEventListener('submit',()=>{const b=document.getElementById('login-submit');b.disabled=true;b.textContent='SIGNING IN…'});</script></body></html><?php
        return;
    }

    if (config_ready()) maybe_run_data_cleanup();
    $month = (string)($_GET['month'] ?? date('Y-m')); [$month, $monthStart, $monthEnd] = month_range($month);
    $period = (string)($_GET['period'] ?? 'month');
    if (!in_array($period, ['7d','day','range','month','year'], true)) $period = 'month';
    $reportYear = max(2020, min((int)date('Y') + 1, (int)($_GET['year'] ?? date('Y'))));
    $reportDate = (string)($_GET['date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $reportDate) || !strtotime($reportDate)) $reportDate = date('Y-m-d');
    $rangeFrom = (string)($_GET['from'] ?? date('Y-m-01'));
    $rangeTo = (string)($_GET['to'] ?? date('Y-m-d'));
    foreach (['rangeFrom','rangeTo'] as $rangeVar) { if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $$rangeVar) || !strtotime($$rangeVar)) $$rangeVar = date('Y-m-d'); }
    if ($period === '7d') {
        $periodEnd = strtotime(date('Y-m-d 23:59:59'));
        $periodStart = strtotime('-6 days', strtotime(date('Y-m-d 00:00:00')));
        $periodLabel = date('d M', $periodStart) . ' – ' . date('d M Y', $periodEnd);
    } elseif ($period === 'day') {
        $periodStart = strtotime($reportDate . ' 00:00:00'); $periodEnd = strtotime($reportDate . ' 23:59:59');
        $periodLabel = date('d M Y', $periodStart);
    } elseif ($period === 'range') {
        $fromTs = strtotime($rangeFrom . ' 00:00:00'); $toTs = strtotime($rangeTo . ' 23:59:59');
        if ($fromTs > $toTs) { [$rangeFrom,$rangeTo] = [$rangeTo,$rangeFrom]; $fromTs = strtotime($rangeFrom . ' 00:00:00'); $toTs = strtotime($rangeTo . ' 23:59:59'); }
        if (($toTs - $fromTs) > 92 * 86400) { $toTs = $fromTs + 92 * 86400 - 1; $rangeTo = date('Y-m-d', $toTs); }
        $periodStart = $fromTs; $periodEnd = $toTs; $periodLabel = $rangeFrom . ' – ' . $rangeTo;
    } elseif ($period === 'year') {
        $periodStart = strtotime(sprintf('%04d-01-01 00:00:00', $reportYear));
        $periodEnd = strtotime(sprintf('%04d-12-31 23:59:59', $reportYear));
        $periodLabel = (string)$reportYear;
    } else {
        $periodStart = $monthStart; $periodEnd = $monthEnd; $periodLabel = $month;
    }
    $tab = (string)($_GET['tab'] ?? 'overview');
    $allowedTabs = ['overview','transactions','unverified','duplicates','sms','api','endpoints','monitor','sim','devices','logs','data','updates','payments','pages','geteway','settings','preview'];
    if (!in_array($tab, $allowedTabs, true)) $tab = 'overview';
    $appKeys = $verifyKeys = $devices = $transactions = $smsRows = $duplicateRows = $apiMetrics = $reportTotals = $firebaseDataView = $simRegistry = $systemLogs = [];
    $publishedRelease = []; $publishedReleases = []; $hostedCheckout = pb_checkout_defaults(); $checkoutSessions = []; $checkoutWebhooks = []; $checkoutProfiles = []; $getewayPayments = []; $getewayRefunds = []; $getewayQueryError = ''; 
    $dataNode = strtolower((string)($_GET['node'] ?? 'verification'));
    if (!in_array($dataNode, ['verification','devices','app_keys','api_keys','monthly_report','api_daily','hosted_checkout','checkout_profiles','geteway_payments','geteway_refunds','checkout_sessions','checkout_webhooks','merchant_orders','merchant_payment_history','system_logs','txn_audit'], true)) $dataNode = 'verification';
    $verification = ['verify_number' => false, 'verify_amount' => true, 'verify_txn_id' => true, 'verify_method' => true, 'wait_seconds' => 10, 'poll_interval_ms' => 250, 'default_rate_limit_per_min' => 6000];
    $loadError = '';
    if (config_ready()) {
        try {
            $needAppKeys = in_array($tab, ['overview','api','monitor'], true);
            $needVerifyKeys = in_array($tab, ['overview','api','monitor','pages'], true);
            $needDevices = in_array($tab, ['overview','devices','monitor'], true);
            $needTransactions = in_array($tab, ['overview','transactions','unverified'], true) || (isset($_GET['export']) && $_GET['export'] === 'transactions');
            $needSim = in_array($tab, ['overview','sim','transactions','unverified'], true);
            $needMetrics = in_array($tab, ['overview','api','monitor'], true);
            $needReports = in_array($tab, ['overview','sim'], true);
            if ($needAppKeys) $appKeys = fb_get('settings/app_upload_keys');
            if ($needVerifyKeys) $verifyKeys = fb_get('settings/verification_api_keys');
            if (in_array($tab, ['pages','api','geteway','preview'], true)) {
                $checkoutProfiles = fb_get('checkout_profiles');
                if (!is_array($checkoutProfiles)) $checkoutProfiles = [];
                uasort($checkoutProfiles, static function ($a, $b) { return (int)($b['updated_at'] ?? $b['created_at'] ?? 0) <=> (int)($a['updated_at'] ?? $a['created_at'] ?? 0); });
            }
            if ($needDevices) $devices = fb_get('devices');
            if (in_array($tab, ['settings','api'], true)) $verification = array_merge($verification, fb_get('settings/verification'));
            if (in_array($tab, ['payments','pages'], true)) {
                $hostedCheckout = pb_checkout_settings();
                $checkoutSessions = fb_query('checkout_sessions', ['orderBy' => '"created_at"', 'limitToLast' => '100']);
                $checkoutWebhooks = fb_query('checkout_webhooks', ['orderBy' => '"created_at"', 'limitToLast' => '200']);
                uasort($checkoutWebhooks, function ($a, $b) { return (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0); });
                uasort($checkoutSessions, function ($a, $b) { return (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0); });
            }
            if ($tab === 'geteway') {
                try {
                    $getewayPayments = fb_query('geteway_payments', ['orderBy' => '"created_at"', 'limitToLast' => '100']);
                    $getewayRefunds = fb_query('geteway_refunds', ['orderBy' => '"created_at"', 'limitToLast' => '100']);
                    uasort($getewayPayments, function ($a, $b) { return (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0); });
                    uasort($getewayRefunds, function ($a, $b) { return (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0); });
                } catch (Throwable $getewayQueryException) {
                    $getewayQueryError = $getewayQueryException->getMessage();
                    pb_admin_log('error', 'geteway_admin_query_failed', $getewayQueryError);
                }
            }
            if ($needTransactions) $transactions = range_transactions($periodStart, $periodEnd, $tab === 'overview' ? 100 : 20000);
            if ($tab === 'sms') $smsRows = fb_query('sms_messages', ['orderBy' => '"created_at"', 'startAt' => (string)$periodStart, 'endAt' => (string)$periodEnd, 'limitToLast' => '2000']);
            if ($tab === 'duplicates') $duplicateRows = fb_query('duplicate_events', ['orderBy' => '"created_at"', 'startAt' => (string)$periodStart, 'endAt' => (string)$periodEnd, 'limitToLast' => '2000']);
            if ($needMetrics) $apiMetrics = period_api_metrics($periodStart, $periodEnd);
            if ($needReports) $reportTotals = period_shards('reports/monthly', 'reports/daily', $period, $month, $reportYear, $periodStart, $periodEnd);
            if ($needSim) $simRegistry = fb_get('reports/sim_registry');
            if ($tab === 'data') {
                $dataPaths = ['verification'=>'settings/verification','devices'=>'devices','app_keys'=>'settings/app_upload_keys','api_keys'=>'settings/verification_api_keys','monthly_report'=>'reports/monthly/' . $month . '/shards','api_daily'=>'metrics/api_daily','hosted_checkout'=>'settings/hosted_checkout','checkout_profiles'=>'checkout_profiles','geteway_payments'=>'geteway_payments','geteway_refunds'=>'geteway_refunds','checkout_sessions'=>'checkout_sessions','checkout_webhooks'=>'checkout_webhooks','merchant_orders'=>'merchant_orders','merchant_payment_history'=>'merchant_payment_history','system_logs'=>'system_logs'];
                $firebaseDataView = fb_get($dataPaths[$dataNode]);
            }
            if ($tab === 'logs') { $systemLogs = fb_query('system_logs', ['orderBy' => '"created_at"', 'limitToLast' => '200']); uasort($systemLogs, function ($a, $b) { return (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0); }); }
            if ($tab === 'updates') { $publishedRelease = fb_get('app_release/current'); $publishedReleases = fb_get('app_release/releases'); }
            uasort($transactions, function ($a, $b) { return (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0); });
            uasort($smsRows, function ($a, $b) { return (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0); });
            uasort($duplicateRows, function ($a, $b) { return (int)($b['stored_at'] ?? $b['created_at'] ?? 0) <=> (int)($a['stored_at'] ?? $a['created_at'] ?? 0); });
        } catch (Throwable $e) { $loadError = $e->getMessage(); pb_admin_log('error', 'admin_data_query', $e->getMessage()); }
    } else $loadError = 'Set Firebase URL, Service Account JSON, PB_KEY_PEPPER, ADMIN_USERNAME and ADMIN_PASSWORD in hosting environment.';

    if ($tab === 'preview') {
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        $previewId = strtolower(trim((string)($_GET['page_id'] ?? '')));
        if (!config_ready() || !preg_match('/^[a-z0-9_-]{8,48}$/', $previewId) || !isset($checkoutProfiles[$previewId]) || !is_array($checkoutProfiles[$previewId])) {
            http_response_code(404);
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="bn"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Preview unavailable</title><body style="font:16px system-ui;padding:32px;background:#f5f6fb;color:#182033"><h2>লাইভ প্রিভিউ পাওয়া যায়নি</h2><p>Checkout Page নির্বাচন করুন অথবা Firebase configuration পরীক্ষা করুন।</p><a href="/admin?tab=pages">Admin Checkout Pages-এ ফিরুন</a></body></html>';
            return;
        }
        try {
            $previewProfile = $checkoutProfiles[$previewId];
            $previewSettings = pb_checkout_settings($previewId);
            $previewSettings['profile_slug'] = (string)($previewProfile['slug'] ?? '');
            $previewSettings['brand_name'] = trim((string)($previewSettings['brand_name'] ?? '')) ?: (string)($previewProfile['name'] ?? 'Payment Gateway');
            $previewOptions = pb_checkout_clean_options($previewSettings);
            $previewToken = bin2hex(random_bytes(32));
            $previewRecord = [
                'status' => 'open', 'amount' => 0.0, 'currency' => 'BDT',
                'order_id' => '', 'invoice_id' => '',
                'external_user_id' => '', 'customer_name' => '',
                'description' => '',
                'page_snapshot' => $previewSettings, 'available_options' => $previewOptions,
                'expires_at' => 0, 'return_url' => '', 'cancel_url' => '',
                'checkout_profile_slug' => (string)($previewProfile['slug'] ?? ''),
                'session_hash_hint' => ''
            ];
            pb_checkout_page($previewToken, $previewRecord);
            return;
        } catch (Throwable $previewError) {
            pb_admin_log('error', 'admin_checkout_preview_failed', get_class($previewError) . ': ' . $previewError->getMessage());
            http_response_code(500);
            echo 'Checkout preview could not be rendered. Check the Admin error log.';
            return;
        }
    }

    if (isset($_GET['export']) && $_GET['export'] === 'transactions') {
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="payment-transactions-' . $period . '-' . $periodLabel . '.csv"');
        $out = fopen('php://output', 'w'); fputcsv($out, ['amount','sender','sender_role','txn_id','method','sim_slot','sim_number','sim_carrier','transaction_type','direction','status','verify_attempt_count','transaction_at','received_at']);
        foreach ($transactions as $tx) if (is_array($tx)) fputcsv($out, [$tx['amount'] ?? 0, $tx['sender'] ?? '', $tx['counterparty_role'] ?? '', $tx['txn_id'] ?? '', $tx['method'] ?? '', $tx['sim_slot'] ?? '', $tx['sim_number'] ?? '', $tx['sim_carrier'] ?? '', $tx['transaction_type'] ?? '', $tx['direction'] ?? '', $tx['status'] ?? '', $tx['verify_attempt_count'] ?? 0, $tx['transaction_at'] ?? '', $tx['received_at'] ?? '']);
        fclose($out); exit;
    }

    $incoming = (float)($reportTotals['incoming_amount'] ?? 0); $outgoing = (float)($reportTotals['outgoing_amount'] ?? 0);
    $incomingCount = (int)($reportTotals['incoming_count'] ?? 0); $outgoingCount = (int)($reportTotals['outgoing_count'] ?? 0);
    $paymentCount = (int)($reportTotals['payment_count'] ?? count($transactions));
    $smsCount = (int)($reportTotals['sms_count'] ?? 0);
    if ($smsCount === 0 && count($smsRows) > 0) $smsCount = count($smsRows);
    $duplicateTxnCount = (int)($reportTotals['duplicate_txn_count'] ?? 0);
    if (in_array($tab, ['transactions','unverified'], true) && count($transactions) > 0 && count($transactions) < 20000) {
        $incoming = 0.0; $outgoing = 0.0; $incomingCount = 0; $outgoingCount = 0; $paymentCount = count($transactions);
        foreach ($transactions as $tx) if (is_array($tx)) {
            $direction = strtolower((string)($tx['direction'] ?? ''));
            if ($direction === 'credit') { $incoming += (float)($tx['amount'] ?? 0); $incomingCount++; }
            if ($direction === 'debit') { $outgoing += (float)($tx['amount'] ?? 0); $outgoingCount++; }
        }
    }
    $simSummary = [];
    $simAggregates = [];
    foreach ($reportTotals as $aggregateField => $aggregateValue) {
        if (preg_match('/^sim_([a-f0-9]{24})_(payment_count|incoming_count|outgoing_count|incoming_amount|outgoing_amount)$/', (string)$aggregateField, $match)) {
            $simAggregates[$match[1]][$match[2]] = (float)$aggregateValue;
        }
    }
    foreach ($simRegistry as $registeredKey => $meta) {
        if (!is_array($meta)) continue;
        $prefix = substr((string)($meta['sim_key'] ?? $registeredKey), 0, 24);
        if ($prefix === '' || !isset($simAggregates[$prefix])) continue;
        $aggregate = $simAggregates[$prefix];
        $simSummary[(string)$registeredKey] = [
            'label' => trim((string)($meta['label'] ?? '')) ?: 'SIM ' . (string)($meta['slot'] ?? 'unknown'),
            'number' => (string)($meta['number'] ?? ''), 'carrier' => (string)($meta['carrier'] ?? ''),
            'slot' => (string)($meta['slot'] ?? ''),
            'count' => (int)($aggregate['payment_count'] ?? 0),
            'incoming' => (float)($aggregate['incoming_amount'] ?? 0),
            'outgoing' => (float)($aggregate['outgoing_amount'] ?? 0),
            'incoming_count' => (int)($aggregate['incoming_count'] ?? 0),
            'outgoing_count' => (int)($aggregate['outgoing_count'] ?? 0),
            'aggregate' => true
        ];
        unset($simAggregates[$prefix]);
    }
    foreach ($simAggregates as $prefix => $aggregate) {
        $simKey = 'aggregate-' . $prefix;
        $simSummary[$simKey] = [
            'label' => 'SIM aggregate ' . $prefix, 'number' => '', 'carrier' => '', 'slot' => '',
            'count' => (int)($aggregate['payment_count'] ?? 0),
            'incoming' => (float)($aggregate['incoming_amount'] ?? 0),
            'outgoing' => (float)($aggregate['outgoing_amount'] ?? 0),
            'incoming_count' => (int)($aggregate['incoming_count'] ?? 0),
            'outgoing_count' => (int)($aggregate['outgoing_count'] ?? 0),
            'aggregate' => true
        ];
    }
    foreach ($transactions as $tx) if (is_array($tx)) {
        $simKey = (string)($tx['sim_key'] ?? '');
        if ($simKey === '') $simKey = 'legacy-unknown';
        $prefix = preg_match('/^[a-f0-9]{64}$/i', $simKey) ? substr($simKey, 0, 24) : '';
        if ($prefix !== '' && isset($simAggregates[$prefix])) continue;
        if ($prefix !== '' && isset($simSummary[$simKey]) && !empty($simSummary[$simKey]['aggregate'])) continue;
        if (!isset($simSummary[$simKey])) {
            $label = trim((string)($tx['sim_label'] ?? ''));
            $number = trim((string)($tx['sim_number'] ?? ''));
            $carrier = trim((string)($tx['sim_carrier'] ?? ''));
            $slot = trim((string)($tx['sim_slot'] ?? ''));
            if ($label === '') $label = $number !== '' ? $number : ($carrier !== '' ? $carrier : ($slot !== '' && $slot !== 'unknown' ? 'SIM ' . $slot : 'Legacy / unknown SIM'));
            $simSummary[$simKey] = ['label'=>$label, 'number'=>$number, 'carrier'=>$carrier, 'slot'=>$slot, 'count'=>0, 'incoming'=>0.0, 'outgoing'=>0.0, 'incoming_count'=>0, 'outgoing_count'=>0, 'aggregate'=>false];
        }
        $simSummary[$simKey]['count']++;
        $direction = strtolower((string)($tx['direction'] ?? ''));
        if ($direction === 'credit') { $simSummary[$simKey]['incoming'] += (float)($tx['amount'] ?? 0); $simSummary[$simKey]['incoming_count']++; }
        if ($direction === 'debit') { $simSummary[$simKey]['outgoing'] += (float)($tx['amount'] ?? 0); $simSummary[$simKey]['outgoing_count']++; }
    }
    uasort($simSummary, function($a,$b) { return ((float)$b['incoming'] + (float)$b['outgoing']) <=> ((float)$a['incoming'] + (float)$a['outgoing']); });
    $rangeTruncated = count($transactions) >= 20000;
    $smsTotal = count($smsRows); $duplicateTotal = count($duplicateRows);
    $detailPageSize = 100;
    $smsPageCount = max(1, (int)ceil($smsTotal / $detailPageSize));
    $smsPage = max(1, min($smsPageCount, (int)($_GET['sms_page'] ?? 1)));
    $duplicatePageCount = max(1, (int)ceil($duplicateTotal / $detailPageSize));
    $duplicatePage = max(1, min($duplicatePageCount, (int)($_GET['duplicate_page'] ?? 1)));
    $smsRows = array_slice($smsRows, ($smsPage - 1) * $detailPageSize, $detailPageSize, true);
    $duplicateRows = array_slice($duplicateRows, ($duplicatePage - 1) * $detailPageSize, $detailPageSize, true);
    $smsPageBase = $_GET; unset($smsPageBase['sms_page']); $smsPageBase['tab'] = 'sms';
    $duplicatePageBase = $_GET; unset($duplicatePageBase['duplicate_page']); $duplicatePageBase['tab'] = 'duplicates';
    $unverified = [];
    foreach ($transactions as $key => $tx) if (is_array($tx) && strtolower((string)($tx['status'] ?? 'unused')) === 'unused' && (int)($tx['verify_attempt_count'] ?? 0) === 0) $unverified[$key] = $tx;
    $verifiedCount = 0; $allTxnIds = [];
    $usedCount = (int)($reportTotals['used_count'] ?? 0);
    if (count($transactions) < 20000 || !array_key_exists('used_count', $reportTotals)) $usedCount = 0;
    foreach ($transactions as $tx) if (is_array($tx)) {
        if ((count($transactions) < 20000 || !array_key_exists('used_count', $reportTotals))
            && in_array(strtolower((string)($tx['status'] ?? '')), ['used','success','verified'], true)) $usedCount++;
        $id = strtoupper((string)($tx['txn_id'] ?? '')); if ($id !== '') $allTxnIds[$id] = true;
        if ((int)($tx['verify_attempt_count'] ?? 0) > 0) $verifiedCount++;
    }
    $apiCompletedRequests = (int)($apiMetrics['requests'] ?? 0);
    $apiSuccess = (int)($apiMetrics['result_success'] ?? 0);
    $apiNotFound = (int)($apiMetrics['result_not_found'] ?? 0);
    $liveVerifyRequests = current_verify_inflight();
    $livePendingByKey = [];
    foreach ($liveVerifyRequests as $activeRequest) {
        $activeHash = strtolower((string)($activeRequest['key_hash'] ?? ''));
        if (preg_match('/^[a-f0-9]{64}$/', $activeHash)) $livePendingByKey[$activeHash] = (int)($livePendingByKey[$activeHash] ?? 0) + 1;
    }
    $apiPending = count($liveVerifyRequests);
    $apiRequests = $apiCompletedRequests + $apiPending;
    $apiFailure = max(0, $apiCompletedRequests - $apiSuccess - $apiNotFound);
    $search = u_lower(trim((string)($_GET['q'] ?? ''))); $methodFilter = strtolower(trim((string)($_GET['method'] ?? ''))); $statusFilter = strtolower(trim((string)($_GET['status'] ?? ''))); $typeFilter = strtolower(trim((string)($_GET['type'] ?? ''))); $directionFilter = strtolower(trim((string)($_GET['direction'] ?? ''))); $simFilter = strtolower(trim((string)($_GET['sim'] ?? '')));
    $numberFilter = normalize_number((string)($_GET['number'] ?? ''));
    $txnFilter = strtoupper(trim((string)($_GET['txn_id'] ?? '')));
    $amountFilterRaw = trim((string)($_GET['amount'] ?? ''));
    $amountFilter = $amountFilterRaw !== '' && is_numeric($amountFilterRaw) ? (float)$amountFilterRaw : null;
    $dateFromFilter = (string)($_GET['date_from'] ?? ''); $dateToFilter = (string)($_GET['date_to'] ?? '');
    $dateFromTs = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFromFilter) ? strtotime($dateFromFilter . ' 00:00:00') : null;
    $dateToTs = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateToFilter) ? strtotime($dateToFilter . ' 23:59:59') : null;
    $filtered = [];
    foreach (($tab === 'unverified' ? $unverified : $transactions) as $k => $tx) {
        if (!is_array($tx)) continue;
        if ($methodFilter !== '' && strtolower((string)($tx['method'] ?? '')) !== $methodFilter) continue;
        if ($statusFilter !== '' && strtolower((string)($tx['status'] ?? '')) !== $statusFilter) continue;
        if ($typeFilter !== '' && strtolower((string)($tx['transaction_type'] ?? '')) !== $typeFilter) continue;
        if ($directionFilter !== '' && strtolower((string)($tx['direction'] ?? '')) !== $directionFilter) continue;
        if ($simFilter !== '' && strtolower((string)($tx['sim_key'] ?? 'legacy-unknown')) !== $simFilter) continue;
        if ($txnFilter !== '' && strpos(strtoupper((string)($tx['txn_id'] ?? '')), $txnFilter) === false) continue;
        if ($numberFilter !== '' && strpos(normalize_number((string)($tx['sender'] ?? '') . ' ' . (string)($tx['sim_number'] ?? '')), $numberFilter) === false) continue;
        if ($amountFilter !== null && abs((float)($tx['amount'] ?? -999999) - $amountFilter) >= 0.005) continue;
        $created = (int)($tx['created_at'] ?? 0);
        if ($dateFromTs !== null && $created < $dateFromTs) continue;
        if ($dateToTs !== null && $created > $dateToTs) continue;
        $hay = u_lower(implode(' ', [(string)($tx['txn_id'] ?? ''),(string)($tx['sender'] ?? ''),(string)($tx['method'] ?? ''),(string)($tx['sim_number'] ?? ''),(string)($tx['sim_carrier'] ?? '')]));
        if ($search !== '' && strpos($hay, $search) === false) continue;
        $filtered[$k] = $tx;
    }
    $filteredTotal = count($filtered);
    $filteredPageSize = 100;
    $filteredPageCount = max(1, (int)ceil($filteredTotal / $filteredPageSize));
    $filteredPage = max(1, min($filteredPageCount, (int)($_GET['page'] ?? 1)));
    $filtered = array_slice($filtered, ($filteredPage - 1) * $filteredPageSize, $filteredPageSize, true);
    $filteredPageBase = $_GET; unset($filteredPageBase['page'], $filteredPageBase['export']); $filteredPageBase['tab'] = $tab;
    $simSearchRaw = trim((string)($_GET['simq'] ?? ''));
    $simSearchDigits = normalize_number($simSearchRaw);
    if ($simSearchRaw !== '') {
        $simSummary = array_filter($simSummary, function($sim) use ($simSearchRaw,$simSearchDigits) {
            $number = normalize_number((string)($sim['number'] ?? ''));
            $hay = u_lower(implode(' ', [(string)($sim['label'] ?? ''),(string)($sim['carrier'] ?? ''),(string)($sim['slot'] ?? '')]));
            return ($simSearchDigits !== '' && $number !== '' && strpos($number, $simSearchDigits) !== false) || strpos($hay, u_lower($simSearchRaw)) !== false;
        });
    }
    $simSearchNumberFound = false;
    foreach ($simSummary as $simItem) if ($simSearchRaw !== '' && $simSearchDigits !== '' && strpos(normalize_number((string)($simItem['number'] ?? '')), $simSearchDigits) !== false) $simSearchNumberFound = true;
    $apiKeyStats = [];
    foreach ($verifyKeys as $keyHash=>$keyRecord) if (is_array($keyRecord)) {
        $prefix = 'key_' . substr((string)$keyHash,0,24) . '_';
        $completedForKey = (int)($apiMetrics[$prefix . 'requests'] ?? 0);
        $success = (int)($apiMetrics[$prefix . 'result_success'] ?? 0);
        $notFound = (int)($apiMetrics[$prefix . 'result_not_found'] ?? 0);
        $pending = (int)($livePendingByKey[strtolower((string)$keyHash)] ?? 0);
        $requests = $completedForKey + $pending;
        if ($requests === 0 && !isset($apiMetrics[$prefix . 'result_success'])) continue;
        $failure = max(0, $completedForKey - $success - $notFound);
        $apiKeyStats[$keyHash] = ['label'=>(string)($keyRecord['label'] ?? $keyRecord['key_hint'] ?? 'API key'), 'hint'=>(string)($keyRecord['key_hint'] ?? ''), 'requests'=>$requests, 'success'=>$success, 'pending'=>$pending, 'not_found'=>$notFound, 'failure'=>$failure, 'rate'=>$requests>0?round(100*$success/$requests,1):0.0, 'failure_rate'=>$requests>0?round(100*max(0,$completedForKey-$success)/$requests,1):0.0];
    }
    $apiSuccessRate = $apiRequests > 0 ? round(100*$apiSuccess/$apiRequests,1) : 0.0;
    $apiFailureRate = $apiRequests > 0 ? round(100*max(0, $apiCompletedRequests - $apiSuccess)/$apiRequests,1) : 0.0;
    $csrf = (string)$_SESSION['csrf'];
    $tabs = ['overview'=>'Overview','sim'=>'SIM Analytics','transactions'=>'Advanced Search','unverified'=>'Not API-checked','monitor'=>'Live API Monitor','sms'=>'Payment SMS','api'=>'API & Keys','endpoints'=>'API Endpoints','pages'=>'Payment Links','payments'=>'Legacy Settings','geteway'=>'Geteway API','devices'=>'Device Monitor','logs'=>'Error Logs','duplicates'=>'Duplicates','data'=>'Firebase Data','updates'=>'App Updates','settings'=>'Settings'];
    $publicBaseUrl = pb_checkout_public_base_url();
    $paymentUrlReady = $publicBaseUrl !== '';
    $badge = function ($value, $good = true) { return '<span class="badge ' . ($good ? 'good' : 'bad') . '">' . h((string)$value) . '</span>'; };
    $devicesNeedAttention = 0; $pendingQueueTotal = 0;
    foreach ($devices as $deviceSummary) {
        if (!is_array($deviceSummary)) continue;
        $pendingQueueTotal += max(0, (int)($deviceSummary['pending_queue_count'] ?? 0));
        if (!empty($deviceSummary['blocked']) || empty($deviceSummary['active'])
            || empty($deviceSummary['permission_sms']) || empty($deviceSummary['permission_notifications'])
            || empty($deviceSummary['permission_battery_exempt']) || !empty($deviceSummary['background_restricted'])
            || empty($deviceSummary['network_connected'])) $devicesNeedAttention++;
    }
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#080f1c"><title>Payment Bridge · Gateway</title><style>
    :root{color-scheme:dark;--bg:#070d18;--side:#0b1423;--panel:#101d30;--panel2:#14243a;--line:#263a55;--text:#edf5ff;--muted:#91a4bf;--mint:#2bd5a1;--blue:#5792ff;--amber:#f1bd62;--red:#fa7180;--shadow:0 18px 46px #0005}*{box-sizing:border-box}body{margin:0;background:radial-gradient(circle at 80% -10%,#183153 0,transparent 35%),var(--bg);color:var(--text);font:14px Inter,system-ui,Arial}.shell{display:grid;grid-template-columns:238px minmax(0,1fr);min-height:100vh}.side{background:#091321;border-right:1px solid var(--line);padding:23px 14px;position:sticky;top:0;height:100vh}.brand{display:flex;align-items:center;gap:11px;padding:4px 9px 25px}.logo{width:39px;height:39px;border-radius:13px;background:linear-gradient(135deg,#27d5a0,#168fbd);display:grid;place-items:center;color:#03251b;font-weight:1000;font-size:17px}.brand strong{display:block;font-size:15px;letter-spacing:.5px}.brand small{color:var(--muted);font-size:10px;letter-spacing:1.6px}.nav a{display:flex;gap:11px;align-items:center;padding:12px 13px;color:#a9bad0;text-decoration:none;border-radius:11px;margin:4px 0;font-weight:650}.nav a.active,.nav a:hover{background:#142840;color:#eaf5ff}.nav .ico{width:20px;text-align:center;color:var(--mint)}.sidebottom{position:absolute;bottom:20px;left:14px;right:14px;color:var(--muted);font-size:11px;border-top:1px solid var(--line);padding:15px 8px}.main{min-width:0;padding:24px clamp(14px,3vw,38px) 60px;max-width:1600px;width:100%;margin:auto}.top{display:flex;justify-content:space-between;gap:14px;align-items:center;margin-bottom:22px}.eyebrow{color:var(--mint);font-size:10px;letter-spacing:2px;font-weight:800}.top h1{font-size:26px;margin:4px 0}.sub{color:var(--muted);font-size:12px}.topright{display:flex;align-items:center;gap:9px;flex-wrap:wrap}.badge{display:inline-flex;align-items:center;padding:5px 9px;border-radius:30px;font-size:10px;font-weight:850;letter-spacing:.5px;background:#203047;color:#c6d7ec}.badge.good{background:#103b32;color:#6ce7c1}.badge.bad{background:#48242d;color:#ffadb6}.badge.warn{background:#45351e;color:#ffd78c}.panel{background:linear-gradient(180deg,#122139,#0e1a2c);border:1px solid var(--line);border-radius:17px;box-shadow:var(--shadow);padding:18px;margin-bottom:16px}.panelhead{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:15px}.panel h2{font-size:15px;margin:0}.panel p{color:var(--muted);font-size:12px;line-height:1.6}.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:16px}.stat{background:linear-gradient(145deg,#142640,#0e1b2d);border:1px solid var(--line);padding:17px;border-radius:15px;min-width:0}.stat .label{color:var(--muted);font-size:11px}.stat .value{font-weight:850;font-size:clamp(18px,2.1vw,25px);margin:8px 0 4px;overflow-wrap:anywhere}.stat .hint{font-size:10px;color:var(--muted)}.mint{color:var(--mint)}.blue{color:#88b5ff}.amber{color:var(--amber)}.red{color:var(--red)}.row{display:flex;align-items:center;gap:9px;flex-wrap:wrap}.row form{margin:0}.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px}.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}label{display:block;color:#a9bad0;font-size:11px;margin:9px 0 5px}input,select,button,.btn{font:inherit;border:1px solid #304663;border-radius:10px;padding:10px 11px;background:#0a1627;color:var(--text);width:100%;min-width:0}input[type=checkbox]{width:auto;accent-color:var(--mint);margin-right:7px}button,.btn{background:linear-gradient(135deg,#25c99a,#159b88);color:#03251d;border:0;font-weight:850;cursor:pointer;text-decoration:none;text-align:center;display:inline-block}button.secondary,.btn.secondary{background:#263b57;color:#e6f1ff}button.danger{background:#7c2f3d;color:#fff}button.small{width:auto;padding:7px 10px;font-size:11px}.tablewrap{overflow:auto;border:1px solid var(--line);border-radius:12px}table{width:100%;border-collapse:collapse;min-width:720px;font-size:12px}th,td{text-align:left;padding:11px 12px;border-bottom:1px solid #24364e;white-space:nowrap}.message-cell{white-space:normal;min-width:260px;max-width:460px;overflow-wrap:anywhere;word-break:break-word;line-height:1.5}.message-cell summary{cursor:pointer;white-space:normal;overflow-wrap:anywhere;max-width:430px}.full-message{white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word;max-width:460px;padding:9px;margin-top:7px;border:1px solid var(--line);border-radius:8px;background:#081526}.wrap-cell{white-space:normal;overflow-wrap:anywhere;word-break:break-word;max-width:220px}.sub{overflow-wrap:anywhere}th{background:#14243a;color:#9db1ca;font-size:10px;text-transform:uppercase;letter-spacing:.7px}tr:last-child td{border-bottom:0}.muted{color:var(--muted)}.keybox{font:800 14px ui-monospace,monospace;overflow-wrap:anywhere;word-break:break-word;background:#071321;border:1px dashed #318f79;padding:13px;border-radius:10px;margin:10px 0}.notice{overflow-wrap:anywhere;word-break:break-word;border:1px solid #267d68;background:#0d302b;color:#b8ffe9;padding:13px;border-radius:12px;margin-bottom:15px}.warning{border-color:#735629;background:#332817;color:#ffe2a9}.sectionnote{font-size:11px;color:var(--muted);line-height:1.6}.barrow{display:grid;grid-template-columns:78px 1fr 90px;gap:10px;align-items:center;margin:10px 0;font-size:11px;color:var(--muted)}.bar{height:8px;background:#1b2b42;border-radius:10px;overflow:hidden}.bar i{height:100%;display:block;background:linear-gradient(90deg,#21bd9a,#5f9dff);border-radius:10px}.filter{display:grid;grid-template-columns:2fr 1fr 1fr auto;gap:9px;align-items:end;margin-bottom:14px}.inlineform{display:flex;gap:7px;align-items:center;flex-wrap:wrap}.inlineform select{width:auto;min-width:110px}.inlineform button{width:auto}.checkgrid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.checkitem{padding:12px;border:1px solid var(--line);border-radius:11px;background:#0b1728}.checkitem label{margin:0;color:var(--text);font-size:12px}.topmobile{display:none}.empty{padding:27px;text-align:center;color:var(--muted)}@media(max-width:1000px){.stats{grid-template-columns:repeat(2,minmax(0,1fr))}.shell{grid-template-columns:205px minmax(0,1fr)}}@media(max-width:720px){.checkout-page-grid{grid-template-columns:1fr}.shell{display:block}.side{position:relative;width:auto;height:auto;padding:10px;border-right:0;border-bottom:1px solid var(--line)}.brand{padding:5px 8px 12px}.nav{display:flex;overflow:auto;gap:4px;padding-bottom:3px}.nav a{white-space:nowrap;margin:0;padding:10px;font-size:11px}.sidebottom{display:none}.main{padding-top:18px}.top{align-items:flex-start;flex-direction:column}.stats{gap:8px}.stat{padding:13px}.grid2,.grid3{grid-template-columns:1fr}.filter{grid-template-columns:1fr 1fr}.filter .wide{grid-column:1/-1}.checkgrid{grid-template-columns:1fr}}@media(max-width:390px){.stats{grid-template-columns:1fr 1fr}.stat .value{font-size:18px}}
    
.quicknav{display:none;max-width:520px;margin:0 0 16px}.quicknav select{width:100%;background:var(--panel2);border:1px solid var(--line);border-radius:12px;padding:12px;color:var(--text)}.top{position:sticky;top:0;z-index:30;padding:12px 0;background:rgba(7,13,24,.92);backdrop-filter:blur(16px);border-bottom:1px solid rgba(38,58,85,.55)}.topright form{margin:0}.topright{gap:8px}.panel{min-width:0}.checkout-page-card[hidden]{display:none!important}.panelhead{flex-wrap:wrap}.tablewrap{max-width:100%}.nav a{transition:background .18s ease,color .18s ease,transform .18s ease}.nav a:hover{transform:translateX(2px)}button,.btn{transition:filter .18s ease,transform .18s ease,box-shadow .18s ease}button:hover,.btn:hover{filter:brightness(1.08);box-shadow:0 8px 22px #0003}html.admin-desktop body{overflow-x:auto}html.admin-desktop .shell{min-width:1280px;grid-template-columns:238px minmax(1000px,1fr)}html.admin-desktop .side{position:sticky;top:0;height:100vh}html.admin-desktop .main{max-width:none;width:100%;margin:0}html.admin-desktop .quicknav{display:none}@media(max-width:720px){.nav{display:none}.quicknav{display:block}.side{padding:10px}.top{position:static;align-items:flex-start;flex-direction:column}.topright{width:100%;justify-content:flex-start}.main{padding:14px 12px 42px}.panel{padding:14px}.panelhead{align-items:flex-start}.filter{grid-template-columns:1fr 1fr}.filter .wide{grid-column:1/-1}html.admin-desktop .shell{display:grid;grid-template-columns:238px minmax(1000px,1fr)}html.admin-desktop .nav{display:block}html.admin-desktop .quicknav{display:none}html.admin-desktop .top{position:sticky;flex-direction:row;align-items:center}html.admin-desktop .topright{width:auto}}@media(prefers-reduced-motion:reduce){.nav a,button,.btn{transition:none!important}}
.checkout-create-panel>summary{color:#34c7a2}.checkout-binding-box{grid-column:1/-1;border:1px solid var(--line);background:#0b1728;border-radius:13px;padding:12px}.checkout-binding-box>.checkgrid{margin:8px 0}.checkout-binding-box .checkout-page-assignment{max-height:190px;overflow:auto;padding:4px}.checkout-binding-box .checkitem{padding:9px}.checkout-binding-box small.muted{font-size:10px}.checkout-page-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;align-items:start}.checkout-page-grid .checkout-page-card{margin:0}.checkout-page-card{transition:border-color .15s,transform .15s}.checkout-page-card:hover{border-color:#385274}.checkout-page-card[hidden]{display:none!important}
</style></head><body><div class="shell"><aside class="side"><div class="brand"><div class="logo">PB</div><div><strong>PAYMENT GATEWAY</strong></div></div><nav class="nav"><?php foreach ($tabs as $id=>$label): $icons=['overview'=>'◫','sim'=>'▤','transactions'=>'⌕','unverified'=>'◷','monitor'=>'⌁','duplicates'=>'≋','sms'=>'▣','api'=>'⌘','endpoints'=>'⌘','payments'=>'৳','pages'=>'▣','geteway'=>'৳','devices'=>'▦','logs'=>'⚠','data'=>'◈','updates'=>'⇧','settings'=>'⚙']; ?><a class="<?= $tab===$id?'active':'' ?>" href="/admin?tab=<?=h($id)?>&amp;month=<?=h($month)?>&amp;period=<?=h($period)?>&amp;year=<?=h((string)$reportYear)?>"><span class="ico"><?=$icons[$id]?></span><?=h($label)?></a><?php endforeach; ?></nav></aside><main class="main"><header class="top"><div><?php if($tab==='overview'): ?><div class="eyebrow">PAYMENT OPERATIONS / BD</div><?php endif; ?><h1><?=h($tabs[$tab])?></h1><div class="sub"><?php if(in_array($tab,['overview','sim','transactions','monitor'],true)): ?>Selected period: <?=h($periodLabel)?> · Asia/Dhaka<?php endif; ?><?php if($tab==='overview' && $publicBaseUrl!==''): ?> · Service URL: <?=h($publicBaseUrl)?><?php endif; ?></div></div><div class="topright"><span class="badge" id="backendBuildMarker">BACKEND v4.9.4</span><?=$badge($paymentUrlReady?'PUBLIC URL READY':'PUBLIC URL REQUIRED',$paymentUrlReady)?><button type="button" class="secondary small" id="layoutModeToggle" aria-pressed="false">Desktop view</button><?php if($tab==='overview'): ?><a class="btn secondary small" href="/api/health" target="_blank" rel="noopener">API HEALTH</a><?=$badge(config_ready() && $paymentUrlReady?'GATEWAY READY':(config_ready()?'PAYMENT URL CONFIG REQUIRED':'CONFIG REQUIRED'),config_ready() && $paymentUrlReady)?><?php endif; ?><form method="post"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><button class="secondary small">Sign out</button></form></div></header><div class="quicknav"><select aria-label="Admin section" onchange="if(this.value)location.href=this.value"><?php foreach($tabs as $navId=>$navLabel):?><option value="/admin?tab=<?=h($navId)?>" <?=$tab===$navId?'selected':''?>><?=h($navLabel)?></option><?php endforeach;?></select></div>
    <?php if ($tab !== 'overview'): ?><div class="row" style="margin:-8px 0 16px"><a class="btn secondary small" href="/admin?tab=overview&amp;period=<?=h($period)?>&amp;month=<?=h($month)?>&amp;year=<?=h((string)$reportYear)?>">← Overview</a><button type="button" class="secondary small" onclick="if(history.length>1){history.back();}else{location.href='/admin?tab=overview';}">Back</button></div><?php endif; ?>
    <?php if ($flash !== ''): ?><div class="notice"><?=h($flash)?></div><?php endif; ?>
    <?php if ($newAppKey !== ''): ?><div class="notice"><b>New App Upload Key — copy now</b><div class="keybox" id="freshappkey"><?=h($newAppKey)?></div><button class="small" onclick="copyTextValue(document.getElementById('freshappkey').innerText)">Copy key</button><p>One key may be entered on many phones. After this notice closes, use Copy key in the active key list whenever needed.</p></div><?php endif; ?>
    <?php if ($newVerifyKey !== ''): ?><div class="notice"><b>New Verification API Key — copy now</b><div class="keybox" id="freshverifykey"><?=h($newVerifyKey)?></div><button class="small" onclick="copyTextValue(document.getElementById('freshverifykey').innerText)">Copy key</button><p>Use this key only from your server-side integration. Never expose it in public JavaScript.</p></div><?php endif; ?>
    <?php if ($newMerchantKey !== ''): ?><div class="notice"><b>New Merchant API Key — copy both credentials now</b><label>Merchant API Key</label><div class="keybox" id="freshmerchantkey"><?=h($newMerchantKey)?></div><button class="small" onclick="copyTextValue(document.getElementById('freshmerchantkey').innerText)">Copy API Key</button><label>Webhook Signing Secret</label><div class="keybox" id="freshmerchantsecret"><?=h($newMerchantWebhookSecret)?></div><button class="small" onclick="copyTextValue(document.getElementById('freshmerchantsecret').innerText)">Copy Webhook Secret</button><p>Store both only on your merchant server. They are encrypted in Firebase; Admin → API & Keys can copy active credentials. Never put them in browser JavaScript.</p></div><?php endif; ?>
    <?php if ($loadError !== ''): ?><div class="notice warning"><?=h($loadError)?></div><?php endif; ?>
    <?php if (!$paymentUrlReady && in_array($tab, ['endpoints','pages','geteway'], true)): ?><div class="notice warning">Public customer Payment URL is not configured. Set <code>PB_PUBLIC_BASE_URL</code> to the public HTTPS Gateway domain (or set <code>ALTARE_URL</code>). Payment creation will remain disabled until this is valid.</div><?php endif; ?>
    <?php if(in_array($tab,['overview','sim','transactions','monitor'],true)): ?>
    <?php $exportParams = ['tab'=>'transactions','period'=>$period,'date'=>$reportDate,'from'=>$rangeFrom,'to'=>$rangeTo,'month'=>$month,'year'=>$reportYear,'export'=>'transactions']; ?>
    <form method="get" id="reportPeriodForm" class="row" style="margin:0 0 16px"><input type="hidden" name="tab" value="<?=h($tab)?>"><label style="margin:0">Report period</label><select name="period" id="reportPeriodSelect" style="max-width:145px"><option value="day" <?=$period==='day'?'selected':''?>>Single day</option><option value="7d" <?=$period==='7d'?'selected':''?>>Last 7 days</option><option value="range" <?=$period==='range'?'selected':''?>>Date range</option><option value="month" <?=$period==='month'?'selected':''?>>Month</option><option value="year" <?=$period==='year'?'selected':''?>>Year</option></select><?php if($period==='day'): ?><input type="date" name="date" value="<?=h($reportDate)?>" style="max-width:160px"><?php elseif($period==='range'): ?><input type="date" name="from" value="<?=h($rangeFrom)?>" style="max-width:160px"><input type="date" name="to" value="<?=h($rangeTo)?>" style="max-width:160px"><?php elseif($period==='month'): ?><input type="month" name="month" value="<?=h($month)?>" style="max-width:160px"><?php elseif($period==='year'): ?><input type="number" name="year" min="2020" max="<?=date('Y')+1?>" value="<?=h((string)$reportYear)?>" style="max-width:110px"><?php endif; ?><button class="small">Apply</button><?php if($tab==='transactions'): ?><a class="btn secondary small" href="/admin?<?=h(http_build_query($exportParams))?>">Export CSV</a><?php endif; ?></form>
    <?php endif; ?>
    <?php if ($tab === 'overview'): ?>
      <div class="stats"><div class="stat"><div class="label">MONEY RECEIVED · CREDIT</div><div class="value mint"><?=h(money($incoming))?></div><div class="hint"><?=number_format($incomingCount)?> incoming transactions</div></div><div class="stat"><div class="label">MONEY SENT · DEBIT</div><div class="value amber"><?=h(money($outgoing))?></div><div class="hint"><?=number_format($outgoingCount)?> outgoing transactions</div></div><div class="stat"><div class="label">PAYMENT TXN IDS</div><div class="value blue"><?=number_format($paymentCount)?></div><div class="hint">Unique Method + Txn ID records</div></div><div class="stat"><div class="label">RECENT NOT API-CHECKED</div><div class="value red"><?=number_format(count($unverified))?></div><div class="hint">Latest 100 payment records only · <a href="/admin?tab=unverified">View all</a></div></div><div class="stat"><div class="label">API VERIFY REQUESTS</div><div class="value"><?=number_format($apiRequests)?></div><div class="hint"><?=number_format($apiSuccess)?> successful · <a href="/admin?tab=monitor&amp;period=<?=h($period)?>&amp;month=<?=h($month)?>&amp;year=<?=h((string)$reportYear)?>">View all</a></div></div><div class="stat"><div class="label">USED / VERIFIED PAYMENTS</div><div class="value mint"><?=number_format($usedCount)?></div><div class="hint">Transactions marked used</div></div><div class="stat"><div class="label">PAYMENT SMS</div><div class="value"><?=number_format($smsCount)?></div><div class="hint">Payment notifications saved · <a href="/admin?tab=sms&amp;period=<?=h($period)?>&amp;month=<?=h($month)?>&amp;year=<?=h((string)$reportYear)?>">View all</a></div></div><div class="stat"><div class="label">DUPLICATE TXN</div><div class="value amber"><?=number_format($duplicateTxnCount)?></div><div class="hint">Repeated Method + Txn ID uploads · <a href="/admin?tab=duplicates&amp;period=<?=h($period)?>&amp;month=<?=h($month)?>&amp;year=<?=h((string)$reportYear)?>">View all</a></div></div><div class="stat"><div class="label">APP INSTANCES</div><div class="value"><?=number_format(count($devices))?></div><div class="hint">Installations seen by backend · <a href="/admin?tab=devices">View all</a></div></div><div class="stat"><div class="label">API KEYS</div><div class="value"><?=number_format(count(array_filter($verifyKeys, function($v){return is_array($v)&&!empty($v['active']);})))?></div><div class="hint">Active verification keys · <a href="/admin?tab=api">View all</a></div></div></div>
      <div class="grid2"><section class="panel"><div class="panelhead"><h2>Money flow</h2><div class="row"><span class="badge good"><?=h($periodLabel)?></span><a class="btn secondary small" href="/admin?tab=transactions&amp;period=<?=h($period)?>&amp;month=<?=h($month)?>&amp;year=<?=h((string)$reportYear)?>">View all</a></div></div><div class="barrow"><span>Received</span><div class="bar"><i style="width:<?=($incoming+$outgoing)>0?max(2,min(100,100*$incoming/($incoming+$outgoing))):0?>%"></i></div><b><?=h(money($incoming))?></b></div><div class="barrow"><span>Sent</span><div class="bar"><i style="width:<?=($incoming+$outgoing)>0?max(2,min(100,100*$outgoing/($incoming+$outgoing))):0?>%;background:linear-gradient(90deg,#e8ac50,#e46d75)"></i></div><b><?=h(money($outgoing))?></b></div><p>Incoming is counted from SMS parsed as <b>credit</b>; outgoing is counted from <b>debit</b>. Unknown direction is not included in money-flow totals.</p></section><section class="panel"><div class="panelhead"><h2>Payment follow-up</h2><span class="badge warn">Action needed</span></div><p><b class="red"><?=count($unverified)?></b> payments have arrived but no verification request has been matched to their Txn ID (including requests received before SMS sync).</p><p><b><?=number_format($apiPending)?></b> pending now · <b><?=number_format($apiNotFound)?></b> not found · <b><?=number_format($apiFailure)?></b> other failures · <b><?=number_format($apiMetrics['result_duplicate'] ?? 0)?></b> duplicate results.</p><a class="btn secondary" href="/admin?tab=unverified&amp;period=<?=h($period)?>&amp;month=<?=h($month)?>&amp;year=<?=h((string)$reportYear)?>">Review unchecked payments</a></section></div>
      <section class="panel"><div class="panelhead"><h2>SIM-wise money flow</h2><div class="row"><span class="badge"><?=count($simSummary)?> lines</span><a class="btn secondary small" href="/admin?tab=sim&amp;period=<?=h($period)?>&amp;month=<?=h($month)?>&amp;year=<?=h((string)$reportYear)?>">View all</a></div></div><p>Incoming এবং outgoing payment SMS যে SIM slot দিয়ে এসেছে, সেই SIM অনুযায়ী হিসাব। পুরোনো transaction-এ SIM data না থাকলে Legacy / unknown SIM দেখাবে. <?php if($rangeTruncated): ?><b>Note: transaction list is capped at 20,000 records. Current-version SIM totals use daily/monthly aggregates; older records without SIM aggregates are estimated from loaded rows.</b><?php endif;?></p><div class="tablewrap"><table><thead><tr><th>SIM / Carrier</th><th>Number</th><th>Payments</th><th>Received</th><th>Sent</th><th>Net</th></tr></thead><tbody><?php if(!$simSummary):?><tr><td colspan="6" class="empty">No SIM-tagged transactions in this period.</td></tr><?php else: $simShown=0; foreach($simSummary as $sim): if($simShown++>=5) break;?><tr><td class="wrap-cell"><?=h((string)$sim['label'])?><?php if($sim['carrier']!==''):?><small class="muted"><?=h((string)$sim['carrier'])?></small><?php endif;?></td><td><?=h((string)($sim['number']!==''?$sim['number']:'Not supplied by Android'))?></td><td><?=number_format((int)$sim['count'])?></td><td class="mint"><?=h(money((float)$sim['incoming']))?></td><td class="amber"><?=h(money((float)$sim['outgoing']))?></td><td><?=h(money((float)$sim['incoming']-(float)$sim['outgoing']))?></td></tr><?php endforeach; endif;?></tbody></table></div></section>
      <section class="panel"><div class="panelhead"><h2>Latest payments · Advanced Search</h2><a class="btn secondary small" href="/admin?tab=transactions&amp;period=<?=h($period)?>&amp;month=<?=h($month)?>&amp;year=<?=h((string)$reportYear)?>">View all</a></div><?php if (!$transactions): ?><div class="empty">No payments in this selected period yet.</div><?php else: ?><div class="tablewrap"><table><thead><tr><th>Amount</th><th>Sender</th><th>Sender role</th><th>Txn ID</th><th>Method</th><th>SIM / Line</th><th>Type</th><th>Direction</th><th>Status</th></tr></thead><tbody><?php $n=0; foreach ($transactions as $id=>$tx): if (!is_array($tx)||$n++>=12) continue; ?><tr><td><?=h(money((float)($tx['amount']??0)))?></td><td><?=h((string)($tx['sender']??''))?></td><td><?=h((string)($tx['counterparty_role']??''))?></td><td><?=h((string)($tx['txn_id']??''))?></td><td><?=h(strtoupper((string)($tx['method']??'')))?></td><td class="wrap-cell"><?=h((string)($tx['sim_label']??'Legacy / unknown SIM'))?> <?=h((string)($tx['sim_number']??''))?></td><td><?=h((string)($tx['transaction_type']??''))?></td><td><?=h(strtoupper((string)($tx['direction']??'')))?></td><td><?=$badge(strtoupper((string)($tx['status']??'UNUSED')),($tx['status']??'unused')==='used')?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
    <?php elseif ($tab === 'sim'): ?>
      <section class="panel"><div class="panelhead"><h2>SIM-wise Income / Expense Analytics</h2><span class="badge good"><?=h($periodLabel)?></span></div><p>SIM নম্বর লিখে নির্দিষ্ট লাইনের হিসাব খুঁজুন। নির্বাচিত সময় অনুযায়ী Received, Sent, Net এবং transaction count দেখানো হবে। Android যদি SIM-এর phone number OS থেকে না দেয়, তাহলে carrier / SIM slot দিয়ে খুঁজুন।</p><form class="filter" method="get"><input type="hidden" name="tab" value="sim"><input type="hidden" name="period" value="<?=h($period)?>"><input type="hidden" name="month" value="<?=h($month)?>"><input type="hidden" name="year" value="<?=h((string)$reportYear)?>"><input type="hidden" name="date" value="<?=h($reportDate)?>"><input type="hidden" name="from" value="<?=h($rangeFrom)?>"><input type="hidden" name="to" value="<?=h($rangeTo)?>"><div class="wide"><label>SIM phone number / carrier / slot</label><input name="simq" value="<?=h($simSearchRaw)?>" placeholder="017XXXXXXXX / Grameenphone / SIM 1"></div><div><label>&nbsp;</label><button>Search SIM</button></div><div><label>&nbsp;</label><a class="btn secondary" href="/admin?tab=sim&amp;period=<?=h($period)?>&amp;month=<?=h($month)?>&amp;year=<?=h((string)$reportYear)?>">Clear</a></div></form><div class="stats"><div class="stat"><div class="label">SIM LINES FOUND</div><div class="value blue"><?=count($simSummary)?></div><div class="hint">Registered SIM identities</div></div><div class="stat"><div class="label">TOTAL RECEIVED</div><div class="value mint"><?=h(money(array_sum(array_map(function($v){return (float)$v['incoming'];},$simSummary))))?></div><div class="hint">Incoming transactions</div></div><div class="stat"><div class="label">TOTAL SENT</div><div class="value amber"><?=h(money(array_sum(array_map(function($v){return (float)$v['outgoing'];},$simSummary))))?></div><div class="hint">Outgoing transactions</div></div><div class="stat"><div class="label">NET</div><div class="value"><?=h(money(array_sum(array_map(function($v){return (float)$v['incoming']-(float)$v['outgoing'];},$simSummary))))?></div><div class="hint">Received minus sent</div></div></div><div class="tablewrap"><table><thead><tr><th>SIM / Carrier</th><th>SIM Number</th><th>Slot</th><th>Payments</th><th>Received</th><th>Sent</th><th>Net</th><th>Income count</th><th>Expense count</th></tr></thead><tbody><?php if(!$simSummary):?><tr><td colspan="9" class="empty">No SIM information matches this search and period.</td></tr><?php else:foreach($simSummary as $sim):?><tr><td><?=h((string)$sim['label'])?><?php if($sim['carrier']!==''):?><small class="muted"><?=h((string)$sim['carrier'])?></small><?php endif;?></td><td><?=h((string)($sim['number']!==''?$sim['number']:'Not supplied'))?></td><td><?=h((string)($sim['slot']!==''?$sim['slot']:'Unknown'))?></td><td><?=number_format((int)$sim['count'])?></td><td class="mint"><?=h(money((float)$sim['incoming']))?></td><td class="amber"><?=h(money((float)$sim['outgoing']))?></td><td><?=h(money((float)$sim['incoming']-(float)$sim['outgoing']))?></td><td><?=number_format((int)$sim['incoming_count'])?></td><td><?=number_format((int)$sim['outgoing_count'])?></td></tr><?php endforeach;endif;?></tbody></table></div></section>
    <?php elseif ($tab === 'transactions' || $tab === 'unverified'): ?>
      <section class="panel"><div class="panelhead"><h2><?=h($tab==='unverified'?'Payments not requested by API':'Advanced Search · Payment transactions')?></h2><span class="badge"><?=number_format($filteredTotal)?> matches · page <?=number_format($filteredPage)?> / <?=number_format($filteredPageCount)?></span></div><form class="filter" method="get"><input type="hidden" name="tab" value="<?=h($tab)?>"><input type="hidden" name="month" value="<?=h($month)?>"><input type="hidden" name="period" value="<?=h($period)?>"><input type="hidden" name="year" value="<?=h((string)$reportYear)?>"><div class="wide"><label>Keyword</label><input name="q" value="<?=h($search)?>" placeholder="Search text"></div><div><label>Sender / SIM number</label><input name="number" value="<?=h((string)($_GET['number']??''))?>" placeholder="01XXXXXXXXX"></div><div><label>Transaction ID</label><input name="txn_id" value="<?=h($txnFilter)?>" placeholder="Txn ID"></div><div><label>Exact amount (BDT)</label><input type="number" step="0.01" min="0" name="amount" value="<?=h($amountFilterRaw)?>" placeholder="500.00"></div><div><label>From date</label><input type="date" name="date_from" value="<?=h($dateFromFilter)?>"></div><div><label>To date</label><input type="date" name="date_to" value="<?=h($dateToFilter)?>"></div><div><label>Method</label><select name="method"><option value="">All methods</option><?php foreach(['bkash','nagad','rocket'] as $m):?><option value="<?=$m?>" <?=$methodFilter===$m?'selected':''?>><?=ucfirst($m)?></option><?php endforeach;?></select></div><div><label>Status</label><select name="status"><option value="">All</option><?php foreach(['unused','used','pending','failed','refunded'] as $s):?><option value="<?=$s?>" <?=$statusFilter===$s?'selected':''?>><?=ucfirst($s)?></option><?php endforeach;?></select></div><div><label>Transaction type</label><select name="type"><option value="">All types</option><?php foreach(['send_money','payment_received','bangla_qr_payment','cash_in','cash_out','payment','money_received','bill_payment','add_money','remittance','npsb_transfer','mobile_recharge','other_payment'] as $t):?><option value="<?=$t?>" <?=$typeFilter===$t?'selected':''?>><?=h(ucwords(str_replace('_',' ',$t)))?></option><?php endforeach;?></select></div><div><label>Direction</label><select name="direction"><option value="">All</option><?php foreach(['credit','debit','unknown'] as $d):?><option value="<?=$d?>" <?=$directionFilter===$d?'selected':''?>><?=ucfirst($d)?></option><?php endforeach;?></select></div><div><label>SIM / Line</label><select name="sim"><option value="">All SIMs</option><?php foreach($simSummary as $sk=>$sim):?><option value="<?=h((string)$sk)?>" <?= $simFilter===$sk?'selected':'' ?>><?=h((string)$sim['label'])?></option><?php endforeach;?></select></div><div><label>&nbsp;</label><button>Filter</button></div></form><?php if (!$filtered): ?><div class="empty">No transactions match these filters.</div><?php else: ?><div class="tablewrap"><table><thead><tr><th>Amount</th><th>Sender</th><th>Sender role</th><th>Txn ID</th><th>Method</th><th>SIM / Line</th><th>Type</th><th>Direction</th><th>Status</th><th>API attempts</th><th>Received</th><th>Update</th></tr></thead><tbody><?php foreach($filtered as $id=>$tx): ?><tr><td><?=h(money((float)($tx['amount']??0)))?></td><td><?=h((string)($tx['sender']??''))?></td><td><?=h((string)($tx['counterparty_role']??''))?></td><td><?=h((string)($tx['txn_id']??''))?></td><td><?=h(strtoupper((string)($tx['method']??'')))?></td><td class="wrap-cell"><?=h((string)($tx['sim_label']??'Legacy / unknown SIM'))?> <?=h((string)($tx['sim_number']??''))?><?php if(!empty($tx['sim_carrier'])):?> · <?=h((string)$tx['sim_carrier'])?><?php endif;?></td><td><?=h((string)($tx['transaction_type']??''))?></td><td><?=h((string)($tx['direction']??''))?></td><td><?=$badge(strtoupper((string)($tx['status']??'UNUSED')),($tx['status']??'unused')==='used')?></td><td><?=number_format((int)($tx['verify_attempt_count']??0))?></td><td><?=!empty($tx['transaction_at'])?h((string)$tx['transaction_at']):h(date('d/m/Y H:i',(int)($tx['received_at_ms']??0)/1000))?></td><td><form method="post" class="inlineform"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="status_update"><input type="hidden" name="txn_key" value="<?=h((string)$id)?>"><select name="status"><option value="unused">unused</option><option value="used">used</option><option value="pending">pending</option><option value="failed">failed</option><option value="refunded">refunded</option></select><button class="small">Save</button></form><?php if(!empty($tx['verification_consumed']) || in_array(strtolower((string)($tx['status']??'')),['used','success','verified'],true)):?><details style="margin-top:6px"><summary class="muted">Admin release for re-verification</summary><form method="post" onsubmit="return confirm('This allows the same payment TxnID to pass verification again. This may cause double credit. Proceed only after manual review.');"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="release_txn"><input type="hidden" name="txn_key" value="<?=h((string)$id)?>"><input name="reason" minlength="12" maxlength="240" required placeholder="Reason for controlled release"><button class="danger small">Release once for re-verification</button></form></details><?php endif;?></td></tr><?php endforeach;?></tbody></table></div><?php if($filteredPageCount>1):?><div class="row" style="justify-content:space-between;margin-top:12px"><span class="muted">Page <?=number_format($filteredPage)?> of <?=number_format($filteredPageCount)?> · <?=number_format($filteredTotal)?> matching records (up to 20,000 loaded)</span><div class="row"><?php if($filteredPage>1):?><a class="btn secondary small" href="/admin?<?=h(http_build_query(array_merge($filteredPageBase,['page'=>$filteredPage-1])))?>">Previous</a><?php endif;?><?php if($filteredPage<$filteredPageCount):?><a class="btn secondary small" href="/admin?<?=h(http_build_query(array_merge($filteredPageBase,['page'=>$filteredPage+1])))?>">Next</a><?php endif;?></div></div><?php endif;?><?php endif;?></section>
    <?php elseif ($tab === 'duplicates'): ?>
      <section class="panel"><div class="panelhead"><h2>Duplicate transaction attempts</h2><span class="badge warn"><?=count($duplicateRows)?> events</span></div><p>একই Method + Transaction ID আগে পাওয়া থাকলে নতুন SMS overwrite করা হয় না। একই SMS retry হলে আবার duplicate count হয় না; আলাদা SMS-এ একই Txn ID এলে এখানে দেখা যায়।</p><div class="tablewrap"><table><thead><tr><th>Method</th><th>Txn ID</th><th>Amount</th><th>Installation</th><th>Detected</th></tr></thead><tbody><?php foreach($duplicateRows as $dup):if(!is_array($dup))continue;?><tr><td><?=h(strtoupper((string)($dup['method']??'')))?></td><td><?=h((string)($dup['txn_id']??''))?></td><td><?=h(money((float)($dup['amount']??0)))?></td><td><?=h(substr((string)($dup['device_id']??''),0,16))?></td><td><?=!empty($dup['stored_at'])?h(date('d/m/Y H:i',(int)$dup['stored_at'])):'-'?></td></tr><?php endforeach;?></tbody></table></div><?php if($duplicatePageCount>1):?><div class="row" style="justify-content:space-between;margin-top:12px"><span class="muted">Page <?=number_format($duplicatePage)?> of <?=number_format($duplicatePageCount)?> · latest 2,000 loaded</span><div class="row"><?php if($duplicatePage>1):?><a class="btn secondary small" href="/admin?<?=h(http_build_query(array_merge($duplicatePageBase,['duplicate_page'=>$duplicatePage-1])))?>">Previous</a><?php endif;?><?php if($duplicatePage<$duplicatePageCount):?><a class="btn secondary small" href="/admin?<?=h(http_build_query(array_merge($duplicatePageBase,['duplicate_page'=>$duplicatePage+1])))?>">Next</a><?php endif;?></div></div><?php endif;?></section>
    <?php elseif ($tab === 'sms'): ?>
      <section class="panel"><div class="panelhead"><h2>All Payment SMS in selected period</h2><span class="badge"><?=number_format($smsTotal)?> records<?=($smsTotal>=2000)?' · latest 2,000 loaded':''?> · page <?=number_format($smsPage)?> / <?=number_format($smsPageCount)?></span></div><div class="tablewrap"><table><thead><tr><th>Amount</th><th>Counterparty</th><th>Txn ID</th><th>Method</th><th>SMS Sender</th><th>SIM / Line</th><th>Type</th><th>SMS Trust</th><th>Message</th></tr></thead><tbody><?php foreach($smsRows as $sms):if(!is_array($sms))continue;?><tr><td><?=h(money((float)($sms['amount']??0)))?></td><td><?=h((string)($sms['sender']??''))?></td><td><?=h((string)($sms['txn_id']??''))?></td><td><?=h(strtoupper((string)($sms['method']??'')))?></td><td><?=h((string)($sms['sms_sender']??''))?></td><td class="wrap-cell"><?=h((string)($sms['sim_label']??'Legacy / unknown SIM'))?> <?=h((string)($sms['sim_number']??''))?></td><td><?=h((string)($sms['transaction_type']??''))?></td><td><?php if(!empty($sms['sender_verified'])): ?><span class="badge good">SENDER ID OK</span><?php else: ?><span class="badge warn">UNTRUSTED SENDER</span><?php endif; ?> <small class="muted"><?=h((string)($sms['parse_status']??''))?></small></td><td class="message-cell"><details><summary><?=h(u_substr((string)($sms['message']??''),0,110))?><?=u_substr((string)($sms['message']??''),110,1)!=='' ? '…' : ''?></summary><div class="full-message"><?=nl2br(h((string)($sms['message']??'')))?></div></details></td></tr><?php endforeach;?></tbody></table></div><?php if($smsPageCount>1):?><div class="row" style="justify-content:space-between;margin-top:12px"><span class="muted">Page <?=number_format($smsPage)?> of <?=number_format($smsPageCount)?> · latest 2,000 loaded</span><div class="row"><?php if($smsPage>1):?><a class="btn secondary small" href="/admin?<?=h(http_build_query(array_merge($smsPageBase,['sms_page'=>$smsPage-1])))?>">Previous</a><?php endif;?><?php if($smsPage<$smsPageCount):?><a class="btn secondary small" href="/admin?<?=h(http_build_query(array_merge($smsPageBase,['sms_page'=>$smsPage+1])))?>">Next</a><?php endif;?></div></div><?php endif;?></section>
    <?php elseif ($tab === 'api'): ?>
      <section class="panel"><div class="panelhead"><h2>Merchant API Keys &amp; Webhook Secrets</h2><span class="badge good">SERVER-TO-SERVER</span></div>
        <p>অন্য ওয়েবসাইটের Add Money / Pay Now backend থেকে এই Merchant API Key ব্যবহার করে Order তৈরি করবে। Webhook URL দিলে Payment PAID হওয়ার পর আপনার সার্ভারে HMAC-SHA256 signed event যাবে। API key এবং webhook secret কখনো browser JavaScript-এ রাখবেন না।</p>
        <form method="post" class="grid2"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="create_merchant_key"><div><label>Merchant / Website label</label><input name="label" maxlength="80" placeholder="My Store / Main Website" required></div><div style="grid-column:1/-1"><?php admin_checkout_page_binding_fields($checkoutProfiles, [], 'new-merchant-key'); ?></div><div><label>SMS wait seconds</label><input type="number" name="wait_seconds" min="0" max="60" value="10"></div><div><label>Polling interval (ms)</label><input type="number" name="poll_interval_ms" min="500" max="3000" value="500"></div><div><label>Requests / minute</label><input type="number" name="rate_limit_per_min" min="10" max="6000" value="6000"></div><div><button>Create Merchant API Key + Webhook Secret</button></div></form>
        <div class="tablewrap" style="margin-top:14px"><table><thead><tr><th>Key Hint</th><th>Merchant</th><th>Status</th><th>API Key</th><th>Webhook Secret</th><th>Checkout Page</th><th>Action</th></tr></thead><tbody>
        <?php $merchantKeyCount=0; foreach($verifyKeys as $merchantHash=>$merchantRow): if(!is_array($merchantRow)||empty($merchantRow['merchant_api_enabled']))continue; $merchantKeyCount++; $merchantPlain=decrypt_admin_key($merchantRow); $merchantWebhookPlain=decrypt_admin_key(['secret_cipher'=>(string)($merchantRow['webhook_secret_cipher']??''),'secret_iv'=>(string)($merchantRow['webhook_secret_iv']??''),'secret_tag'=>(string)($merchantRow['webhook_secret_tag']??'')]); ?>
          <tr><td><?=h((string)($merchantRow['key_hint']??''))?></td><td><?=h((string)($merchantRow['label']??''))?></td><td><?=$badge(!empty($merchantRow['active'])?'ACTIVE':'REVOKED',!empty($merchantRow['active']))?></td><td><?php if($merchantPlain!==''):?><button type="button" class="secondary small" data-secret="<?=h($merchantPlain)?>" onclick="copyAdminSecret(this)">Copy key</button><?php else:?><span class="muted">Unavailable</span><?php endif;?></td><td><?php if($merchantWebhookPlain!==''):?><button type="button" class="secondary small" data-secret="<?=h($merchantWebhookPlain)?>" onclick="copyAdminSecret(this)">Copy secret</button><?php else:?><span class="muted">Unavailable</span><?php endif;?></td><td><?php $assignedPageIds=is_array($merchantRow['checkout_profile_ids']??null)?$merchantRow['checkout_profile_ids']:array_filter([(string)($merchantRow['checkout_profile_id']??'')]); $assignedPageNames=[]; foreach($assignedPageIds as $assignedPageId){if(isset($checkoutProfiles[(string)$assignedPageId]))$assignedPageNames[]=(string)($checkoutProfiles[(string)$assignedPageId]['name']??$assignedPageId);} ?><?=h($assignedPageNames?implode(', ',$assignedPageNames):'Legacy global')?></td><td><?php if(!empty($merchantRow['active'])):?><details><summary>Settings</summary><form method="post" style="min-width:220px;margin-top:8px"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="update_merchant_key_limit"><input type="hidden" name="hash" value="<?=h((string)$merchantHash)?>"><label>Requests per minute</label><input type="number" name="rate_limit_per_min" min="10" max="6000" value="<?=h((string)($merchantRow['rate_limit_per_min']??6000))?>"><button class="small">Save limit</button></form><form method="post" style="min-width:220px;margin-top:8px"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="bind_merchant_key_page"><input type="hidden" name="hash" value="<?=h((string)$merchantHash)?>"><?php $currentAssignedIds=is_array($merchantRow['checkout_profile_ids']??null)?$merchantRow['checkout_profile_ids']:array_filter([(string)($merchantRow['checkout_profile_id']??'')]); admin_checkout_page_binding_fields($checkoutProfiles,$currentAssignedIds,'bind-'.(string)$merchantHash,empty($currentAssignedIds)); ?><button class="small">Save Checkout Page assignment</button></form><form method="post" style="margin-top:8px"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="revoke_verify_key"><input type="hidden" name="hash" value="<?=h((string)$merchantHash)?>"><button class="danger small">Revoke</button></form></details><?php else:?>—<?php endif;?></td></tr>
        <?php endforeach; if($merchantKeyCount===0):?><tr><td colspan="7" class="empty">No Merchant API keys yet.</td></tr><?php endif;?></tbody></table></div>
      </section>
      <div class="grid2"><section class="panel"><div class="panelhead"><h2>App upload keys</h2><span class="badge good">Multi-device</span></div><p>একই PBU key ৬০+ ফোনে ব্যবহার করা যাবে। এই key-এর rate limit সব ফোনের মোট request-এ ভাগ হবে। Encrypted key এখানে প্রতিবার Admin login-এর পর আবার Copy করা যাবে; PB_KEY_PEPPER অপরিবর্তিত রাখুন।</p><form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="create_app_key"><label>Key label</label><input name="label" placeholder="Main Android / 60+ phones"><label>Requests / minute (10–6000)</label><input type="number" name="rate_limit_per_min" min="10" max="6000" value="6000"><button>Create app key</button></form><div class="tablewrap" style="margin-top:12px"><table><thead><tr><th>Key Hint</th><th>Label</th><th>Status</th><th>Copy key</th><th>Rate / min</th><th>Action</th></tr></thead><tbody><?php foreach($appKeys as $hash=>$k):if(!is_array($k))continue;$copySecret=decrypt_admin_key($k);?><tr><td><?=h((string)($k['key_hint']??''))?></td><td><?=h((string)($k['label']??''))?></td><td><?=$badge(!empty($k['active'])?'ACTIVE':'REVOKED',!empty($k['active']))?></td><td><?php if($copySecret!==''):?><button type="button" class="secondary small" data-secret="<?=h($copySecret)?>" onclick="copyAdminSecret(this)">Copy key</button><?php else:?><span class="muted">Legacy key</span><?php endif;?></td><td><?php if(!empty($k['active'])):?><details><summary><?=number_format((int)($k['rate_limit_per_min']??pb_app_rate_limit_default()))?> / min · Edit</summary><form method="post" style="min-width:180px;margin-top:8px"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="update_app_key_limit"><input type="hidden" name="hash" value="<?=h((string)$hash)?>"><label>Requests per minute</label><input type="number" name="rate_limit_per_min" min="10" max="6000" value="<?=h((string)($k['rate_limit_per_min']??pb_app_rate_limit_default()))?>"><button class="small">Save limit</button></form></details><?php else:?>—<?php endif;?></td><td><?php if(!empty($k['active'])):?><form method="post" style="display:inline-block"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="revoke_app_key"><input type="hidden" name="hash" value="<?=h((string)$hash)?>"><button class="danger small">Revoke</button></form><?php endif;?><form method="post" style="display:inline-block" onsubmit="return confirm('Permanently delete this App Upload Key? Devices using it will lose access.')"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="delete_app_key"><input type="hidden" name="hash" value="<?=h((string)$hash)?>"><button class="danger small">Delete</button></form></td></tr><?php endforeach;?></tbody></table></div></section><section class="panel"><div class="panelhead"><h2>Verification API keys</h2><span class="badge good">Multi-client</span></div><p>Merchant website বা অন্য server-side Backend থেকে payment verify করার জন্য। Encrypted API key Admin-এ যেকোনো সময় আবার Copy করা যাবে; PB_KEY_PEPPER অপরিবর্তিত রাখুন। API Key একইসঙ্গে একাধিক integration ব্যবহার করতে পারে। তৈরি করার সময় বা পরে Rules & limits থেকে Number, Amount, Txn ID, Method ON/OFF, Wait, Polling এবং Rate Limit প্রতিটি Key-এর জন্য আলাদা করে বদলানো যাবে।</p><form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="create_verify_key"><input type="hidden" name="verify_rules_present" value="1"><label>Key label</label><input name="label" placeholder="Website / Merchant Backend"><label>Verification rules for this key</label><div class="checkgrid"><?php foreach(['verify_number'=>'Sender number','verify_amount'=>'Amount','verify_txn_id'=>'Transaction ID','verify_method'=>'Payment method'] as $field=>$label):?><div class="checkitem"><label><input type="checkbox" name="<?=$field?>" <?=!empty($verification[$field])?'checked':''?>><?=h($label)?></label></div><?php endforeach;?></div><div class="grid3"><div><label>Wait for SMS (seconds · 0–60)</label><input type="number" name="wait_seconds" min="0" max="60" value="10"></div><div><label>Polling interval (ms · 150–3000)</label><input type="number" name="poll_interval_ms" min="150" max="3000" step="50" value="250"></div><div><label>Requests / minute (10–6000)</label><input type="number" name="rate_limit_per_min" min="10" max="6000" value="<?=h((string)($verification['default_rate_limit_per_min']??6000))?>"></div></div><button class="secondary">Create verification key</button></form><div class="tablewrap" style="margin-top:12px"><table><thead><tr><th>Key Hint</th><th>Label</th><th>Status</th><th>Copy key</th><th>Wait · Poll · Rate/min</th><th>Action</th></tr></thead><tbody><?php foreach($verifyKeys as $hash=>$k):if(!is_array($k))continue;$copySecret=decrypt_admin_key($k);?><tr><td><?=h((string)($k['key_hint']??''))?></td><td><?=h((string)($k['label']??''))?></td><td><?=$badge(!empty($k['active'])?'ACTIVE':'REVOKED',!empty($k['active']))?></td><td><?php if($copySecret!==''):?><button type="button" class="secondary small" data-secret="<?=h($copySecret)?>" onclick="copyAdminSecret(this)">Copy key</button><?php else:?><span class="muted">Legacy key</span><?php endif;?></td><td><?php if(!empty($k['active'])):?><details><summary>Rules &amp; limits</summary><form method="post" style="min-width:260px;margin-top:9px"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="update_verify_key_timing"><input type="hidden" name="verify_rules_present" value="1"><input type="hidden" name="hash" value="<?=h((string)$hash)?>"><div class="checkgrid"><?php foreach(['verify_number'=>'Number','verify_amount'=>'Amount','verify_txn_id'=>'Txn ID','verify_method'=>'Method'] as $field=>$label):?><div class="checkitem"><label><input type="checkbox" name="<?=$field?>" <?=!empty($k[$field] ?? $verification[$field] ?? false)?'checked':''?>><?=h($label)?></label></div><?php endforeach;?></div><label>Wait · seconds</label><input type="number" name="wait_seconds" min="0" max="60" value="<?=h((string)($k['wait_seconds']??10))?>"><label>Polling · ms</label><input type="number" name="poll_interval_ms" min="150" max="3000" step="50" value="<?=h((string)($k['poll_interval_ms']??250))?>"><label>Requests / minute</label><input type="number" name="rate_limit_per_min" min="10" max="6000" value="<?=h((string)($k['rate_limit_per_min']??$verification['default_rate_limit_per_min']??6000))?>"><button class="small" style="margin-top:8px">Save key settings</button></form></details><?php else:?>—<?php endif;?></td><td><?php if(!empty($k['active'])):?><form method="post" style="display:inline-block"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="revoke_verify_key"><input type="hidden" name="hash" value="<?=h((string)$hash)?>"><button class="danger small">Revoke</button></form><?php endif;?><form method="post" style="display:inline-block" onsubmit="return confirm('Permanently delete this Verification API Key? Integrations using it will stop working.')"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="delete_verify_key"><input type="hidden" name="hash" value="<?=h((string)$hash)?>"><button class="danger small">Delete</button></form></td></tr><?php endforeach;?></tbody></table></div></section></div>
      <section class="panel"><h2>Verification API example</h2><p>GET request supports `amount` and legacy `ammount`; POST + X-API-Key header is safer. Key query string public browser code-এ রাখবে না।</p><div class="keybox">GET /api/verify?amount=505&amp;txnid=DKD7G02UOP&amp;method=bkash<br>X-API-Key: PBV_KEY</div><div class="sectionnote">Transaction ID-only lookup: `GET /api/verify?txnid=DKD7G02UOP` + `X-API-Key: PBV_KEY` (only Transaction ID rule ON থাকলে amount/method/number input লাগবে না; matching complete transaction record response-এ আসবে)। `status` Boolean, `result` result label. প্রতি PBV key-এর নিজস্ব rolling requests/minute limit-ও এখানে set করা যায়.</div><div class="keybox">POST /api/verify<br>Content-Type: application/json<br>X-API-Key: PBV_KEY<br><br>{&quot;amount&quot;:505,&quot;txnid&quot;:&quot;DKD7G02UOP&quot;,&quot;method&quot;:&quot;bkash&quot;}<br><br>TxnID-only POST body: {&quot;txnid&quot;:&quot;DKD7G02UOP&quot;} (Transaction ID rule ছাড়া অন্য verification rule OFF থাকতে হবে)</div><p>Selected period-এর মোট Verify Request: <b><?=number_format($apiRequests)?></b> · Success: <b><?=number_format($apiSuccess)?></b> · Pending now: <b><?=number_format($apiPending)?></b> · Not Found: <b><?=number_format($apiNotFound)?></b> · Other Failure: <b><?=number_format($apiFailure)?></b> · Success rate: <b><?=h((string)$apiSuccessRate)?>%</b> · Failure rate: <b><?=h((string)$apiFailureRate)?>%</b></p></section>
    <?php elseif ($tab === 'endpoints'): ?>
      <section class="panel"><div class="panelhead"><h2>API Endpoint Catalog</h2><span class="badge good">AUTH &amp; METHODS</span></div><div class="row" style="justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap"><div><label>Base URL</label><div class="keybox" id="apiBaseUrl"><?=h($publicBaseUrl!==''?$publicBaseUrl:'Not configured')?></div></div><button type="button" class="secondary" onclick="copyTextValue(document.getElementById('apiBaseUrl').textContent)">Copy Base URL</button></div><p class="sectionnote">এই catalog-এ live backend-এর route, HTTP method, authentication এবং request fields দেখানো হয়েছে। PBV Verification Key ও PBM Merchant Key আলাদা scope। Secret key URL path/query, public frontend JavaScript বা Android APK-তে রাখবেন না; server-to-server request-এ X-API-Key header ব্যবহার করুন। Customer link হবে <code>GET /pay?trackingNumber={trackingNumber}</code>; এটি Create Payment response থেকে পাওয়া পূর্ণ URL।</p></section>
      <section class="panel"><div class="panelhead"><h2>Health &amp; Android App</h2></div><div class="tablewrap"><table><thead><tr><th>Method</th><th>Endpoint</th><th>Authentication</th><th>Purpose / Request</th></tr></thead><tbody>
      <tr><td>GET</td><td><code>/healthz</code></td><td>Public</td><td>Container liveness and backend version.</td></tr>
      <tr><td>GET</td><td><code>/api/health</code></td><td>Public</td><td>Backend configuration and Firebase connectivity.</td></tr>
      <tr><td>POST</td><td><code>/api/app/validate</code></td><td>PBU · <code>X-App-Key</code></td><td>App login/activation. JSON: <code>package_name</code>, <code>device_id</code>, device/app and permission metadata.</td></tr>
      <tr><td>POST</td><td><code>/api/heartbeat</code></td><td>PBU · <code>X-App-Key</code></td><td>Refresh device activity, status, queue count, SIM and optional location metadata.</td></tr>
      <tr><td>POST</td><td><code>/api/disconnect</code></td><td>PBU · <code>X-App-Key</code></td><td>Mark this installation disconnected. JSON includes <code>package_name</code> and <code>device_id</code>.</td></tr>
      <tr><td>POST</td><td><code>/api/ingest</code></td><td>PBU · <code>X-App-Key</code></td><td>Single SMS upload. JSON includes <code>package_name</code>, <code>device_id</code>, and <code>item</code>.</td></tr>
      <tr><td>POST</td><td><code>/api/ingest/batch</code></td><td>PBU · <code>X-App-Key</code></td><td>Batch SMS upload. JSON includes <code>package_name</code>, <code>device_id</code>, and <code>items</code> array (1–24). Each item: <code>sms_key</code>, <code>message</code>, <code>sms_sender</code>, <code>received_at_ms</code>, optional SIM fields.</td></tr>
      <tr><td>GET</td><td><code>/api/app/latest</code></td><td>PBU · <code>X-App-Key</code>, <code>X-App-Package</code></td><td>Check published app version and update metadata.</td></tr>
      <tr><td>GET</td><td><code>/api/app/apk</code></td><td>PBU · <code>X-App-Key</code>, <code>X-App-Package</code></td><td>Download the authenticated, published APK.</td></tr>
      </tbody></table></div></section>
      <section class="panel"><div class="panelhead"><h2>Payment Verification</h2><span class="badge">PBV KEY</span></div><div class="tablewrap"><table><thead><tr><th>Method</th><th>Endpoint</th><th>Authentication</th><th>Parameters</th></tr></thead><tbody>
      <tr><td>GET</td><td><code>/api/verify</code></td><td>PBV · <code>X-API-Key</code> header (query is legacy only)</td><td><code>txnid</code> (or <code>txn_id</code>), <code>amount</code>, <code>method</code>; optional <code>number</code>.</td></tr>
      <tr><td>POST</td><td><code>/api/verify</code></td><td>PBV · <code>X-API-Key</code></td><td>JSON: <code>{"txnid":"ABC12345","amount":500,"method":"nagad"}</code>. POST/header is recommended.</td></tr>
      </tbody></table></div><div class="keybox">GET <?=h($publicBaseUrl)?>/api/verify?txnid=ABC12345&amp;amount=500&amp;method=nagad
X-API-Key: PBV_KEY</div><div class="keybox">POST <?=h($publicBaseUrl)?>/api/verify
X-API-Key: PBV_KEY
Content-Type: application/json

{"txnid":"ABC12345","amount":500,"method":"nagad"}</div></section>
      <section class="panel"><div class="panelhead"><h2>Hosted Checkout</h2><span class="badge">PBM / SESSION</span></div><div class="tablewrap"><table><thead><tr><th>Method</th><th>Endpoint</th><th>Authentication</th><th>Purpose / Request</th></tr></thead><tbody>
      <tr><td>POST</td><td><code>/api/checkout/create</code></td><td>PBM · <code>X-API-Key</code></td><td>JSON: <code>checkout_page</code> (required for shared multi-page key), <code>order_id</code>, <code>amount</code>, <code>currency=BDT</code>, <code>customer_name</code>, <code>user_id</code>, optional <code>return_url</code>, <code>webhook_url</code>, <code>metadata</code>. Returns <code>payment_url</code> and <code>session_id</code>.</td></tr>
      <tr><td>GET</td><td><code>/pay?trackingNumber={trackingNumber}</code></td><td>Unique token in URL</td><td>One customer URL; opens the Hosted Checkout page.</td></tr>
      <tr><td>GET</td><td><code>/pay?trackingNumber={trackingNumber}</code> · <code>X-PB-Checkout-Action: status</code></td><td>Same payment URL</td><td>Live status for the customer page.</td></tr>
      <tr><td>POST</td><td><code>/pay?trackingNumber={trackingNumber}</code> · <code>X-PB-Checkout-Action: verify</code></td><td>Same payment URL</td><td>Submit the selected account and TxnID; verification uses the same payment token.</td></tr>
      <tr><td>POST</td><td><code>/pay?trackingNumber={trackingNumber}</code> · <code>X-PB-Checkout-Action: cancel</code></td><td>Same payment URL</td><td>Cancel an open session using the same payment token.</td></tr>
      <tr><td>POST</td><td><code>/api/webhooks/dispatch</code></td><td><code>PB_WEBHOOK_DISPATCH_SECRET</code> · <code>X-PB-Dispatch-Key</code></td><td>Optional protected retry dispatcher for pending merchant webhook deliveries.</td></tr>
      </tbody></table></div><div class="keybox">POST <?=h($publicBaseUrl)?>/api/checkout/create
X-API-Key: PBM_MERCHANT_KEY
Content-Type: application/json

{"order_id":"ORDER-1001","amount":500,"currency":"BDT","customer_name":"Customer","user_id":"USER-1001","return_url":"https://merchant.example/return","webhook_url":"https://merchant.example/webhook","metadata":{"plan":"basic"}}</div><p class="sectionnote">Create Payment is server-to-server. It returns one unique GET payment_url. Use that same URL in Telegram, Website or App; the checkout page uses it for status GET and TxnID verification POST. Do not expose PBM/PBV keys in mobile app or customer browser code.</p></section>

      <section class="panel"><div class="panelhead"><h2>Geteway Merchant API · v1 / v2</h2><span class="badge good">PBM AUTHENTICATION</span></div><div class="tablewrap"><table><thead><tr><th>Method</th><th>Endpoint</th><th>Authentication</th><th>Purpose</th></tr></thead><tbody>
      <tr><td>POST</td><td><code>/api/geteway/test-request</code></td><td>PBM · X-API-Key / Bearer</td><td>Read-only payment payload validation; no payment session/index is created (rate-limit counter may update).</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/test-request')">Copy</button></td></tr>
      <tr><td>POST</td><td><code>/api/geteway/create-payment</code></td><td>PBM · Bearer / X-API-Key</td><td>Create an invoice-bound hosted checkout session. JSON: <code>order_id</code>, <code>amount</code>, <code>currency</code>, customer fields, optional return/cancel/webhook URL and metadata.</td></tr>
      <tr><td>POST</td><td><code>/api/geteway/verify-payment</code></td><td>PBM · Bearer / X-API-Key</td><td>Verify a <code>pp_id</code>; completed only after an SMS TxnID is matched and consumed.</td></tr>
      <tr><td>GET</td><td><code>/api/geteway/status?pp_id=...</code></td><td>PBM · Bearer / X-API-Key</td><td>Read the merchant-owned payment status.</td></tr>
      <tr><td>POST</td><td><code>/api/geteway/transaction-status</code></td><td>PBM · Bearer / X-API-Key</td><td>v1 order lookup. For a shared multi-page key include <code>checkout_page</code> plus <code>invoice_number</code> or <code>order_id</code>.</td></tr>
      <tr><td>POST</td><td><code>/api/geteway/v2/transaction-status</code></td><td>PBM · Bearer / X-API-Key</td><td>v2 transaction lookup. JSON: <code>trxId</code> or <code>trx_id</code>.</td></tr>
      <tr><td>POST</td><td><code>/api/geteway/cancel-payment</code></td><td>PBM · Bearer / X-API-Key</td><td>Cancel an open payment owned by this merchant. JSON: <code>pp_id</code>.</td></tr>
      <tr><td>POST</td><td><code>/api/geteway/refund-payment</code></td><td>PBM · Bearer / X-API-Key</td><td>Create a refund request for Admin processing. MFS payout is not automated.</td></tr>
      <tr><td>GET</td><td><code>/pay?trackingNumber={trackingNumber}</code></td><td>Unique payment URL token</td><td>One customer URL for Telegram, website and app. Opens the assigned branded checkout page.</td></tr>
      <tr><td>GET</td><td><code>/pay?trackingNumber={trackingNumber}</code> + <code>X-PB-Checkout-Action: status</code></td><td>Same URL token</td><td>Customer-safe live status for the open checkout page.</td></tr>
      <tr><td>POST</td><td><code>/pay?trackingNumber={trackingNumber}</code> + <code>X-PB-Checkout-Action: verify</code></td><td>Same URL token</td><td>Submit account ID and TxnID; payment is marked paid only after incoming SMS/Firebase match.</td></tr>
      <tr><td>POST</td><td><code>/pay?trackingNumber={trackingNumber}</code> + <code>X-PB-Checkout-Action: cancel</code></td><td>Same URL token</td><td>Cancel an open customer payment session.</td></tr>
      </tbody></table></div><div class="keybox">POST <?=h($publicBaseUrl)?>/api/geteway/create-payment
Authorization: Bearer PBM_MERCHANT_KEY
Content-Type: application/json

{"checkout_page":"main-store","order_id":"ORDER-1001","amount":250,"currency":"BDT","full_name":"Customer","mobile_number":"01712345678","user_id":"USER-1001","return_url":"https://merchant.example/return","cancel_url":"https://merchant.example/cancel","webhook_url":"https://merchant.example/webhook","metadata":{"cart_id":"CART-1001"}}</div><div class="keybox">POST <?=h($publicBaseUrl)?>/api/geteway/transaction-status
Authorization: Bearer PBM_MERCHANT_KEY
Content-Type: application/json

{"checkout_page":"main-store","invoice_number":"ORDER-1001"}</div><div class="keybox">GET <?=h($publicBaseUrl)?>/api/geteway/transaction-history?checkout_page=main-store&amp;limit=50
Authorization: Bearer PBM_MERCHANT_KEY

Use the returned next_cursor as the before query parameter for the next page.</div><div class="keybox">POST <?=h($publicBaseUrl)?>/api/geteway/v2/transaction-status
Authorization: Bearer PBM_MERCHANT_KEY
Content-Type: application/json

{"trxId":"ABC123456"}</div><p class="sectionnote">Create one Checkout Page per website in Admin → Checkout Pages. Assign one PBM API Key to one or more pages in API &amp; Keys. Every create/test request with a multi-page key must include that website's page slug in <code>checkout_page</code>; the gateway will reject unassigned slugs. Each selected page uses its own methods, receiving accounts, brand and allowed website domains. Keep PBM keys on your own website backend, never in browser JavaScript.</p></section>
      <section class="panel"><div class="panelhead"><h2>Use the same Payment URL anywhere</h2><span class="badge good">TELEGRAM · WEBSITE · APP</span></div><p>Create Payment API-এর response-এর <code>payment_url</code> হলো সম্পূর্ণ unique GET URL। এই একটি URL Telegram Inline Button, HTML/PHP website বা mobile app-এর link-এ বসালেই customer-এর checkout খুলবে। ওই URL-এর token দিয়েই page status GET এবং TxnID verification POST করে।</p><div class="grid2"><div><h3>Telegram Inline Button</h3><div class="keybox">$keyboard = ['inline_keyboard' =&gt; [[['text' =&gt; 'Pay Now', 'url' =&gt; $payment['payment_url']]]]];</div></div><div><h3>Website / App Link</h3><div class="keybox">&lt;a href="&lt;?= htmlspecialchars($payment['payment_url'], ENT_QUOTES, 'UTF-8') ?&gt;"&gt;Pay Now&lt;/a&gt;</div></div></div><p class="sectionnote">Create Payment API call server-side হবে। PBM secret Telegram button, HTML, JavaScript বা Android APK-তে দেবেন না।</p></section>
      <section class="panel"><div class="panelhead"><h2>Integration guides</h2><span class="badge">SERVER-SIDE SDK</span></div><div class="grid2"><div><h3>PHP / Custom Website</h3><p>Call Create Payment from your PHP backend. Redirect to returned <code>payment_url</code>. On webhook, verify HMAC and call v1 status before fulfilling the order.</p><div class="keybox">$ch = curl_init($base . '/api/geteway/create-payment');
curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$pbmKey,'Content-Type: application/json'], CURLOPT_POSTFIELDS=>json_encode($payload)]);
$response = json_decode(curl_exec($ch), true);
if (!empty($response['payment_url'])) header('Location: '.$response['payment_url']);</div></div><div><h3>WordPress / WooCommerce</h3><p>Create a small server-side payment gateway plugin. Store the PBM key in protected WordPress options; use order ID and total from WooCommerce server data. Never trust the amount sent by the browser.</p></div><div><h3>WHMCS</h3><p>Use the module callback to create a payment using the invoice ID and amount from WHMCS. Use v1 invoice status or webhook to mark the invoice paid exactly once.</p></div><div><h3>SMM Panel</h3><p>Use the panel's server-side payment callback. Pass the panel user ID and unique order ID. Credit wallet only after signed webhook plus server-side verification.</p></div><div><h3>Laravel</h3><p>Store PBM in <code>.env</code> on the server, call the API with Laravel HTTP Client, use queued jobs for webhook retry and database transactions for wallet credit.</p></div><div><h3>SDK</h3><p>Any language can integrate using HTTPS JSON. A client SDK must call the merchant backend; do not embed PBM secrets in Android or browser JavaScript.</p></div></div><p class="sectionnote">No external provider account or provider API key is used. Hosted MFS options are the accounts enabled on your own Checkout Page. This version does not process bank-card acquiring, EMI or automatic MFS payouts.</p></section>
    <?php elseif ($tab === 'monitor'): ?>
      <div class="stats">
        <div class="stat"><div class="label">VERIFY REQUESTS</div><div class="value blue"><?=number_format($apiRequests)?></div><div class="hint">Selected period including active requests</div></div>
        <div class="stat"><div class="label">SUCCESS</div><div class="value mint"><?=number_format($apiSuccess)?></div><div class="hint"><?=h((string)$apiSuccessRate)?>% of all requests</div></div>
        <div class="stat"><div class="label">PENDING NOW</div><div class="value amber"><?=number_format($apiPending)?></div><div class="hint">Currently active verification calls</div></div>
        <div class="stat"><div class="label">NOT FOUND</div><div class="value red"><?=number_format($apiNotFound)?></div><div class="hint">Timed out before matching SMS</div></div>
        <div class="stat"><div class="label">OTHER FAILURE</div><div class="value red"><?=number_format($apiFailure)?></div><div class="hint">Mismatch, duplicate, service or rate-limit errors</div></div>
        <div class="stat"><div class="label">ACTIVE DEVICES</div><div class="value"><?=number_format(count(array_filter($devices,function($d){return is_array($d)&&!empty($d['active'])&&empty($d['blocked'])&&(time()-(int)($d['last_heartbeat_at']??0))<=180;})))?></div><div class="hint">Heartbeat within 3 minutes</div></div>
      </div>
      <section class="panel"><div class="panelhead"><h2>API request count by key</h2><span class="badge good">Live pending + aggregated results</span></div><p>প্রতি PBV key-এর request, success, বর্তমানে চলমান Pending, Not Found, failure এবং success rate দেখানো হয়। Active Pending শুধু বর্তমান app instance-এর ক্ষণস্থায়ী tracker; request শেষ বা ২ মিনিট অতিক্রম করলে তা সরে যায়। কোনো request body বা plaintext key log করা হয় না।</p><div class="tablewrap"><table><thead><tr><th>Key label</th><th>Key hint</th><th>Requests</th><th>Success</th><th>Pending now</th><th>Not Found</th><th>Failure</th><th>Success rate</th><th>Failure rate</th><th>Status</th></tr></thead><tbody><?php if(!$apiKeyStats):?><tr><td colspan="10" class="empty">No per-key API activity for this period yet.</td></tr><?php else:foreach($apiKeyStats as $keyStat):?><tr><td><?=h($keyStat['label'])?></td><td><?=h($keyStat['hint'])?></td><td><?=number_format($keyStat['requests'])?></td><td class="mint"><?=number_format($keyStat['success'])?></td><td class="amber"><?=number_format($keyStat['pending'])?></td><td><?=number_format($keyStat['not_found'])?></td><td class="red"><?=number_format($keyStat['failure'])?></td><td><?=h((string)$keyStat['rate'])?>%</td><td><?=h((string)$keyStat['failure_rate'])?>%</td><td><?=$badge($keyStat['rate']>=95?'HEALTHY':($keyStat['rate']>=80?'WATCH':'CHECK'),$keyStat['rate']>=95)?></td></tr><?php endforeach;endif;?></tbody></table></div><p class="sectionnote">Rate limit rejection is recorded as a non-success. Malformed requests rejected before API-key authentication may not be attributed to a specific key.</p></section>
    <?php elseif ($tab === 'data'): ?>
      <section class="panel"><div class="panelhead"><h2>Firebase Realtime Database data</h2><span class="badge good">Read only · Admin</span></div><p>এখানে selected Firebase node-এর বর্তমান data দেখা যাবে। Service Account key বা raw API key কখনো Firebase-এ সংরক্ষণ করা হয় না।</p><form method="get" class="filter"><input type="hidden" name="tab" value="data"><input type="hidden" name="month" value="<?=h($month)?>"><input type="hidden" name="period" value="<?=h($period)?>"><input type="hidden" name="year" value="<?=h((string)$reportYear)?>"><div class="wide"><label>Firebase path</label><select name="node"><?php foreach(['verification'=>'settings/verification','devices'=>'devices','app_keys'=>'settings/app_upload_keys','api_keys'=>'settings/verification_api_keys','monthly_report'=>'reports/monthly/' . $month . '/shards','api_daily'=>'metrics/api_daily','hosted_checkout'=>'settings/hosted_checkout','checkout_profiles'=>'checkout_profiles','geteway_payments'=>'geteway_payments','geteway_refunds'=>'geteway_refunds','checkout_sessions'=>'checkout_sessions','checkout_webhooks'=>'checkout_webhooks','merchant_orders'=>'merchant_orders','merchant_payment_history'=>'merchant_payment_history','system_logs'=>'system_logs','txn_audit'=>'transaction_admin_audit'] as $k=>$label):?><option value="<?=h($k)?>" <?=$dataNode===$k?'selected':''?>><?=h($label)?></option><?php endforeach;?></select></div><div><label>&nbsp;</label><button>Load node</button></div></form><div class="keybox" style="white-space:pre;overflow:auto;max-height:560px;font-size:11px"><?=h(json_encode($firebaseDataView, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}')?></div></section>
    <?php elseif ($tab === 'logs'): ?>
      <section class="panel"><div class="panelhead"><h2>Recent system and API errors</h2><span class="badge warn"><?=number_format(count($systemLogs))?> events</span></div><p>Logs omit raw SMS bodies, Firebase credentials and full API keys. Events are kept as best-effort Firebase audit records.</p><div class="tablewrap"><table><thead><tr><th>Time</th><th>Level</th><th>Category</th><th>Message</th><th>Route</th><th>HTTP</th><th>Device / Txn hint</th></tr></thead><tbody><?php if(!$systemLogs):?><tr><td colspan="7" class="empty">No error events recorded.</td></tr><?php else:foreach($systemLogs as $log):if(!is_array($log))continue;?><tr><td><?=!empty($log['created_at'])?h(date('d/m/Y H:i:s',(int)$log['created_at'])):'—'?></td><td><?=$badge(strtoupper((string)($log['level']??'INFO')),($log['level']??'')==='info')?></td><td><?=h((string)($log['category']??''))?></td><td class="wrap-cell"><?=h((string)($log['message']??''))?></td><td><?=h((string)($log['route']??''))?></td><td><?=number_format((int)($log['http_status']??0))?></td><td><small><?=h((string)($log['device_hint']??''))?> <?=h((string)($log['txn_hint']??''))?></small></td></tr><?php endforeach;endif;?></tbody></table></div><p class="sectionnote">A log write failure is also written to the container error log. Successful requests are not logged individually to limit Firebase overhead.</p></section>
    <?php elseif ($tab === 'devices'): ?>
      <section class="panel"><div class="panelhead"><h2>Connected Android installations</h2><span class="badge"><?=count($devices)?> total · <?=$devicesNeedAttention?> need attention</span></div><p>এক নজরে permission, heartbeat ও pending queue health। বর্তমানে মোট <?=$pendingQueueTotal?>টি payment SMS device queue-তে pending আছে। কোনো device key binding বা signer SHA-256 নেই; একই App Upload Key একাধিক device-এ ব্যবহার করা যায়।</p><div class="tablewrap"><table><thead><tr><th>Installation ID</th><th>Label</th><th>Model</th><th>Status</th><th>Last Login</th><th>Last Connect</th><th>Last Heartbeat</th><th>App Version</th><th>Android SDK</th><th>SIM Info</th><th>SMS</th><th>Notifications</th><th>Battery</th><th>Background</th><th>Network</th><th>Pending Queue</th><th>Location Sharing</th><th>Last Location</th><th>Last SMS Received</th><th>Last SMS Sync</th><th>Last Sync Error</th><th>Control</th></tr></thead><tbody><?php foreach($devices as $id=>$d):if(!is_array($d))continue;?><tr><td><?=h(substr((string)$id,0,18))?>…</td><td><?=h((string)($d['label']??''))?></td><td><?=h((string)($d['model']??''))?></td><td><?php $heartbeatAge = time() - (int)($d['last_heartbeat_at'] ?? 0); $deviceState = !empty($d['blocked']) ? 'BLOCKED' : ($heartbeatAge <= 180 && !empty($d['network_connected']) ? 'ONLINE' : ($heartbeatAge <= 600 ? 'SYNC ISSUE' : 'OFFLINE')); ?><?=$badge($deviceState,$deviceState==='ONLINE')?></td><td><?=!empty($d['last_login_at'])?h(date('d/m/Y H:i',(int)$d['last_login_at'])):'-'?></td><td><?=!empty($d['last_connect_at'])?h(date('d/m/Y H:i',(int)$d['last_connect_at'])):'-'?></td><td><?=!empty($d['last_heartbeat_at'])?h(date('d/m/Y H:i',(int)$d['last_heartbeat_at'])):'-'?></td><td><?=h((string)($d['app_version']??'-'))?></td><td><?=!empty($d['android_sdk'])?h((string)$d['android_sdk']):'-'?></td><td><?php if(!empty($d['permission_sim_info'])&&is_array($d['sim_info']??null)&&count($d['sim_info'])):?><?=number_format((int)($d['sim_count']??count($d['sim_info'])))?> SIM<?php foreach(array_slice($d['sim_info'],0,4) as $simRow):?><small class="muted"><?=h((string)($simRow['slot']??'?'))?> · <?=h((string)($simRow['carrier']??$simRow['label']??'SIM'))?></small><?php endforeach;?><?php else:?><?=$badge('NOT SHARED',false)?><?php endif;?></td><td><?=$badge(array_key_exists('permission_sms',$d)?(!empty($d['permission_sms'])?'GRANTED':'MISSING'):'UNKNOWN',array_key_exists('permission_sms',$d)&&!empty($d['permission_sms']))?></td><td><?=$badge(array_key_exists('permission_notifications',$d)?(!empty($d['permission_notifications'])?'ALLOWED':'BLOCKED'):'UNKNOWN',array_key_exists('permission_notifications',$d)&&!empty($d['permission_notifications']))?></td><td><?=$badge(array_key_exists('permission_battery_exempt',$d)?(!empty($d['permission_battery_exempt'])?'EXEMPT':'OPTIMIZED'):'UNKNOWN',array_key_exists('permission_battery_exempt',$d)&&!empty($d['permission_battery_exempt']))?></td><td><?=$badge(array_key_exists('background_restricted',$d)?(!empty($d['background_restricted'])?'RESTRICTED':'OK'):'UNKNOWN',array_key_exists('background_restricted',$d)&&empty($d['background_restricted']))?></td><td><?=$badge(array_key_exists('network_connected',$d)?(!empty($d['network_connected'])?'ONLINE':'OFFLINE'):'UNKNOWN',array_key_exists('network_connected',$d)&&!empty($d['network_connected']))?></td><td><?=number_format((int)($d['pending_queue_count']??0))?></td><td><?=$badge(!empty($d['location_sharing_enabled'])?'SHARING ON':'OFF',!empty($d['location_sharing_enabled']))?></td><td><?php if(!empty($d['location_sharing_enabled'])&&isset($d['location_latitude'],$d['location_longitude'])):$mapUrl='https://www.google.com/maps?q='.rawurlencode((string)$d['location_latitude'].','.(string)$d['location_longitude']);?><a class="btn secondary small" href="<?=h($mapUrl)?>" target="_blank" rel="noopener">View Map</a><small class="muted">±<?=h((string)round((float)($d['location_accuracy_m']??0)))?>m · <?=!empty($d['location_updated_at'])?h(date('d/m/Y H:i',(int)floor((int)$d['location_updated_at']/1000))):'—'?></small><?php elseif(!empty($d['location_sharing_enabled'])):?>Waiting for location fix<?php else:?>Not shared<?php endif;?></td><td><?=!empty($d['last_sms_received_at'])?h(date('d/m/Y H:i',(int)floor((int)$d['last_sms_received_at']/1000))):'—'?></td><td><?=!empty($d['last_sms_synced_at'])?h(date('d/m/Y H:i',(int)floor((int)$d['last_sms_synced_at']/1000))):'—'?></td><td class="wrap-cell"><?=h((string)($d['last_sync_error']??''))?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="device_toggle"><input type="hidden" name="device_id" value="<?=h((string)$id)?>"><input type="hidden" name="blocked" value="<?=empty($d['blocked'])?'1':'0'?>"><button class="<?=empty($d['blocked'])?'danger':'small'?> small"><?=empty($d['blocked'])?'Block':'Unblock'?></button></form></td></tr><?php endforeach;?></tbody></table></div></section>
    <?php elseif ($tab === 'updates'): ?>
      <section class="panel"><div class="panelhead"><h2>Publish Android App Update</h2><span class="badge good">APK update channel</span></div><p>Signed APK upload করলে app-এর ডান পাশের ⋮ menu-তে লাল update indicator দেখাবে। Package name <code><?=h(pb_android_package_name())?></code> হতে হবে। APK-এর Version Code ও Version Name manifest থেকে স্বয়ংক্রিয় পড়া হবে; যেকোনো valid Version Code upload করা যাবে। ফোনে in-place update করতে Version Code installed app-এর চেয়ে বেশি এবং signing certificate একই হতে হবে। ২২ MB বা তার চেয়ে বড় APK-ও upload করা যাবে।</p><div class="grid2"><div><div class="stat"><div class="label">CURRENT PUBLISHED VERSION</div><div class="value blue"><?=h((string)($publishedRelease['version_name']??'Not published'))?></div><div class="hint">Version Code: <?=number_format((int)($publishedRelease['version_code']??0))?> · <?=!empty($publishedRelease['enabled'])?'Enabled':'No active release'?></div></div><p>APK SHA-256: <code><?=h((string)($publishedRelease['sha256']??'—'))?></code></p><p>File size: <?=!empty($publishedRelease['size_bytes'])?h(number_format((int)$publishedRelease['size_bytes']/1048576,2).' MB'):'—'?></p><p>Last published: <?=!empty($publishedRelease['published_at'])?h(date('d/m/Y H:i',(int)$publishedRelease['published_at'])):'—'?></p><form method="post" onsubmit="return confirm('Remove the currently published APK and disable app updates? Existing installed apps will remain installed.')"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="delete_app_release"><input type="hidden" name="version_code" value="<?=h((string)($publishedRelease['version_code']??0))?>"><button class="danger" <?=empty($publishedRelease['version_code'])?'disabled':''?>>Delete current published APK</button></form></div><div><form id="appUpdateForm" method="get" data-csrf="<?=h($csrf)?>"><noscript><p class="notice warning">JavaScript must be enabled to upload APK files in small parts. No whole-file PHP upload is used.</p></noscript><label>Version Code</label><input value="Read automatically from the APK manifest" readonly><label>Version Name (optional · APK manifest fallback)</label><input name="version_name" maxlength="32" placeholder="e.g. 3.1.2"><label>Minimum supported Version Code (0 = no minimum)</label><input type="number" name="min_supported_version" min="0" value="0"><label>Release notes</label><textarea name="release_notes" rows="3" maxlength="1200" placeholder="Bug fixes and improvements"></textarea><label>APK file (up to 128 MB · chunked upload · package name must be <?=h(pb_android_package_name())?>)</label><input type="file" name="apk" accept=".apk,application/vnd.android.package-archive" required><button type="submit" disabled style="margin-top:12px">Upload, Verify &amp; Publish</button><div id="apkUploadProgress" style="display:none;margin-top:14px;background:#1b2b42;border-radius:12px;overflow:hidden;height:12px"><div id="apkUploadBar" style="height:100%;width:0%;background:linear-gradient(90deg,#21bd9a,#5f9dff)"></div></div><p id="apkUploadStatus" class="sectionnote" aria-live="polite">The APK is sent in 256 KB parts, so the complete APK does not need to fit PHP upload_max_filesize or post_max_size in one request. Each part is read back from the single Firebase database. Final publishing checks package name <?=h(pb_android_package_name())?> and calculates whole-file SHA-256 and size.</p></form></div></div></section>
      <section class="panel"><div class="panelhead"><h2>Uploaded App Versions</h2><span class="badge"><?=count($publishedReleases)?> versions</span></div><div class="tablewrap"><table><thead><tr><th>Version</th><th>Code</th><th>File Size</th><th>SHA-256</th><th>Published</th><th>Status</th><th>Action</th></tr></thead><tbody><?php if(!$publishedReleases):?><tr><td colspan="7" class="empty">No version archive yet. New verified uploads will appear here.</td></tr><?php else:foreach($publishedReleases as $code=>$release):if(!is_array($release))continue;?><tr><td><?=h((string)($release['version_name']??''))?></td><td><?=number_format((int)$code)?></td><td><?=number_format((int)($release['size_bytes']??0)/1048576,2)?> MB</td><td class="wrap-cell"><?=h(substr((string)($release['sha256']??''),0,20))?>…</td><td><?=!empty($release['published_at'])?h(date('d/m/Y H:i',(int)$release['published_at'])):'—'?></td><td><?=$badge(empty($release['enabled'])?'DELETED':((int)($publishedRelease['version_code']??0)===(int)$code?'LATEST':'ARCHIVED'),!empty($release['enabled'])&&(int)($publishedRelease['version_code']??0)===(int)$code)?></td><td><form method="post" onsubmit="return confirm('Permanently delete this APK file?')"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="delete_app_release"><input type="hidden" name="version_code" value="<?=h((string)$code)?>"><button class="danger small">Delete APK</button></form></td></tr><?php endforeach;endif;?></tbody></table></div><p class="sectionnote">Every valid <?=h(pb_android_package_name())?> APK is accepted and the most recently uploaded release becomes the current update target. Android itself only installs an in-place update when the APK Version Code is higher than the installed app and the signing certificate matches.</p></section>
      <script>(function(){var f=document.getElementById('appUpdateForm');if(!f)return;var chunkSize=0;function request(fields,blob,onProgress){return new Promise(function(resolve,reject){var data=new FormData();Object.keys(fields).forEach(function(k){data.append(k,fields[k]);});if(blob)data.append('chunk',blob,'apk-part.bin');var x=new XMLHttpRequest();x.open('POST',location.pathname+'?tab=updates',true);x.onload=function(){var obj=null;try{obj=JSON.parse(x.responseText||'{}');}catch(e){}if(x.status>=200&&x.status<300&&obj&&obj.ok)resolve(obj);else reject(new Error(obj&&obj.message?obj.message:'Server upload failed (HTTP '+x.status+').'));};x.onerror=function(){reject(new Error('Network/DNS error during this APK part.'));};if(onProgress)x.upload.onprogress=onProgress;x.send(data);});}async function retry(fields,blob,progress){var last;for(var n=0;n<3;n++){try{return await request(fields,blob,progress);}catch(e){last=e;if(n<2)await new Promise(function(r){setTimeout(r,500*(n+1));});}}throw last;}f.addEventListener('submit',async function(e){e.preventDefault();var file=f.querySelector('input[type=file]').files[0];var status=document.getElementById('apkUploadStatus');var wrap=document.getElementById('apkUploadProgress');var bar=document.getElementById('apkUploadBar');var button=f.querySelector('button[type=submit],button:not([type])');if(!file){status.textContent='Select an APK file first.';return;}if(file.size<1000||file.size>128*1024*1024){status.textContent='APK must be between 1 KB and 128 MB.';return;}var csrf=f.getAttribute('data-csrf')||'';wrap.style.display='block';bar.style.width='0%';if(button)button.disabled=true;try{status.textContent='Starting secure upload…';var begin=await retry({action:'begin_app_upload',csrf:csrf,file_size:String(file.size),file_name:file.name},null);var id=begin.upload_id;chunkSize=Number(begin.chunk_size)||0;if(chunkSize<32768||chunkSize>256*1024)throw new Error('Server returned an invalid APK chunk size. Reload the page and retry.');var total=Number(begin.chunk_count)||Math.ceil(file.size/chunkSize);if(total!==Math.ceil(file.size/chunkSize))throw new Error('APK chunk plan does not match file size.');status.textContent='Uploading APK in '+total+' small parts…';var sent=0;for(var i=0;i<total;i++){var from=i*chunkSize;var to=Math.min(file.size,from+chunkSize);var part=file.slice(from,to);var base={action:'upload_app_chunk',csrf:csrf,upload_id:id,chunk_no:String(i)};status.textContent='Uploading APK part '+(i+1)+' of '+total+'…';await retry(base,part,function(ev){if(ev.lengthComputable){var pct=Math.min(99,Math.round(((sent+ev.loaded)/file.size)*100));bar.style.width=pct+'%';status.textContent='Uploading APK: '+pct+'% ('+((sent+ev.loaded)/1048576).toFixed(2)+' / '+(file.size/1048576).toFixed(2)+' MB)';}});sent+=part.size;var pct=Math.min(99,Math.round(sent/file.size*100));bar.style.width=pct+'%';status.textContent='Uploaded '+(i+1)+' / '+total+' parts · '+(sent/1048576).toFixed(2)+' MB';}status.textContent='All parts uploaded. Reassembling APK and checking package name…';var finish=await retry({action:'finish_app_upload',csrf:csrf,upload_id:id,version_name:f.querySelector('[name=version_name]').value,min_supported_version:f.querySelector('[name=min_supported_version]').value,release_notes:f.querySelector('[name=release_notes]').value},null);bar.style.width='100%';status.textContent='Published successfully: '+finish.version_name+' · '+(finish.size_bytes/1048576).toFixed(2)+' MB. SHA-256 and package name verified.';setTimeout(function(){location.reload();},1200);}catch(err){status.textContent='Upload failed: '+(err&&err.message?err.message:'Unknown error');}finally{if(button)button.disabled=false;}});var submitBtn=f.querySelector('button[type=submit]');if(submitBtn)submitBtn.disabled=false;})();</script>
    <?php elseif ($tab === 'pages'): ?>
      <section class="panel"><div class="panelhead"><h2>Checkout Pages</h2><span class="badge good">MULTI-WEBSITE</span></div><p>প্রতিটি Website-এর জন্য আলাদা numbered hosted checkout profile তৈরি করুন। Method, receiving number, logo, instructions, allowed domain ও page enable/disable আলাদাভাবে নিয়ন্ত্রণ করুন। একই PBM Merchant API Key একাধিক page-এ assign করা যাবে; প্রতিটি request-এর checkout_page slug দিয়ে সাইট নির্বাচন হবে। নতুন session নতুন settings snapshot নেবে; আগে তৈরি হওয়া payment link expiry পর্যন্ত আগের number/settings ব্যবহার করবে।</p><div class="stats"><div class="stat"><div class="label">TOTAL PAGES</div><div class="value blue"><?=number_format(count($checkoutProfiles))?></div></div><div class="stat"><div class="label">ACTIVE PAGES</div><div class="value mint"><?=number_format(count(array_filter($checkoutProfiles,static function($p){return is_array($p)&&!empty($p['enabled']);})))?></div></div><div class="stat"><div class="label">DISABLED PAGES</div><div class="value amber"><?=number_format(count($checkoutProfiles)-count(array_filter($checkoutProfiles,static function($p){return is_array($p)&&!empty($p['enabled']);})))?></div></div></div></section>
      <section class="panel"><details class="checkout-api-guide"><summary style="cursor:pointer;font-size:15px;font-weight:700;color:#34c7a2">Checkout API · Integration guide &amp; examples</summary><div style="padding-top:14px">
        <p><strong>Integration flow:</strong> প্রতিটি website-এর জন্য আলাদা page তৈরি ও enable করুন → API &amp; Keys-এ একটি PBM Merchant API key তৈরি করে একাধিক page assign করুন → প্রতিটি site-এর server-side request-এ সেই page-এর slug <code>checkout_page</code> পাঠান → returned <code>payment_url</code>-এ customer-কে পাঠান → signed webhook অথবা PBM status API দিয়ে PAID নিশ্চিত করুন। একাধিক page assign করা থাকলে <code>checkout_page</code> বাধ্যতামূলক; key নিজে থেকেই কোনো website অনুমান করে না।</p>
        <p class="sectionnote">Base URL: <code><?=h($publicBaseUrl)?></code> · Authentication: <code>X-API-Key: PBM_...</code> or <code>Authorization: Bearer PBM_...</code>. Keep the PBM key and webhook secret on your server only. Never add them to browser JavaScript, public source code or an Android APK.</p>
        <p class="sectionnote">Checkout URL ঠিকভাবে খোলার জন্য Altare Environment-এ <code>PB_PUBLIC_BASE_URL=https://payment-gateway.go.altare.global</code> সেট করুন। Website-এ সাধারণ link/redirect ব্যবহার করুন; iframe চাইলে উপরের Allowed website domains-এ merchant domain যোগ করুন। পুরোনো link-এর session settings snapshot পুরোনো allowlist ধরে রাখতে পারে, তাই domain যোগ করার পর নতুন Payment URL তৈরি করুন।</p>
        <h3 style="margin-top:16px">Telegram Bot · Pay Button</h3>
        <div class="keybox" style="white-space:pre-wrap;overflow-wrap:anywhere">payment = requests.post(
    BASE_URL + "/api/geteway/create-payment",
    headers={"X-API-Key": PBM_KEY, "Content-Type": "application/json"},
    json={
        "checkout_page": "main-store",
        "order_id": invoice_id,
        "user_id": str(update.effective_user.id),
        "amount": amount,
        "currency": "BDT"
    },
    timeout=20
).json()

if not payment.get("status") or not payment.get("payment_url"):
    raise RuntimeError(payment.get("message", "Payment link could not be created"))

button = InlineKeyboardButton("Pay Now", url=payment["payment_url"])
reply_markup = InlineKeyboardMarkup([[button]])</div>
        <p class="sectionnote">এখানে BASE_URL ও PBM_KEY Bot-এর server environment থেকে নিন। Customer-কে শুধু Gateway response-এর <code>payment_url</code> দিন; <code>{trackingNumber}</code> নিজে তৈরি বা অনুমান করবেন না। Normal Telegram URL button iframe নয়, তাই Allowed Domains লাগবে না।</p>
        <h3 style="margin-top:16px">Website · normal link / redirect</h3>
        <div class="keybox" style="white-space:pre-wrap;overflow-wrap:anywhere">$paymentUrl = $gatewayResponse['payment_url'];
header('Location: ' . $paymentUrl, true, 303);
exit;</div>
        <p class="sectionnote">PBM key কেবল Website-এর server environment-এ রাখুন। Browser JavaScript, HTML source, Telegram message বা Android APK-তে রাখবেন না।</p>
        <div class="tablewrap"><table><thead><tr><th>Method</th><th>Endpoint</th><th>Authentication / Purpose</th><th>Action</th></tr></thead><tbody>
          <tr><td>POST</td><td><code>/api/geteway/test-request</code></td><td>PBM · X-API-Key / Bearer</td><td>Read-only payment payload validation; no payment session/index is created (rate-limit counter may update).</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/test-request')">Copy</button></td></tr>
      <tr><td>POST</td><td><code>/api/geteway/create-payment</code></td><td>Create a payment session; returns one unique <code>payment_url</code> and <code>pp_id</code>.</td></tr>
          <tr><td>POST</td><td><code>/api/geteway/verify-payment</code></td><td>Verify a session using <code>pp_id</code>.</td></tr>
          <tr><td>GET</td><td><code>/api/geteway/status?pp_id=...</code></td><td>Read current payment status.</td></tr>
          <tr><td>POST</td><td><code>/api/geteway/transaction-status</code></td><td>v1 lookup by <code>invoice_number</code>/<code>order_id</code>; shared multi-page keys also send <code>checkout_page</code>.</td></tr>
          <tr><td>POST</td><td><code>/api/geteway/v2/transaction-status</code></td><td>v2 lookup by <code>trxId</code> or <code>trx_id</code>.</td></tr>
          <tr><td>POST</td><td><code>/api/geteway/cancel-payment</code></td><td>Cancel an open session.</td></tr>
          <tr><td>POST</td><td><code>/api/geteway/refund-payment</code></td><td>Create a manual Admin-reviewed refund request; no automatic payout.</td></tr>
          <tr><td>GET</td><td><code>/pay?trackingNumber={trackingNumber}</code></td><td>Single customer link; opens checkout in a browser, Telegram or app.</td></tr>
          <tr><td>GET</td><td><code>/pay?trackingNumber={trackingNumber}</code> + <code>X-PB-Checkout-Action: status</code></td><td>Same URL path for live customer status.</td></tr>
          <tr><td>POST</td><td><code>/pay?trackingNumber={trackingNumber}</code> + <code>X-PB-Checkout-Action: verify</code></td><td>Same URL path for TxnID verification.</td></tr>
        </tbody></table></div>
        <h3 style="margin-top:16px">PHP server-side example</h3>
        <div class="keybox" style="white-space:pre-wrap;overflow-wrap:anywhere">&lt;?php
$baseUrl = '<?=h($publicBaseUrl)?>';
$merchantKey = getenv('PAYMENT_GATEWAY_PBM_KEY');
$order = loadTrustedOrderFromYourDatabase($orderId);
$payload = [
    'checkout_page' => 'main-store',
    'order_id' => (string)$order['id'],
    'user_id' => (string)$order['user_id'],
    'amount' => (float)$order['total_amount'],
    'currency' => 'BDT',
    'customer_name' => (string)$order['customer_name'],
    'customer_mobile' => (string)$order['mobile'],
    'return_url' => 'https://merchant.example/payment-return',
    'cancel_url' => 'https://merchant.example/payment-cancel',
    'webhook_url' => 'https://merchant.example/payment-webhook',
    'description' => 'Order payment'
];
$ch = curl_init($baseUrl . '/api/geteway/create-payment');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-API-Key: ' . $merchantKey],
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_TIMEOUT => 25
]);
$response = curl_exec($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
if ($response === false || $httpCode &lt; 200 || $httpCode &gt;= 300) throw new RuntimeException('Payment session could not be created.');
$result = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
if (empty($result['payment_url']) || empty($result['pp_id'])) throw new RuntimeException('Gateway response is incomplete.');
header('Location: ' . $result['payment_url'], true, 303);
exit;</div>
        <p class="sectionnote">Calculate the amount from your own trusted order database, not the customer’s browser. A return URL is not payment proof. Mark the order paid only after server-side status verification or a valid HMAC-signed <code>payment.paid</code> webhook, using idempotent order updates. Refund requests are recorded for manual Admin payout; automatic MFS disbursement is not included.</p>
      </div></details></section>
      <section class="panel"><details class="checkout-create-panel"><summary style="cursor:pointer;font-weight:800;font-size:15px">＋ Create a new checkout page</summary><div style="padding-top:14px"><?php admin_checkout_page_form($csrf,'create_checkout_page',[]); ?></div></details></section>
      <?php $requestedEditId=strtolower(trim((string)($_GET['edit_page']??''))); if($requestedEditId!=='' && isset($checkoutProfiles[$requestedEditId]) && is_array($checkoutProfiles[$requestedEditId])): $editingProfile=$checkoutProfiles[$requestedEditId]; $editingProfile['id']=$requestedEditId; ?><section class="panel"><div class="panelhead"><h2>Edit checkout page · <?=h((string)($editingProfile['name']??''))?></h2><a class="secondary small" href="?tab=pages">Back to page list</a></div><?php admin_checkout_page_form($csrf,'update_checkout_page',$editingProfile); ?></section><?php endif; ?>
      <?php if (!$checkoutProfiles): ?><section class="panel empty">No checkout pages have been created yet.</section><?php else: ?><section class="panel"><div class="panelhead"><h2>Checkout pages</h2><span class="badge"><?=number_format(count($checkoutProfiles))?> pages</span></div><input id="checkoutPageSearch" type="search" placeholder="Search by website, page name or URL slug"><div class="sectionnote">প্রতিটি পেজ আলাদাভাবে numbered। পেজ edit করলে শুধু ওই পেজের editor load হবে; logo, number, method, SMS sender, QR ও API binding আলাদাভাবে update করতে পারবেন।</div></section><div class="checkout-page-grid"><?php $pageIndex=0; foreach ($checkoutProfiles as $profileId=>$profileRow): if (!is_array($profileRow)) continue; $pageIndex++; $profileRow['id']=(string)$profileId; $pageUrl=$paymentUrlReady?$publicBaseUrl.'/pay?trackingNumber={trackingNumber}':''; $htmlPayLink=$paymentUrlReady?'<a href="'.$pageUrl.'">Pay Now</a>':''; $boundKeys=[]; foreach($verifyKeys as $keyHash=>$keyRow){if(!is_array($keyRow)||empty($keyRow['merchant_api_enabled']))continue;$assignedIds=is_array($keyRow['checkout_profile_ids']??null)?$keyRow['checkout_profile_ids']:array_filter([(string)($keyRow['checkout_profile_id']??'')]);if(in_array((string)$profileId,array_map('strval',$assignedIds),true))$boundKeys[]=(string)($keyRow['label']??$keyRow['key_hint']??$keyHash);} ?>
        <section class="panel checkout-page-card" data-search="<?=h(u_lower((string)($profileRow['name']??'').' '.(string)($profileRow['slug']??'').' '.implode(' ',is_array($profileRow['allowed_domains']??null)?$profileRow['allowed_domains']:[])))?>"><div class="panelhead"><div style="display:flex;align-items:center;gap:12px;min-width:0"><span class="page-index" style="display:grid;place-items:center;min-width:44px;height:42px;border-radius:12px;background:#17263c;color:#57d2b3;font-size:15px;font-weight:900">#<?=h(str_pad((string)$pageIndex,2,'0',STR_PAD_LEFT))?></span><div><h2><?=h((string)($profileRow['name']??'Checkout page'))?></h2><div class="sub"><?=h((string)($profileRow['slug']??''))?></div></div></div><?=$badge(!empty($profileRow['enabled'])?'ACTIVE':'DISABLED',!empty($profileRow['enabled']))?></div>
          <div class="keybox"><div class="muted" style="font:800 10px system-ui;letter-spacing:.7px;margin-bottom:7px">ONE CUSTOMER PAYMENT URL · GET</div><div style="display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap"><span><?= $paymentUrlReady ? h($pageUrl) : 'Public Gateway URL is not configured' ?></span><?php if($paymentUrlReady): ?><button type="button" class="secondary small" data-copy="<?=h($pageUrl)?>" onclick="copyTextValue(this.dataset.copy)">Copy URL Pattern</button><?php endif; ?></div><p class="sectionnote">এটি URL format। প্রতিটি payment তৈরি হলে API response-এ এর বদলে একটি পূর্ণ unique <code>payment_url</code> পাওয়া যাবে। সেই পূর্ণ URL সরাসরি Telegram Inline Button, Website বা App-এ ব্যবহার করতে হবে।</p></div>
          <?php if($paymentUrlReady): ?><div class="row" style="justify-content:flex-end"><button type="button" class="secondary small" data-copy="<?=h($htmlPayLink)?>" onclick="copyTextValue(this.dataset.copy)">Copy HTML Pay Button Pattern</button></div><?php endif; ?>
          <p class="sectionnote">একই <code>https://.../pay?trackingNumber={trackingNumber}</code> link GET করলে Checkout page খুলবে, ওই link-এ status GET ও verification POST-ও হবে। কোনো আলাদা verify URL প্রয়োজন নেই।</p>
          <p class="sectionnote">Allowed domains: <?=h(implode(', ',is_array($profileRow['allowed_domains']??null)?$profileRow['allowed_domains']:[])) ?: 'Not restricted by profile'?> · Assigned keys: <?=h(implode(', ',$boundKeys) ?: 'No key assigned')?></p>
          <div class="row" style="justify-content:space-between;flex-wrap:wrap"><form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="toggle_checkout_page"><input type="hidden" name="profile_id" value="<?=h((string)$profileId)?>"><button class="<?=!empty($profileRow['enabled'])?'danger':'secondary'?> small"><?=!empty($profileRow['enabled'])?'Disable new payments':'Enable page'?></button></form><div class="row" style="gap:8px;flex-wrap:wrap"><a class="secondary small" href="?tab=pages&amp;edit_page=<?=h((string)$profileId)?>">Edit logo, numbers &amp; methods</a><a class="small" href="?tab=preview&amp;page_id=<?=h((string)$profileId)?>" rel="nofollow">Live Preview · Secure</a></div></div>
        </section>
      <?php endforeach; ?></div><script>(function(){var input=document.getElementById('checkoutPageSearch');if(!input)return;var cards=[].slice.call(document.querySelectorAll('.checkout-page-card'));input.addEventListener('input',function(){var q=(input.value||'').toLowerCase().trim();cards.forEach(function(card){card.hidden=q!==''&&(card.getAttribute('data-search')||'').indexOf(q)===-1;});});})();</script><?php endif; ?>
      <section class="panel"><div class="panelhead"><h2>Generated Payment URLs</h2><span class="badge"><?=number_format(count($checkoutSessions))?> recent</span></div><p>প্রতিটি Create Payment API request-এর জন্য আলাদা cryptographically-random tracking token তৈরি হয়। এই একই পূর্ণ GET link Telegram Inline Button, Website বা App-এ দিন। User ID, Invoice ID, Amount এবং Merchant reference ওই token-এর Firebase session-এর সঙ্গে বাঁধা থাকে।</p><div class="field" style="max-width:520px;margin:12px 0"><label for="paymentLinkSearch">Find payment by invoice, user ID, customer, TxnID or token</label><input id="paymentLinkSearch" type="search" placeholder="Search invoice / user / TxnID / status"></div><div class="tablewrap"><table id="generatedPaymentTable"><thead><tr><th>Created</th><th>Invoice / Order</th><th>User ID</th><th>Customer</th><th>Amount</th><th>Status</th><th>Method</th><th>TxnID</th><th>Tracking</th><th>Payment URL</th><th>Action</th></tr></thead><tbody><?php if(!$checkoutSessions):?><tr><td colspan="11" class="empty">Create a payment through the Merchant API; its generated URL will appear here.</td></tr><?php else:foreach($checkoutSessions as $sessionHash=>$checkoutRow):if(!is_array($checkoutRow))continue;$paymentToken=(string)($checkoutRow['payment_id']??'');$validPaymentToken=preg_match('/^[a-f0-9]{64}$/',$paymentToken)===1;$actualPayUrl=($paymentUrlReady && $validPaymentToken)?$publicBaseUrl.'/pay?trackingNumber='.rawurlencode($paymentToken):'';$invoiceValue=(string)($checkoutRow['invoice_id']??$checkoutRow['order_id']??'');$userValue=(string)($checkoutRow['external_user_id']??'');$customerValue=(string)($checkoutRow['customer_name']??'');$txnValue=(string)($checkoutRow['verified_txn_id']??'');$methodValue=(string)($checkoutRow['verified_method']??'');$statusValue=(string)($checkoutRow['status']??'unknown');$merchantReference=(string)($checkoutRow['metadata']['reference']??($checkoutRow['metadata']['merchant_reference']??''));$searchValue=strtolower(implode(' ',[$invoiceValue,$userValue,$customerValue,$merchantReference,$txnValue,$methodValue,$statusValue,$paymentToken]));?><tr data-payment-search="<?=h($searchValue)?>"><td><?=!empty($checkoutRow['created_at'])?h(date('d/m/Y H:i',(int)$checkoutRow['created_at'])):'—'?></td><td><?=h($invoiceValue)?></td><td><?=h($userValue)?></td><td><?=h($customerValue)?></td><td><?=h(money((float)($checkoutRow['amount']??0)))?></td><td><?=$badge(strtoupper($statusValue),$statusValue==='paid')?></td><td><?=h($methodValue!==''?strtoupper($methodValue):'—')?></td><td><?=h($txnValue!==''?$txnValue:'—')?></td><td><code><?=h($validPaymentToken?substr($paymentToken,0,12):'—')?></code></td><td class="wrap-cell"><?= $actualPayUrl!=='' ? h($actualPayUrl) : (!$paymentUrlReady && $validPaymentToken ? 'Public Gateway URL is not configured' : 'Link unavailable for this legacy record') ?></td><td><?php if($actualPayUrl!==''):?><div class="row"><button type="button" class="secondary small" data-copy="<?=h($actualPayUrl)?>" onclick="copyTextValue(this.dataset.copy)">Copy URL</button><a class="secondary small" target="_blank" rel="noopener noreferrer" href="<?=h($actualPayUrl)?>">Check / Open</a></div><?php else:?><span class="muted">—</span><?php endif;?></td></tr><?php endforeach;endif;?></tbody></table></div><p id="paymentLinkNoMatch" class="empty" hidden>No matching payment was found in the latest 100 sessions.</p><script>(function(){var input=document.getElementById('paymentLinkSearch'),table=document.getElementById('generatedPaymentTable'),empty=document.getElementById('paymentLinkNoMatch');if(!input||!table)return;input.addEventListener('input',function(){var q=input.value.toLowerCase().trim(),visible=0;table.querySelectorAll('tbody tr[data-payment-search]').forEach(function(row){var show=!q||(row.getAttribute('data-payment-search')||'').indexOf(q)!==-1;row.hidden=!show;if(show)visible++;});if(empty)empty.hidden=visible!==0;});})();</script></section>
    <?php elseif ($tab === 'payments'): ?>
      <section class="panel"><div class="panelhead"><h2>Legacy global checkout settings</h2><?=$badge(!empty($hostedCheckout['enabled'])?'ENABLED':'DISABLED',!empty($hostedCheckout['enabled']))?></div><p>এই tab পুরোনো unassigned PBM key ও backward compatibility-এর জন্য রাখা হয়েছে। নতুন website/page তৈরি, logo, number, Personal/Agent, QR এবং domain আলাদাভাবে পরিচালনা করতে <a href="?tab=pages">Checkout Pages</a> ব্যবহার করুন। একই PBM key একাধিক page-এ assign করা যাবে। নতুন integration-এর জন্য এই দীর্ঘ global form ব্যবহার করার প্রয়োজন নেই।</p><p class="sectionnote">Legacy global configuration Firebase-এ রাখা আছে; এখানে পরিবর্তন না করলেও page-specific checkout প্রভাবিত হবে না।</p></section>
      <details class="panel"><summary style="cursor:pointer;font-weight:800;color:#f1bd62">Open legacy global settings (old integrations only)</summary><div style="padding-top:14px">
      <form method="post">
        <input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="save_hosted_checkout">
        <section class="panel"><div class="panelhead"><h2>Checkout branding & verification</h2><span class="badge">SERVER-SIDE SETTINGS</span></div>
          <div class="checkitem"><label><input type="checkbox" name="checkout_enabled" <?=!empty($hostedCheckout['enabled'])?'checked':''?>>Enable Hosted Checkout API and payment page</label></div>
          <div class="grid2">
            <div><label>Brand / Merchant name</label><input name="brand_name" maxlength="80" value="<?=h((string)$hostedCheckout['brand_name'])?>" placeholder="Your Business Name"></div>
            <div><label>Logo URL (optional · HTTPS only)</label><input type="url" name="logo_url" value="<?=h((string)$hostedCheckout['logo_url'])?>" placeholder="https://yourdomain.com/logo.png"></div>
          </div>
          <label>Payment instructions shown to customers</label><textarea name="payment_note" rows="2" maxlength="500"><?=h((string)$hostedCheckout['payment_note'])?></textarea>
          <div class="grid2">
            <div><label>SMS sync wait seconds (0–60)</label><input type="number" name="wait_seconds" min="0" max="60" value="<?=h((string)$hostedCheckout['wait_seconds'])?>"></div>
            <div><label>Firebase polling interval (500–3000 ms)</label><input type="number" name="poll_interval_ms" min="500" max="3000" step="50" value="<?=h((string)$hostedCheckout['poll_interval_ms'])?>"></div>
          </div>
          <p class="sectionnote">Hosted Checkout always checks the server-owned session amount, selected payment method and TxnID, and accepts only incoming (credit) payment records. Customer phone number, email, WhatsApp and sender-number collection are disabled.</p>
        </section>
        <section class="panel"><div class="panelhead"><h2>Payment accounts</h2><span class="badge">bKash · Nagad · Rocket</span></div>
          <div class="grid3">
          <?php foreach (['bkash'=>'bKash','nagad'=>'Nagad','rocket'=>'Rocket'] as $method=>$methodLabel): $methodCfg=$hostedCheckout['methods'][$method]??[]; ?>
            <details class="panel" style="margin:0;padding:14px;background:#0b1728">
              <summary style="cursor:pointer;list-style:inside;font-weight:800;display:flex;align-items:center;justify-content:space-between"><span><?=h($methodLabel)?></span><span class="badge <?=!empty($methodCfg['enabled'])?'good':''?>"><?=!empty($methodCfg['enabled'])?'ON':'OFF'?></span></summary>
              <div style="padding-top:9px">
              <div class="checkitem"><label><input type="checkbox" name="<?=$method?>_enabled" <?=!empty($methodCfg['enabled'])?'checked':''?>>Enable <?=h($methodLabel)?></label></div>
              <label>Display name</label><input name="<?=$method?>_display_name" maxlength="40" value="<?=h((string)($methodCfg['display_name']??$methodLabel))?>">
              <?php foreach (['personal'=>'Personal','agent'=>'Agent'] as $accountType=>$accountLabel): $accountCfg=$methodCfg['accounts'][$accountType]??[]; ?>
                <div class="checkitem" style="margin-top:12px"><label><input type="checkbox" name="<?=$method?>_<?=$accountType?>_enabled" <?=!empty($accountCfg['enabled'])?'checked':''?>>Enable <?=h($accountLabel)?> account</label></div>
                <label><?=h($accountLabel)?> recipient number</label><input name="<?=$method?>_<?=$accountType?>_number" maxlength="40" value="<?=h((string)($accountCfg['number']??''))?>" placeholder="01XXXXXXXXX">
                <label>Display serial (smaller number appears first)</label><input type="number" min="1" max="999" name="<?=$method?>_<?=$accountType?>_order" value="<?=h((string)($accountCfg['sort_order']??1))?>">
                <label>Collector SIM phone number (optional)</label><input name="<?=$method?>_<?=$accountType?>_collector_sim_number" maxlength="40" value="<?=h((string)($accountCfg['collector_sim_number']??''))?>" placeholder="017XXXXXXXX or +88017XXXXXXXX; leave blank if unused"><small class="muted">Optional. If not a valid Bangladesh mobile number, this field is ignored and will not block checkout setup.</small>
                <label><?=h($accountLabel)?> instructions (optional)</label><textarea name="<?=$method?>_<?=$accountType?>_instructions" rows="2" maxlength="500" placeholder="Open app → Send Money / Agent payment"><?=h((string)($accountCfg['instructions']??''))?></textarea>
              <?php endforeach; ?>
              </div>
            </details>
          <?php endforeach; ?>
          </div>
          <p class="sectionnote">প্রতিটি enabled account-এর serial 1–999 দিন। ছোট serial আগে দেখাবে; একই serial হলে bKash → Nagad → Rocket এবং Personal → Agent ক্রমে দেখাবে। Account type হিসেবে Personal অথবা Agent নির্ধারণ করুন। Customer পেজে Support tab দেখানো হয় না। এখানে কোনো secret API key বা OTP রাখা হয় না।</p>
        </section>
        <section class="panel"><div class="panelhead"><h2>SMS sender ID verification</h2><span class="badge warn">EXACT ALLOWLIST</span></div>
          <p>Android SMS-এর প্রকৃত originating address এখানে হুবহু দিন। উদাহরণ: <code>bKash</code>, <code>16247</code>, <code>NAGAD</code>, <code>DBBL</code>। কমা দিয়ে একাধিক sender ID লিখতে পারবেন। তালিকায় না থাকলে SMS Admin-এর SMS তালিকায় থাকবে, কিন্তু payment transaction তৈরি হবে না এবং Checkout Paid হবে না। Provider-এর sender ID SIM/route অনুযায়ী আলাদা হতে পারে—আপনার Collector ফোনে যে ID দেখা যায় সেটিই দিন।</p>
          <div class="grid3">
            <?php foreach (['bkash'=>'bKash','nagad'=>'Nagad','rocket'=>'Rocket'] as $senderMethod=>$senderLabel): ?>
              <div><label><?=h($senderLabel)?> allowed SMS sender IDs</label><input name="<?=$senderMethod?>_sms_senders" maxlength="800" value="<?=h(implode(', ', (array)($hostedCheckout['sms_sender_allowlist'][$senderMethod] ?? [])))?>" placeholder="<?=h(strtoupper($senderMethod))?>, short code"></div>
            <?php endforeach; ?>
          </div>
          <p class="sectionnote">Backend raw SMS body থেকে Amount, TrxID, payment type ও credit/debit আবার parse করে। Android থেকে পাঠানো amount/direction একা বিশ্বাস করা হয় না। OTP/PIN/security SMS বাদ থাকে।</p>
        </section>
        <details class="panel"><summary style="cursor:pointer;font-weight:800;display:flex;align-items:center;justify-content:space-between"><span>Bangla QR · Static Merchant QR</span><span class="badge">ACQUIRER-ISSUED QR</span></summary>
          <div style="padding-top:12px">
          <?php $qrAdmin = is_array($hostedCheckout['bangla_qr'] ?? null) ? $hostedCheckout['bangla_qr'] : []; ?>
          <div class="checkitem"><label><input type="checkbox" name="qr_enabled" <?=!empty($qrAdmin['enabled'])?'checked':''?>>Enable Bangla QR checkout option</label></div>
          <label>Bangla QR image URL (HTTPS)</label><input type="url" name="qr_image_url" maxlength="2048" value="<?=h((string)($qrAdmin['image_url']??''))?>" placeholder="https://your-domain.com/your-acquirer-issued-bangla-qr.png">
          <div class="grid2">
            <div><label>Merchant name shown below QR</label><input name="qr_merchant_name" maxlength="80" value="<?=h((string)($qrAdmin['merchant_name']??''))?>" placeholder="Must match your acquirer record"></div>
            <div><label>Display serial</label><input type="number" min="1" max="999" name="qr_sort_order" value="<?=h((string)($qrAdmin['sort_order']??99))?>"></div>
          </div>
          <label>QR payment instructions</label><textarea name="qr_instructions" rows="3" maxlength="500"><?=h((string)($qrAdmin['instructions']??''))?></textarea>
          <p class="sectionnote">এখানে আপনার ব্যাংক/MFS/acquirer থেকে পাওয়া আসল Bangla QR image দিন। এই সংস্করণে Static QR সমর্থিত: গ্রাহক তার bank/MFS app দিয়ে Scan to Pay করে checkout-এ দেখানো exact amount নিজে লিখবে। QR দেখানো মাত্র payment সফল হবে না; নির্বাচিত wallet provider-এর Bangla QR credit SMS, Amount এবং TxnID মিলতে হবে। Dynamic amount QR তৈরি করতে acquirer-এর authenticated API/onboarding integration প্রয়োজন; কোনো random QR payload তৈরি করা হবে না।</p>
          </div>
        </details>
        <section class="panel" style="padding-top:13px"><button>Save Hosted Checkout settings</button></section>
      </form>
      <section class="panel"><div class="panelhead"><h2>Merchant API · Test and create payment</h2><span class="badge good">PER PAGE · PBM</span></div>
        <p>একটি PBM Merchant API Key এক বা একাধিক Checkout Page-এ assign করতে পারবেন। একই key দিয়ে সব website-এর payment তৈরি হবে; প্রতিটি request-এ সংশ্লিষ্ট page slug <code>checkout_page</code> দিতে হবে। PBM key শুধু নিজের website backend-এ রাখবেন; browser JavaScript, HTML, Android APK বা public repository-তে নয়।</p>
        <h3>Step 1 · Safe request validation</h3>
        <div class="keybox" style="white-space:pre-wrap;overflow-wrap:anywhere">POST <?=h($publicBaseUrl)?>/api/geteway/test-request
X-API-Key: PBM_MERCHANT_KEY
Content-Type: application/json

{
  "checkout_page": "main-store",
  "order_id": "ORDER-DRYRUN-001",
  "user_id": "USER-DRYRUN-001",
  "amount": 125.00,
  "currency": "BDT",
  "full_name": "Test Customer",
  "mobile_number": "01712345678",
  "return_url": "https://merchant.example/payment-return",
  "cancel_url": "https://merchant.example/payment-cancel",
  "metadata": {"environment":"dry-run"}
}

Expected: mode=dry_run, data.ok=true,
would_create_payment=false, payment_session_writes=0.</div>
        <p class="sectionnote">Dry-run payment session বা payment index তৈরি করে না। স্বাভাবিক PBM authentication ও rate-limit counter কাজ করবে। এটি আলাদা sandbox processor নয় এবং fake paid result তৈরি করবে না।</p>
        <h3>Step 2 · Create a real payment session</h3>
        <div class="keybox" style="white-space:pre-wrap;overflow-wrap:anywhere">POST <?=h($publicBaseUrl)?>/api/geteway/create-payment
X-API-Key: PBM_MERCHANT_KEY
Content-Type: application/json

{
  "checkout_page": "main-store",
  "order_id": "ORDER-1001",
  "user_id": "USER-1001",
  "amount": 450.00,
  "currency": "BDT",
  "full_name": "Customer Name",
  "mobile_number": "01712345678",
  "return_url": "https://merchant.example/payment-return",
  "cancel_url": "https://merchant.example/payment-cancel",
  "webhook_url": "https://merchant.example/payment-webhook",
  "description": "Order payment",
  "metadata": {"cart_id":"CART-1001"}
}

Success: save pp_id and payment_url, then redirect the customer to payment_url. checkout_url is returned as a legacy alias with the same value.</div>
        <h3>Step 3 · Confirm payment before fulfilment</h3>
        <p>Use PBM-authenticated <code>GET /api/geteway/status?pp_id=...</code>, <code>POST /api/geteway/verify-payment</code>, or the signed <code>payment.paid</code> webhook. A customer browser return or public checkout status alone is not settlement proof. Credit/fulfil an order only once after a server-side verified <code>completed</code> status or a verified webhook.</p>
        <p class="sectionnote">Customer UI live polling: <code>GET /pay?trackingNumber=TRACKING_NUMBER</code> with <code>X-PB-Checkout-Action: status</code>. The checkout page uses its own one Payment URL for status and TxnID verification. Merchant settlement must still use PBM-authenticated status or the signed webhook.</p>
        <p class="sectionnote">Webhook headers: <code>X-PB-Event</code>, <code>X-PB-Delivery</code>, <code>X-PB-Timestamp</code>, <code>X-PB-Signature: t=UNIX,v1=HEX_HMAC</code>। Signature = HMAC-SHA256(timestamp + "." + raw JSON body, webhook secret)। Duplicate delivery আটকাতে <code>X-PB-Delivery</code> সংরক্ষণ করুন। Amount অবশ্যই আপনার server-এর trusted order database থেকে নেবেন।</p>
        <p class="sectionnote">Session ৩০ মিনিটে expire হয়। PBM key browser-এ রাখবেন না। Refund endpoint request তৈরি করে; MFS payout Admin manual process করে।</p>
      </section>
      <section class="panel"><div class="panelhead"><h2>Protected webhook retry</h2><span class="badge">OPTIONAL CRON</span></div>
        <p>Altare App Variables-এ <code>PB_WEBHOOK_DISPATCH_SECRET</code> (কমপক্ষে ৩২ অক্ষর) দিন। বাইরের cron প্রতি ৫ মিনিটে নিচের POST endpoint-এ <code>X-PB-Dispatch-Key</code> header পাঠালে pending webhook retry হবে।</p>
        <div class="keybox">POST /api/webhooks/dispatch</div>
      </section>
      <section class="panel"><div class="panelhead"><h2>Recent Hosted Checkout sessions</h2><span class="badge"><?=number_format(count($checkoutSessions))?> latest</span></div>
        <div class="tablewrap"><table><thead><tr><th>Created</th><th>Invoice</th><th>Customer</th><th>Amount</th><th>Method</th><th>TxnID</th><th>Webhook</th><th>Payment Status</th><th>Action</th></tr></thead><tbody>
        <?php if(!$checkoutSessions): ?><tr><td colspan="9" class="empty">No hosted checkout sessions yet.</td></tr><?php else: foreach($checkoutSessions as $sessionHash=>$checkoutRow): if(!is_array($checkoutRow))continue; $checkoutStatus=strtolower((string)($checkoutRow['status']??'unknown')); ?>
          <tr><td><?=!empty($checkoutRow['created_at'])?h(date('d/m/Y H:i',(int)$checkoutRow['created_at'])):'—'?></td><td><?=h((string)($checkoutRow['invoice_id']??''))?></td><td><?=h((string)($checkoutRow['customer_name']??''))?><?php if(!empty($checkoutRow['external_user_id'])):?><small class="muted">User: <?=h((string)$checkoutRow['external_user_id'])?></small><?php endif;?></td><td><?=h(money((float)($checkoutRow['amount']??0)))?></td><td><?=h(strtoupper((string)($checkoutRow['verified_method']??'')))?></td><td><?=h((string)($checkoutRow['verified_txn_id']??''))?></td><td><?php $hookRow=$checkoutWebhooks[(string)$sessionHash]??[]; $hookStatus=(string)($hookRow['status']??(!empty($checkoutRow['webhook_url'])?'pending':'—')); ?><?=$badge(strtoupper($hookStatus),$hookStatus==='delivered')?></td><td><?=$badge(strtoupper($checkoutStatus),$checkoutStatus==='paid')?></td><td><?php if($checkoutStatus==='open'): ?><form method="post" onsubmit="return confirm('Cancel this checkout session?')"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="checkout_cancel_admin"><input type="hidden" name="session_hash" value="<?=h((string)$sessionHash)?>"><button class="danger small">Cancel</button></form><?php else: ?><span class="muted">—</span><?php endif;?></td></tr>
        <?php endforeach; endif; ?></tbody></table></div>
        <p class="sectionnote">এখানে সাম্প্রতিক ১০০টি session দেখানো হয়। Paid session API verification-এর মাধ্যমে atomicভাবে consume করা হয়েছে; Admin status edit দিয়ে আবার unused করা যাবে না।</p>
      </section>
      </div></details>
    <?php elseif ($tab === 'geteway'): ?>
      <?php $activeCheckoutPageCount=0; foreach($checkoutProfiles as $checkoutProfileRow){if(!is_array($checkoutProfileRow)||empty($checkoutProfileRow['enabled'])||empty($checkoutProfileRow['settings']['enabled']))continue;if(pb_checkout_clean_options($checkoutProfileRow['settings']))$activeCheckoutPageCount++;} $hostedCheckoutActive=$activeCheckoutPageCount>0||!empty($hostedCheckout['enabled']); ?>
      <section class="panel"><div class="panelhead"><h2>Geteway API</h2><span class="badge good">OWN GATEWAY · FIREBASE</span></div><div class="stats"><div class="stat"><div class="label">PAYMENT RECORDS</div><div class="value blue"><?=number_format(count($getewayPayments))?></div><div class="hint">Recent merchant payment sessions</div></div><div class="stat"><div class="label">REFUND REQUESTS</div><div class="value amber"><?=number_format(count($getewayRefunds))?></div><div class="hint">Manual MFS refund workflow</div></div><div class="stat"><div class="label">ACTIVE CHECKOUT PAGES</div><div class="value mint"><?=number_format($activeCheckoutPageCount)?></div><div class="hint"><?=$hostedCheckoutActive?'Hosted Checkout enabled':'No active checkout configuration'?></div></div></div><p>এটি Firebase-ভিত্তিক নিজস্ব Merchant Payment Gateway। bKash/Nagad/Rocket-এর external provider API নেই; Customer আপনার configured Personal/Agent receiving number-এ নিজে exact amount পাঠাবে। Android collector-এর incoming SMS থেকে Gateway TxnID, Amount, Method ও credit direction যাচাই করে Firebase-এ Paid করবে; তারপর signed merchant webhook যাবে।</p></section>
      <section class="panel"><div class="panelhead"><h2>API Endpoints</h2><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>')">Copy Base URL</button></div><div class="tablewrap"><table><thead><tr><th>Method</th><th>Endpoint</th><th>Authentication</th><th>Purpose</th><th>Action</th></tr></thead><tbody>
      <tr><td>POST</td><td><code>/api/geteway/test-request</code></td><td>PBM · X-API-Key / Bearer</td><td>Read-only payment payload validation; no payment session/index is created (rate-limit counter may update).</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/test-request')">Copy</button></td></tr>
      <tr><td>POST</td><td><code>/api/geteway/create-payment</code></td><td>PBM · X-API-Key / Bearer</td><td>Create a Firebase checkout session and return one unique payment_url + pp_id.</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/create-payment')">Copy</button></td></tr>
      <tr><td>POST</td><td><code>/api/geteway/verify-payment</code></td><td>PBM · X-API-Key / Bearer</td><td>Check pp_id; returns completed only after the checkout SMS/TxnID verification succeeds.</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/verify-payment')">Copy</button></td></tr>
      <tr><td>GET</td><td><code>/api/geteway/status?pp_id=...</code></td><td>PBM · X-API-Key / Bearer</td><td>Read the current Firebase payment state for this merchant.</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/status?pp_id=...')">Copy</button></td></tr>
      <tr><td>POST</td><td><code>/api/geteway/transaction-status</code></td><td>PBM · X-API-Key / Bearer</td><td>v1 status by invoice_number/order_id; send checkout_page for a shared multi-page key.</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/transaction-status')">Copy</button></td></tr>
      <tr><td>GET</td><td><code>/api/geteway/transaction-history</code></td><td>PBM · X-API-Key / Bearer</td><td>Paginated transaction history, isolated by the selected Checkout Page. Query: checkout_page, limit (1–100), before cursor.</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/transaction-history?checkout_page=main-store&amp;limit=50')">Copy</button></td></tr>
      <tr><td>POST</td><td><code>/api/geteway/v2/transaction-status</code></td><td>PBM · X-API-Key / Bearer</td><td>v2 status by verified trxId or trx_id.</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/v2/transaction-status')">Copy</button></td></tr>
      <tr><td>POST</td><td><code>/api/geteway/cancel-payment</code></td><td>PBM · X-API-Key / Bearer</td><td>Cancel an open payment session owned by this merchant.</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/cancel-payment')">Copy</button></td></tr>
      <tr><td>POST</td><td><code>/api/geteway/refund-payment</code></td><td>PBM · X-API-Key / Bearer</td><td>Create a full-refund request for Admin review. Does not send money automatically.</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/geteway/refund-payment')">Copy</button></td></tr>
      
      <tr><td>GET</td><td><code>/pay?trackingNumber={trackingNumber}</code></td><td>Payment token in URL</td><td>One customer URL: opens the checkout page.</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/pay?trackingNumber={trackingNumber}')">Copy URL pattern</button></td></tr>
      <tr><td>GET</td><td><code>/pay?trackingNumber={trackingNumber}</code> + <code>X-PB-Checkout-Action: status</code></td><td>Same URL token</td><td>Live customer-safe payment status.</td><td><button type="button" class="secondary small" onclick="copyTextValue('X-PB-Checkout-Action: status')">Copy header</button></td></tr>
      <tr><td>POST</td><td><code>/pay?trackingNumber={trackingNumber}</code> + <code>X-PB-Checkout-Action: verify</code></td><td>Same URL token</td><td>Submit account ID and TxnID for verification.</td><td><button type="button" class="secondary small" onclick="copyTextValue('X-PB-Checkout-Action: verify')">Copy header</button></td></tr>
      <tr><td>POST</td><td><code>/pay?trackingNumber={trackingNumber}</code> + <code>X-PB-Checkout-Action: cancel</code></td><td>Same URL token</td><td>Cancel an open payment session.</td><td><button type="button" class="secondary small" onclick="copyTextValue('X-PB-Checkout-Action: cancel')">Copy header</button></td></tr>
      <tr><td>POST</td><td><code>/api/webhooks/dispatch</code></td><td>PB_WEBHOOK_DISPATCH_SECRET</td><td>Protected retry dispatcher for pending signed merchant webhook deliveries.</td><td><button type="button" class="secondary small" onclick="copyTextValue('<?=h($publicBaseUrl)?>/api/webhooks/dispatch')">Copy</button></td></tr>
      </tbody></table></div><p class="sectionnote">Customer receives one unique <code>payment_url</code> from Create Payment. Use that exact URL in Telegram, Website or App. The old redirect/checkout paths remain only for backward compatibility and are not the primary integration. Opening it displays checkout; the same path handles status and TxnID verification using <code>X-PB-Checkout-Action</code>. Create a PBM key in API &amp; Keys. Never place PBM keys in public HTML, browser JavaScript or Android APK.</p></section>
      <section class="panel"><div class="panelhead"><h2>Merchant return &amp; webhook URLs</h2><span class="badge">YOUR WEBSITE</span></div><div class="grid2"><div><h3>return_url</h3><p>Customer payment verify হলে আপনার website-এ ফিরে যাবে। Query-তে `pp_id`, `payment_session`, `payment_status=success` এবং `order_id` যুক্ত হবে। Return URL-কে final payment proof হিসেবে ব্যবহার করবেন না।</p></div><div><h3>cancel_url</h3><p>Customer checkout cancel করলে আপনার website-এ `payment_status=cancelled` সহ ফিরে যাবে।</p></div><div><h3>webhook_url</h3><p>Payment confirmed হলে server-to-server signed `payment.paid` event পাঠানো হবে। HMAC signature verify করে idempotently order update করবেন।</p></div><div><h3>Refund</h3><p>Refund API request তৈরি করে। bKash/Nagad/Rocket payout Admin manually পাঠিয়ে real reference দিয়ে complete করবেন।</p></div></div></section>
      <section class="panel"><div class="panelhead"><h2>PHP / Custom Website Integration</h2><span class="badge">SERVER TO SERVER</span></div><div class="keybox" style="white-space:pre-wrap;overflow-wrap:anywhere">POST <?=h($publicBaseUrl)?>/api/geteway/create-payment
Authorization: Bearer PBM_MERCHANT_KEY
Content-Type: application/json

{
  "order_id": "ORDER-1001",
  "amount": 450,
  "currency": "BDT",
  "full_name": "Customer Name",
  "email_address": "customer@example.com",
  "mobile_number": "01712345678",
  "user_id": "USER-1001",
  "return_url": "https://merchant.example/payment-return",
  "cancel_url": "https://merchant.example/payment-cancel",
  "webhook_url": "https://merchant.example/payment-webhook",
  "metadata": {"plan":"gold"}
}

Success response:
{"status":true,"pp_id":"64-character-payment-token","payment_url":"<?=h($publicBaseUrl)?>/pay?trackingNumber=64_CHARACTER_RANDOM_TOKEN","checkout_url":"<?=h($publicBaseUrl)?>/pay?trackingNumber=64_CHARACTER_RANDOM_TOKEN"}

POST <?=h($publicBaseUrl)?>/api/geteway/verify-payment
Authorization: Bearer PBM_MERCHANT_KEY
Content-Type: application/json
{"pp_id":"64-character-payment-token"}

GET <?=h($publicBaseUrl)?>/api/geteway/status?pp_id=64-character-payment-token
X-API-Key: PBM_MERCHANT_KEY

POST <?=h($publicBaseUrl)?>/api/geteway/refund-payment
X-API-Key: PBM_MERCHANT_KEY
Content-Type: application/json
{"pp_id":"64-character-payment-token","reason":"Customer cancelled order"}</div><p class="sectionnote">For a simple integration, create an order in your own database, request a checkout URL from this API, redirect the customer, then verify pp_id from your server or process the signed payment.paid webhook. The amount is validated and stored by this Gateway before checkout is shown.</p></section>
      <section class="panel"><div class="panelhead"><h2>Integration Guides</h2><span class="badge">PHP · WORDPRESS · WHMCS · SMM · LARAVEL · SDK</span></div><div class="grid2"><div><h3>PHP / CodeIgniter</h3><p>Call the create-payment API from your server using cURL. Redirect the browser to the returned payment_url. Keep the PBM key in server-side configuration.</p></div><div><h3>WordPress</h3><p>Create a WooCommerce payment gateway method. In process_payment(), call the create-payment API and return a redirect result. Verify the signed webhook before marking the order paid.</p></div><div><h3>WHMCS</h3><p>Create a gateway module with payment link generation, callback handler and server-side status verification. Use the WHMCS invoice ID as order_id.</p></div><div><h3>SMM Panel</h3><p>In the Add Funds flow, create a pending payment using the user's panel ID as user_id and order_id as a unique invoice. Credit wallet balance only after verified webhook/status.</p></div><div><h3>Laravel</h3><p>Use Http::withToken($pbmKey)->post($base.'/api/geteway/create-payment', $payload). Store pp_id against the local order; never trust the return URL alone.</p></div><div><h3>Telegram Inline Button</h3><p>Use the exact `payment_url` returned by Create Payment in the button. The same URL opens checkout and carries the payment token used for status and TxnID verification.</p><div class="keybox">['text' =&gt; 'Pay Now', 'url' =&gt; $payment['payment_url']]</div></div><div><h3>SDK</h3><p>All SDKs use the same JSON endpoints and PBM server key. A lightweight PHP example is included in API_GUIDE_BN.md.</p></div></div></section>
      <?php if ($getewayQueryError !== ''): ?><section class="panel"><div class="alert"><?=h($getewayQueryError)?></div><p class="sectionnote">Publish the geteway_payments and geteway_refunds .indexOn rules from Firebase_LOCKED_RULES.json while preserving the existing access rules.</p></section><?php endif; ?>
      <section class="panel"><div class="panelhead"><h2>Recent Geteway Payments</h2><span class="badge"><?=number_format(count($getewayPayments))?> records</span></div><div class="tablewrap"><table><thead><tr><th>Created</th><th>Checkout Page</th><th>Order</th><th>pp_id hint</th><th>User ID</th><th>Amount</th><th>Status</th><th>Method</th><th>TxnID</th><th>Refund</th></tr></thead><tbody><?php if (!$getewayPayments): ?><tr><td colspan="10" class="empty">No Geteway payments yet. Create a Checkout Page and assign a PBM key.</td></tr><?php else: foreach ($getewayPayments as $paymentRow): if (!is_array($paymentRow)) continue; ?><tr><td><?=!empty($paymentRow['created_at'])?h(date('d/m/Y H:i',(int)$paymentRow['created_at'])):'—'?></td><td><?=h((string)($paymentRow['checkout_profile_slug']??'Legacy'))?></td><td><?=h((string)($paymentRow['order_id']??''))?></td><td><code><?=h((string)($paymentRow['pp_id_hint']??''))?></code></td><td><?=h((string)($paymentRow['user_id']??''))?></td><td><?=h(money((float)($paymentRow['amount']??0)))?></td><td><?=$badge(strtoupper((string)($paymentRow['status']??'unknown')),($paymentRow['status']??'')==='completed')?></td><td><?=h(strtoupper((string)($paymentRow['verified_method']??'')))?></td><td><?=h((string)($paymentRow['verified_txn_id']??''))?></td><td><?=h((string)($paymentRow['refund_status']??'—'))?></td></tr><?php endforeach; endif; ?></tbody></table></div></section>
      <section class="panel"><div class="panelhead"><h2>Refund Requests</h2><span class="badge warn"><?=number_format(count($getewayRefunds))?> requests</span></div><p>Refunds on bKash, Nagad and Rocket are not automatically transferred by this API. The endpoint creates a request; Admin must manually send the refund through the relevant MFS app, then mark it completed with the real refund reference.</p><div class="tablewrap"><table><thead><tr><th>Created</th><th>Refund ID</th><th>Order</th><th>Amount</th><th>Reason</th><th>Status</th><th>Admin action</th></tr></thead><tbody><?php if (!$getewayRefunds): ?><tr><td colspan="7" class="empty">No refund requests.</td></tr><?php else: foreach ($getewayRefunds as $refundHash=>$refundRow): if (!is_array($refundRow)) continue; ?><tr><td><?=!empty($refundRow['created_at'])?h(date('d/m/Y H:i',(int)$refundRow['created_at'])):'—'?></td><td><code><?=h((string)($refundRow['refund_id']??''))?></code></td><td><?=h((string)($refundRow['order_id']??''))?></td><td><?=h(money((float)($refundRow['amount']??0)))?></td><td class="wrap-cell"><?=h((string)($refundRow['reason']??''))?></td><td><?=$badge(strtoupper((string)($refundRow['status']??'unknown')),($refundRow['status']??'')==='refunded')?></td><td><?php if(($refundRow['status']??'')==='requested'): ?><details><summary>Process</summary><form method="post" style="min-width:220px;margin-top:8px"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="geteway_refund_update"><input type="hidden" name="refund_hash" value="<?=h((string)$refundHash)?>"><label>Refund reference (required if refunded)</label><input name="refund_reference" maxlength="100"><label>Note / reason</label><input name="refund_note" maxlength="300" required><div class="row"><button class="small" name="refund_status" value="refunded">Mark refunded</button><button class="danger small" name="refund_status" value="rejected">Reject</button></div></form></details><?php else: ?><span class="muted"><?=h((string)($refundRow['admin_note']??''))?></span><?php endif; ?></td></tr><?php endforeach; endif; ?></tbody></table></div></section>
    <?php elseif ($tab === 'settings'): ?>
      <div class="grid2"><section class="panel"><h2>Verification rules</h2><p>Enabled rules are ANDed together. Txn ID always locates the canonical transaction record, even if its comparison switch is turned off.</p><form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="save_verification"><div class="checkgrid"><?php foreach(['verify_number'=>'Sender number','verify_amount'=>'Amount','verify_txn_id'=>'Transaction ID','verify_method'=>'Payment method'] as $field=>$label):?><div class="checkitem"><label><input type="checkbox" name="<?=$field?>" <?=!empty($verification[$field])?'checked':''?>><?=h($label)?></label></div><?php endforeach;?></div><label>Wait for SMS sync (seconds, 0–60)</label><input type="number" name="wait_seconds" min="0" max="60" value="<?=h((string)$verification['wait_seconds'])?>"><label>Firebase polling interval (ms, 150–3000)</label><input type="number" name="poll_interval_ms" min="150" max="3000" step="50" value="<?=h((string)$verification['poll_interval_ms'])?>"><label>Default API Requests / Minute (10–6000 · per-key value overrides this)</label><input type="number" name="default_rate_limit_per_min" min="10" max="6000" value="<?=h((string)($verification['default_rate_limit_per_min']??6000))?>"><button style="margin-top:13px">Save verification settings</button></form></section><section class="panel"><h2>Automatic Data Cleanup</h2><p>Only old raw SMS messages and duplicate-event detail rows are eligible. Canonical payment_transactions, TxnID indexes, API keys and aggregates are never deleted.</p><?php $maintenanceSettings = []; try { $maintenanceSettings = fb_get('settings/maintenance'); } catch (Throwable $ignored) {} ?><form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="run_cleanup"><label>Keep data for at least (days · minimum 90)</label><input type="number" min="90" max="3650" name="retention_days" value="<?=h((string)($maintenanceSettings['cleanup_retention_days']??365))?>"><div class="checkitem"><label><input type="checkbox" name="automatic_cleanup" <?=!array_key_exists('automatic_cleanup',$maintenanceSettings)||!empty($maintenanceSettings['automatic_cleanup'])?'checked':''?>>Enable daily automatic cleanup</label></div><button style="margin-top:10px">Save &amp; Run Cleanup</button></form></section></div>
    <?php endif; ?>
    </main></div><script>function copyTextValue(value){var ok=function(){alert('Copied to clipboard');};if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(value).then(ok).catch(function(){fallback();});}else fallback();function fallback(){var t=document.createElement('textarea');t.value=value;t.style.position='fixed';t.style.opacity='0';document.body.appendChild(t);t.select();try{if(document.execCommand('copy'))ok();else alert('Copy unavailable. Select and copy the key manually.');}catch(e){alert('Copy unavailable. Select and copy the key manually.');}document.body.removeChild(t);}}function copyAdminSecret(button){copyTextValue(button.dataset.secret||'');var old=button.textContent;button.textContent='Copy key';setTimeout(function(){button.textContent=old;},1200);}</script><script>(function(){var root=document.documentElement;var button=document.getElementById('layoutModeToggle');var mode='auto';try{mode=localStorage.getItem('paymentGatewayAdminLayout')||'auto';}catch(e){}function apply(){root.classList.toggle('admin-desktop',mode==='desktop');if(button){button.textContent=mode==='desktop'?'Responsive view':'Desktop view';button.setAttribute('aria-pressed',mode==='desktop'?'true':'false');}}apply();if(button)button.addEventListener('click',function(){mode=mode==='desktop'?'auto':'desktop';try{localStorage.setItem('paymentGatewayAdminLayout',mode);}catch(e){}apply();});})();</script></body></html><?php
}

define('PB_BOOTSTRAPPED', true);
require_once __DIR__ . '/checkout.php';
require_once __DIR__ . '/merchant_webhooks.php';
require_once __DIR__ . '/geteway.php';
$route = current_route();
if (strpos($route, 'api/') === 0 || $route === 'healthz') handle_api();
if (strpos($route, 'checkout/page/') === 0) {
    $paymentToken = (string)($GLOBALS['PB_CHECKOUT_ROUTE_TOKEN'] ?? substr($route, strlen('checkout/page/')));
    $paymentAction = strtolower(trim((string)($_SERVER['HTTP_X_PB_CHECKOUT_ACTION'] ?? '')));
    $requestMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($requestMethod === 'GET' && $paymentAction === 'status') { pb_api_checkout_public_status(); exit; }
    if ($requestMethod === 'POST') {
        if ($paymentAction === 'verify') { pb_api_checkout_verify(); exit; }
        if ($paymentAction === 'cancel') { pb_api_checkout_cancel(); exit; }
        json_out(405, ['ok'=>false, 'message'=>'Use X-PB-Checkout-Action: verify or cancel for POST requests to a payment URL.']);
    }
    pb_checkout_page($paymentToken);
}
admin_page();
