<?php


if (!defined('PB_BOOTSTRAPPED')) { http_response_code(404); exit; }

function pb_checkout_webhook_secret(array $keyRecord): string {
    $copy = [
        'secret_cipher' => (string)($keyRecord['webhook_secret_cipher'] ?? ''),
        'secret_iv' => (string)($keyRecord['webhook_secret_iv'] ?? ''),
        'secret_tag' => (string)($keyRecord['webhook_secret_tag'] ?? '')
    ];
    return decrypt_admin_key($copy);
}


function pb_checkout_webhook_target(string $url): array {
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
        throw new RuntimeException('Webhook URL must be HTTPS without credentials or fragments.');
    }
    $host = strtolower(rtrim((string)$parts['host'], '.'));
    if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) throw new RuntimeException('Webhook URL must use a public DNS hostname, not an IP address.');
    $port = (int)($parts['port'] ?? 443);
    if ($port !== 443) throw new RuntimeException('Webhook URL must use HTTPS port 443.');
    $ips = @gethostbynamel($host);
    if (!is_array($ips) || !$ips) throw new RuntimeException('Webhook hostname did not resolve to a public IPv4 address.');
    $public = [];
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new RuntimeException('Webhook hostname resolved to a non-public address; delivery refused.');
        }
        $public[] = $ip;
    }
    $path = (string)($parts['path'] ?? '/');
    if ($path === '') $path = '/';
    if (isset($parts['query']) && $parts['query'] !== '') $path .= '?' . $parts['query'];
    return ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $public[0], 'path' => $path];
}

function pb_checkout_webhook_payload(array $session, string $sessionHash): array {
    $paidAt = (int)($session['verified_at'] ?? time());
    $amount = (float)($session['amount'] ?? 0);
    $invoice = (string)($session['order_id'] ?? $session['invoice_id'] ?? '');
    $trxId = (string)($session['verified_txn_id'] ?? '');
    $method = (string)($session['verified_method'] ?? '');
    return [
        'id' => 'evt_' . substr($sessionHash, 0, 32),
        'type' => 'payment.paid',
        'created_at' => $paidAt,
        'invoice_number' => $invoice,
        'trx_status' => 'Success',
        'trx_id' => $trxId,
        'trx_amount' => $amount,
        'request_amount' => number_format($amount, 2, '.', ''),
        'payment_amount' => number_format($amount, 2, '.', ''),
        'order_date_time' => date('Y-m-d H:i:s', $paidAt),
        'payment_method' => $method,
        'reference' => (string)($session['metadata']['reference'] ?? ''),
        'checkout_items' => (string)($session['description'] ?? ''),
        'data' => [
            'order_id' => (string)($session['order_id'] ?? $session['invoice_id'] ?? ''),
            'invoice_id' => (string)($session['invoice_id'] ?? ''),
            'payment_session_id' => (string)($session['session_hash_hint'] ?? substr($sessionHash, 0, 12)),
            'user_id' => (string)($session['external_user_id'] ?? ''),
            'customer_name' => (string)($session['customer_name'] ?? ''),
            'customer_email' => (string)($session['customer_email'] ?? ''),
            'customer_mobile' => (string)($session['customer_mobile'] ?? ''),
            'payment_id' => (string)($session['payment_id'] ?? ''),
            'amount' => (float)($session['amount'] ?? 0),
            'currency' => (string)($session['currency'] ?? 'BDT'),
            'status' => 'paid',
            'payment_method' => (string)($session['verified_method'] ?? ''),
            'transaction_id' => (string)($session['verified_txn_id'] ?? ''),
            'paid_at' => (int)($session['verified_at'] ?? time()),
            'metadata' => is_array($session['metadata'] ?? null) ? $session['metadata'] : []
        ]
    ];
}

function pb_checkout_dispatch_session_webhook(string $sessionHash): void {
    if (!preg_match('/^[a-f0-9]{64}$/', $sessionHash)) return;
    $session = fb_get('checkout_sessions/' . $sessionHash);
    if (!is_array($session) || strtolower((string)($session['status'] ?? '')) !== 'paid') return;
    $webhookUrl = trim((string)($session['webhook_url'] ?? ''));
    if ($webhookUrl === '') return;
    $outPath = 'checkout_webhooks/' . $sessionHash;
    $outbox = fb_get($outPath);
    if (!$outbox) {
        $outbox = [
            'status' => 'pending', 'event' => 'payment.paid', 'url' => $webhookUrl,
            'payload' => pb_checkout_webhook_payload($session, $sessionHash),
            'created_at' => time(), 'attempts' => 0, 'next_attempt_at' => 0,
            'delivery_id' => 'dlv_' . bin2hex(random_bytes(12))
        ];
        if (!fb_create_only($outPath, $outbox)) $outbox = fb_get($outPath);
    }
    if (!is_array($outbox) || ($outbox['status'] ?? '') === 'delivered') return;
    if ((int)($outbox['next_attempt_at'] ?? 0) > time()) return;
    if ((int)($outbox['attempts'] ?? 0) >= 8) return;

    $keyHash = (string)($session['merchant_key_hash'] ?? $session['verification_key_hash'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $keyHash)) return;
    $merchantKey = fb_get('settings/verification_api_keys/' . $keyHash);
    if (empty($merchantKey['active']) || empty($merchantKey['merchant_api_enabled'])) return;
    $secret = pb_checkout_webhook_secret($merchantKey);
    if ($secret === '') return;

    $read = fb_request('GET', $outPath, null, ['X-Firebase-ETag: true'], [], 3.0);
    if ($read['code'] < 200 || $read['code'] >= 300 || !is_array($read['json'])) return;
    $current = $read['json'];
    if (($current['status'] ?? '') === 'delivered' || (int)($current['next_attempt_at'] ?? 0) > time()
        || (int)($current['attempts'] ?? 0) >= 8) return;
    if (($current['status'] ?? '') === 'sending' && time() - (int)($current['locked_at'] ?? 0) < 90) return;
    $etag = trim((string)($read['headers']['etag'] ?? ''));
    if ($etag === '') return;
    $lockId = bin2hex(random_bytes(12));
    $current['status'] = 'sending';
    $current['locked_at'] = time();
    $current['lock_id'] = $lockId;
    $lock = fb_request('PUT', $outPath, $current, ['If-Match: ' . $etag], [], 3.0);
    if ($lock['code'] !== 200 && $lock['code'] !== 204) return;

    $httpCode = 0; $errorClass = '';
    try {
        $target = pb_checkout_webhook_target((string)$current['url']);
        $rawBody = json_encode($current['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($rawBody)) throw new RuntimeException('Could not encode webhook body.');
        $timestamp = (string)time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        $ch = curl_init((string)$target['url']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_POSTFIELDS => $rawBody,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json', 'Accept: application/json',
                'X-PB-Event: payment.paid',
                'X-PB-Delivery: ' . (string)$current['delivery_id'],
                'X-PB-Timestamp: ' . $timestamp,
                'X-PB-Signature: t=' . $timestamp . ',v1=' . $signature
            ],
            CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $target['ip']]
        ]);
        $responseBody = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($responseBody === false) $errorClass = 'network_error';
        curl_close($ch);
        if ($httpCode < 200 || $httpCode >= 300) $errorClass = $errorClass ?: 'http_' . $httpCode;
    } catch (Throwable $e) {
        $errorClass = preg_match('/^[A-Za-z0-9_-]{1,40}$/', $e->getMessage()) ? $e->getMessage() : 'delivery_rejected';
    }

    $finishRead = fb_request('GET', $outPath, null, ['X-Firebase-ETag: true'], [], 3.0);
    if ($finishRead['code'] < 200 || $finishRead['code'] >= 300 || !is_array($finishRead['json'])) return;
    $finish = $finishRead['json'];
    if (!hash_equals($lockId, (string)($finish['lock_id'] ?? ''))) return;
    $finishEtag = trim((string)($finishRead['headers']['etag'] ?? ''));
    if ($finishEtag === '') return;
    $attempts = (int)($finish['attempts'] ?? 0) + 1;
    $finish['attempts'] = $attempts;
    $finish['last_attempt_at'] = time();
    $finish['last_http_code'] = $httpCode;
    $finish['last_error'] = $errorClass;
    $finish['locked_at'] = null;
    $finish['lock_id'] = null;
    if ($httpCode >= 200 && $httpCode < 300 && $errorClass === '') {
        $finish['status'] = 'delivered';
        $finish['delivered_at'] = time();
        $finish['next_attempt_at'] = 0;
    } else {
        $finish['status'] = $attempts >= 8 ? 'failed' : 'pending';
        $finish['next_attempt_at'] = time() + min(3600, 15 * (2 ** min(7, $attempts - 1)));
    }
    fb_request('PUT', $outPath, $finish, ['If-Match: ' . $finishEtag], [], 3.0);
}

function pb_checkout_on_paid(array $session): void {
    if (function_exists('geteway_sync_payment_index')) {
        try { geteway_sync_payment_index(['record' => $session]); } catch (Throwable $ignored) {}
    }
    $sessionHash = (string)($session['session_hash'] ?? '');
    if ($sessionHash === '' || !preg_match('/^[a-f0-9]{64}$/', $sessionHash)) return;
    try {
        pb_checkout_dispatch_session_webhook($sessionHash);
    } catch (Throwable $e) {
        error_log('[PB_WEBHOOK] immediate delivery deferred: ' . get_class($e));
    }
}

function pb_checkout_dispatch_pending_webhooks(int $limit = 10): int {
    $batchSize = max(1, min(50, $limit));
    $rows = [];
    
    
    foreach (['pending', 'sending'] as $wantedStatus) {
        $batch = fb_query('checkout_webhooks', [
            'orderBy' => '"status"',
            'equalTo' => json_encode($wantedStatus),
            'limitToFirst' => (string)$batchSize
        ]);
        foreach ($batch as $sessionHash => $row) $rows[$sessionHash] = $row;
    }
    $count = 0;
    foreach ($rows as $sessionHash => $row) {
        if (!is_array($row) || ($row['status'] ?? '') === 'delivered') continue;
        try { pb_checkout_dispatch_session_webhook((string)$sessionHash); $count++; } catch (Throwable $ignored) {}
    }
    return $count;
}

function pb_api_webhook_dispatch(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['ok'=>false,'message'=>'POST required.']);
    $expected = envv('PB_WEBHOOK_DISPATCH_SECRET');
    $provided = trim(header_value('X-PB-Dispatch-Key'));
    if (strlen($expected) < 32 || $provided === '' || !hash_equals($expected, $provided)) pb_checkout_json(401, ['ok'=>false,'message'=>'Invalid dispatch secret.']);
    $count = pb_checkout_dispatch_pending_webhooks(25);
    pb_checkout_json(200, ['ok'=>true,'attempted'=>$count]);
}
