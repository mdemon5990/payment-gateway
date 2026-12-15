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
            'sort_order' => 99,
            'provider_sms_validation' => ['bkash'=>[], 'nagad'=>[], 'rocket'=>[]]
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
    static $senderMap = null;
    $sender = u_lower(trim($sender));
    if ($sender === '') return '';
    if ($senderMap === null) {
        $senderMap = [];
        $addSettings = static function (array $settings) use (&$senderMap): void {
            $defaults = pb_checkout_defaults();
            $savedAllow = is_array($settings['sms_sender_allowlist'] ?? null) ? $settings['sms_sender_allowlist'] : [];
            foreach (['bkash', 'nagad', 'rocket'] as $method) {
                $rawList = $savedAllow[$method] ?? $defaults['sms_sender_allowlist'][$method];
                if (is_string($rawList)) $rawList = explode(',', $rawList);
                if (!is_array($rawList)) continue;
                foreach ($rawList as $value) {
                    $id = u_lower(trim((string)$value));
                    if ($id === '' || !preg_match('/^[\p{L}0-9._-]{2,40}$/u', $id)) continue;
                    $senderMap[$id][$method] = true;
                }
            }
        };

        try {
            $legacy = fb_get('settings/hosted_checkout');
            if (is_array($legacy)) $addSettings($legacy);
        } catch (Throwable $ignored) {}

        try {
            $profiles = fb_get('checkout_profiles');
            if (is_array($profiles)) {
                foreach ($profiles as $profile) {
                    if (!is_array($profile) || empty($profile['enabled'])) continue;
                    $settings = is_array($profile['settings'] ?? null) ? $profile['settings'] : [];
                    if (empty($settings['enabled'])) continue;
                    $addSettings($settings);
                }
            }
        } catch (Throwable $ignored) {}
    }
    $matches = array_keys($senderMap[$sender] ?? []);
    return count($matches) === 1 ? (string)$matches[0] : '';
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

function pb_checkout_qr_sms_validation_ready(array $qr, array $senderAllowlist = []): bool {
    $checks = is_array($qr['provider_sms_validation'] ?? null) ? $qr['provider_sms_validation'] : [];
    foreach (['bkash', 'nagad', 'rocket'] as $provider) {
        $check = is_array($checks[$provider] ?? null) ? $checks[$provider] : [];
        $sender = u_lower(trim((string)($check['sender_id'] ?? '')));
        $allow = is_array($senderAllowlist[$provider] ?? null) ? array_map(static fn($v) => u_lower(trim((string)$v)), $senderAllowlist[$provider]) : [];
        if (empty($check['verified']) || ($check['parser_version'] ?? '') !== 'sms-v1' || $sender === '' || !in_array($sender, $allow, true)) return false;
    }
    return true;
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
    if (!empty($qr['enabled']) && $qrImage !== '' && pb_checkout_qr_sms_validation_ready($qr, is_array($settings['sms_sender_allowlist'] ?? null) ? $settings['sms_sender_allowlist'] : [])) {
        $options[] = [
            'id' => 'bangla_qr', 'method' => 'bangla_qr',
            'method_name' => 'Bangla QR', 'account_type' => 'qr', 'label' => 'স্ক্যান করে পেমেন্ট',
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

function pb_checkout_save_from_post(array $post, array $existingSettings = []): array {
    $settings = pb_checkout_defaults();
    $existingQr = is_array($existingSettings['bangla_qr'] ?? null) ? $existingSettings['bangla_qr'] : [];
    $existingValidation = is_array($existingQr['provider_sms_validation'] ?? null) ? $existingQr['provider_sms_validation'] : $settings['bangla_qr']['provider_sms_validation'];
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
    if ($qrEnabled && !pb_checkout_qr_sms_validation_ready(['provider_sms_validation'=>$existingValidation], $settings['sms_sender_allowlist'])) throw new RuntimeException('Bangla QR cannot be enabled yet. Validate one real incoming QR payment SMS from each of bKash, Nagad and Rocket in the Admin QR validation section first.');
    $settings['bangla_qr'] = [
        'enabled' => $qrEnabled,
        'mode' => 'static',
        'image_url' => $qrImage,
        'merchant_name' => u_substr(trim((string)($post['qr_merchant_name'] ?? '')), 0, 80),
        'instructions' => u_substr(trim((string)($post['qr_instructions'] ?? '')), 0, 500),
        'sort_order' => max(1, min(999, (int)($post['qr_sort_order'] ?? 99))),
        'provider_sms_validation' => $existingValidation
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
    return rtrim($baseUrl, '/') . '/pay?trackingNumber=' . rawurlencode($token);
}

function pb_checkout_merchant_order_index_path(string $keyHash, string $orderId, string $profileId = '', bool $pageScoped = false): string {
    $keyHash = strtolower(trim($keyHash));
    if (!preg_match('/^[a-f0-9]{64}$/', $keyHash)) throw new InvalidArgumentException('Invalid Merchant API key hash for order index.');
    $path = 'merchant_orders/' . $keyHash . '/';
    if ($pageScoped) {
        $profileId = strtolower(trim($profileId));
        if (!preg_match('/^[a-z0-9_-]{8,48}$/', $profileId)) throw new InvalidArgumentException('Invalid Checkout Page scope for order index.');
        $path .= $profileId . '/';
    }
    return $path . hash('sha256', strtoupper(trim($orderId)));
}

function pb_checkout_create_session_record(array $body, array $key, string $source = 'merchant_api'): array {
    $profileBundle = function_exists('geteway_profile_for_key') ? geteway_profile_for_key($key, $body) : ['id'=>'','slug'=>'','name'=>'','settings'=>pb_checkout_settings(),'allowed_domains'=>[]];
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
    
    $assignedProfileIds = is_array($key['record']['checkout_profile_ids'] ?? null) ? array_values(array_unique(array_map('strval', $key['record']['checkout_profile_ids']))) : [];
    if (!$assignedProfileIds && !empty($key['record']['checkout_profile_id'])) $assignedProfileIds = [(string)$key['record']['checkout_profile_id']];
    $hasModernPageAssignments = is_array($key['record']['checkout_profile_ids'] ?? null) && count($assignedProfileIds) > 0;
    $pageScopedOrder = $hasModernPageAssignments && (string)($profileBundle['id'] ?? '') !== '';
    $merchantOrderPath = pb_checkout_merchant_order_index_path((string)$key['hash'], $invoiceId, (string)($profileBundle['id'] ?? ''), $pageScopedOrder);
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
    $sessionToken = trim((string)($body['session_id'] ?? ($GLOBALS['PB_CHECKOUT_ROUTE_TOKEN'] ?? '')));
    $session = pb_checkout_get_session($sessionToken);
    if (!$session) pb_checkout_json(404, ['ok' => false, 'message' => 'Checkout session not found.']);
    $result = pb_checkout_cancel_session((string)$session['hash']);
    pb_checkout_json((int)$result['http_code'], ['ok'=>$result['ok'], 'status'=>$result['status'], 'message'=>$result['message']]);
}

function pb_api_checkout_public_status(): void {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        pb_checkout_json(405, ['ok'=>false, 'message'=>'GET required.']);
    }
    $token = trim((string)($_GET['session_id'] ?? ($_GET['pp_id'] ?? ($GLOBALS['PB_CHECKOUT_ROUTE_TOKEN'] ?? ''))));
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        pb_checkout_json(422, ['ok'=>false, 'message'=>'A valid checkout session token is required.']);
    }
    $sessionHash = hash('sha256', $token);
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $limitHash = hash('sha256', $sessionHash . "\0" . $remote);
    $limit = pb_token_bucket_rate_limit('checkout-public-status', $limitHash, 60, 60, 60);
    if (empty($limit['available'])) {
        header('Retry-After: 3');
        pb_checkout_json(503, ['ok'=>false, 'message'=>'Checkout status is temporarily unavailable.']);
    }
    if (empty($limit['allowed'])) {
        header('Retry-After: ' . max(1, (int)$limit['retry_after']));
        pb_checkout_json(429, ['ok'=>false, 'message'=>'Too many status checks. Retry shortly.']);
    }
    $session = pb_checkout_get_session($token);
    if (!$session) pb_checkout_json(404, ['ok'=>false, 'message'=>'Checkout session not found.']);
    $session = pb_checkout_refresh_expiry($session);
    $session = pb_checkout_recover_stale_session($session);
    $record = is_array($session['record'] ?? null) ? $session['record'] : [];
    if (strtolower((string)($record['status'] ?? '')) === 'verifying') {
        $session = pb_checkout_reconcile_session($session);
        $record = is_array($session['record'] ?? null) ? $session['record'] : [];
    }
    $status = strtolower((string)($record['status'] ?? 'unknown'));
    $paid = $status === 'paid';
    pb_checkout_json(200, [
        'ok'=>true,
        'status'=>$status,
        'order_id'=>(string)($record['order_id'] ?? $record['invoice_id'] ?? ''),
        'amount'=>(float)($record['amount'] ?? 0),
        'currency'=>(string)($record['currency'] ?? 'BDT'),
        'expires_at'=>(int)($record['expires_at'] ?? 0),
        'verified_at'=>$paid ? (int)($record['verified_at'] ?? 0) : 0,
        'method'=>$paid ? (string)($record['verified_method'] ?? '') : '',
        'txn_id'=>$paid ? (string)($record['verified_txn_id'] ?? '') : '',
        'retry_after_ms'=>2500
    ]);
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
    $token = trim((string)($body['session_id'] ?? ($GLOBALS['PB_CHECKOUT_ROUTE_TOKEN'] ?? '')));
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

function pb_checkout_page(string $token, ?array $previewRecord = null): void {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Content-Type: text/html; charset=utf-8');
    $isAdminPreview = is_array($previewRecord);
    $session = [];
    if ($isAdminPreview) {
        $session = ['record' => $previewRecord];
    } else {
        try { $session = pb_checkout_get_session($token); } catch (Throwable $e) { $session = []; }
    }
    $error = '';
    if (!$session) { http_response_code(404); $error = 'This payment link is invalid or no longer available.'; }
    elseif ($session) {
        $expectedSlug = strtolower(trim((string)($session['record']['checkout_profile_slug'] ?? ($session['record']['page_snapshot']['profile_slug'] ?? ''))));
        $requestedSlug = strtolower(trim((string)($GLOBALS['PB_CHECKOUT_REQUEST_SLUG'] ?? '')));
        if ($requestedSlug !== '' && ($expectedSlug === '' || !hash_equals($expectedSlug, $requestedSlug))) { http_response_code(404); $session = []; $error = 'This checkout page is not available.'; }
    }
    if ($session && !$isAdminPreview) {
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
    $returnLink = $isAdminPreview ? '' : pb_checkout_return_link((string)($record['return_url'] ?? ''), $token, 'success', $orderId);
    $cancelLink = $isAdminPreview ? '' : pb_checkout_return_link((string)($record['cancel_url'] ?? ''), $token, 'cancelled', $orderId);
    $externalUserId = trim((string)($record['external_user_id'] ?? ''));
    $customerName = trim((string)($record['customer_name'] ?? ''));
    $optionsJson = json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    if ($optionsJson === false) $optionsJson = '[]';
    $availableMethods = [];
    foreach ($options as $option) {
        if (!is_array($option)) continue;
        $method = strtolower((string)($option['method'] ?? ''));
        if (in_array($method, ['bkash','nagad','rocket','bangla_qr'], true)) $availableMethods[$method] = true;
    }
    $providerMeta = [
        'bkash'=>['name'=>'bKash','sub'=>'মোবাইল ফাইন্যান্সিয়াল সার্ভিস','logo'=>'bKash','class'=>'bkash'],
        'nagad'=>['name'=>'Nagad','sub'=>'ডিজিটাল ফাইন্যান্সিয়াল সার্ভিস','logo'=>'নগদ','class'=>'nagad'],
        'rocket'=>['name'=>'Rocket','sub'=>'ডাচ্-বাংলা মোবাইল ব্যাংকিং','logo'=>'ROCKET','class'=>'rocket'],
        'bangla_qr'=>['name'=>'বাংলা QR','sub'=>'যাচাইকৃত QR পেমেন্ট','logo'=>'QR','class'=>'qr']
    ];
    $initialNotice = $error;
    if (!$isAdminPreview && $initialNotice === '' && $status === 'paid') $initialNotice = 'Payment has been verified by the gateway.';
    elseif (!$isAdminPreview && $initialNotice === '' && $status === 'expired') $initialNotice = 'This payment link has expired.';
    elseif (!$isAdminPreview && $initialNotice === '' && $status === 'cancelled') $initialNotice = 'This payment was cancelled.';
    elseif (!$isAdminPreview && $initialNotice === '' && $status === 'verifying') $initialNotice = 'Verification is already running. We are checking the latest payment status.';
    $expiresAt = (int)($record['expires_at'] ?? 0);
    $verifyWaitSeconds = max(0, min(60, (int)($snapshot['wait_seconds'] ?? 10)));
    $paymentPollIntervalMs = max(1500, min(5000, (int)($snapshot['poll_interval_ms'] ?? 500) * 4));
    $description = trim((string)($record['description'] ?? ''));
    ?>
<!doctype html>
<html lang="bn">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f7f8fc"><title><?=h($brand)?> · নিরাপদ পেমেন্ট চেকআউট</title>
<style>
:root{color-scheme:light;--ink:#172033;--muted:#69758b;--line:#e5e9f1;--soft:#f5f7fb;--paper:#fff;--primary:#5a54e8;--primary-soft:#f0efff;--success:#0d9b70;--danger:#d9435c;--shadow:0 18px 55px rgba(27,39,72,.09)}
*{box-sizing:border-box}html{min-height:100%;background:var(--soft)}body{margin:0;min-height:100vh;min-height:100dvh;background:radial-gradient(circle at 10% 0,#eeefff 0,transparent 35%),var(--soft);font-family:Inter,system-ui,-apple-system,"Segoe UI",Arial,sans-serif;color:var(--ink);padding:24px 16px calc(28px + env(safe-area-inset-bottom,0px))}
button,input{font:inherit}button{touch-action:manipulation}#checkout-root{width:100%;max-width:1040px;margin:0 auto}.checkout-header{display:flex;align-items:center;justify-content:space-between;gap:16px;margin:0 auto 18px;max-width:1040px}.brand-lockup{display:flex;align-items:center;gap:12px;min-width:0}.merchant-logo{width:46px;height:46px;border:1px solid var(--line);border-radius:14px;object-fit:contain;background:#fff;padding:5px;flex:0 0 auto}.merchant-mark{width:46px;height:46px;border-radius:14px;background:linear-gradient(135deg,#625cf3,#3f3ab7);display:grid;place-items:center;color:#fff;font-size:15px;font-weight:900;letter-spacing:-1px;box-shadow:0 7px 17px #5851dd30;flex:0 0 auto}.merchant-title{font-size:16px;font-weight:800;line-height:1.2;overflow-wrap:anywhere}.secure-label{display:flex;align-items:center;gap:7px;color:#607086;font-size:11px;font-weight:750;letter-spacing:.08em;white-space:nowrap}.secure-dot{width:8px;height:8px;border-radius:50%;background:#18b881;box-shadow:0 0 0 4px #18b8811c}
.checkout-layout{display:grid;grid-template-columns:minmax(0,1.45fr) minmax(285px,.85fr);gap:18px;align-items:start}.checkout-card{background:var(--paper);border:1px solid #e9edf4;border-radius:22px;box-shadow:var(--shadow);min-width:0;overflow:hidden}.main-card{padding:25px}.summary-card{padding:22px;position:sticky;top:16px}.card-heading{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;margin-bottom:17px}.eyebrow{color:#858da0;font-size:10px;font-weight:850;letter-spacing:.12em;text-transform:uppercase}.heading-title{font-size:21px;font-weight:850;letter-spacing:-.035em;margin:5px 0 0}.cancel-btn{border:1px solid var(--line);background:#fff;color:#788196;width:36px;height:36px;border-radius:11px;font-size:21px;cursor:pointer;display:grid;place-items:center}.amount-box{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:17px 18px;margin:0 0 22px;border-radius:16px;background:linear-gradient(115deg,#f4f2ff,#faf9ff);border:1px solid #e8e5ff}.amount-caption{font-size:10px;color:#777c9e;font-weight:800;letter-spacing:.09em;text-transform:uppercase}.amount-value{font-size:27px;font-weight:900;letter-spacing:-.04em;color:#3935a9;white-space:nowrap}.step-title{display:flex;align-items:center;gap:9px;font-size:13px;font-weight:850;margin:19px 0 11px}.step-number{width:23px;height:23px;display:grid;place-items:center;border-radius:8px;background:#eeeefe;color:#514bd6;font-size:11px;font-weight:900}.method-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.method-card{display:flex;align-items:center;gap:11px;padding:12px 13px;text-align:left;border:1.5px solid var(--line);background:#fff;border-radius:15px;min-height:76px;cursor:pointer;transition:border-color .18s,box-shadow .18s,transform .18s,background .18s;position:relative;min-width:0}.method-card:hover{border-color:#b9b7f3;transform:translateY(-1px);box-shadow:0 7px 18px rgba(58,53,160,.07)}.method-card.selected{border-color:var(--primary);background:#f8f7ff;box-shadow:0 0 0 3px #5a54e814}.method-logo{width:48px;height:42px;display:grid;place-items:center;border-radius:11px;color:#fff;font-size:13px;font-weight:900;letter-spacing:-.6px;flex:0 0 auto;box-shadow:inset 0 1px 0 #ffffff40}.method-logo.bkash{background:#e2136e}.method-logo.nagad{background:linear-gradient(135deg,#f47a20,#e84828);font-family:system-ui;font-size:17px}.method-logo.rocket{background:#5b2b83;font-size:10px;letter-spacing:.4px}.method-logo.qr{background:#263c5d;font-size:18px}.method-text{display:flex;flex-direction:column;gap:3px;min-width:0}.method-text strong{font-size:13px;font-weight:850}.method-text small{font-size:10px;color:var(--muted);line-height:1.35}.method-check{margin-left:auto;flex:0 0 auto;width:20px;height:20px;border-radius:50%;border:1.5px solid #d8dce7;color:transparent;display:grid;place-items:center;font-size:12px;font-weight:900}.method-card.selected .method-check{background:var(--primary);border-color:var(--primary);color:#fff;animation:checkPop .2s ease-out}@keyframes checkPop{from{transform:scale(.6)}to{transform:scale(1)}}
.account-area{margin-top:19px;animation:fadeUp .22s ease-out}.account-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.account-choice{border:1.5px solid var(--line);background:#fff;border-radius:14px;padding:13px;text-align:left;cursor:pointer;transition:all .18s;min-width:0}.account-choice:hover{border-color:#b8b5f3}.account-choice.selected{border-color:var(--primary);background:#f8f7ff;box-shadow:0 0 0 3px #5a54e811}.account-choice .type{display:block;color:#69758b;font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.08em}.account-choice strong{display:block;margin-top:5px;font-size:14px}.account-choice small{display:block;margin-top:5px;color:#858da0;font-size:10px}.selected-panel{margin-top:16px;padding:17px;border:1px solid #e5e7f7;border-radius:17px;background:linear-gradient(140deg,#fbfbff,#f6f7fc);animation:fadeUp .2s ease-out}.selected-panel[hidden],.account-area[hidden]{display:none}.selected-heading{font-size:14px;font-weight:850;margin:0 0 6px}.instructions{font-size:11px;color:#65718a;line-height:1.55;margin:0 0 13px}.number-row{display:flex;align-items:center;gap:9px;padding:11px 12px;border:1px dashed #c9c9ef;border-radius:12px;background:#fff;margin:12px 0}.number-value{font-size:19px;letter-spacing:.02em;font-weight:900;flex:1;overflow-wrap:anywhere}.copy-btn{border:0;border-radius:9px;background:#efedff;color:#4c46c9;padding:9px 12px;font-size:11px;font-weight:850;cursor:pointer;min-width:76px}.copy-btn.copied{background:#e3f8ef;color:#0b8f65}.qr-wrap{display:flex;flex-direction:column;align-items:center;gap:10px;padding:14px;border-radius:14px;background:#fff;border:1px solid var(--line);margin:12px 0}.qr-image{max-width:240px;width:100%;max-height:240px;object-fit:contain;cursor:zoom-in;border:1px solid #eff1f5;border-radius:10px;background:#fff}.qr-actions{display:flex;gap:8px;flex-wrap:wrap;justify-content:center}.subtle-btn{border:1px solid var(--line);background:#fff;color:#4d5870;border-radius:9px;padding:8px 11px;font-size:11px;font-weight:750;cursor:pointer}.provider-select{width:100%;border:1px solid var(--line);border-radius:10px;background:#fff;padding:11px 12px;color:var(--ink);font-size:13px}.field-label{display:block;font-size:11px;color:#46516a;font-weight:800;margin:13px 0 6px}.txn-input{width:100%;padding:13px 14px;border-radius:12px;border:1px solid #dfe3ed;background:#fff;color:var(--ink);outline:none;font-size:15px;letter-spacing:.03em}.txn-input:focus{border-color:var(--primary);box-shadow:0 0 0 3px #5a54e815}.verify-btn{width:100%;border:0;border-radius:13px;padding:15px 18px;background:linear-gradient(110deg,#625cf0,#4944d0);color:#fff;font-size:14px;font-weight:850;cursor:pointer;margin-top:16px;box-shadow:0 9px 20px #514bd62b;transition:transform .15s,opacity .15s}.verify-btn:not(:disabled):active{transform:scale(.99)}.verify-btn:disabled{opacity:.55;cursor:not-allowed;box-shadow:none}.live-status{display:flex;align-items:flex-start;gap:10px;border:1px solid var(--line);background:#fafbfe;border-radius:13px;padding:12px 13px;margin-top:14px}.live-indicator{width:9px;height:9px;border-radius:50%;background:#99a3b5;flex:0 0 auto;margin-top:4px}.live-status.checking .live-indicator{background:#f1a53a;box-shadow:0 0 0 4px #f1a53a20;animation:pulse 1.2s infinite}.live-status.paid{border-color:#bcebd9;background:#f1fbf7}.live-status.paid .live-indicator{background:#16a778;box-shadow:0 0 0 4px #16a77820}.live-status.error{border-color:#f4d1d7;background:#fff7f8}.live-copy strong{display:block;font-size:11px}.live-copy span{display:block;font-size:10px;color:var(--muted);line-height:1.45;margin-top:3px}.summary-title{font-size:16px;font-weight:850;margin:0 0 16px}.summary-merchant{font-size:12px;font-weight:800;overflow-wrap:anywhere}.summary-description{font-size:10px;color:var(--muted);line-height:1.5;margin-top:5px}.summary-divider{height:1px;background:var(--line);margin:17px 0}.summary-row{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding:8px 0;font-size:11px}.summary-row span{color:var(--muted)}.summary-row strong{text-align:right;max-width:65%;overflow-wrap:anywhere;font-size:11px}.summary-row.amount strong{font-size:17px;color:#3935a9}.summary-status{display:inline-flex;align-items:center;gap:6px;padding:5px 9px;border-radius:20px;background:#fff7e9;color:#a16615;font-size:9px;font-weight:900;letter-spacing:.04em}.summary-status.paid{background:#e8f8f1;color:#0b8d65}.summary-footer{font-size:10px;color:#858da0;line-height:1.55;margin-top:17px}.notice{border-radius:11px;padding:10px 12px;font-size:11px;line-height:1.5;margin:12px 0;border:1px solid #dce8fa;background:#f4f8ff;color:#315e97}.notice.error{border-color:#f2cdd3;background:#fff6f7;color:#b52c43}.notice.success{border-color:#bfe9d9;background:#f1fbf7;color:#087c59}.notice[hidden]{display:none}.modal{position:fixed;inset:0;z-index:100;background:#111827b8;backdrop-filter:blur(5px);display:none;align-items:center;justify-content:center;padding:18px}.modal.show{display:flex}.modal-card{position:relative;width:min(100%,420px);border-radius:22px;background:#fff;box-shadow:0 22px 80px #0004;padding:26px;text-align:center;animation:modalIn .24s ease-out}.modal-card h2{font-size:21px;margin:14px 0 6px}.modal-card p{font-size:12px;line-height:1.55;color:var(--muted);margin:0}.success-mark{width:78px;height:78px;border-radius:50%;margin:0 auto;display:grid;place-items:center;background:#e4f8f0;color:#0a9b6c;box-shadow:0 0 0 9px #e4f8f055;animation:successPop .55s cubic-bezier(.2,1.5,.4,1)}.success-mark svg{width:39px;height:39px;stroke:currentColor;stroke-width:3;fill:none;stroke-linecap:round;stroke-linejoin:round;stroke-dasharray:60;stroke-dashoffset:60;animation:drawCheck .55s .2s ease forwards}@keyframes successPop{from{transform:scale(.3);opacity:.3}to{transform:scale(1);opacity:1}}@keyframes drawCheck{to{stroke-dashoffset:0}}@keyframes modalIn{from{transform:translateY(12px) scale(.98);opacity:0}to{transform:translateY(0) scale(1);opacity:1}}@keyframes fadeUp{from{opacity:0;transform:translateY(7px)}to{opacity:1;transform:translateY(0)}}@keyframes pulse{50%{opacity:.35;transform:scale(.8)}}.modal-actions{display:grid;grid-template-columns:1fr;gap:9px;margin-top:19px}.modal-actions button{border:0;border-radius:11px;padding:13px;font-size:12px;font-weight:850;cursor:pointer}.primary-modal{background:#514bdc;color:#fff}.secondary-modal{background:#f1f3f8;color:#4b566d}.qr-modal-card{max-width:560px;padding:20px}.qr-modal-card img{max-width:100%;max-height:72vh;object-fit:contain}.qr-modal-card .modal-actions{grid-template-columns:1fr 1fr}.footer{text-align:center;color:#969daf;font-size:9px;margin-top:17px}.checkout-layout.preview-layout{grid-template-columns:minmax(0,1fr);max-width:760px;margin:0 auto}.checkout-layout.preview-layout .main-card{width:100%}.preview-layout .verify-btn:disabled{opacity:1;cursor:default;box-shadow:0 9px 20px #514bd62b}.preview-layout .cancel-btn:disabled{opacity:1;cursor:default}
@media(min-width:900px){.main-card{padding:30px}.summary-card{padding:25px}.checkout-header{margin-bottom:22px}}
@media(max-width:760px){body{padding:13px 11px calc(20px + env(safe-area-inset-bottom,0px))}.checkout-header{margin-bottom:12px}.checkout-layout{grid-template-columns:1fr;gap:12px}.summary-card{position:static;order:2;padding:17px}.main-card{padding:18px}.heading-title{font-size:19px}.amount-value{font-size:24px}.footer{margin-top:12px}}
@media(max-width:390px){.method-grid,.account-grid{grid-template-columns:1fr}.method-card{min-height:68px}.main-card{padding:15px}.merchant-title{font-size:14px}.secure-label{font-size:9px}.amount-box{padding:13px}.amount-value{font-size:22px}.card-heading{margin-bottom:13px}}
@media(max-height:620px) and (min-width:761px){body{padding-top:12px;padding-bottom:12px}.summary-card{position:static}.checkout-layout{align-items:start}.main-card{padding:18px}}
@media(prefers-reduced-motion:reduce){*,*::before,*::after{animation-duration:.01ms!important;animation-iteration-count:1!important;scroll-behavior:auto!important;transition-duration:.01ms!important}}
</style>
</head>
<body>
<div id="checkout-root">
  <header class="checkout-header">
    <div class="brand-lockup">
      <?php if ($logo !== ''): ?><img class="merchant-logo" src="<?=h($logo)?>" alt="<?=h($brand)?>" referrerpolicy="no-referrer"><?php else: ?><div class="merchant-mark">PAY</div><?php endif; ?>
      <div><div class="merchant-title"><?=h($brand)?></div><div class="eyebrow" style="margin-top:4px">নিরাপদ পেমেন্ট চেকআউট</div></div>
    </div>
    <div class="secure-label"><span class="secure-dot"></span><span>নিরাপদ চেকআউট</span></div>
  </header>
  <div class="checkout-layout<?= $isAdminPreview ? ' preview-layout' : '' ?>">
    <main class="checkout-card main-card">
      <div class="card-heading"><div><div class="eyebrow">পেমেন্ট</div><h1 class="heading-title">পেমেন্টের মাধ্যম বেছে নিন</h1></div><button type="button" class="cancel-btn" id="openCancel" aria-label="পেমেন্ট বাতিল" <?= $isAdminPreview ? 'disabled title="Preview mode"' : '' ?>>×</button></div>
      <div class="amount-box"><div><div class="amount-caption">মোট টাকা · BDT</div><div class="eyebrow" style="margin-top:5px"><?= $isAdminPreview ? 'অর্ডার তৈরি হলে পরিমাণ দেখা যাবে' : 'ঠিক এই পরিমাণই পাঠান' ?></div></div><div class="amount-value"><?= $isAdminPreview ? '—' : h(money($amount)) ?></div></div>
      <?php if ($initialNotice !== ''): ?><div class="notice <?=in_array($status,['expired','cancelled'],true)||$error!==''?'error':($status==='paid'?'success':'') ?>" id="pageNotice"><?=h($initialNotice)?></div><?php else: ?><div class="notice" id="pageNotice" hidden></div><?php endif; ?>
      <div class="step-title"><span class="step-number">1</span> পেমেন্ট মাধ্যম নির্বাচন করুন</div>
      <div class="method-grid" id="methodGrid">
        <?php foreach ($availableMethods as $method=>$unused): $meta=$providerMeta[$method]; ?>
          <button type="button" class="method-card" data-method="<?=h($method)?>">
            <span class="method-logo <?=h($meta['class'])?>"><?=h($meta['logo'])?></span>
            <span class="method-text"><strong><?=h($meta['name'])?></strong><small><?=h($meta['sub'])?></small></span>
            <span class="method-check">✓</span>
          </button>
        <?php endforeach; ?>
      </div>
      <?php if (!$availableMethods): ?><div class="notice error">এই পেমেন্ট লিংকে কোনো মাধ্যম চালু নেই। মার্চেন্টের সঙ্গে যোগাযোগ করুন।</div><?php endif; ?>
      <div class="account-area" id="accountArea" hidden>
        <div class="step-title"><span class="step-number">2</span> অ্যাকাউন্টের ধরন নির্বাচন করুন</div>
        <div class="account-grid" id="accountGrid">
          <?php foreach ($options as $option): if (!is_array($option)) continue; $method=(string)($option['method']??''); $isQr=$method==='bangla_qr'; $number=(string)($option['number']??''); $last4=$number!==''?substr(preg_replace('/\D/','',$number),-4):''; ?>
            <button type="button" class="account-choice" data-method="<?=h($method)?>" data-account-id="<?=h((string)$option['id'])?>">
              <span class="type"><?=$isQr?'QR পেমেন্ট':h(ucfirst((string)($option['account_type']??'account')))?></span>
              <strong><?=$isQr?'বাংলা QR স্ক্যান করুন':h((string)($option['account_type']??'') === 'personal' ? 'ব্যক্তিগত অ্যাকাউন্ট' : ((string)($option['account_type']??'') === 'agent' ? 'এজেন্ট অ্যাকাউন্ট' : 'অ্যাকাউন্ট'))?></strong>
              <small><?=$isQr?'মার্চেন্টের QR কোড':($last4!==''?'শেষ চার সংখ্যা •••• '.h($last4):'এই রিসিভিং অ্যাকাউন্ট বেছে নিন')?></small>
            </button>
          <?php endforeach; ?>
        </div>
      </div>
      <section class="selected-panel" id="selectedPanel" hidden>
        <div class="step-title" style="margin:0 0 10px"><span class="step-number">3</span> পেমেন্ট সম্পন্ন করুন</div>
        <h2 class="selected-heading" id="selectedTitle">নির্বাচিত অ্যাকাউন্ট</h2>
        <p class="instructions" id="paymentInstruction"><?=h((string)($snapshot['payment_note'] ?? 'Send the exact amount shown above.'))?></p>
        <div class="number-row" id="recipientNumberRow" hidden><span class="number-value" id="recipientNumber"></span><button type="button" class="copy-btn" id="copyNumber">নম্বর কপি</button></div>
        <div class="qr-wrap" id="qrWrap" hidden>
          <img id="qrImage" class="qr-image" alt="Merchant payment QR code" loading="eager">
          <div class="summary-merchant" id="qrMerchantName"></div>
          <div class="qr-actions"><button type="button" class="subtle-btn" id="zoomQr">QR বড় করে দেখুন</button><button type="button" class="subtle-btn" id="saveQr">ছবি সংরক্ষণ</button></div>
          <label class="field-label" for="qrProvider" style="width:100%;text-align:left">কোন অ্যাপ দিয়ে QR স্ক্যান করেছেন?</label>
          <select class="provider-select" id="qrProvider"><option value="">পেমেন্ট অ্যাপ নির্বাচন করুন</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="rocket">Rocket</option></select>
        </div>
        <p class="instructions" id="amountInstruction"><?= $isAdminPreview ? 'নির্বাচিত অ্যাকাউন্টে মার্চেন্টের নির্ধারিত অর্ডারের টাকা পাঠান।' : 'নির্বাচিত অ্যাকাউন্টে ঠিক ' . h(money($amount)) . ' পাঠান।' ?></p>
        <label class="field-label" for="txnId">ট্রানজ্যাকশন আইডি (TrxID)</label>
        <input class="txn-input" id="txnId" type="text" maxlength="100" placeholder="ট্রানজ্যাকশন আইডি লিখুন" autocomplete="off" autocapitalize="characters" spellcheck="false">
        <button type="button" class="verify-btn" id="verifyPayment" <?=($isAdminPreview||$status!=='open'||!$options)?'disabled':''?>>পেমেন্ট করেছি · যাচাই করুন</button>
        <div class="live-status" id="liveStatus" aria-live="polite"><span class="live-indicator"></span><div class="live-copy"><strong id="liveTitle">পেমেন্টের তথ্যের অপেক্ষায়</strong><span id="liveMessage">মাধ্যম ও অ্যাকাউন্ট নির্বাচন করে TrxID লিখুন।</span></div></div>
      </section>
      <?php if ($status==='paid'): ?><div class="live-status paid" style="margin-top:16px"><span class="live-indicator"></span><div class="live-copy"><strong>পেমেন্ট ইতিমধ্যে নিশ্চিত</strong><span>সার্ভারে এই পেমেন্ট Paid হিসেবে সংরক্ষিত হয়েছে।</span></div></div><?php endif; ?>
      <div class="footer">প্রকৃত incoming transaction record মিললেই পেমেন্ট নিশ্চিত হয়।</div>
    </main>
    <?php if (!$isAdminPreview): ?><aside class="checkout-card summary-card">
      <h2 class="summary-title">অর্ডারের বিবরণ</h2>
      <div class="summary-merchant"><?=h($brand)?></div>
      <?php if ($description !== ''): ?><div class="summary-description"><?=h($description)?></div><?php endif; ?>
      <div class="summary-divider"></div>
      <div class="summary-row"><span>ইনভয়েস / অর্ডার আইডি</span><strong><?=h($orderId!==''?$orderId:'—')?></strong></div>
      <?php if ($customerName!==''): ?><div class="summary-row"><span>গ্রাহক</span><strong><?=h($customerName)?></strong></div><?php endif; ?>
      <?php if ($externalUserId!==''): ?><div class="summary-row"><span>ইউজার আইডি</span><strong><?=h($externalUserId)?></strong></div><?php endif; ?>
      <div class="summary-row amount"><span>মোট</span><strong><?=h(money($amount))?></strong></div>
      <div class="summary-divider"></div>
      <div class="summary-row"><span>পেমেন্ট রেফারেন্স</span><strong><code><?=h(substr((string)($record['session_hash_hint']??hash('sha256',$token)),0,12))?></code></strong></div>
      <div class="summary-row"><span>পেমেন্টের অবস্থা</span><strong><span class="summary-status <?= $status==='paid'?'paid':'' ?>" id="summaryStatus"><?=h(strtoupper($status))?></span></strong></div>
      <div class="summary-row"><span>মেয়াদ শেষ</span><strong id="expiryText" data-expires="<?=h((string)$expiresAt)?>"><?=$expiresAt>0?h(date('d M Y, H:i',(int)$expiresAt)):'—'?></strong></div>
      <?php if (!empty($record['verified_txn_id'])): ?><div class="summary-row"><span>TxnID</span><strong><?=h((string)$record['verified_txn_id'])?></strong></div><?php endif; ?>
      <div class="summary-footer">পেমেন্ট নিশ্চিত না হওয়া পর্যন্ত পেজ বন্ধ করবেন না। Gateway নিশ্চিত করার পরেই মার্চেন্ট ওয়েবসাইটে ফেরা যাবে <strong>PAID</strong>.</div>
    </aside><?php endif; ?>
  </div>
</div>
<div class="modal" id="cancelModal"><div class="modal-card"><h2>এই পেমেন্ট বাতিল করবেন?</h2><p>Gateway পেমেন্ট Paid হিসেবে নিশ্চিত না করে থাকলেই শুধু এই সেশন বাতিল হবে।</p><div class="modal-actions"><button class="secondary-modal" type="button" id="keepPayment">পেমেন্ট চালিয়ে যান</button><button class="primary-modal" type="button" id="confirmCancel" style="background:#c83e56">সেশন বাতিল</button></div></div></div>
<div class="modal" id="successModal" role="dialog" aria-modal="true" aria-labelledby="successTitle"><div class="modal-card"><div class="success-mark"><svg viewBox="0 0 48 48"><path d="M10 25l9 9L38 14"/></svg></div><h2 id="successTitle">পেমেন্ট সফল</h2><p id="successMessage">Gateway আপনার পেমেন্ট নিশ্চিত করেছে।</p><div class="modal-actions"><button class="primary-modal" type="button" id="continueMerchant" <?= $returnLink===''?'hidden':'' ?>>মার্চেন্টে ফিরে যান</button><button class="secondary-modal" type="button" id="closeSuccess" <?= $returnLink!==''?'hidden':'' ?>>সম্পন্ন</button></div></div></div>
<div class="modal" id="qrModal" role="dialog" aria-modal="true" aria-label="বড় করে দেখা পেমেন্ট QR"><div class="modal-card qr-modal-card"><img id="qrZoomImage" alt="Zoomed merchant payment QR"><div class="modal-actions"><button type="button" class="secondary-modal" id="closeQr">বন্ধ করুন</button><button type="button" class="primary-modal" id="saveQrLarge">QR ছবি সংরক্ষণ</button></div></div></div>
<script>
(function(){
'use strict';
var sessionId=<?=json_encode($token,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
var options=<?=$optionsJson?>;
var initialStatus=<?=json_encode($status,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
var paymentPollIntervalMs=<?= (int)$paymentPollIntervalMs ?>;
var verifyWaitSeconds=<?= (int)$verifyWaitSeconds ?>;
var adminPreview=<?= $isAdminPreview ? 'true' : 'false' ?>;
var returnLinkUrl=<?=json_encode($returnLink,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
var cancelLink=<?=json_encode($cancelLink,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
var methodGrid=document.getElementById('methodGrid'),accountArea=document.getElementById('accountArea'),selectedPanel=document.getElementById('selectedPanel');
var accountButtons=[].slice.call(document.querySelectorAll('.account-choice'));
var verifyButton=document.getElementById('verifyPayment'),notice=document.getElementById('pageNotice');
var selectedMethod='',selected=null,pollTimer=null,pollCount=0,polling=false,statusOnlyRetry=false,paidShown=false,expiresAt=Number((document.getElementById('expiryText')||{}).dataset&&document.getElementById('expiryText').dataset.expires||0);
var optionMap={};options.forEach(function(o){optionMap[o.id]=o;});
var paymentResourceUrl=window.location.pathname+window.location.search;
var checkoutActionHeader='X-PB-Checkout-Action';
function bnText(value){var map={
'Copied to clipboard.':'কপি করা হয়েছে।','Copy was blocked. Select and copy the number manually.':'কপি করা যায়নি। নম্বরটি নিজে নির্বাচন করে কপি করুন।',
'Choose your receiving account':'রিসিভিং অ্যাকাউন্ট নির্বাচন করুন','Select Personal or Agent. The selected account number will appear below.':'Personal অথবা Agent নির্বাচন করুন। নির্বাচিত নম্বর নিচে দেখা যাবে।',
'No active account':'কোনো অ্যাকাউন্ট চালু নেই','This payment method has no configured receiving account. Choose another method.':'এই মাধ্যমে কোনো রিসিভিং অ্যাকাউন্ট সেট করা নেই। অন্য মাধ্যম বেছে নিন।',
'Payment account selected':'পেমেন্ট অ্যাকাউন্ট নির্বাচন হয়েছে','Send the exact amount, then enter the transaction ID from your successful receipt.':'ঠিক পরিমাণ টাকা পাঠিয়ে সফল রসিদ থেকে TrxID লিখুন।',
'Still waiting for payment confirmation':'পেমেন্ট নিশ্চিত হওয়ার অপেক্ষায়','The gateway has not returned a final status yet. Tap Check Status Again to safely check the server again.':'Gateway এখনো চূড়ান্ত অবস্থা দেয়নি। সার্ভারে আবার নিরাপদে পরীক্ষা করতে নিচের বাটনে চাপ দিন।',
'Check Status Again':'অবস্থা আবার দেখুন','Checking Status…':'অবস্থা পরীক্ষা হচ্ছে…','Checking payment status':'পেমেন্টের অবস্থা পরীক্ষা হচ্ছে','Rechecking the saved server-side session. No second payment request will be created.':'সার্ভারে সংরক্ষিত একই পেমেন্ট সেশন পরীক্ষা হচ্ছে। নতুন পেমেন্ট তৈরি হবে না।',
'Payment successful':'পেমেন্ট সফল','The gateway confirmed the amount and transaction ID.':'Gateway টাকার পরিমাণ ও TrxID নিশ্চিত করেছে।','Payment verified successfully.':'পেমেন্ট সফলভাবে যাচাই হয়েছে।',
'Payment link expired':'পেমেন্ট লিংকের মেয়াদ শেষ','Payment cancelled':'পেমেন্ট বাতিল','This payment session is no longer available.':'এই পেমেন্ট সেশনটি আর ব্যবহার করা যাবে না।',
'Verifying transaction':'লেনদেন যাচাই হচ্ছে','Matching the TxnID, provider, amount and incoming SMS record.':'TxnID, মাধ্যম, পরিমাণ ও আসল incoming SMS মিলিয়ে দেখা হচ্ছে।',
'Connection interrupted':'সংযোগ বিচ্ছিন্ন হয়েছে','The gateway status service is temporarily unavailable. We will retry.':'Gateway status service সাময়িকভাবে পাওয়া যাচ্ছে না। আবার চেষ্টা করা হবে।',
'Reconnecting':'পুনরায় সংযোগ করা হচ্ছে','Waiting for the gateway status service to respond.':'Gateway status service-এর উত্তরের অপেক্ষা করা হচ্ছে।',
'Payment verified ✓':'পেমেন্ট যাচাই হয়েছে ✓','Payment Verified ✓':'পেমেন্ট যাচাই হয়েছে ✓',
'Checking your transaction':'আপনার লেনদেন যাচাই হচ্ছে','Sending a secure verification request to the gateway.':'Gateway-তে নিরাপদ যাচাই অনুরোধ পাঠানো হচ্ছে।',
'Verification interrupted':'যাচাই প্রক্রিয়া বাধাগ্রস্ত','The request did not receive a valid response. The payment has not been marked paid by this page.':'সঠিক উত্তর পাওয়া যায়নি। এই পেজ থেকে পেমেন্ট Paid করা হয়নি।',
'Transaction not found yet. Check the TxnID and wait until the collector SMS has synced.':'এখনো TrxID পাওয়া যায়নি। TrxID পরীক্ষা করুন এবং Collector SMS Sync হওয়া পর্যন্ত অপেক্ষা করুন।',
'This transaction ID has already been used for another successful payment.':'এই TrxID আগে অন্য সফল পেমেন্টে ব্যবহার হয়েছে।',
'Admin Preview-এ পেমেন্ট যাচাই বন্ধ।':'Admin Preview-তে পেমেন্ট যাচাই বন্ধ রয়েছে।',
'Please select payment method.':'পেমেন্টের মাধ্যম নির্বাচন করুন।','Select one of the enabled payment accounts.':'চালু থাকা পেমেন্ট অ্যাকাউন্টগুলোর একটি নির্বাচন করুন।','Select Personal or Agent.':'Personal অথবা Agent নির্বাচন করুন।','This payment method has no configured receiving account. Choose another method.':'এই মাধ্যমে কোনো রিসিভিং অ্যাকাউন্ট সেট করা নেই। অন্য মাধ্যম বেছে নিন।','Enter a valid transaction ID from your payment receipt.':'পেমেন্ট রসিদ থেকে সঠিক TrxID লিখুন।','Choose the app used to pay this QR.':'QR পেমেন্টে ব্যবহৃত অ্যাপ নির্বাচন করুন।','The gateway could not verify this transaction yet.':'Gateway এখনো এই লেনদেন যাচাই করতে পারেনি।','Network/server error. Check your connection and retry.':'নেটওয়ার্ক বা সার্ভার সমস্যা হয়েছে। সংযোগ পরীক্ষা করে আবার চেষ্টা করুন।','Could not cancel this payment.':'পেমেন্ট বাতিল করা যায়নি।','Network error while cancelling this payment.':'পেমেন্ট বাতিলের সময় নেটওয়ার্ক সমস্যা হয়েছে।','The selected payment account is unavailable.':'নির্বাচিত পেমেন্ট অ্যাকাউন্টটি পাওয়া যাচ্ছে না।','Payment account selected':'পেমেন্ট অ্যাকাউন্ট নির্বাচন হয়েছে','The gateway could not confirm this payment.':'Gateway এই পেমেন্ট নিশ্চিত করতে পারেনি।','Checking payment status':'পেমেন্টের অবস্থা পরীক্ষা হচ্ছে','Payment link expired':'পেমেন্ট লিংকের মেয়াদ শেষ','Payment cancelled':'পেমেন্ট বাতিল হয়েছে','Payment confirmed':'পেমেন্ট নিশ্চিত হয়েছে','Verification in progress':'যাচাই চলছে','Transaction not found yet':'লেনদেন এখনো পাওয়া যায়নি','Payment has been verified by the gateway.':'Gateway পেমেন্টটি যাচাই করেছে।','This payment was cancelled.':'এই পেমেন্ট বাতিল করা হয়েছে।','This payment link has expired.':'এই পেমেন্ট লিংকের মেয়াদ শেষ হয়েছে।',
'Payment confirmed':'পেমেন্ট নিশ্চিত হয়েছে','Select a payment account first.':'প্রথমে পেমেন্ট অ্যাকাউন্ট নির্বাচন করুন।','Please select payment method.':'পেমেন্টের মাধ্যম নির্বাচন করুন।','The gateway did not confirm PAID yet. No merchant redirect was made. Rechecking the server status.':'Gateway এখনো PAID নিশ্চিত করেনি। মার্চেন্ট সাইটে পাঠানো হয়নি; সার্ভারে আবার পরীক্ষা হচ্ছে।','Could not confirm the paid state from the server. No merchant redirect was made. Rechecking the server status.':'সার্ভার থেকে Paid অবস্থা নিশ্চিত করা যায়নি। মার্চেন্ট সাইটে পাঠানো হয়নি; আবার পরীক্ষা হচ্ছে।','Checking final status':'চূড়ান্ত অবস্থা যাচাই হচ্ছে','Verifying final status':'চূড়ান্ত যাচাই চলছে','Payment confirmed':'পেমেন্ট নিশ্চিত হয়েছে','Payment method selected':'পেমেন্টের মাধ্যম নির্বাচন হয়েছে','Payment account selected':'পেমেন্ট অ্যাকাউন্ট নির্বাচন হয়েছে','Select the payment app used to scan the QR.':'QR স্ক্যান করতে ব্যবহৃত পেমেন্ট অ্যাপ নির্বাচন করুন।','The gateway could not verify this transaction yet.':'Gateway এখনো এই লেনদেন যাচাই করতে পারেনি।',
'Checking paid status':'Paid অবস্থা যাচাই হচ্ছে','Checking status':'পেমেন্টের অবস্থা পরীক্ষা হচ্ছে','Payment confirmed':'পেমেন্ট নিশ্চিত হয়েছে','The gateway confirmed the amount and transaction ID.':'Gateway টাকার পরিমাণ ও TrxID নিশ্চিত করেছে।','Could not confirm the paid state from the server. No merchant redirect was made. Rechecking the server status.':'সার্ভার থেকে Paid অবস্থা নিশ্চিত করা যায়নি। মার্চেন্ট সাইটে পাঠানো হয়নি; আবার পরীক্ষা হচ্ছে।','The gateway did not confirm PAID yet. No merchant redirect was made. Rechecking the server status.':'Gateway এখনো PAID নিশ্চিত করেনি। মার্চেন্ট সাইটে পাঠানো হয়নি; আবার পরীক্ষা হচ্ছে।','Transaction matched. Waiting for the session record to confirm PAID.':'লেনদেন মিলে গেছে। সেশনটি PAID হিসেবে নিশ্চিত হওয়ার অপেক্ষা করা হচ্ছে।','Could not re-check server status yet. Use মার্চেন্টে ফিরে যান to retry; the page will not redirect until PAID is confirmed.':'সার্ভারের অবস্থা আবার পরীক্ষা করা যায়নি। PAID নিশ্চিত না হওয়া পর্যন্ত পেজ মার্চেন্ট সাইটে ফেরত পাঠাবে না।','Could not confirm the paid state from the server. No merchant redirect was made. Rechecking the server status.':'সার্ভার থেকে Paid অবস্থা নিশ্চিত করা যায়নি। মার্চেন্ট সাইটে পাঠানো হয়নি; আবার পরীক্ষা হচ্ছে।','The status endpoint is rate-limiting repeated checks. Retrying shortly.':'বারবার status check হওয়ায় সাময়িক সীমা প্রয়োগ হয়েছে। কিছুক্ষণ পর আবার চেষ্টা করা হবে।','Could not cancel this payment.':'এই পেমেন্ট বাতিল করা যায়নি।','This payment session has been cancelled.':'এই পেমেন্ট সেশন বাতিল করা হয়েছে।','The gateway marked this session as cancelled.':'Gateway এই সেশন বাতিল হিসেবে চিহ্নিত করেছে।','QR image saved.':'QR ছবি সংরক্ষণ করা হয়েছে।','The QR host blocked direct download. The image was opened in a new tab; use your browser ছবি সংরক্ষণ option.':'QR সাইট সরাসরি ডাউনলোড বন্ধ করেছে। ছবিটি নতুন ট্যাবে খোলা হয়েছে; ব্রাউজার থেকে সংরক্ষণ করুন।','Order ':'অর্ডার ',' has been confirmed.':' নিশ্চিত হয়েছে।','Transaction ID: ':'ট্রানজ্যাকশন আইডি: ','Payment successful':'পেমেন্ট সফল','Payment cancelled':'পেমেন্ট বাতিল হয়েছে','Payment link expired':'পেমেন্ট লিংকের মেয়াদ শেষ','Payment has been verified by the gateway.':'Gateway পেমেন্টটি যাচাই করেছে।'
};return Object.prototype.hasOwnProperty.call(map,value)?map[value]:value;}
function showNotice(message,kind){notice.hidden=false;notice.className='notice'+(kind?' '+kind:'');notice.textContent=bnText(message);}
function setLive(title,message,kind){var el=document.getElementById('liveStatus');el.className='live-status'+(kind?' '+kind:'');document.getElementById('liveTitle').textContent=bnText(title);document.getElementById('liveMessage').textContent=bnText(message);}
function setSummaryStatus(value){var el=document.getElementById('summaryStatus');if(el){el.textContent=({'open':'অপেক্ষমান','paid':'পরিশোধিত','expired':'মেয়াদ শেষ','cancelled':'বাতিল','verifying':'যাচাই হচ্ছে','processing':'প্রক্রিয়াধীন'}[String(value||'').toLowerCase()]||String(value||'UNKNOWN').toUpperCase());el.className='summary-status'+(value==='paid'?' paid':'');}var detail=document.getElementById('detailStatus');if(detail)detail.textContent=String(value||'UNKNOWN').toUpperCase();}
function copyValue(value,button){var finish=function(){if(button){var old=button.textContent;button.textContent='Copied ✓';button.classList.add('copied');setTimeout(function(){button.textContent=old;button.classList.remove('copied');},1500);}showNotice('Copied to clipboard.','success');};
 if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(value).then(finish).catch(function(){fallback();});}else fallback();
 function fallback(){var input=document.createElement('textarea');input.value=value;input.setAttribute('readonly','');input.style.position='fixed';input.style.opacity='0';document.body.appendChild(input);input.select();var ok=false;try{ok=document.execCommand('copy');}catch(e){}document.body.removeChild(input);if(ok)finish();else showNotice('Copy was blocked. Select and copy the number manually.','error');}}
function selectMethod(method){selectedMethod=method;selected=null;selectedPanel.hidden=true;accountArea.hidden=false;accountButtons.forEach(function(btn){var visible=btn.getAttribute('data-method')===method;btn.hidden=!visible;btn.classList.remove('selected');});methodGrid.querySelectorAll('.method-card').forEach(function(btn){btn.classList.toggle('selected',btn.getAttribute('data-method')===method);});var first=accountButtons.find(function(btn){return btn.getAttribute('data-method')===method;});if(first){setLive('রিসিভিং অ্যাকাউন্ট নির্বাচন করুন','Personal অথবা Agent নির্বাচন করুন। নির্বাচিত নম্বর নিচে দেখা যাবে।','');}else{accountArea.hidden=true;setLive('কোনো অ্যাকাউন্ট চালু নেই','এই মাধ্যমে কোনো রিসিভিং অ্যাকাউন্ট সেট করা নেই। অন্য মাধ্যম বেছে নিন।','error');}}
function selectAccount(accountId,button){selected=optionMap[accountId]||null;if(!selected)return;accountButtons.forEach(function(btn){btn.classList.toggle('selected',btn===button);});selectedPanel.hidden=false;
 var isQr=selected.method==='bangla_qr';
 var accountTypeLabel=isQr?'বাংলা QR':(String(selected.account_type||'').toLowerCase()==='personal'?'ব্যক্তিগত':(String(selected.account_type||'').toLowerCase()==='agent'?'এজেন্ট':'অ্যাকাউন্ট'));document.getElementById('selectedTitle').textContent=selected.method_name+' · '+accountTypeLabel;
 document.getElementById('paymentInstruction').textContent=selected.instructions||<?=json_encode((string)($snapshot['payment_note']??'Send the exact amount shown above.'),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
 var numberRow=document.getElementById('recipientNumberRow'),qrWrap=document.getElementById('qrWrap');numberRow.hidden=isQr;qrWrap.hidden=!isQr;
 if(isQr){var img=document.getElementById('qrImage');img.src=selected.qr_image_url;img.dataset.qrUrl=selected.qr_image_url;document.getElementById('qrMerchantName').textContent=selected.qr_merchant_name||'পেমেন্ট অ্যাপে মার্চেন্টের নাম নিশ্চিত করুন';document.getElementById('amountInstruction').textContent='QR স্ক্যান করে ঠিক <?=h(money($amount))?> পরিমাণ লিখুন।';document.getElementById('qrProvider').value='';}
 else{document.getElementById('recipientNumber').textContent=selected.number||'';document.getElementById('amountInstruction').textContent='এই অ্যাকাউন্টে ঠিক <?=h(money($amount))?> পাঠান।';}
 document.getElementById('txnId').focus({preventScroll:true});setLive('পেমেন্ট অ্যাকাউন্ট নির্বাচন হয়েছে','ঠিক পরিমাণ টাকা পাঠিয়ে সফল রসিদ থেকে TrxID লিখুন।','');
}
if(methodGrid){methodGrid.addEventListener('click',function(event){var button=event.target.closest('[data-method]');if(button)selectMethod(button.getAttribute('data-method'));});}
accountButtons.forEach(function(button){button.addEventListener('click',function(){selectAccount(button.getAttribute('data-account-id'),button);});});
var copyButton=document.getElementById('copyNumber');if(copyButton)copyButton.addEventListener('click',function(){if(selected&&!selected.qr_image_url)copyValue(String(selected.number||''),copyButton);});
function statusRequest(){var headers={'Accept':'application/json'};headers[checkoutActionHeader]='status';return fetch(paymentResourceUrl,{method:'GET',cache:'no-store',headers:headers}).then(function(response){return response.json().then(function(data){return {http:response.status,data:data||{}};});});}
function stopPolling(){polling=false;if(pollTimer){clearTimeout(pollTimer);pollTimer=null;}}
function pauseStatusPolling(){stopPolling();if(paidShown)return;statusOnlyRetry=true;verifyButton.disabled=false;verifyButton.textContent='অবস্থা আবার দেখুন';setLive('Still waiting for payment confirmation','The gateway has not returned a final status yet. Tap Check Status Again to safely check the server again.','checking');}
function confirmPaidAndReturn(){if(!returnLinkUrl)return;statusRequest().then(function(result){if(result.http===200&&result.data.status==='paid'){window.location.assign(returnLinkUrl);}else{setLive('Payment confirmed','Merchant return is paused until the server status is confirmed as PAID.','paid');}}).catch(function(){setLive('Payment confirmed','Could not re-check server status yet. Use মার্চেন্টে ফিরে যান to retry; the page will not redirect until PAID is confirmed.','paid');});}
function showPaid(data){if(paidShown)return;paidShown=true;statusOnlyRetry=false;stopPolling();verifyButton.disabled=true;verifyButton.textContent='পেমেন্ট যাচাই হয়েছে ✓';setSummaryStatus('paid');setLive('পেমেন্ট সফল','The gateway confirmed the amount and transaction ID.','paid');showNotice('Payment verified successfully.','success');var msg='Order '+(data&&data.order_id?data.order_id:'')+' has been confirmed.';if(data&&data.txn_id)msg+=' Transaction ID: '+data.txn_id+'.';document.getElementById('successMessage').textContent=msg;document.getElementById('successModal').classList.add('show');if(returnLinkUrl){setTimeout(confirmPaidAndReturn,2400);}}
function handleStatus(data){if(!data||!data.status)return false;setSummaryStatus(data.status);if(data.status==='paid'){showPaid(data);return true;}if(data.status==='expired'||data.status==='cancelled'){stopPolling();statusOnlyRetry=false;verifyButton.disabled=true;setLive(data.status==='expired'?'Payment link expired':'Payment cancelled','This payment session is no longer available.','error');return true;}if(data.status==='verifying'||data.status==='processing'){setLive('Verifying transaction','Matching the TxnID, provider, amount and incoming SMS record.','checking');return false;}return false;}
function startPolling(maxSeconds){stopPolling();polling=true;statusOnlyRetry=false;pollCount=0;var interval=Math.max(1500,Math.min(5000,paymentPollIntervalMs||2000));var max=Math.max(1,Math.ceil((maxSeconds||60)*1000/interval));var tick=function(){if(!polling)return;pollCount++;statusRequest().then(function(result){if(result.http===200){var done=handleStatus(result.data);if(done)stopPolling();}else if(result.http===429){setLive('Checking status','The status endpoint is rate-limiting repeated checks. Retrying shortly.','checking');}else if(result.http>=500){setLive('Connection interrupted','The gateway status service is temporarily unavailable. We will retry.','checking');}}).catch(function(){setLive('Reconnecting','Waiting for the gateway status service to respond.','checking');}).finally(function(){if(!polling)return;if(pollCount>=max){pauseStatusPolling();return;}pollTimer=setTimeout(tick,interval);});};tick();}
function saveQr(url){if(!url)return;var filename='payment-qr-'+String(<?=json_encode($orderId,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>||'checkout').replace(/[^a-z0-9_-]/gi,'-')+'.png';fetch(url,{mode:'cors',credentials:'omit',cache:'no-store'}).then(function(response){if(!response.ok)throw new Error('QR download failed');return response.blob();}).then(function(blob){var objectUrl=URL.createObjectURL(blob);var a=document.createElement('a');a.href=objectUrl;a.download=filename;document.body.appendChild(a);a.click();a.remove();setTimeout(function(){URL.revokeObjectURL(objectUrl);},1500);showNotice('QR image saved.','success');}).catch(function(){window.open(url,'_blank','noopener');showNotice('The QR host blocked direct download. The image was opened in a new tab; use your browser ছবি সংরক্ষণ option.','error');});}
var qrImage=document.getElementById('qrImage'),qrModal=document.getElementById('qrModal');
function openQr(){if(!qrImage.src)return;document.getElementById('qrZoomImage').src=qrImage.src;qrModal.classList.add('show');}
document.getElementById('zoomQr').addEventListener('click',openQr);qrImage.addEventListener('click',openQr);document.getElementById('closeQr').addEventListener('click',function(){qrModal.classList.remove('show');});
document.getElementById('saveQr').addEventListener('click',function(){saveQr(qrImage.dataset.qrUrl||qrImage.src);});document.getElementById('saveQrLarge').addEventListener('click',function(){saveQr(qrImage.dataset.qrUrl||qrImage.src);});
document.getElementById('openCancel').addEventListener('click',function(){document.getElementById('cancelModal').classList.add('show');});document.getElementById('keepPayment').addEventListener('click',function(){document.getElementById('cancelModal').classList.remove('show');});
document.getElementById('confirmCancel').addEventListener('click',function(){if(adminPreview)return;var b=this;b.disabled=true;fetch(paymentResourceUrl,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-PB-Checkout-Action':'cancel'},body:JSON.stringify({})}).then(function(r){return r.json().then(function(d){return {http:r.status,data:d||{}};});}).then(function(r){document.getElementById('cancelModal').classList.remove('show');if(r.data.ok){setSummaryStatus('cancelled');verifyButton.disabled=true;showNotice('This payment session has been cancelled.','error');setLive('Payment cancelled','The gateway marked this session as cancelled.','error');if(cancelLink)window.location.assign(cancelLink);}else{showNotice(r.data.message||'Could not cancel this payment.','error');} }).catch(function(){showNotice('Network error while cancelling this payment.','error');}).finally(function(){b.disabled=false;});});
verifyButton.addEventListener('click',function(){if(adminPreview)return;if(paidShown)return;if(statusOnlyRetry){statusOnlyRetry=false;verifyButton.disabled=true;verifyButton.textContent='অবস্থা পরীক্ষা হচ্ছে…';setLive('Checking payment status','Rechecking the saved server-side session. No second payment request will be created.','checking');startPolling(90);return;}if(!selected){showNotice('Select a payment account first.','error');return;}var txn=(document.getElementById('txnId').value||'').trim().toUpperCase();if(!/^[A-Z0-9_-]{4,100}$/.test(txn)){showNotice('Enter a valid transaction ID from your payment receipt.','error');return;}var payload={account_id:selected.id,txn_id:txn};if(selected.method==='bangla_qr'){var provider=document.getElementById('qrProvider').value;if(!provider){showNotice('Choose the app used to pay this QR.','error');return;}payload.qr_provider=provider;}
 verifyButton.disabled=true;setLive('Checking your transaction','Sending a secure verification request to the gateway.','checking');startPolling(Math.max(55,verifyWaitSeconds+35));
 fetch(paymentResourceUrl,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-PB-Checkout-Action':'verify'},body:JSON.stringify(payload)}).then(function(response){return response.json().then(function(data){return {http:response.status,data:data||{}};});}).then(function(result){var data=result.data;if(data.status===true&&data.result==='success'){statusRequest().then(function(r){if(r.http===200&&r.data.status==='paid')showPaid(r.data);else{setLive('Verifying final status','Transaction matched. Waiting for the session record to confirm PAID.','checking');startPolling(Math.max(35,verifyWaitSeconds+20));}}).catch(function(){setLive('Verifying final status','Transaction matched. Waiting for the server to confirm PAID before returning.','checking');startPolling(Math.max(35,verifyWaitSeconds+20));});return;}
 if(['paid','expired','cancelled','processing','verifying'].indexOf(String(data.result||''))>=0){setLive(data.result==='paid'?'পেমেন্ট সফল':'Verification in progress',data.message||'Checking the latest payment status.','checking');startPolling(Math.max(55,verifyWaitSeconds+35));return;}
 var msg=data.message||'The gateway could not verify this transaction yet.';if(data.result==='not_found')msg='Transaction not found yet. Check the TxnID and wait until the collector SMS has synced.';if(data.result==='duplicate')msg='This transaction ID has already been used for another successful payment.';showNotice(msg,'error');setLive(data.result==='not_found'?'Transaction not found yet':'Verification not completed',msg,'error');stopPolling();verifyButton.disabled=false;
 }).catch(function(){stopPolling();showNotice('Network/server error. Check your connection and retry.','error');setLive('Verification interrupted','The request did not receive a valid response. The payment has not been marked paid by this page.','error');verifyButton.disabled=false;});
});
document.getElementById('continueMerchant').addEventListener('click',confirmPaidAndReturn);document.getElementById('closeSuccess').addEventListener('click',function(){document.getElementById('successModal').classList.remove('show');});
if(expiresAt>0){var expiryNode=document.getElementById('expiryText');function updateExpiry(){var left=expiresAt-Math.floor(Date.now()/1000);if(left<=0){expiryNode.textContent='Expired';if(initialStatus==='open'){setSummaryStatus('expired');verifyButton.disabled=true;}return;}var m=Math.floor(left/60),s=left%60;expiryNode.textContent=m+'m '+String(s).padStart(2,'0')+'s left';}updateExpiry();setInterval(updateExpiry,1000);}
if(initialStatus==='paid'){verifyButton.disabled=true;verifyButton.textContent='Payment Verified ✓';setLive('Checking paid status','Confirming the saved paid status before merchant return.','checking');statusRequest().then(function(r){if(r.http===200&&r.data.status==='paid')showPaid(r.data);else{setLive('পেমেন্টের অবস্থা needs confirmation','The gateway did not confirm PAID yet. No merchant redirect was made. Rechecking the server status.','error');startPolling(90);}}).catch(function(){setLive('পেমেন্টের অবস্থা needs confirmation','Could not confirm the paid state from the server. No merchant redirect was made. Rechecking the server status.','error');startPolling(90);});}
else if(initialStatus==='verifying'){setLive('Verification in progress','We are checking the current server-side verification status.','checking');startPolling(90);}
else if(initialStatus==='expired'||initialStatus==='cancelled'){verifyButton.disabled=true;}
})();
</script>
</body></html>
<?php
    exit;
}
