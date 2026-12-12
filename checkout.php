<?php

if (!defined('PB_BOOTSTRAPPED')) { http_response_code(404); exit; }

function pb_checkout_default_sms_senders(): array {
    
    
    return [
        'bkash' => ['bkash', '16247'],
        'nagad' => ['nagad', '16167'],
        'rocket' => ['dbbl', 'rocket', '16216']
    ];
}

function pb_checkout_defaults(): array {
    $methods = [];
    $sequence = 1;
    foreach (['bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket'] as $key => $label) {
        $methods[$key] = [
            'enabled' => false,
            'display_name' => $label,
            'accounts' => [
                'personal' => ['enabled' => false, 'label' => 'PERSONAL', 'number' => '', 'collector_sim_number' => '', 'instructions' => '', 'sort_order' => $sequence++],
                'agent' => ['enabled' => false, 'label' => 'AGENT', 'number' => '', 'collector_sim_number' => '', 'instructions' => '', 'sort_order' => $sequence++]
            ]
        ];
    }
    return [
        'enabled' => false,
        'brand_name' => 'Payment Gateway',
        'logo_url' => '',
        'payment_note' => 'Send the exact amount shown on this page, then enter your transaction ID.',
        'verify_sender_number' => false,
        'verify_recipient_sim' => false,
        'wait_seconds' => 10,
        'poll_interval_ms' => 500,
        'methods' => $methods,
        'sms_sender_allowlist' => pb_checkout_default_sms_senders(),
        'bangla_qr' => [
            'enabled' => false,
            'mode' => 'static',
            'image_url' => '',
            'merchant_name' => '',
            'instructions' => 'Scan this Bangla QR or upload its image in a participating bank/MFS app where supported. For a static QR, enter the exact amount shown on this checkout and confirm the merchant name before paying.',
            'sort_order' => 99
        ],
        'updated_at' => 0
    ];
}

function pb_checkout_settings(string $profileId = ''): array {
    $defaults = pb_checkout_defaults();
    if ($profileId !== '') {
        if (!preg_match('/^[a-z0-9_-]{8,48}$/', $profileId)) throw new InvalidArgumentException('Checkout page identifier is invalid.');
        $saved = fb_get('checkout_profiles/' . $profileId . '/settings');
    } else {
        $saved = fb_get('settings/hosted_checkout');
    }
    if (!is_array($saved)) $saved = [];
    $settings = array_replace_recursive($defaults, $saved);
    
    foreach (['bkash', 'nagad', 'rocket'] as $method) {
        $savedAccounts = $saved['methods'][$method]['accounts'] ?? [];
        if (is_array($savedAccounts) && !isset($savedAccounts['agent']) && isset($savedAccounts['merchant']) && is_array($savedAccounts['merchant'])) {
            $settings['methods'][$method]['accounts']['agent'] = array_replace(
                $defaults['methods'][$method]['accounts']['agent'],
                $savedAccounts['merchant'],
                ['label' => 'AGENT']
            );
        }
        if (!isset($settings['methods'][$method]) || !is_array($settings['methods'][$method])) $settings['methods'][$method] = $defaults['methods'][$method];
        foreach (['personal', 'agent'] as $accountType) {
            if (!isset($settings['methods'][$method]['accounts'][$accountType]) || !is_array($settings['methods'][$method]['accounts'][$accountType])) {
                $settings['methods'][$method]['accounts'][$accountType] = $defaults['methods'][$method]['accounts'][$accountType];
            }
            $settings['methods'][$method]['accounts'][$accountType]['label'] = strtoupper($accountType);
            $settings['methods'][$method]['accounts'][$accountType]['sort_order'] = max(1, min(999, (int)($settings['methods'][$method]['accounts'][$accountType]['sort_order'] ?? $defaults['methods'][$method]['accounts'][$accountType]['sort_order'])));
            $simValue = trim((string)($settings['methods'][$method]['accounts'][$accountType]['collector_sim_number'] ?? ''));
            $settings['methods'][$method]['accounts'][$accountType]['collector_sim_number'] = $simValue === '' ? '' : pb_checkout_normalize_bd_mfs_number($simValue);
            $numberValue = trim((string)($settings['methods'][$method]['accounts'][$accountType]['number'] ?? ''));
            $normalizedNumber = $numberValue === '' ? '' : pb_checkout_normalize_bd_mfs_number($numberValue);
            if ($normalizedNumber !== '') $settings['methods'][$method]['accounts'][$accountType]['number'] = $normalizedNumber;
        }
        unset($settings['methods'][$method]['accounts']['merchant']);
    }
    $savedAllow = is_array($saved['sms_sender_allowlist'] ?? null) ? $saved['sms_sender_allowlist'] : [];
    foreach (['bkash', 'nagad', 'rocket'] as $method) {
        $rawList = $savedAllow[$method] ?? $defaults['sms_sender_allowlist'][$method];
        if (is_string($rawList)) $rawList = explode(',', $rawList);
        if (!is_array($rawList)) $rawList = $defaults['sms_sender_allowlist'][$method];
        $clean = [];
        foreach ($rawList as $senderId) {
            $senderId = u_lower(trim((string)$senderId));
            if ($senderId !== '' && preg_match('/^[\p{L}0-9._-]{2,40}$/u', $senderId)) $clean[$senderId] = $senderId;
        }
        $settings['sms_sender_allowlist'][$method] = array_values($clean);
    }
    $qr = is_array($settings['bangla_qr'] ?? null) ? $settings['bangla_qr'] : $defaults['bangla_qr'];
    $qr['mode'] = 'static'; 
    $qr['image_url'] = pb_checkout_https_url((string)($qr['image_url'] ?? ''));
    $qr['sort_order'] = max(1, min(999, (int)($qr['sort_order'] ?? 99)));
    $settings['bangla_qr'] = array_replace($defaults['bangla_qr'], $qr);
    
    unset($settings['support_note'], $settings['support_whatsapp'], $settings['support_email'], $settings['support_phone'], $settings['customer_phone'], $settings['customer_email']);
    $settings['verify_sender_number'] = false;
    $settings['verify_recipient_sim'] = false;
    return $settings;
}

function pb_checkout_sender_method(string $sender): string {
    $sender = u_lower(trim($sender));
    if ($sender === '') return '';
    try { $settings = pb_checkout_settings(); }
    catch (Throwable $ignored) { $settings = pb_checkout_defaults(); }
    foreach (['bkash', 'nagad', 'rocket'] as $method) {
        foreach (($settings['sms_sender_allowlist'][$method] ?? []) as $allowed) {
            if (hash_equals((string)$allowed, $sender)) return $method;
        }
    }
    return '';
}

function pb_gateway_normalize_sms_digits(string $value): string {
    return strtr($value, [
        '০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
    ]);
}


function pb_gateway_parse_sms(string $body): array {
    $body = pb_gateway_normalize_sms_digits(trim($body));
    $lower = u_lower($body);
    if ($body === '' || preg_match('/\b(?:otp|one[ -]?time password|verification code|security code|pin(?: code)?|password)\b/i', $body)) {
        return ['ok'=>false, 'reason'=>'empty_or_sensitive'];
    }
    $txnId = '';
    if (preg_match('/\b(?:trx\s*id|trxid|txn\s*id|txnid|tnx\s*id|tnxid|transaction\s*(?:id|no\.?|number))\s*[:#=\-]?\s*([A-Z0-9][A-Z0-9_-]{3,31})/i', $body, $m)) {
        $txnId = strtoupper($m[1]);
    }
    $amount = 0.0;
    $amountPatterns = [
        '/\b(?:amount|received\s+amount|payment\s+amount|credited\s+amount)\s*[:=]?\s*(?:(?:tk\.?|bdt|৳|taka|টাকা)\s*)?([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu',
        '/(?:tk\.?|bdt|৳|taka|টাকা)\s*[:=\-]?\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu',
        '/([0-9][0-9,]*(?:\.[0-9]{1,2})?)\s*(?:tk\.?|bdt|৳|taka|টাকা)/iu'
    ];
    foreach ($amountPatterns as $pattern) {
        if (preg_match($pattern, $body, $m)) { $amount = (float)str_replace(',', '', $m[1]); break; }
    }
    $fee = 0.0; $balance = 0.0;
    if (preg_match('/\b(?:fee|comm(?:ission)?)\s*[:=]?\s*(?:(?:tk\.?|bdt|৳)\s*)?([0-9][0-9,]*(?:\.[0-9]{1,2})?)/i', $body, $m)) $fee = (float)str_replace(',', '', $m[1]);
    if (preg_match('/\b(?:balance|your\s+a\/c\s+balance)\s*[:=]?\s*(?:(?:tk\.?|bdt|৳)\s*)?([0-9][0-9,]*(?:\.[0-9]{1,2})?)/i', $body, $m)) $balance = (float)str_replace(',', '', $m[1]);

    $hasQr = preg_match('/bangla\s*[- ]?qr|qr\s+payment/i', $body) === 1;
    $hasCashOut = preg_match('/cash[\s-]*out/i', $body) === 1;
    $hasCashIn = preg_match('/cash[\s-]*in/i', $body) === 1;
    $hasReceived = preg_match('/you\s+have\s+received|money\s+received|payment\s+received|received\s+payment|received\s+from|\breceived\b|\bcredited\b|টাকা\s*[প][ে]য়েছেন/i', $body) === 1;
    $hasDebit = preg_match('/you\s+have\s+sent|you\s+sent|sent\s+to|paid\s+to|you\s+paid|\bdebited\b|successful\s+to\b/i', $body) === 1;
    $hasFrom = preg_match('/\bfrom\s+(?:(?:other\s+)?mfs\s+)?(?:a\/c\s*:\s*)?(?:\+?88)?01[3-9][0-9*]{8,9}/i', $body) === 1;
    $hasTo = preg_match('/\bto\s+(?:a\/c\s*:\s*)?(?:\+?88)?01[3-9][0-9*]{8,9}/i', $body) === 1;

    $type = 'other_payment';
    if ($hasQr) $type = 'bangla_qr_payment';
    elseif ($hasCashIn) $type = 'cash_in';
    elseif ($hasCashOut) $type = 'cash_out';
    elseif (preg_match('/you\s+have\s+received\s+payment|payment\s+received|received\s+payment|\bpayment\b.{0,50}\breceived\b/i', $body)) $type = 'payment_received';
    elseif (preg_match('/you\s+have\s+received|money\s+received|received\s+from/i', $body)) $type = 'send_money';
    elseif (preg_match('/send\s+money|p2p/i', $body)) $type = 'send_money';
    elseif (preg_match('/\bpayment\b/i', $body)) $type = 'payment';

    
    
    
    $direction = 'unknown';
    if ($hasDebit && !$hasReceived) $direction = 'debit';
    elseif ($hasQr && $hasReceived) $direction = 'credit';
    elseif ($hasCashOut) {
        if ($hasReceived || ($hasFrom && !$hasTo)) $direction = 'credit';
        elseif ($hasTo || $hasDebit) $direction = 'debit';
    } elseif ($hasCashIn) {
        if ($hasTo && !$hasFrom) $direction = 'debit';
        elseif ($hasReceived || $hasFrom) $direction = 'credit';
    } elseif ($hasReceived) $direction = 'credit';
    elseif (preg_match('/\bto\s+/i', $body)) $direction = 'debit';

    $counterparty = '';
    if (preg_match('/\b(?:from|sender|sender\s+number|customer|uddokta|agent|উদ্যোক্তা)\s*[:=]?\s*(?:a\/c\s*:\s*)?((?:\+?88)?01[3-9][0-9*]{8,9})/iu', $body, $m)) {
        $counterparty = preg_replace('/\D+/', '', $m[1]);
    }
    $reference = '';
    if (preg_match('/\b(?:ref|reference)\s*[:#=\-]?\s*([^\r\n.]{1,80})/i', $body, $m)) $reference = trim($m[1]);
    $ok = $txnId !== '' && $amount > 0 && in_array($direction, ['credit','debit'], true);
    return [
        'ok'=>$ok, 'reason'=>$ok?'':'missing_txn_amount_or_direction',
        'txn_id'=>$txnId, 'amount'=>$amount, 'fee_amount'=>$fee, 'balance'=>$balance,
        'transaction_type'=>$type, 'direction'=>$direction, 'counterparty_number'=>$counterparty,
        'reference'=>$reference, 'parse_status'=>$ok?'complete':($txnId===''?'missing_txn_id':($amount<=0?'missing_amount':'unknown_direction'))
    ];
}

function pb_checkout_https_url(string $value, bool $allowLocalHttp = false): string {
    $value = trim($value);
    if ($value === '') return '';
    $parts = parse_url($value);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return '';
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)$parts['host']);
    if ($scheme !== 'https' && !($allowLocalHttp && $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true))) return '';
    if (filter_var($host, FILTER_VALIDATE_IP) !== false && !in_array($host, ['127.0.0.1', '::1'], true)) return '';
    return $value;
}

function pb_checkout_public_base_url(): string {
    
    
    $base = trim(envv('PB_PUBLIC_BASE_URL'));
    if ($base === '') $base = trim(envv('ALTARE_URL'));
    if ($base !== '') {
        $parts = parse_url($base);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || !in_array((string)($parts['path'] ?? ''), ['', '/'], true)) return '';
        $safe = pb_checkout_https_url($base, true);
        if ($safe === '') return '';
        return rtrim($safe, '/');
    }
    
    
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if (!preg_match('/^(localhost|127\.0\.0\.1)(:\d{1,5})?$/', $host)) return '';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme = $https ? 'https' : 'http';
    return pb_checkout_https_url($scheme . '://' . $host, true);
}

function pb_checkout_clean_options(array $settings): array {
    $options = [];
    $stableIndex = 0;
    foreach (['bkash', 'nagad', 'rocket'] as $method) {
        $methodCfg = $settings['methods'][$method] ?? [];
        if (!is_array($methodCfg) || empty($methodCfg['enabled'])) continue;
        $displayName = trim((string)($methodCfg['display_name'] ?? ucfirst($method)));
        if ($displayName === '') $displayName = ucfirst($method);
        foreach (['personal', 'agent'] as $accountType) {
            $account = $methodCfg['accounts'][$accountType] ?? [];
            if (!is_array($account) || empty($account['enabled'])) continue;
            $number = trim((string)($account['number'] ?? ''));
            if ($number === '') continue;
            $options[] = [
                'id' => $method . '_' . $accountType,
                'method' => $method,
                'method_name' => u_substr($displayName, 0, 40),
                'account_type' => $accountType,
                'label' => strtoupper($accountType),
                'number' => u_substr($number, 0, 40),
                'collector_sim_number' => u_substr(trim((string)($account['collector_sim_number'] ?? '')), 0, 40),
                'instructions' => u_substr(trim((string)($account['instructions'] ?? '')), 0, 500),
                'sort_order' => max(1, min(999, (int)($account['sort_order'] ?? 999))),
                '_stable_index' => $stableIndex++
            ];
        }
    }
    $qr = is_array($settings['bangla_qr'] ?? null) ? $settings['bangla_qr'] : [];
    $qrImage = pb_checkout_https_url((string)($qr['image_url'] ?? ''));
    if (!empty($qr['enabled']) && $qrImage !== '') {
        $options[] = [
            'id' => 'bangla_qr', 'method' => 'bangla_qr',
            'method_name' => 'Bangla QR', 'account_type' => 'qr', 'label' => 'SCAN & PAY',
            'number' => '', 'collector_sim_number' => '', 'instructions' => u_substr(trim((string)($qr['instructions'] ?? '')), 0, 500),
            'qr_image_url' => $qrImage,
            'qr_merchant_name' => u_substr(trim((string)($qr['merchant_name'] ?? '')), 0, 80),
            'sort_order' => max(1, min(999, (int)($qr['sort_order'] ?? 99))),
            '_stable_index' => $stableIndex++
        ];
    }
    usort($options, function (array $a, array $b): int {
        $byOrder = ((int)$a['sort_order']) <=> ((int)$b['sort_order']);
        return $byOrder !== 0 ? $byOrder : (((int)$a['_stable_index']) <=> ((int)$b['_stable_index']));
    });
    foreach ($options as &$option) unset($option['_stable_index']);
    unset($option);
    return $options;
}


function pb_checkout_normalize_bd_mfs_number(string $raw): string {
    $digitsMap = [
        '০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9'
    ];
    $translated = strtr(trim($raw), $digitsMap);
    if (preg_match('/(?:^|[^0-9])(?:00880|\+?880)[\s().-]*(1[3-9](?:[\s().-]*[0-9]){8})(?![0-9])/', $translated, $match)) {
        $local = '0' . preg_replace('/[^0-9]/', '', $match[1]);
        if (preg_match('/^01[3-9][0-9]{8}$/', $local)) return $local;
    }
    if (preg_match('/(?:^|[^0-9])(01[3-9](?:[\s().-]*[0-9]){8})(?![0-9])/', $translated, $match)) {
        $local = preg_replace('/[^0-9]/', '', $match[1]);
        if (preg_match('/^01[3-9][0-9]{8}$/', $local)) return $local;
    }
    $digits = preg_replace('/[^0-9]+/', '', $translated) ?? '';
    if (strpos($digits, '00880') === 0 && strlen($digits) === 15) $digits = '0' . substr($digits, 5);
    elseif (strpos($digits, '880') === 0 && strlen($digits) === 13) $digits = '0' . substr($digits, 3);
    return preg_match('/^01[3-9][0-9]{8}$/', $digits) ? $digits : '';
}

function pb_checkout_save_from_post(array $post): array {
    $settings = pb_checkout_defaults();
    $settings['enabled'] = isset($post['checkout_enabled']);
    $brand = trim((string)($post['brand_name'] ?? 'Payment Gateway'));
    $settings['brand_name'] = u_substr($brand !== '' ? $brand : 'Payment Gateway', 0, 80);
    $logoUrl = trim((string)($post['logo_url'] ?? ''));
    if ($logoUrl !== '' && pb_checkout_https_url($logoUrl) === '') throw new RuntimeException('Logo URL must be a valid HTTPS URL.');
    $settings['logo_url'] = $logoUrl;
    $settings['payment_note'] = u_substr(trim((string)($post['payment_note'] ?? '')), 0, 500);
    $settings['verify_sender_number'] = false;
    $settings['verify_recipient_sim'] = false;
    $settings['wait_seconds'] = max(0, min(60, (int)($post['wait_seconds'] ?? 10)));
    $settings['poll_interval_ms'] = max(500, min(3000, (int)($post['poll_interval_ms'] ?? 500)));
    $settings['sms_sender_allowlist'] = [];
    $defaultSenders = pb_checkout_default_sms_senders();
    foreach (['bkash', 'nagad', 'rocket'] as $senderMethod) {
        $rawSenders = trim((string)($post[$senderMethod . '_sms_senders'] ?? implode(',', $defaultSenders[$senderMethod])));
        $senderItems = preg_split('/[,;\r\n]+/', $rawSenders) ?: [];
        $cleanSenders = [];
        foreach ($senderItems as $senderId) {
            $senderId = u_lower(trim((string)$senderId));
            if ($senderId === '') continue;
            if (!preg_match('/^[\p{L}0-9._-]{2,40}$/u', $senderId)) throw new RuntimeException('Invalid ' . ucfirst($senderMethod) . ' SMS sender ID. Use exact sender IDs separated by commas.');
            $cleanSenders[$senderId] = $senderId;
        }
        if (count($cleanSenders) > 20) throw new RuntimeException('Maximum 20 SMS sender IDs are allowed per provider.');
        $settings['sms_sender_allowlist'][$senderMethod] = array_values($cleanSenders);
    }
    $qrImage = trim((string)($post['qr_image_url'] ?? ''));
    if ($qrImage !== '' && pb_checkout_https_url($qrImage) === '') throw new RuntimeException('Bangla QR image must be a valid HTTPS URL from your bank/acquirer.');
    $qrEnabled = isset($post['qr_enabled']);
    if ($qrEnabled && $qrImage === '') throw new RuntimeException('Upload your acquirer-issued Static Bangla QR image to a public HTTPS location and enter its URL.');
    $settings['bangla_qr'] = [
        'enabled' => $qrEnabled,
        'mode' => 'static',
        'image_url' => $qrImage,
        'merchant_name' => u_substr(trim((string)($post['qr_merchant_name'] ?? '')), 0, 80),
        'instructions' => u_substr(trim((string)($post['qr_instructions'] ?? '')), 0, 500),
        'sort_order' => max(1, min(999, (int)($post['qr_sort_order'] ?? 99)))
    ];

    $defaultSequence = 1;
    foreach (['bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket'] as $method => $label) {
        $methodEnabled = isset($post[$method . '_enabled']);
        $displayName = trim((string)($post[$method . '_display_name'] ?? $label));
        $accounts = [];
        foreach (['personal' => 'PERSONAL', 'agent' => 'AGENT'] as $accountType => $accountLabel) {
            $numberRaw = trim((string)($post[$method . '_' . $accountType . '_number'] ?? ''));
            $number = $numberRaw === '' ? '' : pb_checkout_normalize_bd_mfs_number($numberRaw);
            $enabled = isset($post[$method . '_' . $accountType . '_enabled']);
            if ($enabled && $number === '') {
                throw new RuntimeException(ucfirst($method) . ' ' . strtolower($accountLabel) . ' recipient number must be a valid Bangladesh mobile number, e.g. 017XXXXXXXX or +88017XXXXXXXX.');
            }
            $collectorSimRaw = trim((string)($post[$method . '_' . $accountType . '_collector_sim_number'] ?? ''));
            $collectorSim = $collectorSimRaw === '' ? '' : pb_checkout_normalize_bd_mfs_number($collectorSimRaw);
            $sequenceRaw = trim((string)($post[$method . '_' . $accountType . '_order'] ?? ''));
            $sequence = $sequenceRaw === '' ? $defaultSequence : (int)$sequenceRaw;
            if ($sequence < 1 || $sequence > 999) throw new RuntimeException('Account display sequence must be between 1 and 999.');
            $accounts[$accountType] = [
                'enabled' => $enabled,
                'label' => $accountLabel,
                'number' => $number,
                'collector_sim_number' => $collectorSim,
                'instructions' => u_substr(trim((string)($post[$method . '_' . $accountType . '_instructions'] ?? '')), 0, 500),
                'sort_order' => $sequence
            ];
            $defaultSequence++;
        }
        $settings['methods'][$method] = [
            'enabled' => $methodEnabled,
            'display_name' => u_substr($displayName !== '' ? $displayName : $label, 0, 40),
            'accounts' => $accounts
        ];
    }
    if ($settings['enabled'] && count(pb_checkout_clean_options($settings)) === 0) {
        throw new RuntimeException('Enable at least one payment method account and enter its recipient number before enabling Hosted Checkout.');
    }
    $settings['updated_at'] = time();
    return $settings;
}

function pb_checkout_session_path(string $hash): string { return 'checkout_sessions/' . $hash; }

function pb_checkout_create_rate_limit(string $keyHash, int $limit = 6000): array {
    $ceiling = function_exists('pb_rate_limit_ceiling') ? pb_rate_limit_ceiling() : 6000;
    return pb_token_bucket_rate_limit('merchant-create', $keyHash, $limit, 6000, $ceiling);
}

function pb_checkout_json(int $status, array $data): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function pb_checkout_get_session(string $token): array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return [];
    $hash = hash('sha256', $token);
    $record = fb_get(pb_checkout_session_path($hash));
    if (!is_array($record) || empty($record['verification_key_hash'])) return [];
    return ['hash' => $hash, 'path' => pb_checkout_session_path($hash), 'record' => $record];
}


function pb_checkout_get_session_by_hash(string $hash): array {
    if (!preg_match('/^[a-f0-9]{64}$/', $hash)) return [];
    $record = fb_get(pb_checkout_session_path($hash));
    if (!is_array($record) || empty($record['verification_key_hash'])) return [];
    return ['hash' => $hash, 'path' => pb_checkout_session_path($hash), 'record' => $record];
}





function pb_checkout_reconcile_session(array $session): array {
    $record = is_array($session['record'] ?? null) ? $session['record'] : [];
    $status = strtolower((string)($record['status'] ?? ''));
    $txnId = strtoupper(trim((string)($record['verify_txn_id'] ?? '')));
    $method = strtolower(trim((string)($record['verify_method'] ?? '')));
    if (!in_array($status, ['open', 'verifying'], true)
        || $txnId === '' || !preg_match('/^[A-Z0-9_-]{4,100}$/', $txnId)
        || !in_array($method, ['bkash', 'nagad', 'rocket'], true)) return $session;
    $session['_reconcile_check_ok'] = false;
    try {
        $candidate = query_candidate($method, $txnId, 2.5);
        $session['_reconcile_check_ok'] = true;
        if (!is_array($candidate)) return $session;
        $payment = $candidate['record'] ?? [];
        if (!is_array($payment) || empty($payment['verification_consumed'])
            || !hash_equals((string)($session['hash'] ?? ''), (string)($payment['checkout_session_hash'] ?? ''))
            || strtoupper((string)($payment['txn_id'] ?? '')) !== $txnId
            || strtolower((string)($payment['method'] ?? '')) !== $method) return $session;
        
        
        $session['_reconcile_consumed'] = true;
        $patch = [
            'status' => 'paid',
            'verify_started_at' => null,
            'verify_attempt_id' => null,
            'verify_txn_id' => null,
            'verify_method' => null,
            'verified_at' => (int)($payment['verified_at'] ?? time()),
            'verified_txn_id' => $txnId,
            'verified_method' => $method,
            'verified_amount' => (float)($payment['amount'] ?? 0),
            'verification_source' => 'hosted_checkout',
            'last_attempt_result' => 'success',
            'last_attempt_message' => 'Payment session reconciled from the consumed transaction record.'
        ];
        fb_write('PATCH', (string)$session['path'], $patch, 4.0);
        $session['record'] = array_merge($record, $patch);
        if (function_exists('pb_checkout_on_paid')) {
            $paidRecord = $session['record'];
            $paidRecord['session_hash'] = (string)($session['hash'] ?? '');
            pb_checkout_on_paid($paidRecord);
        }
    } catch (Throwable $e) {
        error_log('[PB_CHECKOUT] session reconciliation skipped: ' . get_class($e));
    }
    return $session;
}


function pb_checkout_recover_stale_session(array $session): array {
    if (!empty($session['_reconcile_consumed']) || empty($session['_reconcile_check_ok'])) return $session;
    $path = (string)($session['path'] ?? '');
    if ($path === '') return $session;
    try {
        $read = fb_request('GET', $path, null, ['X-Firebase-ETag: true'], [], 3.0);
        if ($read['code'] < 200 || $read['code'] >= 300 || !is_array($read['json'])) return $session;
        $record = $read['json'];
        if (strtolower((string)($record['status'] ?? '')) !== 'verifying'
            || (int)($record['verify_started_at'] ?? 0) <= 0
            || time() - (int)$record['verify_started_at'] < 180) return $session;
        $etag = trim((string)($read['headers']['etag'] ?? ''));
        if ($etag === '') return $session;
        $sessionExpired = (int)($record['expires_at'] ?? 0) <= time();
        $record['status'] = $sessionExpired ? 'expired' : 'open';
        $record['verify_started_at'] = null;
        $record['verify_attempt_id'] = null;
        $record['verify_txn_id'] = null;
        $record['verify_method'] = null;
        if ($sessionExpired) $record['expired_at'] = time();
        $record['last_attempt_result'] = 'interrupted';
        $record['last_attempt_message'] = $sessionExpired
            ? 'A stale verification lease was safely closed because the checkout session had expired.'
            : 'A stale verification lease was safely reopened after checking the canonical transaction record.';
        $write = fb_request('PUT', $path, $record, ['If-Match: ' . $etag], [], 3.0);
        if ($write['code'] >= 200 && $write['code'] < 300) $session['record'] = $record;
    } catch (Throwable $e) {
        error_log('[PB_CHECKOUT] stale session recovery skipped: ' . get_class($e));
    }
    return $session;
}


function pb_checkout_refresh_expiry(array $session): array {
    $path = (string)($session['path'] ?? '');
    if ($path === '') return $session;
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $record = is_array($session['record'] ?? null) ? $session['record'] : [];
        if (strtolower((string)($record['status'] ?? '')) !== 'open' || (int)($record['expires_at'] ?? 0) > time()) return $session;
        try {
            $read = fb_request('GET', $path, null, ['X-Firebase-ETag: true'], [], 3.0);
            if ($read['code'] < 200 || $read['code'] >= 300 || !is_array($read['json'])) return $session;
            $current = $read['json'];
            if (strtolower((string)($current['status'] ?? '')) !== 'open' || (int)($current['expires_at'] ?? 0) > time()) {
                $session['record'] = $current;
                return $session;
            }
            $etag = trim((string)($read['headers']['etag'] ?? ''));
            if ($etag === '') return $session;
            $current['status'] = 'expired';
            $current['expired_at'] = time();
            $write = fb_request('PUT', $path, $current, ['If-Match: ' . $etag], [], 3.0);
            if ($write['code'] === 412) continue;
            if ($write['code'] >= 200 && $write['code'] < 300) {
                $session['record'] = $current;
                return $session;
            }
            return $session;
        } catch (Throwable $e) {
            error_log('[PB_CHECKOUT] expiry refresh skipped: ' . get_class($e));
            return $session;
        }
    }
    return $session;
}


function pb_checkout_cancel_session(string $sessionHash, bool $admin = false): array {
    if (!preg_match('/^[a-f0-9]{64}$/', $sessionHash)) return ['http_code'=>404, 'ok'=>false, 'status'=>'not_found', 'message'=>'Checkout session not found.'];
    $path = pb_checkout_session_path($sessionHash);
    $read = fb_request('GET', $path, null, ['X-Firebase-ETag: true'], [], 3.0);
    if ($read['code'] === 404 || ($read['code'] >= 200 && $read['code'] < 300 && !is_array($read['json']))) {
        return ['http_code'=>404, 'ok'=>false, 'status'=>'not_found', 'message'=>'Checkout session not found.'];
    }
    if ($read['code'] < 200 || $read['code'] >= 300 || !is_array($read['json'])) {
        return ['http_code'=>503, 'ok'=>false, 'status'=>'service_unavailable', 'message'=>'Checkout service is temporarily unavailable.'];
    }
    $record = $read['json'];
    if (strtolower((string)($record['status'] ?? '')) !== 'open') {
        return ['http_code'=>409, 'ok'=>false, 'status'=>(string)($record['status'] ?? 'unknown'), 'message'=>'Only an open checkout session can be cancelled.'];
    }
    if ((int)($record['expires_at'] ?? 0) <= time()) {
        $record['status'] = 'expired';
        $record['expired_at'] = time();
        $etag = trim((string)($read['headers']['etag'] ?? ''));
        if ($etag === '') return ['http_code'=>503, 'ok'=>false, 'status'=>'service_unavailable', 'message'=>'Could not obtain a safe session lock.'];
        $write = fb_request('PUT', $path, $record, ['If-Match: ' . $etag], [], 3.0);
        if ($write['code'] === 412) return ['http_code'=>409, 'ok'=>false, 'status'=>'conflict', 'message'=>'The checkout changed while it was being cancelled. Refresh and try again.'];
        if ($write['code'] < 200 || $write['code'] >= 300) return ['http_code'=>503, 'ok'=>false, 'status'=>'service_unavailable', 'message'=>'Could not update the expired checkout session.'];
        return ['http_code'=>409, 'ok'=>false, 'status'=>'expired', 'message'=>'This checkout session has expired.'];
    }
    $etag = trim((string)($read['headers']['etag'] ?? ''));
    if ($etag === '') return ['http_code'=>503, 'ok'=>false, 'status'=>'service_unavailable', 'message'=>'Could not obtain a safe session lock.'];
    $record['status'] = 'cancelled';
    $record['cancelled_at'] = time();
    if ($admin) $record['cancelled_by_admin'] = true;
    $write = fb_request('PUT', $path, $record, ['If-Match: ' . $etag], [], 3.0);
    if ($write['code'] === 412) return ['http_code'=>409, 'ok'=>false, 'status'=>'conflict', 'message'=>'The checkout changed while it was being cancelled. Refresh and try again.'];
    if ($write['code'] < 200 || $write['code'] >= 300) return ['http_code'=>503, 'ok'=>false, 'status'=>'service_unavailable', 'message'=>'Could not cancel this checkout session.'];
    return ['http_code'=>200, 'ok'=>true, 'status'=>'cancelled', 'message'=>'Checkout session cancelled.'];
}


function pb_checkout_payment_url(string $baseUrl, array $session, string $token): string {
    $slug = strtolower(trim((string)($session['checkout_profile_slug'] ?? ($session['page_snapshot']['profile_slug'] ?? ''))));
    if ($slug !== '' && preg_match('/^[a-z0-9][a-z0-9-]{1,47}$/', $slug)) return $baseUrl . '/checkout/' . rawurlencode($slug) . '/' . $token;
    return $baseUrl . '/pay/' . $token;
}

function pb_checkout_create_session_record(array $body, array $key, string $source = 'merchant_api'): array {
    $profileBundle = function_exists('geteway_profile_for_key') ? geteway_profile_for_key($key) : ['id'=>'','slug'=>'','name'=>'','settings'=>pb_checkout_settings(),'allowed_domains'=>[]];
    $settings = $profileBundle['settings'];
    if (empty($settings['enabled'])) throw new RuntimeException('Hosted Checkout is disabled by administrator.');
    if (empty($key['record']['active']) || empty($key['record']['merchant_api_enabled'])) {
        throw new InvalidArgumentException('A dedicated active PBM Merchant API key is required. Create one from Admin → API & Keys.');
    }
    $amountRaw = $body['amount'] ?? null;
    $amountText = is_scalar($amountRaw) ? trim((string)$amountRaw) : '';
    if ($amountText === '' || !preg_match('/^\d{1,9}(?:\.\d{1,2})?$/', $amountText)) throw new InvalidArgumentException('A valid amount with no more than two decimal places is required.');
    $amount = round((float)$amountText, 2);
    if ($amount < 0.01 || $amount > 100000000) throw new InvalidArgumentException('Amount must be between 0.01 and 100,000,000 BDT.');
    $currency = strtoupper(trim((string)($body['currency'] ?? 'BDT')));
    if ($currency !== 'BDT') throw new InvalidArgumentException('Only BDT currency is currently supported.');
    $options = pb_checkout_clean_options($settings);
    if (!$options) throw new RuntimeException('No payment method is currently available.');
    $customer = is_array($body['customer'] ?? null) ? $body['customer'] : [];
    $customerName = trim((string)($body['customer_name'] ?? ($customer['name'] ?? '')));
    if (strlen($customerName) > 100) throw new InvalidArgumentException('customer_name is limited to 100 characters.');
    if ($source === 'merchant_api' && $customerName === '') throw new InvalidArgumentException('customer_name is required for Merchant API orders.');
    $customerEmail = trim((string)($body['customer_email'] ?? ''));
    if ($customerEmail !== '' && (!filter_var($customerEmail, FILTER_VALIDATE_EMAIL) || strlen($customerEmail) > 180)) throw new InvalidArgumentException('customer_email is invalid.');
    $customerMobileRaw = trim((string)($body['customer_mobile'] ?? ''));
    $customerMobile = $customerMobileRaw === '' ? '' : pb_checkout_normalize_bd_mfs_number($customerMobileRaw);
    if ($customerMobileRaw !== '' && $customerMobile === '') throw new InvalidArgumentException('customer_mobile must be a valid Bangladesh mobile number.');
    $externalUserId = trim((string)($body['user_id'] ?? ($body['external_user_id'] ?? '')));
    if ($externalUserId !== '' && (!preg_match('/^[A-Za-z0-9._:@\/-]{1,128}$/', $externalUserId))) throw new InvalidArgumentException('user_id may contain letters, numbers, dot, underscore, colon, slash and hyphen only.');
    if ($source !== 'admin' && $externalUserId === '') throw new InvalidArgumentException('user_id is required so the merchant account can be credited after payment.');
    $returnUrl = trim((string)($body['return_url'] ?? ''));
    if (strlen($returnUrl) > 2048 || ($returnUrl !== '' && pb_checkout_https_url($returnUrl) === '')) throw new InvalidArgumentException('return_url must be a valid HTTPS URL no longer than 2048 characters.');
    $cancelUrl = trim((string)($body['cancel_url'] ?? $returnUrl));
    if (strlen($cancelUrl) > 2048 || ($cancelUrl !== '' && pb_checkout_https_url($cancelUrl) === '')) throw new InvalidArgumentException('cancel_url must be a valid HTTPS URL no longer than 2048 characters.');
    $webhookUrl = trim((string)($body['webhook_url'] ?? ''));
    if (strlen($webhookUrl) > 2048) throw new InvalidArgumentException('webhook_url must be no longer than 2048 characters.');
    if ($webhookUrl !== '') {
        $webhookParts = parse_url($webhookUrl);
        if (pb_checkout_https_url($webhookUrl) === '' || !is_array($webhookParts)
            || isset($webhookParts['fragment']) || (int)($webhookParts['port'] ?? 443) !== 443) {
            throw new InvalidArgumentException('webhook_url must be a public HTTPS URL on port 443, without credentials or fragments.');
        }
        if (empty($key['record']['merchant_api_enabled'])) throw new InvalidArgumentException('webhook_url requires a Merchant API key created from Admin → API & Keys.');
        if (empty($key['record']['webhook_secret_cipher'])) throw new RuntimeException('Merchant webhook secret is not configured. Rotate/create the Merchant API key again.');
    }
    $allowedDomains = is_array($profileBundle['allowed_domains'] ?? null) ? $profileBundle['allowed_domains'] : [];
    if ($allowedDomains) {
        foreach (['return_url'=>$returnUrl, 'cancel_url'=>$cancelUrl, 'webhook_url'=>$webhookUrl] as $urlField=>$candidateUrl) {
            if ($candidateUrl === '') continue;
            $candidateHost = strtolower(rtrim((string)(parse_url($candidateUrl, PHP_URL_HOST) ?? ''), '.'));
            if ($candidateHost === '' || !in_array($candidateHost, $allowedDomains, true)) {
                throw new InvalidArgumentException($urlField . ' host is not registered for this checkout page. Add the domain in Admin → Checkout Pages.');
            }
        }
    }
    $invoiceId = trim((string)($body['order_id'] ?? ($body['invoice_id'] ?? '')));
    if ($source === 'merchant_api' && $invoiceId === '') throw new InvalidArgumentException('order_id is required for Merchant API orders.');
    if ($invoiceId !== '' && !preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $invoiceId)) throw new InvalidArgumentException('order_id may contain letters, numbers, dot, underscore, colon and hyphen only.');
    if ($invoiceId === '') $invoiceId = strtoupper('INV-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)));
    $metadata = $body['metadata'] ?? [];
    if (!is_array($metadata)) throw new InvalidArgumentException('metadata must be a JSON object.');
    $metadataJson = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($metadataJson) || strlen($metadataJson) > 4000) throw new InvalidArgumentException('metadata must be valid JSON and no larger than 4 KB.');
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $baseUrl = pb_checkout_public_base_url();
    if ($baseUrl === '') throw new RuntimeException('Public backend URL is not configured. Set PB_PUBLIC_BASE_URL or confirm the hosting domain.');
    $session = [
        'status' => 'open',
        'amount' => $amount,
        'currency' => 'BDT',
        'invoice_id' => u_substr($invoiceId, 0, 100),
        'order_id' => u_substr($invoiceId, 0, 100),
        'payment_id' => $token,
        'gateway' => 'geteway',
        'checkout_profile_id' => (string)($profileBundle['id'] ?? ''),
        'checkout_profile_slug' => (string)($profileBundle['slug'] ?? ''),
        'checkout_profile_name' => (string)($profileBundle['name'] ?? ''),
        'description' => u_substr(trim((string)($body['description'] ?? '')), 0, 180),
        'customer_name' => u_substr($customerName, 0, 100),
        'customer_email' => $customerEmail,
        'customer_mobile' => $customerMobile,
        'external_user_id' => u_substr($externalUserId, 0, 128),
        'metadata' => $metadata,
        'merchant_name' => (string)$settings['brand_name'],
        'return_url' => $returnUrl,
        'cancel_url' => $cancelUrl,
        'webhook_url' => $webhookUrl,
        'merchant_key_hash' => (string)$key['hash'],
        'verification_key_hash' => (string)$key['hash'],
        'available_options' => $options,
        'page_snapshot' => [
            'brand_name' => (string)$settings['brand_name'],
            'profile_id' => (string)($profileBundle['id'] ?? ''),
            'profile_slug' => (string)($profileBundle['slug'] ?? ''),
            'profile_name' => (string)($profileBundle['name'] ?? ''),
            'logo_url' => (string)$settings['logo_url'],
            'payment_note' => (string)$settings['payment_note'],
            'bangla_qr' => is_array($settings['bangla_qr'] ?? null) ? $settings['bangla_qr'] : [],
            
            'verify_sender_number' => false,
            'verify_recipient_sim' => false,
            'wait_seconds' => max(0, min(60, (int)($key['record']['wait_seconds'] ?? $settings['wait_seconds']))),
            'poll_interval_ms' => max(500, min(3000, (int)($key['record']['poll_interval_ms'] ?? $settings['poll_interval_ms'])))
        ],
        'source' => $source,
        'created_at' => time(),
        'expires_at' => time() + 1800,
        'session_hash_hint' => substr($tokenHash, 0, 12)
    ];
    $sessionPath = pb_checkout_session_path($tokenHash);
    if (!fb_create_only($sessionPath, $session)) throw new RuntimeException('Could not create checkout session. Retry safely.');
    
    $merchantOrderPath = 'merchant_orders/' . (string)$key['hash'] . '/' . hash('sha256', strtoupper($invoiceId));
    $tokenCipher = function_exists('encrypt_admin_key') ? encrypt_admin_key($token) : [];
    $orderIndex = [
        'order_id' => $invoiceId, 'session_hash' => $tokenHash,
        'checkout_profile_id' => (string)($profileBundle['id'] ?? ''),
        'created_at' => time(), 'source' => $source
    ];
    
    
    if ($tokenCipher) {
        $orderIndex['session_token_cipher'] = $tokenCipher['secret_cipher'];
        $orderIndex['session_token_iv'] = $tokenCipher['secret_iv'];
        $orderIndex['session_token_tag'] = $tokenCipher['secret_tag'];
    }
    if (!fb_create_only($merchantOrderPath, $orderIndex)) {
        try { fb_delete($sessionPath); } catch (Throwable $ignored) {}
        $existingIndex = fb_get($merchantOrderPath);
        $existingHash = (string)($existingIndex['session_hash'] ?? '');
        $existingSession = preg_match('/^[a-f0-9]{64}$/', $existingHash)
            ? fb_get(pb_checkout_session_path($existingHash)) : [];
        $existingToken = function_exists('decrypt_admin_key') ? decrypt_admin_key([
            'secret_cipher' => (string)($existingIndex['session_token_cipher'] ?? ''),
            'secret_iv' => (string)($existingIndex['session_token_iv'] ?? ''),
            'secret_tag' => (string)($existingIndex['session_token_tag'] ?? '')
        ]) : '';
        $existingMetadataJson = is_array($existingSession)
            ? json_encode($existingSession['metadata'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : false;
        $metadataMatches = is_string($existingMetadataJson)
            && hash_equals(hash('sha256', $existingMetadataJson), hash('sha256', $metadataJson));
        $sameOrder = is_array($existingSession)
            && hash_equals((string)$key['hash'], (string)($existingSession['merchant_key_hash'] ?? ''))
            && strtoupper((string)($existingSession['order_id'] ?? '')) === strtoupper($invoiceId)
            && abs((float)($existingSession['amount'] ?? -1) - $amount) < 0.005
            && strtoupper((string)($existingSession['currency'] ?? '')) === $currency
            && hash_equals((string)($existingSession['external_user_id'] ?? ''), $externalUserId)
            && hash_equals((string)($existingSession['customer_name'] ?? ''), $customerName)
            && hash_equals((string)($existingSession['customer_email'] ?? ''), $customerEmail)
            && hash_equals((string)($existingSession['customer_mobile'] ?? ''), $customerMobile)
            && (string)($existingSession['source'] ?? '') === $source
            && (string)($existingSession['checkout_profile_id'] ?? '') === (string)($profileBundle['id'] ?? '')
            && (string)($existingSession['return_url'] ?? '') === $returnUrl
            && (string)($existingSession['cancel_url'] ?? '') === $cancelUrl
            && (string)($existingSession['webhook_url'] ?? '') === $webhookUrl
            && (string)($existingSession['description'] ?? '') === u_substr(trim((string)($body['description'] ?? '')), 0, 180)
            && $metadataMatches;
        if ($sameOrder && preg_match('/^[a-f0-9]{64}$/', $existingToken)) {
            return [
                'ok' => true, 'reused_existing' => true,
                'session_id' => $existingToken,
                'payment_url' => pb_checkout_payment_url($baseUrl, $existingSession, $existingToken),
                'status' => (string)($existingSession['status'] ?? 'unknown'),
                'order_id' => (string)($existingSession['order_id'] ?? $invoiceId),
                'invoice_id' => (string)($existingSession['invoice_id'] ?? $invoiceId),
                'user_id' => (string)($existingSession['external_user_id'] ?? $externalUserId),
                'amount' => (float)($existingSession['amount'] ?? $amount),
                'currency' => (string)($existingSession['currency'] ?? $currency),
                'expires_at' => (int)($existingSession['expires_at'] ?? 0),
                'session_hash' => $existingHash,
                'session' => $existingSession
            ];
        }
        throw new DomainException('This order_id has already been used with this Merchant API key and its saved details do not match. Use a new unique order_id.');
    }
    return [
        'ok' => true,
        'reused_existing' => false,
        'session_id' => $token,
        'payment_url' => pb_checkout_payment_url($baseUrl, $session, $token),
        'status' => 'open',
        'order_id' => $invoiceId,
        'invoice_id' => $invoiceId,
        'user_id' => $externalUserId,
        'amount' => $amount,
        'currency' => 'BDT',
        'expires_at' => $session['expires_at'],
        'session_hash' => $tokenHash,
        'session' => $session
    ];
}

function pb_api_checkout_create(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['ok' => false, 'message' => 'POST required.']);
    $body = request_json();
    $apiKey = trim(header_value('X-API-Key'));
    if ($apiKey === '') $apiKey = trim((string)($body['apikey'] ?? ''));
    $key = verification_key_record($apiKey);
    if (empty($key['record']['merchant_api_enabled'])) pb_checkout_json(403, ['ok'=>false,'message'=>'A PBM Merchant API key is required.']);
    $checkoutRate = pb_checkout_create_rate_limit((string)$key['hash'], (int)($key['record']['rate_limit_per_min'] ?? 6000));
    if (empty($checkoutRate['available'])) {
        header('Retry-After: 3');
        pb_checkout_json(503, ['ok'=>false,'message'=>'Checkout rate limiter is temporarily unavailable. Retry shortly.']);
    }
    header('X-RateLimit-Limit: ' . (int)$checkoutRate['limit']);
    header('X-RateLimit-Remaining: ' . (int)$checkoutRate['remaining']);
    header('X-RateLimit-Policy: per-key-token-bucket');
    if (empty($checkoutRate['allowed'])) {
        header('Retry-After: ' . max(1, (int)$checkoutRate['retry_after']));
        pb_checkout_json(429, ['ok'=>false,'message'=>'Checkout session creation limit reached. Retry after the indicated time.','limit_per_minute'=>(int)$checkoutRate['limit']]);
    }
    try {
        $created = pb_checkout_create_session_record($body, $key, 'merchant_api');
    } catch (DomainException $e) {
        pb_checkout_json(409, ['ok'=>false,'message'=>$e->getMessage()]);
    } catch (InvalidArgumentException $e) {
        pb_checkout_json(422, ['ok'=>false,'message'=>$e->getMessage()]);
    } catch (Throwable $e) {
        pb_checkout_json(503, ['ok'=>false,'message'=>$e->getMessage()]);
    }
    unset($created['session'], $created['session_hash']);
    pb_checkout_json(!empty($created['reused_existing']) ? 200 : 201, $created);
}

function pb_api_checkout_status(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') pb_checkout_json(405, ['ok' => false, 'message' => 'GET required.']);
    $apiKey = trim(header_value('X-API-Key'));
    if ($apiKey === '') $apiKey = trim((string)($_GET['apikey'] ?? ''));
    $key = verification_key_record($apiKey);
    if (empty($key['record']['merchant_api_enabled'])) pb_checkout_json(403, ['ok'=>false,'message'=>'A PBM Merchant API key is required.']);
    $token = trim(header_value('X-Checkout-Session'));
    if ($token === '') $token = trim((string)($_GET['session_id'] ?? ''));
    $session = pb_checkout_get_session($token);
    if (!$session || !hash_equals((string)$key['hash'], (string)($session['record']['verification_key_hash'] ?? ''))) pb_checkout_json(404, ['ok' => false, 'message' => 'Checkout session not found.']);
    $session = pb_checkout_reconcile_session($session);
    $session = pb_checkout_refresh_expiry($session);
    $session = pb_checkout_recover_stale_session($session);
    $record = $session['record'];
    if (function_exists('pb_checkout_dispatch_session_webhook')) { try { pb_checkout_dispatch_session_webhook((string)$session['hash']); } catch (Throwable $ignored) {} }
    pb_checkout_json(200, [
        'ok' => true,
        'status' => (string)($record['status'] ?? 'unknown'),
        'order_id' => (string)($record['order_id'] ?? $record['invoice_id'] ?? ''),
        'user_id' => (string)($record['external_user_id'] ?? ''),
        'invoice_id' => (string)($record['invoice_id'] ?? ''),
        'amount' => (float)($record['amount'] ?? 0),
        'currency' => (string)($record['currency'] ?? 'BDT'),
        'method' => (string)($record['verified_method'] ?? ''),
        'txn_id' => (string)($record['verified_txn_id'] ?? ''),
        'created_at' => (int)($record['created_at'] ?? 0),
        'expires_at' => (int)($record['expires_at'] ?? 0),
        'verified_at' => (int)($record['verified_at'] ?? 0)
    ]);
}

function pb_api_checkout_cancel(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['ok' => false, 'message' => 'POST required.']);
    $body = request_json();
    $session = pb_checkout_get_session(trim((string)($body['session_id'] ?? '')));
    if (!$session) pb_checkout_json(404, ['ok' => false, 'message' => 'Checkout session not found.']);
    $result = pb_checkout_cancel_session((string)$session['hash']);
    pb_checkout_json((int)$result['http_code'], ['ok'=>$result['ok'], 'status'=>$result['status'], 'message'=>$result['message']]);
}

function pb_checkout_lock_context(): string {
    if (empty($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']) || !is_array($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT'])) return '';
    $ctx =& $GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT'];
    if (!empty($ctx['locked'])) return '';
    $path = (string)($ctx['path'] ?? '');
    if ($path === '') return 'invalid_request';
    $read = fb_request('GET', $path, null, ['X-Firebase-ETag: true'], [], 3.0);
    if ($read['code'] < 200 || $read['code'] >= 300 || !is_array($read['json'])) return 'service_unavailable';
    $record = $read['json'];
    $status = strtolower((string)($record['status'] ?? 'open'));
    if ((int)($record['expires_at'] ?? 0) <= time() && $status === 'open') {
        $expiredEtag = trim((string)($read['headers']['etag'] ?? ''));
        if ($expiredEtag === '') return 'service_unavailable';
        $record['status'] = 'expired';
        $record['expired_at'] = time();
        $expireWrite = fb_request('PUT', $path, $record, ['If-Match: ' . $expiredEtag], [], 3.0);
        if ($expireWrite['code'] === 412) return 'processing';
        if ($expireWrite['code'] < 200 || $expireWrite['code'] >= 300) return 'service_unavailable';
        return 'expired';
    }
    if ($status === 'paid') return 'duplicate';
    if ($status === 'cancelled' || $status === 'expired') return $status;
    if ($status === 'verifying') {
        $started = (int)($record['verify_started_at'] ?? 0);
        if ($started > 0 && time() - $started < 180) return 'processing';
        
    } elseif ($status !== 'open') return 'processing';
    $etag = trim((string)($read['headers']['etag'] ?? ''));
    if ($etag === '') return 'service_unavailable';
    $record['status'] = 'verifying';
    $record['verify_started_at'] = time();
    $attemptId = bin2hex(random_bytes(16));
    $record['verify_attempt_id'] = $attemptId;
    $pendingTxn = strtoupper(trim((string)($ctx['txn_id'] ?? '')));
    $pendingMethod = strtolower(trim((string)($ctx['method'] ?? '')));
    if (preg_match('/^[A-Z0-9_-]{4,100}$/', $pendingTxn) && in_array($pendingMethod, ['bkash','nagad','rocket'], true)) {
        $record['verify_txn_id'] = $pendingTxn;
        $record['verify_method'] = $pendingMethod;
    }
    $write = fb_request('PUT', $path, $record, ['If-Match: ' . $etag], [], 3.0);
    if ($write['code'] === 412) return 'processing';
    if ($write['code'] < 200 || $write['code'] >= 300) return 'service_unavailable';
    $ctx['attempt_id'] = $attemptId;
    $ctx['locked'] = true;
    return '';
}

function pb_checkout_finish_context(bool $success, string $result, ?array $record = null, string $message = ''): void {
    if (empty($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT']) || !is_array($GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT'])) return;
    $ctx =& $GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT'];
    if (empty($ctx['locked'])) return;
    $path = (string)($ctx['path'] ?? '');
    $attemptId = (string)($ctx['attempt_id'] ?? '');
    if ($path === '' || !preg_match('/^[a-f0-9]{32}$/', $attemptId)) { $ctx['locked'] = false; return; }
    try {
        $read = fb_request('GET', $path, null, ['X-Firebase-ETag: true'], [], 3.0);
        if ($read['code'] < 200 || $read['code'] >= 300 || !is_array($read['json'])) {
            throw new RuntimeException('Could not read checkout session for finalization.');
        }
        $current = $read['json'];
        if (strtolower((string)($current['status'] ?? '')) !== 'verifying'
            || !hash_equals($attemptId, (string)($current['verify_attempt_id'] ?? ''))) {
            
            $ctx['locked'] = false;
            return;
        }
        $etag = trim((string)($read['headers']['etag'] ?? ''));
        if ($etag === '') throw new RuntimeException('Firebase did not return a session ETag.');
        $current['status'] = $success ? 'paid' : 'open';
        $current['verify_started_at'] = null;
        $current['verify_attempt_id'] = null;
        $current['last_attempt_at'] = time();
        $current['last_attempt_result'] = u_substr($result, 0, 40);
        $current['last_attempt_message'] = u_substr($message, 0, 180);
        $current['verify_txn_id'] = null;
        $current['verify_method'] = null;
        if ($success && is_array($record)) {
            $current['verified_at'] = time();
            $current['verified_txn_id'] = (string)($record['txn_id'] ?? '');
            $current['verified_method'] = (string)($record['method'] ?? '');
            $current['verified_amount'] = (float)($record['amount'] ?? 0);
            $current['verification_source'] = 'hosted_checkout';
            $current['selected_account_id'] = (string)($ctx['account_id'] ?? '');
        }
        $write = fb_request('PUT', $path, $current, ['If-Match: ' . $etag], [], 4.0);
        if ($write['code'] === 412) {
            error_log('[PB_CHECKOUT] session finalization lost its ETag race; canonical reconciliation will decide the final status.');
        } elseif ($write['code'] < 200 || $write['code'] >= 300) {
            throw new RuntimeException('Checkout session finalization write failed.');
        } elseif ($success && function_exists('pb_checkout_on_paid')) {
            $current['session_hash'] = (string)($ctx['token_hash'] ?? '');
            pb_checkout_on_paid($current);
        }
    } catch (Throwable $e) {
        error_log('[PB_CHECKOUT] session finalization failed: ' . get_class($e));
    }
    $ctx['locked'] = false;
}

function pb_api_checkout_verify(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') pb_checkout_json(405, ['ok' => false, 'message' => 'POST required.']);
    $body = request_json();
    $token = trim((string)($body['session_id'] ?? ''));
    $session = pb_checkout_get_session($token);
    if (!$session) pb_checkout_json(404, ['status' => false, 'result' => 'not_found', 'message' => 'Checkout session not found.']);
    $session = pb_checkout_reconcile_session($session);
    $session = pb_checkout_refresh_expiry($session);
    $session = pb_checkout_recover_stale_session($session);
    $record = $session['record'];
    if (strtolower((string)($record['status'] ?? 'open')) !== 'open') {
        $status = strtolower((string)($record['status'] ?? 'unknown'));
        pb_checkout_json(409, ['status' => false, 'result' => $status, 'message' => $status === 'paid' ? 'This checkout is already paid.' : 'This checkout session is not open.']);
    }
    if ((int)($record['expires_at'] ?? 0) <= time()) {
        pb_checkout_json(410, ['status' => false, 'result' => 'expired', 'message' => 'Checkout session expired. Create a new payment session.']);
    }
    $accountId = trim((string)($body['account_id'] ?? ''));
    $selected = null;
    foreach (($record['available_options'] ?? []) as $option) {
        if (is_array($option) && hash_equals((string)($option['id'] ?? ''), $accountId)) { $selected = $option; break; }
    }
    if (!is_array($selected)) pb_checkout_json(422, ['status' => false, 'result' => 'invalid_request', 'message' => 'Select one of the enabled payment accounts.']);
    $isBanglaQr = (string)($selected['id'] ?? '') === 'bangla_qr';
    $verificationMethod = $isBanglaQr ? strtolower(trim((string)($body['qr_provider'] ?? ''))) : strtolower((string)($selected['method'] ?? ''));
    if (!in_array($verificationMethod, ['bkash', 'nagad', 'rocket'], true)) {
        pb_checkout_json(422, ['status' => false, 'result' => 'invalid_request', 'message' => $isBanglaQr ? 'Choose the bank/MFS app used to pay the Bangla QR.' : 'Selected payment method is invalid.']);
    }
    $txnId = strtoupper(trim((string)($body['txn_id'] ?? '')));
    if ($txnId === '' || strlen($txnId) > 100 || !preg_match('/^[A-Z0-9_-]{4,100}$/', $txnId)) pb_checkout_json(422, ['status' => false, 'result' => 'invalid_request', 'message' => 'Enter a valid transaction ID.']);
    $senderRaw = trim((string)($body['sender_number'] ?? ''));
    $sender = $senderRaw === '' ? '' : pb_checkout_normalize_bd_mfs_number($senderRaw);
    if ($senderRaw !== '' && $sender === '' && !empty($record['page_snapshot']['verify_sender_number'])) pb_checkout_json(422, ['status' => false, 'result' => 'invalid_request', 'message' => 'Enter a valid Bangladesh mobile number used to send this payment.']);
    $keyHash = (string)($record['verification_key_hash'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $keyHash)) pb_checkout_json(401, ['status' => false, 'result' => 'unauthorized', 'message' => 'This checkout key is no longer available.']);
    $keyRecord = fb_get('settings/verification_api_keys/' . $keyHash);
    if (empty($keyRecord['active'])) pb_checkout_json(401, ['status' => false, 'result' => 'unauthorized', 'message' => 'The merchant verification key was revoked. Contact the merchant.']);
    $plainKey = decrypt_admin_key($keyRecord);
    if ($plainKey === '') pb_checkout_json(503, ['status' => false, 'result' => 'service_unavailable', 'message' => 'The merchant verification key cannot be decrypted.']);
    $pageSnapshot = is_array($record['page_snapshot'] ?? null) ? $record['page_snapshot'] : [];
    $GLOBALS['PB_CHECKOUT_VERIFY_CONTEXT'] = [
        'path' => $session['path'],
        'token_hash' => $session['hash'],
        'account_id' => $accountId,
        'txn_id' => $txnId,
        'method' => $verificationMethod,
        'require_qr' => $isBanglaQr,
        'verify_number' => !empty($pageSnapshot['verify_sender_number']),
        'verify_recipient_sim' => !$isBanglaQr && normalize_number((string)($selected['collector_sim_number'] ?? '')) !== '',
        'recipient_number' => (string)($selected['collector_sim_number'] ?? ''),
        'wait_seconds' => max(0, min(60, (int)($pageSnapshot['wait_seconds'] ?? 10))),
        'poll_interval_ms' => max(500, min(3000, (int)($pageSnapshot['poll_interval_ms'] ?? 500))),
        'locked' => false
    ];
    api_verify([
        'apikey' => $plainKey,
        'txn_id' => $txnId,
        'method' => $verificationMethod,
        'amount' => (float)($record['amount'] ?? 0),
        'number' => $sender
    ]);
}

function pb_checkout_return_link(string $url, string $token, string $status = 'success', string $orderId = ''): string {
    if ($url === '') return '';
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return '';
    $query = [];
    if (!empty($parts['query'])) parse_str((string)$parts['query'], $query);
    $query['payment_session'] = $token;
    $query['pp_id'] = $token;
    $query['payment_status'] = in_array($status, ['success', 'cancelled'], true) ? $status : 'success';
    if ($orderId !== '') $query['order_id'] = $orderId;
    $base = $parts['scheme'] . '://' . $parts['host'];
    if (isset($parts['port'])) $base .= ':' . (int)$parts['port'];
    $base .= $parts['path'] ?? '/';
    return $base . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
}

function pb_checkout_page(string $token): void {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');
    header('Content-Type: text/html; charset=utf-8');
    $session = [];
    try { $session = pb_checkout_get_session($token); }
    catch (Throwable $e) { $session = []; }
    $error = '';
    if (!$session) { http_response_code(404); $error = 'This payment link is invalid or no longer available.'; }
    elseif ($session) {
        $expectedSlug = strtolower(trim((string)($session['record']['checkout_profile_slug'] ?? ($session['record']['page_snapshot']['profile_slug'] ?? ''))));
        $requestedSlug = strtolower(trim((string)($GLOBALS['PB_CHECKOUT_REQUEST_SLUG'] ?? '')));
        if ($requestedSlug !== '' && ($expectedSlug === '' || !hash_equals($expectedSlug, $requestedSlug))) { http_response_code(404); $session = []; $error = 'This checkout page is not available.'; }
    }
    if ($session) {
        $session = pb_checkout_reconcile_session($session);
        $session = pb_checkout_refresh_expiry($session);
        $session = pb_checkout_recover_stale_session($session);
    }
    $record = is_array($session['record'] ?? null) ? $session['record'] : [];
    $snapshot = is_array($record['page_snapshot'] ?? null) ? $record['page_snapshot'] : [];
    $brand = trim((string)($snapshot['brand_name'] ?? 'Payment Gateway')) ?: 'Payment Gateway';
    $logo = pb_checkout_https_url((string)($snapshot['logo_url'] ?? ''));
    $options = is_array($record['available_options'] ?? null) ? $record['available_options'] : [];
    $status = strtolower((string)($record['status'] ?? 'open'));
    $amount = (float)($record['amount'] ?? 0);
    $orderId = (string)($record['order_id'] ?? $record['invoice_id'] ?? '');
    $returnLink = pb_checkout_return_link((string)($record['return_url'] ?? ''), $token, 'success', $orderId);
    $cancelLink = pb_checkout_return_link((string)($record['cancel_url'] ?? ''), $token, 'cancelled', $orderId);
    $verifyNumber = false;
    $externalUserId = trim((string)($record['external_user_id'] ?? ''));
    $customerName = trim((string)($record['customer_name'] ?? ''));
    $optionsJson = json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    if ($optionsJson === false) $optionsJson = '[]';
    $initialNotice = $error;
    if ($initialNotice === '' && $status === 'paid') $initialNotice = 'Payment verified successfully.';
    elseif ($initialNotice === '' && $status === 'expired') $initialNotice = 'This payment link has expired.';
    elseif ($initialNotice === '' && $status === 'cancelled') $initialNotice = 'This payment was cancelled.';
    elseif ($initialNotice === '' && $status === 'verifying') $initialNotice = 'Payment verification is already in progress. Refresh this page in a moment.';
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f4f7f9"><title><?=h($brand)?> · Secure Payment</title>
<style>
:root{color-scheme:light;--accent:#ff0049;--ink:#1e293b;--muted:#64748b;--line:#e2e8f0;--soft:#f4f7f9;--green:#00a884}
*{box-sizing:border-box}html,body{margin:0;min-height:100%;background:var(--soft);font-family:Inter,system-ui,-apple-system,"Segoe UI",Arial,sans-serif;color:var(--ink)}
#sp-wrapper{min-height:100vh;min-height:100dvh;display:flex;justify-content:center;align-items:center;padding:15px 15px calc(20px + env(safe-area-inset-bottom,0px))}
#sp-wrapper .sp-box{background:#fff;width:100%;max-width:410px;height:85vh;height:85dvh;max-height:790px;min-height:560px;border-radius:20px;box-shadow:0 10px 35px rgba(0,0,0,.08);display:flex;flex-direction:column;overflow:hidden;position:relative}
.sp-header{padding-top:15px;flex-shrink:0}.sp-topbar{display:flex;justify-content:space-between;align-items:center;padding:0 15px}.sp-topbar img{height:32px;max-width:130px;border-radius:6px;object-fit:contain}.sp-cancel-btn{background:#fee2e2;color:#ef4444;border:0;width:32px;height:32px;border-radius:50%;font-size:16px;display:flex;justify-content:center;align-items:center;cursor:pointer}
.sp-brand{text-align:center;margin-top:5px}.sp-brand-logo{height:55px;max-width:120px;object-fit:contain;border-radius:12px;margin:0 auto;display:block}.sp-brand-mark{height:52px;width:64px;margin:0 auto;display:grid;place-items:center;background:#fff0f4;color:var(--accent);border-radius:14px;font-size:17px;font-weight:850;letter-spacing:-1px}.sp-brand h3{font-size:16px;font-weight:750;color:var(--ink);margin-top:8px}
.sp-header-tabs{display:flex;justify-content:center;gap:10px;margin-top:15px;padding:0 10px 12px;border-bottom:1px solid #f1f5f9}.sp-htab{display:flex;align-items:center;gap:6px;background:#f8fafc;color:#475569;border:1px solid var(--line);padding:7px 14px;border-radius:30px;font-size:12px;font-weight:650;cursor:pointer}.sp-htab.active{background:var(--accent);color:#fff;border-color:var(--accent);box-shadow:0 4px 10px rgba(255,0,73,.2)}
.sp-menu-wrapper{padding:12px 15px 0;flex-shrink:0}.sp-menu{display:flex;background:#f1f5f9;border-radius:30px;padding:4px;width:100%}.sp-mbtn{flex:1;text-align:center;font-size:12px;font-weight:650;color:#64748b;padding:10px 5px;border-radius:25px;cursor:pointer;background:transparent;border:0}.sp-mbtn.active{background:var(--accent);color:#fff;box-shadow:0 4px 10px rgba(255,0,73,.22)}
.sp-content{flex:1;padding:15px;overflow-y:auto;scrollbar-width:thin}.sp-tab-content{display:none;animation:spFadeIn .25s ease}.sp-tab-content.active{display:block}@keyframes spFadeIn{from{opacity:0;transform:translateY(7px)}to{opacity:1;transform:translateY(0)}}
.sp-intro{font-size:12px;color:var(--muted);line-height:1.55;margin:1px 0 8px}.sp-amount-summary{display:flex;align-items:center;justify-content:space-between;gap:12px;background:#fff0f4;border:1px solid #f7c4d2;border-radius:11px;padding:11px 13px;margin:10px 0 8px}.sp-amount-summary span{font-size:10px;font-weight:800;letter-spacing:.8px;color:#9f1239}.sp-amount-summary strong{font-size:19px;font-weight:900;color:#be123c;white-space:nowrap}.sp-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 12px;padding-top:10px}.sp-card{background:#fff;border:2px solid var(--line);border-radius:10px;min-height:74px;display:flex;flex-direction:column;justify-content:center;align-items:center;gap:5px;position:relative;cursor:pointer;transition:all .2s;padding:10px 5px;color:var(--ink)}.sp-card:hover{border-color:var(--accent);box-shadow:0 4px 12px rgba(255,0,73,.1);transform:translateY(-2px)}.sp-card.selected{border-color:var(--accent);background:#fff0f4}.sp-card .method-name{font-size:14px;font-weight:800}.sp-card .account-name{font-size:9px;font-weight:750;color:#64748b;letter-spacing:.7px}.sp-ribbon{position:absolute;top:-10px;right:-5px;background:var(--green);color:#fff;font-size:9px;font-weight:800;padding:4px 8px;border-radius:20px;box-shadow:0 2px 6px rgba(0,184,148,.25);letter-spacing:.4px}
.sp-selected{display:none;margin-top:18px;border:1px solid #f2c7d3;background:#fff8fa;border-radius:13px;padding:13px}.sp-selected.show{display:block}.sp-selected h4{font-size:14px;margin:0 0 8px}.sp-instruction{font-size:11px;color:#64748b;line-height:1.55;margin:0 0 11px}.sp-number-row{display:flex;gap:7px;align-items:center;background:#fff;border:1px dashed #f3a8bd;border-radius:9px;padding:9px 10px;margin-bottom:11px}.sp-number{font-weight:850;font-size:17px;letter-spacing:.5px;overflow-wrap:anywhere;flex:1}.sp-number-row[hidden],.sp-qr-panel[hidden]{display:none!important}.sp-qr-panel{margin:0 0 12px;padding:12px;background:#fff;border:1px solid #e2e8f0;border-radius:11px;text-align:center}.sp-qr-panel img{display:block;width:100%;max-width:230px;max-height:230px;object-fit:contain;margin:0 auto 9px;background:#fff}.sp-qr-merchant{font-size:12px;font-weight:800;color:#334155;margin:6px 0}.sp-qr-panel select{width:100%;padding:10px;border:1px solid var(--line);border-radius:9px;background:#fff;font:inherit;font-size:13px}.sp-copy{border:0;background:#fee2e2;color:#be123c;border-radius:7px;padding:7px 10px;width:auto;font-size:11px;font-weight:750;cursor:pointer}.sp-form label{display:block;font-size:11px;color:#475569;font-weight:650;margin:9px 0 5px}.sp-form input{display:block;width:100%;border:1px solid var(--line);border-radius:9px;background:#fff;padding:11px 12px;font:inherit;font-size:13px;outline:none}.sp-form input:focus{border-color:var(--accent);box-shadow:0 0 0 3px #ff00491b}.sp-pay-btn{flex-shrink:0;width:calc(100% - 30px);margin:0 15px 15px;background:var(--accent);color:#fff;border:0;border-radius:10px;padding:14px;font-size:14px;font-weight:800;cursor:pointer;box-shadow:0 5px 13px rgba(255,0,73,.18)}.sp-pay-btn:disabled{opacity:.55;cursor:not-allowed;box-shadow:none}
.sp-details-box{border:1px solid var(--line);border-radius:12px;padding:13px}.sp-details-box h4{font-size:14px;margin:0 0 10px}.sp-table{width:100%;border-collapse:collapse;font-size:12px}.sp-table th,.sp-table td{text-align:left;padding:9px 4px;border-bottom:1px solid #f1f5f9}.sp-table th{color:#64748b;font-weight:600;width:42%}.sp-table td{font-weight:700;overflow-wrap:anywhere}.sp-table tr:last-child th,.sp-table tr:last-child td{border-bottom:0}
.sp-notice{margin:0 15px 12px;padding:10px 12px;border:1px solid #bfdbfe;background:#eff6ff;color:#1e40af;border-radius:10px;font-size:11px;line-height:1.5}.sp-notice.error{border-color:#fecaca;background:#fef2f2;color:#b91c1c}.sp-notice.success{border-color:#a7f3d0;background:#ecfdf5;color:#047857}.sp-modal-overlay,.sp-redirect-overlay{position:absolute;inset:0;background:rgba(15,23,42,.56);z-index:20;display:none;align-items:center;justify-content:center;padding:20px}.sp-modal-overlay.show,.sp-redirect-overlay.active{display:flex}.sp-modal{background:#fff;width:100%;max-width:300px;border-radius:16px;padding:22px;text-align:center;box-shadow:0 15px 45px #0003}.sp-modal h3{font-size:17px;margin:10px 0 7px}.sp-modal p{font-size:12px;color:#64748b;line-height:1.5}.sp-modal-actions{display:flex;gap:9px;margin-top:17px}.sp-modal-actions button{flex:1;border:0;border-radius:9px;padding:10px 8px;font-size:11px;font-weight:750;cursor:pointer}.sp-btn-keep{background:#f1f5f9;color:#334155}.sp-btn-cancel-pay{background:#fee2e2;color:#b91c1c}.sp-spinner{width:34px;height:34px;border:3px solid #fee2e2;border-top-color:var(--accent);border-radius:50%;margin:0 auto 12px;animation:spin .8s linear infinite}@keyframes spin{to{transform:rotate(360deg)}}.sp-footer{text-align:center;color:#94a3b8;font-size:9px;padding:0 12px 10px}
@media(max-height:620px){#sp-wrapper .sp-box{height:94dvh;min-height:500px}}@media(max-width:360px){.sp-grid{gap:16px 9px}.sp-htab{padding:7px 10px;font-size:11px}.sp-number{font-size:15px}}
</style>
</head>
<body>
<div id="sp-wrapper"><div class="sp-box">
  <div class="sp-header">
    <div class="sp-topbar"><span style="font-size:10px;font-weight:800;letter-spacing:1.5px;color:#94a3b8">SECURE CHECKOUT</span><button type="button" class="sp-cancel-btn" id="openCancelModal" aria-label="Cancel payment">×</button></div>
    <div class="sp-brand">
      <?php if ($logo !== ''): ?><img class="sp-brand-logo" src="<?=h($logo)?>" alt="<?=h($brand)?>" referrerpolicy="no-referrer"><?php else: ?><div class="sp-brand-mark">PAY</div><?php endif; ?>
      <h3><?=h($brand)?></h3>
    </div>
    <div class="sp-header-tabs">
      <button type="button" class="sp-htab active" data-target="sp-mobile_banking"><span>▦</span><span>Payment</span></button>
      <button type="button" class="sp-htab" data-target="sp-brand-details"><span>ⓘ</span><span>Details</span></button>
    </div>
  </div>
  <div class="sp-menu-wrapper"><div class="sp-menu"><button type="button" class="sp-mbtn active" data-target="sp-mobile_banking">Mobile Banking</button></div></div>
  <?php if ($initialNotice !== ''): ?><div class="sp-notice <?= $status==='paid'?'success':(($error!==''||in_array($status,['expired','cancelled'],true))?'error':'') ?>" id="pageNotice"><?=h($initialNotice)?></div><?php else: ?><div class="sp-notice" id="pageNotice" hidden></div><?php endif; ?>
  <div class="sp-content">
    <div class="sp-tab-content active" id="sp-mobile_banking">
      <p class="sp-intro">Choose a payment account below. Send the exact amount, then enter your transaction ID for automatic verification.</p>
      <?php if ($record): ?><div class="sp-amount-summary"><span>AMOUNT TO PAY · BDT</span><strong><?=h(money($amount))?></strong></div><?php endif; ?>
      <?php if ($options): ?><div class="sp-grid" id="paymentGrid">
        <?php foreach ($options as $option): if (!is_array($option)) continue; ?>
          <button type="button" class="sp-card" data-account-id="<?=h((string)$option['id'])?>">
            <span class="method-name"><?=h((string)$option['method_name'])?></span>
            <span class="account-name"><?=h((string)$option['label'])?></span>
            <span class="sp-ribbon"><?=h((string)$option['label'])?></span>
          </button>
        <?php endforeach; ?>
      </div><?php else: ?><div class="sp-notice error">No payment account is available right now.</div><?php endif; ?>
      <div class="sp-selected" id="selectedAccount">
        <h4 id="selectedTitle">Selected payment account</h4>
        <p class="sp-instruction" id="paymentInstruction"><?=h((string)($snapshot['payment_note'] ?? 'Send the exact amount shown below.'))?></p>
        <div class="sp-number-row" id="recipientNumberRow"><span class="sp-number" id="recipientNumber"></span><button type="button" class="sp-copy" id="copyNumber">Copy</button></div>
        <div class="sp-qr-panel" id="qrPanel" hidden>
          <a id="qrOpen" href="#" target="_blank" rel="noopener noreferrer"><img id="qrImage" alt="Acquirer-issued Bangla QR code"></a>
          <div class="sp-qr-merchant" id="qrMerchantName"></div>
          <p class="sp-instruction">Open your bKash, Nagad or Rocket app and scan this QR or upload its image if your app supports it. Confirm the merchant name and enter the exact checkout amount.</p>
          <div class="sp-form"><label for="qrProvider">Which app did you use to pay?</label><select id="qrProvider"><option value="">Select payment app</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="rocket">Rocket</option></select></div>
        </div>
        <p class="sp-instruction" id="amountInstruction">Pay exactly <b><?=h(money($amount))?></b> to the number above. Use the selected account type.</p>
        <div class="sp-form">
          <label for="txnId">Transaction ID (TrxID)</label><input id="txnId" type="text" maxlength="100" placeholder="Enter transaction ID" autocomplete="off" required>
        </div>
      </div>
    </div>
    <div class="sp-tab-content" id="sp-brand-details"><div class="sp-details-box">
      <h4>Transaction Details</h4><table class="sp-table">
        <tr><th>Order ID</th><td><?=h((string)($record['order_id'] ?? $record['invoice_id'] ?? '—'))?></td></tr>
        <?php if ($customerName !== ''): ?><tr><th>Name</th><td><?=h($customerName)?></td></tr><?php endif; ?>
        <?php if ($externalUserId !== ''): ?><tr><th>User ID</th><td><?=h($externalUserId)?></td></tr><?php endif; ?>
        <tr><th>Amount</th><td><?=h(money($amount))?></td></tr><tr><th>Currency</th><td>BDT</td></tr>
        <tr><th>Status</th><td id="detailStatus"><?=h(strtoupper($status))?></td></tr>
        <tr><th>Expires</th><td><?=!empty($record['expires_at'])?h(date('d M Y, H:i',(int)$record['expires_at'])):'—'?></td></tr>
        <?php if (!empty($record['verified_txn_id'])): ?><tr><th>TrxID</th><td><?=h((string)$record['verified_txn_id'])?></td></tr><?php endif; ?>
      </table>
    </div></div>
  </div>
  <button type="button" class="sp-pay-btn" id="verifyPayment" <?=($status!=='open'||!$options)?'disabled':''?>>I Have Paid · Verify Payment</button>
  <div class="sp-footer">Secure server-side payment verification · BDT</div>
  <div class="sp-modal-overlay" id="cancelModalOverlay"><div class="sp-modal"><h3>Cancel Payment?</h3><p>Are you sure you want to cancel this checkout session?</p><div class="sp-modal-actions"><button type="button" class="sp-btn-keep" id="btnKeepPayment">Continue</button><button type="button" class="sp-btn-cancel-pay" id="btnConfirmCancel">Yes, Cancel</button></div></div></div>
  <div class="sp-redirect-overlay" id="redirectOverlay"><div class="sp-modal"><div class="sp-spinner"></div><h3 id="overlayTitle">Checking payment</h3><p id="overlayMessage">Your payment is being checked against the registered transaction records.</p><button type="button" class="sp-btn-keep" id="btnCancelRedirect" style="width:100%;margin-top:12px">Close</button></div></div>
</div></div>
<?php if ($returnLink !== ''): ?><a id="returnLink" href="<?=h($returnLink)?>" hidden rel="noopener noreferrer">Return to merchant</a><?php endif; ?>
<script>
(function(){
  'use strict';
  var sessionId = <?=json_encode($token, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
  var cancelLink = <?=json_encode($cancelLink, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
  var returnLinkUrl = <?=json_encode($returnLink, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
  var options = <?=$optionsJson?>;
  var initialStatus = <?=json_encode($status, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
  var selected = null;
  var grid = document.getElementById('paymentGrid');
  var box = document.getElementById('selectedAccount');
  var verifyButton = document.getElementById('verifyPayment');
  var notice = document.getElementById('pageNotice');
  var overlay = document.getElementById('redirectOverlay');
  function showNotice(message, kind){
    notice.hidden = false; notice.className = 'sp-notice' + (kind ? ' '+kind : ''); notice.textContent = message;
  }
  function returnToMerchant(){if(returnLinkUrl){setTimeout(function(){window.location.assign(returnLinkUrl);},1500);}}
  function setTab(id){
    document.querySelectorAll('.sp-mbtn,.sp-htab').forEach(function(el){el.classList.toggle('active',el.getAttribute('data-target')===id);});
    document.querySelectorAll('.sp-tab-content').forEach(function(el){el.classList.toggle('active',el.id===id);});
  }
  document.querySelectorAll('.sp-mbtn,.sp-htab').forEach(function(el){el.addEventListener('click',function(){setTab(el.getAttribute('data-target'));});});
  var numberRow=document.getElementById('recipientNumberRow');
  var qrPanel=document.getElementById('qrPanel');
  var qrImage=document.getElementById('qrImage');
  var qrOpen=document.getElementById('qrOpen');
  var qrProvider=document.getElementById('qrProvider');
  var amountInstruction=document.getElementById('amountInstruction');
  var defaultPaymentNote=<?=json_encode((string)($snapshot['payment_note'] ?? 'Send the exact amount shown below.'), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
  if(grid){grid.addEventListener('click',function(event){
    var card=event.target.closest('[data-account-id]');if(!card)return;
    selected=options.find(function(item){return item.id===card.getAttribute('data-account-id');})||null;if(!selected)return;
    var isQr=selected.id==='bangla_qr';
    grid.querySelectorAll('.sp-card').forEach(function(el){el.classList.toggle('selected',el===card);});
    document.getElementById('selectedTitle').textContent=selected.method_name+' · '+selected.label;
    document.getElementById('paymentInstruction').textContent=selected.instructions||defaultPaymentNote;
    numberRow.hidden=isQr;qrPanel.hidden=!isQr;
    document.getElementById('recipientNumber').textContent=selected.number||'';
    if(isQr){
      qrImage.src=selected.qr_image_url;qrOpen.href=selected.qr_image_url;
      document.getElementById('qrMerchantName').textContent=selected.qr_merchant_name||'Confirm the merchant name in your payment app';
      amountInstruction.textContent='Enter exactly <?=h(money($amount))?> in your bank/MFS app after scanning the Static Bangla QR.';
      if(qrProvider)qrProvider.value='';
    }else{
      amountInstruction.textContent='Pay exactly <?=h(money($amount))?> to the number above. Use the selected account type.';
    }
    box.classList.add('show');
    showNotice(isQr?'Scan or upload the QR image in your payment app, enter the exact amount, then verify with the QR transaction ID.':'Payment account selected. Send the exact amount, then enter your transaction ID.','');
  });}
  var copy=document.getElementById('copyNumber');if(copy)copy.addEventListener('click',function(){if(!selected||selected.id==='bangla_qr')return;var value=selected.number;if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(value).then(function(){copy.textContent='Copied';setTimeout(function(){copy.textContent='Copy';},1200);}).catch(function(){showNotice('Copy was blocked by the browser. Please copy the number manually.','error');});}else{showNotice('Please copy the recipient number manually.','error');}});
  var cancelOverlay=document.getElementById('cancelModalOverlay');document.getElementById('openCancelModal').addEventListener('click',function(){cancelOverlay.classList.add('show');});document.getElementById('btnKeepPayment').addEventListener('click',function(){cancelOverlay.classList.remove('show');});
  document.getElementById('btnConfirmCancel').addEventListener('click',function(){fetch('/api/checkout/cancel',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({session_id:sessionId})}).then(function(r){return r.json();}).then(function(data){cancelOverlay.classList.remove('show');if(data.ok){showNotice('This payment session has been cancelled.','error');verifyButton.disabled=true;document.getElementById('detailStatus').textContent='CANCELLED';if(cancelLink){window.location.assign(cancelLink);}}else showNotice(data.message||'Could not cancel this session.','error');}).catch(function(){showNotice('Network error while cancelling this payment.','error');});});
  document.getElementById('btnCancelRedirect').addEventListener('click',function(){overlay.classList.remove('active');});
  if(verifyButton){verifyButton.addEventListener('click',function(){
    if(!selected){showNotice('Choose a payment account first.','error');return;}
    var txn=(document.getElementById('txnId').value||'').trim().toUpperCase();
    if(!txn){showNotice('Enter the transaction ID from your payment receipt.','error');return;}
    var payload={session_id:sessionId,account_id:selected.id,txn_id:txn};
    if(selected.id==='bangla_qr'){
      if(!qrProvider||!qrProvider.value){showNotice('Select the bank/MFS app used to pay this Bangla QR.','error');return;}
      payload.qr_provider=qrProvider.value;
    }
    verifyButton.disabled=true;overlay.classList.add('active');
    document.getElementById('overlayTitle').textContent='Checking payment';
    document.getElementById('overlayMessage').textContent='Matching the TxnID, selected provider, exact amount and incoming payment SMS.';
    fetch('/api/checkout/verify',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)})
      .then(function(response){return response.json().then(function(data){return {status:response.status,data:data};});})
      .then(function(result){overlay.classList.remove('active');var data=result.data||{};
        if(data.status===true&&data.result==='success'){
          showNotice('Payment verified successfully. Your payment is confirmed.','success');
          document.getElementById('detailStatus').textContent='PAID';verifyButton.textContent='Payment Verified';verifyButton.disabled=true;
          var ret=document.getElementById('returnLink');if(ret){ret.hidden=false;ret.style.display='block';ret.style.textAlign='center';ret.style.margin='0 15px 12px';ret.style.color='#be123c';ret.style.fontWeight='800';}
          returnToMerchant();
        }else{
          var msg=data.message||'Payment could not be verified.';
          if(data.result==='not_found')msg='Transaction not found yet. Confirm the TxnID and try again after the SMS sync reaches the server.';
          if(data.result==='duplicate')msg='This transaction has already been used for another successful verification.';
          showNotice(msg,'error');
          if(['paid','expired','cancelled','verifying','processing'].indexOf(String(data.result||''))>=0)verifyButton.disabled=true;else verifyButton.disabled=false;
        }
      }).catch(function(){overlay.classList.remove('active');showNotice('Network or server error. Please try again.','error');verifyButton.disabled=false;});
  });}
  if(initialStatus==='paid'){verifyButton.textContent='Payment Verified';verifyButton.disabled=true;var ret=document.getElementById('returnLink');if(ret){ret.hidden=false;ret.style.display='block';ret.style.textAlign='center';ret.style.margin='0 15px 12px';ret.style.color='#be123c';ret.style.fontWeight='800';}returnToMerchant();}
  if(initialStatus!=='open')verifyButton.disabled=true;
})();
</script>
</body></html>
<?php
    exit;
}
