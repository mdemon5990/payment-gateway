<?php


function geteway_profile_for_key(array $key, array $requestBody = [], bool $requireEnabled = true): array {
    $keyRecord = is_array($key['record'] ?? null) ? $key['record'] : [];
    $allowedIds = [];
    $rawIds = $keyRecord['checkout_profile_ids'] ?? [];
    if (is_array($rawIds)) {
        foreach ($rawIds as $rawId) {
            $id = strtolower(trim((string)$rawId));
            if ($id === '') continue;
            if (!preg_match('/^[a-z0-9_-]{8,48}$/', $id)) throw new InvalidArgumentException('Merchant API key has an invalid checkout page assignment.');
            $allowedIds[$id] = $id;
        }
    }
    $legacyId = strtolower(trim((string)($keyRecord['checkout_profile_id'] ?? '')));
    if (!$allowedIds && $legacyId !== '') {
        if (!preg_match('/^[a-z0-9_-]{8,48}$/', $legacyId)) throw new InvalidArgumentException('Merchant API key has an invalid checkout page binding.');
        $allowedIds[$legacyId] = $legacyId;
    }

    $selector = trim((string)($requestBody['checkout_page'] ?? ($requestBody['checkout_slug'] ?? ($requestBody['checkout_profile_id'] ?? ''))));
    if (!$allowedIds) {
        if ($selector !== '') throw new InvalidArgumentException('This Merchant API key has no Checkout Pages assigned. Assign a page in Admin → API & Keys.');
        return ['id'=>'','slug'=>'','name'=>'','allowed_domains'=>[],'settings'=>pb_checkout_settings(),'legacy'=>true,'assigned_profile_ids'=>[]];
    }

    if ($selector === '' && count($allowedIds) > 1) {
        throw new InvalidArgumentException('checkout_page is required because this Merchant API key is assigned to multiple Checkout Pages. Send the page slug, for example "main-store".');
    }

    $selectedId = '';
    if ($selector === '') {
        $selectedId = (string)reset($allowedIds);
    } else {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,47}$/', strtolower($selector))) throw new InvalidArgumentException('checkout_page must be a valid page slug or assigned profile ID.');
        $selector = strtolower($selector);
        foreach ($allowedIds as $allowedId) {
            if ($selector === $allowedId) { $selectedId = $allowedId; break; }
            $candidate = fb_get('checkout_profiles/' . $allowedId);
            if (is_array($candidate) && strtolower((string)($candidate['slug'] ?? '')) === $selector) { $selectedId = $allowedId; break; }
        }
        if ($selectedId === '') throw new InvalidArgumentException('The requested checkout_page is not assigned to this Merchant API key.');
    }

    $profile = fb_get('checkout_profiles/' . $selectedId);
    if (!is_array($profile) || !$profile) throw new InvalidArgumentException('The selected checkout page no longer exists.');
    if ($requireEnabled && empty($profile['enabled'])) throw new DomainException('This checkout page is currently disabled by Admin.');
    $settings = pb_checkout_settings($selectedId);
    if ($requireEnabled && empty($settings['enabled'])) throw new DomainException('Hosted checkout is disabled for this page.');
    $domains = [];
    foreach (($profile['allowed_domains'] ?? []) as $domain) {
        $domain = strtolower(rtrim(trim((string)$domain), '.'));
        if ($domain !== '' && preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))+$/', $domain)) $domains[$domain] = $domain;
    }
    return [
        'id'=>$selectedId,
        'slug'=>(string)($profile['slug'] ?? ''),
        'name'=>(string)($profile['name'] ?? $settings['brand_name'] ?? ''),
        'allowed_domains'=>array_values($domains),
        'settings'=>$settings,
        'legacy'=>false,
        'assigned_profile_ids'=>array_values($allowedIds)
    ];
}

function geteway_find_session_by_order(array $key, string $orderId, array $requestBody = []): array {
    $keyHash = strtolower((string)($key['hash'] ?? ''));
    if (!preg_match('/^[a-f0-9]{64}$/', $keyHash) || $orderId === '') return [];
    $profile = geteway_profile_for_key($key, $requestBody, false);
    $keyRecord = is_array($key['record'] ?? null) ? $key['record'] : [];
    $assignedIds = is_array($keyRecord['checkout_profile_ids'] ?? null) ? array_values(array_unique(array_map('strval', $keyRecord['checkout_profile_ids']))) : [];
    if (!$assignedIds && !empty($keyRecord['checkout_profile_id'])) $assignedIds = [(string)$keyRecord['checkout_profile_id']];
    $hasModernPageAssignments = is_array($keyRecord['checkout_profile_ids'] ?? null) && count($assignedIds) > 0;
    $pageScoped = $hasModernPageAssignments && (string)($profile['id'] ?? '') !== '';
    $orderPath = function_exists('pb_checkout_merchant_order_index_path')
        ? pb_checkout_merchant_order_index_path($keyHash, $orderId, (string)($profile['id'] ?? ''), $pageScoped)
        : ('merchant_orders/' . $keyHash . '/' . hash('sha256', strtoupper($orderId)));
    $index = fb_get($orderPath);
    if ((!is_array($index) || empty($index['session_hash'])) && $pageScoped) {
        $legacyIndex = fb_get('merchant_orders/' . $keyHash . '/' . hash('sha256', strtoupper($orderId)));
        if (is_array($legacyIndex) && (string)($legacyIndex['checkout_profile_id'] ?? '') === (string)$profile['id']) $index = $legacyIndex;
    }
    if (!is_array($index) || empty($index['session_hash'])) return [];
    if ($pageScoped && (string)($index['checkout_profile_id'] ?? '') !== (string)$profile['id']) return [];
    $sessionHash = strtolower((string)$index['session_hash']);
    if (!preg_match('/^[a-f0-9]{64}$/', $sessionHash)) return [];
    $session = pb_checkout_get_session_by_hash($sessionHash);
    if (!$session) return [];
    $owner = (string)($session['record']['merchant_key_hash'] ?? '');
    if ($owner === '' || !hash_equals($keyHash, $owner)) return [];
    if ($pageScoped && (string)($session['record']['checkout_profile_id'] ?? '') !== (string)$profile['id']) return [];
    return $session;
}

function geteway_status_api_response(array $session): array {
    $result = geteway_payment_result($session);
    $status = strtolower((string)($result['status'] ?? 'unknown'));
    $trxStatus = $status === 'completed' ? 'Success' : (in_array($status, ['pending','open','verifying','processing'], true) ? 'Processing' : (in_array($status, ['refunded','refund_pending'], true) ? 'Refund' : 'Failed'));
    return [
        'status_code'=>'200',
        'status'=>'success',
        'message'=>'Transaction found.',
        'data'=>[
            'invoice_number'=>(string)$result['order_id'],
            'invoice_id'=>(string)$result['order_id'],
            'trx_status'=>$trxStatus,
            'trx_id'=>(string)$result['txn_id'],
            'trx_amount'=>(float)$result['amount'],
            'request_amount'=>(string)number_format((float)$result['amount'], 2, '.', ''),
            'payment_amount'=>(string)number_format((float)$result['amount'], 2, '.', ''),
            'order_date_time'=>!empty($result['paid_at'])?date('Y-m-d H:i:s',(int)$result['paid_at']):date('Y-m-d H:i:s',(int)$result['created_at']),
            'trx_date'=>!empty($result['paid_at'])?date('Y-m-d',(int)$result['paid_at']):'',
            'payer_mobile_no'=>'',
            'payment_method'=>(string)$result['method'],
            'reference'=>(string)($session['record']['metadata']['reference'] ?? ''),
            'checkout_items'=>(string)($session['record']['description'] ?? ''),
            'pp_id'=>(string)$result['pp_id'],
            'trackingNumber'=>(string)$result['pp_id'],
            'amount'=>(float)$result['amount'],
            'currency'=>(string)$result['currency'],
            'user_id'=>(string)$result['user_id']
        ]
    ];
}

function geteway_api_transaction_status_v1(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['status_code'=>'405','status'=>'failed','message'=>'POST required.']);
    $body = request_json();
    $key = geteway_merchant_key($body, 'transaction-status-v1');
    $orderId = trim((string)($body['invoice_number'] ?? ($body['order_id'] ?? '')));
    if ($orderId === '' || strlen($orderId) > 100) pb_checkout_json(422, ['status_code'=>'422','status'=>'failed','message'=>'invoice_number is required.']);
    $session = geteway_find_session_by_order($key, $orderId, $body);
    if (!$session) pb_checkout_json(200, ['status_code'=>'2001','status'=>'failed','message'=>'Transaction not found.']);
    $session = pb_checkout_reconcile_session($session);
    $session = pb_checkout_refresh_expiry($session);
    $session = pb_checkout_recover_stale_session($session);
    if (strtolower((string)($session['record']['status'] ?? '')) === 'paid') {
        try { pb_checkout_dispatch_session_webhook((string)$session['hash']); } catch (Throwable $ignored) {}
    }
    geteway_sync_payment_index($session);
    pb_checkout_json(200, geteway_status_api_response($session));
}

function geteway_api_transaction_status_v2(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['status_code'=>'405','status'=>'failed','message'=>'POST required.']);
    $body = request_json();
    $key = geteway_merchant_key($body, 'transaction-status-v2');
    $trxId = strtoupper(trim((string)($body['trxId'] ?? ($body['trx_id'] ?? ''))));
    if (!preg_match('/^[A-Z0-9_-]{4,100}$/', $trxId)) pb_checkout_json(422, ['status_code'=>'422','status'=>'failed','message'=>'trxId is required.']);
    $index = fb_get('geteway_trx_index/' . hash('sha256', $trxId));
    if (!is_array($index)) $index = [];
    $sessionHash = strtolower((string)($index['session_hash'] ?? ''));
    if (!preg_match('/^[a-f0-9]{64}$/', $sessionHash) || !hash_equals((string)$key['hash'], (string)($index['merchant_key_hash'] ?? ''))) {
        pb_checkout_json(200, ['status_code'=>'2001','status'=>'failed','message'=>'Transaction not found in system.']);
    }
    $session = pb_checkout_get_session_by_hash($sessionHash);
    if (!$session || !hash_equals((string)$key['hash'], (string)($session['record']['merchant_key_hash'] ?? ''))) pb_checkout_json(200, ['status_code'=>'2001','status'=>'failed','message'=>'Transaction not found in system.']);
    $session = pb_checkout_reconcile_session($session);
    geteway_sync_payment_index($session);
    pb_checkout_json(200, geteway_status_api_response($session));
}

function geteway_payment_path(string $ppId): string {
    return 'geteway_payments/' . hash('sha256', $ppId);
}

function geteway_refund_path(string $ppId): string {
    return 'geteway_refunds/' . hash('sha256', $ppId);
}

function geteway_merchant_history_scope(string $profileId): string {
    $profileId = strtolower(trim($profileId));
    if ($profileId === '') return 'legacy';
    if (!preg_match('/^[a-z0-9_-]{8,48}$/', $profileId)) throw new InvalidArgumentException('Invalid Checkout Page history scope.');
    return $profileId;
}

function geteway_merchant_history_path(string $keyHash, string $profileId = ''): string {
    $keyHash = strtolower(trim($keyHash));
    if (!preg_match('/^[a-f0-9]{64}$/', $keyHash)) throw new InvalidArgumentException('Invalid Merchant API key for transaction history.');
    return 'merchant_payment_history/' . $keyHash . '/' . geteway_merchant_history_scope($profileId);
}

function geteway_merchant_history_entry_key(int $createdAt, string $ppId): string {
    if (!preg_match('/^[a-f0-9]{64}$/', $ppId)) throw new InvalidArgumentException('Invalid payment reference for transaction history.');
    return sprintf('%010d', max(0, $createdAt)) . '_' . hash('sha256', $ppId);
}

function geteway_write_merchant_history(array $record, string $ppId): void {
    $keyHash = strtolower((string)($record['merchant_key_hash'] ?? ''));
    $profileId = (string)($record['checkout_profile_id'] ?? '');
    $createdAt = (int)($record['created_at'] ?? time());
    $historyPath = geteway_merchant_history_path($keyHash, $profileId) . '/' . geteway_merchant_history_entry_key($createdAt, $ppId);
    $historyRecord = [
        'merchant_key_hash' => $keyHash,
        'checkout_profile_id' => $profileId,
        'checkout_page' => (string)($record['checkout_profile_slug'] ?? ''),
        'order_id' => (string)($record['order_id'] ?? $record['invoice_id'] ?? ''),
        'invoice_id' => (string)($record['invoice_id'] ?? $record['order_id'] ?? ''),
        'user_id' => (string)($record['user_id'] ?? $record['external_user_id'] ?? ''),
        'amount' => (float)($record['amount'] ?? 0),
        'currency' => (string)($record['currency'] ?? 'BDT'),
        'status' => (string)($record['status'] ?? 'pending'),
        'payment_status' => (string)($record['payment_status'] ?? 'open'),
        'payment_method' => (string)($record['verified_method'] ?? ''),
        'transaction_id' => (string)($record['verified_txn_id'] ?? ''),
        'created_at' => $createdAt,
        'updated_at' => (int)($record['updated_at'] ?? time()),
        'paid_at' => (int)($record['verified_at'] ?? 0),
        'refund_status' => (string)($record['refund_status'] ?? '')
    ];
    if (!fb_create_only($historyPath, $historyRecord)) {
        $existing = fb_get($historyPath);
        if (!is_array($existing) || !hash_equals($keyHash, (string)($existing['merchant_key_hash'] ?? ''))) {
            throw new RuntimeException('Transaction history index ownership check failed.');
        }
        fb_write('PATCH', $historyPath, $historyRecord);
    }
}

function geteway_order_id(array $body): string {
    $metadata = is_array($body['metadata'] ?? null) ? $body['metadata'] : [];
    $value = $body['order_id'] ?? ($body['invoice_id'] ?? ($metadata['order_id'] ?? ''));
    return is_scalar($value) ? trim((string)$value) : '';
}

function geteway_normalize_create_body(array $body): array {
    $customer = is_array($body['customer'] ?? null) ? $body['customer'] : [];
    $orderId = geteway_order_id($body);
    $nameValue = $body['customer_name'] ?? ($body['full_name'] ?? ($customer['name'] ?? 'Customer'));
    $userValue = $body['user_id'] ?? ($body['external_user_id'] ?? '');
    $body['order_id'] = $orderId;
    $body['customer_name'] = is_scalar($nameValue) ? trim((string)$nameValue) : 'Customer';
    $body['user_id'] = is_scalar($userValue) ? trim((string)$userValue) : '';
    $body['customer_email'] = is_scalar($body['customer_email'] ?? ($body['email_address'] ?? ($customer['email'] ?? ''))) ? trim((string)($body['customer_email'] ?? ($body['email_address'] ?? ($customer['email'] ?? '')))) : '';
    $body['customer_mobile'] = is_scalar($body['customer_mobile'] ?? ($body['mobile_number'] ?? ($customer['mobile'] ?? ''))) ? trim((string)($body['customer_mobile'] ?? ($body['mobile_number'] ?? ($customer['mobile'] ?? '')))) : '';
    if (!is_array($body['metadata'] ?? null)) $body['metadata'] = [];
    $body['metadata']['order_id'] = $orderId;
    $body['cancel_url'] = trim((string)($body['cancel_url'] ?? ($body['return_url'] ?? '')));
    $body['return_url'] = trim((string)($body['return_url'] ?? ''));
    return $body;
}

function geteway_status_name(array $record): string {
    $status = strtolower(trim((string)($record['status'] ?? 'unknown')));
    if ($status === 'paid') return 'completed';
    if (in_array($status, ['open', 'verifying', 'processing'], true)) return 'pending';
    if (in_array($status, ['cancelled', 'expired', 'failed', 'refunded', 'refund_pending'], true)) return $status;
    return $status !== '' ? $status : 'unknown';
}

function geteway_merchant_key(array $body, string $scope): array {
    $raw = trim(header_value('X-API-Key'));
    if ($raw === '') {
        $authorization = trim(header_value('Authorization'));
        if (preg_match('/^Bearer\s+(.+)$/i', $authorization, $match)) $raw = trim($match[1]);
    }
    if ($raw === '') $raw = trim((string)($body['apikey'] ?? ''));
    $key = verification_key_record($raw);
    if (empty($key['record']['merchant_api_enabled'])) {
        pb_checkout_json(403, ['status' => false, 'result' => 'wrong_key_type', 'message' => 'An active Merchant API key is required. Create one in Admin → API & Keys.']);
    }
    enforce_key_rate_limit('geteway-' . $scope, (string)$key['hash'], (int)($key['record']['rate_limit_per_min'] ?? 6000), 6000, 'Geteway ' . $scope);
    return $key;
}

function geteway_session_for_merchant(string $ppId, array $key): array {
    $session = pb_checkout_get_session($ppId);
    if (!$session) pb_checkout_json(404, ['status' => false, 'result' => 'not_found', 'message' => 'Payment was not found.']);
    $record = $session['record'];
    $owner = (string)($record['merchant_key_hash'] ?? ($record['verification_key_hash'] ?? ''));
    if ($owner === '' || !hash_equals((string)$key['hash'], $owner)) {
        pb_checkout_json(404, ['status' => false, 'result' => 'not_found', 'message' => 'Payment was not found for this Merchant API key.']);
    }
    return $session;
}

function geteway_sync_payment_index(array $session): void {
    $record = is_array($session['record'] ?? null) ? $session['record'] : [];
    $ppId = (string)($record['payment_id'] ?? '');
    if ($ppId === '') return;
    $path = geteway_payment_path($ppId);
    $current = fb_get($path);
    if (!is_array($current) || !$current) return;
    $patch = [
        'status' => geteway_status_name($record),
        'payment_status' => strtolower((string)($record['status'] ?? 'unknown')),
        'verified_method' => (string)($record['verified_method'] ?? ''),
        'verified_txn_id' => (string)($record['verified_txn_id'] ?? ''),
        'verified_at' => (int)($record['verified_at'] ?? 0),
        'checkout_profile_id' => (string)($record['checkout_profile_id'] ?? ($current['checkout_profile_id'] ?? '')),
        'checkout_profile_slug' => (string)($record['checkout_profile_slug'] ?? ($current['checkout_profile_slug'] ?? '')),
        'updated_at' => time()
    ];
    fb_write('PATCH', $path, $patch);
    try { geteway_write_merchant_history(array_merge($current, $record, $patch), $ppId); }
    catch (Throwable $historyError) { error_log('[GETEWAY_HISTORY] ' . get_class($historyError) . ': ' . substr($historyError->getMessage(), 0, 200)); }
    $txnId = strtoupper(trim((string)($record['verified_txn_id'] ?? '')));
    if ($txnId !== '' && preg_match('/^[A-Z0-9_-]{4,100}$/', $txnId) && strtolower((string)($record['status'] ?? '')) === 'paid') {
        $indexRecord = [
            'session_hash'=>(string)($session['hash'] ?? $record['session_hash'] ?? ''),
            'pp_id_hash'=>hash('sha256', $ppId),
            'merchant_key_hash'=>(string)($record['merchant_key_hash'] ?? ''),
            'invoice_number'=>(string)($record['order_id'] ?? $record['invoice_id'] ?? ''),
            'trx_id'=>$txnId,
            'method'=>(string)($record['verified_method'] ?? ''),
            'created_at'=>(int)($record['verified_at'] ?? time())
        ];
        $trxIndexPath = 'geteway_trx_index/' . hash('sha256', $txnId);
        if (!fb_create_only($trxIndexPath, $indexRecord)) {
            $existingIndex = fb_get($trxIndexPath);
            if (is_array($existingIndex) && !hash_equals((string)($existingIndex['pp_id_hash'] ?? ''), (string)$indexRecord['pp_id_hash'])) {
                pb_admin_log('critical', 'geteway_trx_index_conflict', 'A verified transaction ID is already indexed to a different payment.', ['txn_id'=>$txnId]);
            }
        }
    }
}

function geteway_validate_test_request(array $body, array $key, array $profile): array {
    $body = geteway_normalize_create_body($body);
    $settings = is_array($profile['settings'] ?? null) ? $profile['settings'] : [];
    $checks = [];
    $orderId = trim((string)($body['order_id'] ?? ''));
    $checks['order_id'] = $orderId !== '' && preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $orderId) === 1;
    $amountRaw = is_scalar($body['amount'] ?? null) ? trim((string)$body['amount']) : '';
    $amountValid = preg_match('/^\d{1,9}(?:\.\d{1,2})?$/', $amountRaw) === 1;
    $amount = $amountValid ? (float)$amountRaw : 0.0;
    $checks['amount'] = $amountValid && $amount >= 0.01 && $amount <= 100000000;
    $checks['currency'] = strtoupper(trim((string)($body['currency'] ?? 'BDT'))) === 'BDT';
    $checks['customer_name'] = trim((string)($body['customer_name'] ?? '')) !== '' && strlen((string)$body['customer_name']) <= 100;
    $userId = trim((string)($body['user_id'] ?? ''));
    $checks['user_id'] = preg_match('/^[A-Za-z0-9._:@\/-]{1,128}$/', $userId) === 1;
    $email = trim((string)($body['customer_email'] ?? ''));
    $checks['customer_email'] = $email === '' || (filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 180);
    $mobile = trim((string)($body['customer_mobile'] ?? ''));
    $checks['customer_mobile'] = $mobile === '' || pb_checkout_normalize_bd_mfs_number($mobile) !== '';
    foreach (['return_url','cancel_url'] as $field) {
        $url = trim((string)($body[$field] ?? ''));
        $checks[$field] = $url === '' || (pb_checkout_https_url($url) !== '' && strlen($url) <= 2048);
    }
    $webhook = trim((string)($body['webhook_url'] ?? ''));
    $webhookParts = $webhook === '' ? [] : parse_url($webhook);
    $checks['webhook_url'] = $webhook === '' || (pb_checkout_https_url($webhook) !== '' && is_array($webhookParts) && !isset($webhookParts['fragment']) && !isset($webhookParts['user']) && !isset($webhookParts['pass']) && (int)($webhookParts['port'] ?? 443) === 443 && !empty($key['record']['webhook_secret_cipher']));
    $metadata = $body['metadata'] ?? [];
    $metadataJson = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $checks['metadata'] = is_array($metadata) && is_string($metadataJson) && strlen($metadataJson) <= 4000;
    $checks['hosted_checkout_enabled'] = !empty($settings['enabled']);
    $checks['payment_method_available'] = !empty(pb_checkout_clean_options($settings));
    $allowedDomains = is_array($profile['allowed_domains'] ?? null) ? $profile['allowed_domains'] : [];
    foreach (['return_url','cancel_url','webhook_url'] as $field) {
        $url = trim((string)($body[$field] ?? ''));
        if ($url === '' || !$allowedDomains) continue;
        $host = strtolower(rtrim((string)(parse_url($url, PHP_URL_HOST) ?? ''), '.'));
        $checks['domain_' . $field] = $host !== '' && in_array($host, $allowedDomains, true);
    }
    $failed = [];
    foreach ($checks as $name=>$passed) if (!$passed) $failed[] = $name;
    return [
        'ok'=>count($failed) === 0,
        'checks'=>$checks,
        'failed_checks'=>$failed,
        'order_id'=>$orderId,
        'amount'=>$amount,
        'currency'=>'BDT',
        'checkout_page'=>[
            'id'=>(string)($profile['id'] ?? ''),
            'name'=>(string)($profile['name'] ?? ''),
            'slug'=>(string)($profile['slug'] ?? ''),
            'enabled'=>!empty($profile['legacy']) || !empty($profile['enabled'])
        ],
        'would_create_payment'=>false,
        'payment_session_writes'=>0,
        'rate_limit_checks'=>true
    ];
}

function geteway_api_test_request(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['status'=>false,'message'=>'POST required.']);
    $body = geteway_normalize_create_body(request_json());
    $key = geteway_merchant_key($body, 'test-request');
    $profile = geteway_profile_for_key($key, $body);
    $result = geteway_validate_test_request($body, $key, $profile);
    pb_checkout_json(!empty($result['ok']) ? 200 : 422, [
        'status'=>!empty($result['ok']),
        'mode'=>'dry_run',
        'message'=>!empty($result['ok']) ? 'Request validation passed. No payment session was created.' : 'Request validation failed. No payment session was created.',
        'data'=>$result
    ]);
}

function geteway_api_create_payment(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['status' => false, 'message' => 'POST required.']);
    $body = geteway_normalize_create_body(request_json());
    $key = geteway_merchant_key($body, 'create');
    $orderId = trim((string)($body['order_id'] ?? ''));
    if ($orderId === '') pb_checkout_json(422, ['status' => false, 'message' => 'order_id is required.']);
    if (!preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $orderId)) pb_checkout_json(422, ['status' => false, 'message' => 'order_id format is invalid.']);
    $email = (string)($body['customer_email'] ?? '');
    if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 180)) pb_checkout_json(422, ['status' => false, 'message' => 'email_address is invalid.']);
    $mobileRaw = (string)($body['customer_mobile'] ?? '');
    $mobile = $mobileRaw === '' ? '' : pb_checkout_normalize_bd_mfs_number($mobileRaw);
    if ($mobileRaw !== '' && $mobile === '') pb_checkout_json(422, ['status' => false, 'message' => 'mobile_number must be a valid Bangladesh mobile number.']);
    $body['customer_mobile'] = $mobile;
    try {
        $created = pb_checkout_create_session_record($body, $key, 'merchant_api');
    } catch (DomainException $e) {
        pb_checkout_json(409, ['status' => false, 'message' => $e->getMessage()]);
    } catch (InvalidArgumentException $e) {
        pb_checkout_json(422, ['status' => false, 'message' => $e->getMessage()]);
    } catch (Throwable $e) {
        pb_admin_log('error', 'geteway_create_failed', get_class($e) . ': ' . $e->getMessage());
        $message = strpos($e->getMessage(), 'Public backend URL is not configured') !== false
            ? 'Public Payment URL is not configured. Set PB_PUBLIC_BASE_URL to the public HTTPS Gateway domain.'
            : 'Payment session could not be created.';
        pb_checkout_json(503, ['status' => false, 'message' => $message]);
    }
    $ppId = (string)$created['session_id'];
    $session = is_array($created['session'] ?? null) ? $created['session'] : [];
    $session['payment_id'] = $ppId;
    $paymentRecord = [
        'pp_id_hash' => hash('sha256', $ppId),
        'pp_id_hint' => substr($ppId, 0, 12),
        'session_hash' => (string)$created['session_hash'],
        'merchant_key_hash' => (string)$key['hash'],
        'order_id' => (string)$created['order_id'],
        'user_id' => (string)$created['user_id'],
        'amount' => (float)$created['amount'],
        'currency' => 'BDT',
        'status' => geteway_status_name($session),
        'payment_status' => (string)($session['status'] ?? 'open'),
        'customer_name' => (string)($body['customer_name'] ?? ''),
        'customer_email' => $email,
        'customer_mobile' => $mobile,
        'checkout_profile_id' => (string)($session['checkout_profile_id'] ?? ''),
        'checkout_profile_slug' => (string)($session['checkout_profile_slug'] ?? ''),
        'created_at' => (int)($session['created_at'] ?? time()),
        'updated_at' => time()
    ];
    $paymentPath = geteway_payment_path($ppId);
    if (!fb_create_only($paymentPath, $paymentRecord)) {
        $existing = fb_get($paymentPath);
        if (!is_array($existing) || !hash_equals((string)($existing['merchant_key_hash'] ?? ''), (string)$key['hash'])) {
            pb_checkout_json(503, ['status' => false, 'message' => 'Payment record could not be secured in Firebase.']);
        }
        $paymentRecord = array_merge($existing, $paymentRecord);
    }
    try {
        geteway_write_merchant_history($paymentRecord, $ppId);
    } catch (Throwable $historyError) {
        pb_admin_log('error', 'geteway_history_index_write_failed', get_class($historyError) . ': ' . $historyError->getMessage());
        pb_checkout_json(503, ['status'=>false,'message'=>'Payment was created but its merchant history index is not ready. Retry the same order_id safely.']);
    }
    $statusCode = !empty($created['reused_existing']) ? 200 : 201;
    pb_checkout_json($statusCode, [
        'status_code' => (string)$statusCode,
        'status' => true,
        'message' => !empty($created['reused_existing']) ? 'Existing payment session returned.' : 'Payment session created.',
        'invoice_number' => (string)$created['order_id'],
        'payment_amount' => number_format((float)$created['amount'], 2, '.', ''),
        'pp_id' => $ppId,
        'payment_id' => $ppId,
        'trackingNumber' => $ppId,
        'tracking_number' => $ppId,
        'invoice_id' => (string)$created['order_id'],
        'checkout_url' => (string)$created['payment_url'],
        'payment_url' => (string)$created['payment_url'],
        'order_id' => (string)$created['order_id'],
        'user_id' => (string)$created['user_id'],
        'amount' => (float)$created['amount'],
        'currency' => 'BDT',
        'payment_status' => (string)$created['status'],
        'reused_existing' => !empty($created['reused_existing']),
        'expires_at' => (int)$created['expires_at']
    ]);
}

function geteway_payment_result(array $session): array {
    $record = is_array($session['record'] ?? null) ? $session['record'] : [];
    $status = geteway_status_name($record);
    return [
        'status' => $status,
        'pp_id' => (string)($record['payment_id'] ?? ''),
        'trackingNumber' => (string)($record['payment_id'] ?? ''),
        'order_id' => (string)($record['order_id'] ?? $record['invoice_id'] ?? ''),
        'invoice_id' => (string)($record['invoice_id'] ?? $record['order_id'] ?? ''),
        'user_id' => (string)($record['external_user_id'] ?? ''),
        'amount' => (float)($record['amount'] ?? 0),
        'currency' => (string)($record['currency'] ?? 'BDT'),
        'method' => (string)($record['verified_method'] ?? ''),
        'txn_id' => (string)($record['verified_txn_id'] ?? ''),
        'created_at' => (int)($record['created_at'] ?? 0),
        'expires_at' => (int)($record['expires_at'] ?? 0),
        'paid_at' => (int)($record['verified_at'] ?? 0)
    ];
}

function geteway_api_transaction_history(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') pb_checkout_json(405, ['status'=>false,'message'=>'GET required.']);
    $key = geteway_merchant_key($_GET, 'transaction-history');
    try {
        $profile = geteway_profile_for_key($key, $_GET, false);
    } catch (InvalidArgumentException $e) {
        pb_checkout_json(422, ['status'=>false,'message'=>$e->getMessage()]);
    }
    $profileId = (string)($profile['id'] ?? '');
    $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT);
    if ($limit === false || $limit < 1 || $limit > 100) pb_checkout_json(422, ['status'=>false,'message'=>'limit must be an integer between 1 and 100.']);
    $before = trim((string)($_GET['before'] ?? ''));
    if ($before !== '' && !preg_match('/^[0-9]{10}_[a-f0-9]{64}$/', $before)) pb_checkout_json(422, ['status'=>false,'message'=>'before cursor is invalid.']);
    $query = ['orderBy'=>'"$key"', 'limitToLast'=>(string)($limit + 2)];
    if ($before !== '') $query['endAt'] = '"' . $before . '"';
    try {
        $rows = fb_query(geteway_merchant_history_path((string)$key['hash'], $profileId), $query);
    } catch (Throwable $e) {
        pb_admin_log('error', 'geteway_history_query_failed', get_class($e) . ': ' . $e->getMessage());
        pb_checkout_json(503, ['status'=>false,'message'=>'Transaction history is temporarily unavailable.']);
    }
    $ordered = [];
    foreach ($rows as $entryKey=>$row) {
        $entryKey = (string)$entryKey;
        if (!is_array($row) || !preg_match('/^[0-9]{10}_[a-f0-9]{64}$/', $entryKey)) continue;
        if ($before !== '' && strcmp($entryKey, $before) >= 0) continue;
        if (!hash_equals((string)$key['hash'], (string)($row['merchant_key_hash'] ?? ''))) continue;
        if ($profileId !== '' && (string)($row['checkout_profile_id'] ?? '') !== $profileId) continue;
        $ordered[$entryKey] = $row;
    }
    krsort($ordered, SORT_STRING);
    $hasMore = count($ordered) > $limit;
    $visible = array_slice($ordered, 0, $limit, true);
    $items = [];
    foreach ($visible as $entryKey=>$row) {
        $items[] = [
            'order_id'=>(string)($row['order_id'] ?? ''),
            'user_id'=>(string)($row['user_id'] ?? ''),
            'checkout_page'=>(string)($row['checkout_page'] ?? ''),
            'amount'=>(float)($row['amount'] ?? 0),
            'currency'=>(string)($row['currency'] ?? 'BDT'),
            'status'=>(string)($row['status'] ?? 'unknown'),
            'payment_status'=>(string)($row['payment_status'] ?? 'unknown'),
            'payment_method'=>(string)($row['payment_method'] ?? ''),
            'transaction_id'=>(string)($row['transaction_id'] ?? ''),
            'created_at'=>(int)($row['created_at'] ?? 0),
            'updated_at'=>(int)($row['updated_at'] ?? 0),
            'paid_at'=>(int)($row['paid_at'] ?? 0),
            'refund_status'=>(string)($row['refund_status'] ?? '')
        ];
    }
    $nextCursor = $hasMore && $visible ? (string)array_key_last($visible) : '';
    pb_checkout_json(200, [
        'status'=>true,
        'message'=>'Merchant transaction history.',
        'checkout_page'=>$profileId !== '' ? (string)($profile['slug'] ?? '') : 'legacy',
        'count'=>count($items),
        'limit'=>(int)$limit,
        'has_more'=>$hasMore,
        'next_cursor'=>$nextCursor,
        'items'=>$items
    ]);
}

function geteway_api_verify_payment(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['status' => false, 'message' => 'POST required.']);
    $body = request_json();
    $key = geteway_merchant_key($body, 'verify');
    $ppId = trim((string)($body['trackingNumber'] ?? ($body['pp_id'] ?? ($body['payment_id'] ?? ($body['session_id'] ?? '')))));
    if (!preg_match('/^[a-f0-9]{64}$/', $ppId)) pb_checkout_json(422, ['status' => false, 'message' => 'A valid pp_id is required.']);
    $session = geteway_session_for_merchant($ppId, $key);
    $session['record']['payment_id'] = $ppId;
    $session = pb_checkout_reconcile_session($session);
    $session = pb_checkout_refresh_expiry($session);
    $session = pb_checkout_recover_stale_session($session);
    if (strtolower((string)($session['record']['status'] ?? '')) === 'paid') {
        try { pb_checkout_dispatch_session_webhook((string)$session['hash']); } catch (Throwable $ignored) {}
    }
    geteway_sync_payment_index($session);
    $result = geteway_payment_result($session);
    $result['ok'] = true;
    $result['message'] = $result['status'] === 'completed' ? 'Payment verified successfully.' : 'Payment has not been confirmed yet.';
    pb_checkout_json(200, $result);
}

function geteway_api_payment_status(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') pb_checkout_json(405, ['status' => false, 'message' => 'GET required.']);
    $key = geteway_merchant_key($_GET, 'status');
    $ppId = trim((string)($_GET['trackingNumber'] ?? ($_GET['pp_id'] ?? ($_GET['payment_id'] ?? ''))));
    if (!preg_match('/^[a-f0-9]{64}$/', $ppId)) pb_checkout_json(422, ['status' => false, 'message' => 'A valid pp_id is required.']);
    $session = geteway_session_for_merchant($ppId, $key);
    $session['record']['payment_id'] = $ppId;
    $session = pb_checkout_reconcile_session($session);
    $session = pb_checkout_refresh_expiry($session);
    $session = pb_checkout_recover_stale_session($session);
    if (strtolower((string)($session['record']['status'] ?? '')) === 'paid') {
        try { pb_checkout_dispatch_session_webhook((string)$session['hash']); } catch (Throwable $ignored) {}
    }
    geteway_sync_payment_index($session);
    pb_checkout_json(200, array_merge(['ok' => true], geteway_payment_result($session)));
}

function geteway_api_cancel_payment(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['status'=>false,'message'=>'POST required.']);
    $body = request_json();
    $key = geteway_merchant_key($body, 'cancel');
    $ppId = trim((string)($body['trackingNumber'] ?? ($body['pp_id'] ?? ($body['payment_id'] ?? ''))));
    if (!preg_match('/^[a-f0-9]{64}$/', $ppId)) pb_checkout_json(422, ['status'=>false,'message'=>'A valid pp_id is required.']);
    $session = geteway_session_for_merchant($ppId, $key);
    $result = pb_checkout_cancel_session((string)$session['hash'], false);
    if (empty($result['ok'])) pb_checkout_json((int)($result['http_code'] ?? 409), ['status'=>false,'payment_status'=>(string)($result['status'] ?? 'failed'),'message'=>(string)($result['message'] ?? 'Payment could not be cancelled.')]);
    $updated = pb_checkout_get_session_by_hash((string)$session['hash']);
    if ($updated) geteway_sync_payment_index($updated);
    pb_checkout_json(200, ['status'=>true,'status_code'=>'200','pp_id'=>$ppId,'order_id'=>(string)($session['record']['order_id'] ?? ''),'payment_status'=>'cancelled','message'=>'Open payment session cancelled.']);
}

function geteway_api_refund_payment(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['status' => false, 'message' => 'POST required.']);
    $body = request_json();
    $key = geteway_merchant_key($body, 'refund');
    $ppId = trim((string)($body['trackingNumber'] ?? ($body['pp_id'] ?? ($body['payment_id'] ?? ''))));
    if (!preg_match('/^[a-f0-9]{64}$/', $ppId)) pb_checkout_json(422, ['status' => false, 'message' => 'A valid pp_id is required.']);
    $session = geteway_session_for_merchant($ppId, $key);
    $session = pb_checkout_reconcile_session($session);
    $record = $session['record'];
    if (strtolower((string)($record['status'] ?? '')) !== 'paid') pb_checkout_json(409, ['status' => false, 'message' => 'Only completed payments can be submitted for refund.']);
    $fullAmount = round((float)($record['amount'] ?? 0), 2);
    $requestedAmount = isset($body['amount']) && is_numeric($body['amount']) ? round((float)$body['amount'], 2) : $fullAmount;
    if ($requestedAmount <= 0 || abs($requestedAmount - $fullAmount) > 0.0049) pb_checkout_json(422, ['status' => false, 'message' => 'Only full-amount refund requests are supported. Partial refunds are not enabled.']);
    $reason = trim((string)($body['reason'] ?? ''));
    if ($reason === '' || strlen($reason) > 300) pb_checkout_json(422, ['status' => false, 'message' => 'A refund reason of 1–300 characters is required.']);
    $path = geteway_refund_path($ppId);
    $refundId = 'GWR-' . strtoupper(bin2hex(random_bytes(8)));
    $refundRecord = [
        'refund_id' => $refundId,
        'pp_id_hash' => hash('sha256', $ppId),
        'pp_id_hint' => substr($ppId, 0, 12),
        'session_hash' => (string)$session['hash'],
        'merchant_key_hash' => (string)$key['hash'],
        'order_id' => (string)($record['order_id'] ?? $record['invoice_id'] ?? ''),
        'amount' => $requestedAmount,
        'currency' => 'BDT',
        'reason' => u_substr($reason, 0, 300),
        'status' => 'requested',
        'created_at' => time(),
        'updated_at' => time(),
        'refund_mode' => 'manual_mfs'
    ];
    if (!fb_create_only($path, $refundRecord)) {
        $existing = fb_get($path);
        if (!is_array($existing) || !hash_equals((string)($existing['merchant_key_hash'] ?? ''), (string)$key['hash'])) {
            pb_checkout_json(404, ['status' => false, 'message' => 'Payment was not found.']);
        }
        pb_checkout_json(200, ['status' => true, 'refund_id' => (string)($existing['refund_id'] ?? ''), 'refund_status' => (string)($existing['status'] ?? 'requested'), 'reused_existing' => true, 'message' => 'A refund request already exists for this payment.']);
    }
    fb_write('PATCH', geteway_payment_path($ppId), ['refund_status' => 'requested', 'refund_requested_at' => time()]);
    pb_admin_log('info', 'geteway_refund_requested', 'Merchant submitted a refund request.', ['txn_id' => (string)($record['verified_txn_id'] ?? '')]);
    pb_checkout_json(202, ['status' => true, 'refund_id' => $refundId, 'refund_status' => 'requested', 'amount' => $requestedAmount, 'currency' => 'BDT', 'message' => 'Refund request was submitted for Admin review. Funds are not automatically transferred.']);
}

function geteway_api_checkout_redirect(): void {
    $body = [];
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') $body = $_GET;
    else $body = array_merge($_GET, $_POST, request_json());
    $ppId = trim((string)($body['trackingNumber'] ?? ($body['pp_id'] ?? ($body['payment_id'] ?? ($body['session_id'] ?? '')))));
    if (!preg_match('/^[a-f0-9]{64}$/', $ppId)) pb_checkout_json(422, ['status' => false, 'message' => 'A valid pp_id is required.']);
    $session = pb_checkout_get_session($ppId);
    if (!$session) pb_checkout_json(404, ['status' => false, 'message' => 'Payment link was not found.']);
    $keyRaw = trim(header_value('X-API-Key'));
    $authorization = trim(header_value('Authorization'));
    if ($keyRaw === '' && preg_match('/^Bearer\s+(.+)$/i', $authorization, $match)) $keyRaw = trim($match[1]);
    if ($keyRaw !== '') {
        $key = verification_key_record($keyRaw);
        $owner = (string)($session['record']['merchant_key_hash'] ?? '');
        if (empty($key['record']['merchant_api_enabled']) || $owner === '' || !hash_equals((string)$key['hash'], $owner)) pb_checkout_json(404, ['status' => false, 'message' => 'Payment link was not found.']);
    }
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Location: ' . pb_checkout_payment_url(pb_checkout_public_base_url(), is_array($session['record'] ?? null) ? $session['record'] : [], $ppId), true, 302);
    exit;
}

function geteway_handle_route(string $route, string $method): void {
    if ($route === 'api/geteway/test-request') { geteway_api_test_request(); return; }
    if ($route === 'api/geteway/create-payment') { geteway_api_create_payment(); return; }
    if ($route === 'api/geteway/verify-payment') { geteway_api_verify_payment(); return; }
    if ($route === 'api/geteway/status') { geteway_api_payment_status(); return; }
    if ($route === 'api/geteway/transaction-history') { geteway_api_transaction_history(); return; }
    if ($route === 'api/geteway/transaction-status') { geteway_api_transaction_status_v1(); return; }
    if ($route === 'api/geteway/v2/transaction-status') { geteway_api_transaction_status_v2(); return; }
    if ($route === 'api/geteway/cancel-payment') { geteway_api_cancel_payment(); return; }
    if ($route === 'api/geteway/refund-payment') { geteway_api_refund_payment(); return; }
    if ($route === 'api/geteway/checkout/redirect') { geteway_api_checkout_redirect(); return; }
    pb_checkout_json(404, ['status' => false, 'message' => 'Geteway API endpoint not found.']);
}
