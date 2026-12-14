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
                'personal' => ['enabled' => false, 'label' => 'PERSONAL', 'holder_name' => '', 'number' => '', 'collector_sim_number' => '', 'instructions' => '', 'sort_order' => $sequence++],
                'agent' => ['enabled' => false, 'label' => 'AGENT', 'holder_name' => '', 'number' => '', 'collector_sim_number' => '', 'instructions' => '', 'sort_order' => $sequence++]
            ]
        ];
    }
    return [
        'enabled' => false,
        'brand_name' => 'Payment Gateway',
        'logo_url' => '',
        'home_url' => '',
        'support_phone' => '',
        'support_whatsapp' => '',
        'support_email' => '',
        'payment_note' => 'এই পেজে দেখানো সঠিক পরিমাণ পাঠান। সফল পেমেন্টের রসিদ থেকে TrxID লিখুন। / Send the exact amount, then enter the receipt TrxID.',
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
            'instructions' => 'সমর্থিত ব্যাংক/MFS অ্যাপে QR স্ক্যান করুন। Static QR হলে পেজে দেখানো সঠিক Amount লিখুন এবং পেমেন্টের আগে মার্চেন্টের নাম মিলিয়ে নিন। / Scan the QR, enter the exact amount and confirm the merchant name.',
            'test_method' => '', 'test_sender_id' => '', 'test_signature' => '', 'tested_at' => 0,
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
    $qrTestMethod = strtolower((string)($settings['bangla_qr']['test_method'] ?? ''));
    $qrTestSender = u_lower(trim((string)($settings['bangla_qr']['test_sender_id'] ?? '')));
    $qrTestSignature = strtolower((string)($settings['bangla_qr']['test_signature'] ?? ''));
    $qrTested = in_array($qrTestMethod, ['bkash', 'nagad', 'rocket'], true)
        && $qrTestSender !== ''
        && preg_match('/^[a-f0-9]{64}$/', $qrTestSignature) === 1
        && (int)($settings['bangla_qr']['tested_at'] ?? 0) > 0
        && in_array($qrTestSender, $settings['sms_sender_allowlist'][$qrTestMethod] ?? [], true);
    if (!empty($settings['bangla_qr']['enabled']) && !$qrTested) $settings['bangla_qr']['enabled'] = false;
    
    $settings['home_url'] = pb_checkout_https_url((string)($settings['home_url'] ?? ''));
    $settings['support_phone'] = u_substr(trim((string)($settings['support_phone'] ?? '')), 0, 32);
    $whatsapp = preg_replace('/\D+/', '', (string)($settings['support_whatsapp'] ?? ''));
    if (strpos($whatsapp, '0') === 0 && strlen($whatsapp) === 11) $whatsapp = '88' . $whatsapp;
    if (strpos($whatsapp, '880') !== 0 || strlen($whatsapp) < 12 || strlen($whatsapp) > 15) $whatsapp = '';
    $settings['support_whatsapp'] = $whatsapp;
    $supportEmail = trim((string)($settings['support_email'] ?? ''));
    $settings['support_email'] = $supportEmail !== '' && filter_var($supportEmail, FILTER_VALIDATE_EMAIL) ? $supportEmail : '';
    unset($settings['support_note'], $settings['customer_phone'], $settings['customer_email']);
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
        '/(?:\b(?:amount|received\s+amount|payment\s+amount|credited\s+amount)|পরিমাণ)\s*[:=]?\s*(?:(?:tk\.?|bdt|৳|taka|টাকা)\s*)?([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu',
        '/(?:tk\.?|bdt|৳|taka|টাকা)\s*[:=\-]?\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu',
        '/([0-9][0-9,]*(?:\.[0-9]{1,2})?)\s*(?:tk\.?|bdt|৳|taka|টাকা)/iu',
        '/(?:credited|debited|transferred|received)\s+(?:with\s+)?(?:tk\.?|bdt|৳)?\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)/iu'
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
    elseif (preg_match('/\bnpsb\b/i', $body)) $type = 'npsb_transfer';
    elseif ($hasCashIn) $type = 'cash_in';
    elseif ($hasCashOut) $type = 'cash_out';
    elseif (preg_match('/you\s+have\s+received\s+payment|payment\s+received|received\s+payment|\bpayment\b.{0,50}\breceived\b/i', $body)) $type = 'payment_received';
    elseif (preg_match('/you\s+have\s+received|money\s+received|received\s+from/i', $body)) $type = 'send_money';
    elseif (preg_match('/you\s+have\s+sent|you\s+sent|sent\s+to|send\s+money|p2p\s+transfer|person\s+to\s+person/i', $body)) $type = 'send_money';
    elseif (preg_match('/merchant\s+payment|payment\s+tk|payment\s+successful|\bpayment\b/i', $body)) $type = 'payment';
    elseif (preg_match('/bill\s+pay|bill\s+payment/i', $body)) $type = 'bill_payment';
    elseif (preg_match('/add\s+money/i', $body)) $type = 'add_money';
    elseif (preg_match('/remittance/i', $body)) $type = 'remittance';
    elseif (preg_match('/recharge|top[ -]?up/i', $body)) $type = 'mobile_recharge';
    elseif (preg_match('/\bcredited\b/i', $body)) $type = 'money_received';

    
    
    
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
                'holder_name' => u_substr(trim((string)($account['holder_name'] ?? '')), 0, 80),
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

function pb_checkout_save_from_post(array $post, array $existingSettings = []): array {
    $settings = pb_checkout_defaults();
    $settings['enabled'] = isset($post['checkout_enabled']);
    $brand = trim((string)($post['brand_name'] ?? 'Payment Gateway'));
    $settings['brand_name'] = u_substr($brand !== '' ? $brand : 'Payment Gateway', 0, 80);
    $logoUrl = trim((string)($post['logo_url'] ?? ''));
    if ($logoUrl !== '' && pb_checkout_https_url($logoUrl) === '') throw new RuntimeException('Logo URL must be a valid HTTPS URL.');
    $settings['logo_url'] = $logoUrl;
    $homeUrl = trim((string)($post['home_url'] ?? ''));
    if ($homeUrl !== '' && pb_checkout_https_url($homeUrl) === '') throw new RuntimeException('Home URL must be a valid HTTPS URL.');
    $settings['home_url'] = $homeUrl;
    $settings['support_phone'] = u_substr(trim((string)($post['support_phone'] ?? '')), 0, 32);
    $settings['support_whatsapp'] = preg_replace('/\D+/', '', (string)($post['support_whatsapp'] ?? ''));
    $supportEmail = trim((string)($post['support_email'] ?? ''));
    if ($supportEmail !== '' && (!filter_var($supportEmail, FILTER_VALIDATE_EMAIL) || strlen($supportEmail) > 180)) throw new RuntimeException('Support email is invalid.');
    $settings['support_email'] = $supportEmail;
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
    $qrTestMethod = strtolower(trim((string)($post['qr_test_method'] ?? '')));
    $qrTestSender = u_lower(trim((string)($post['qr_test_sender_id'] ?? '')));
    $qrTestSample = trim((string)($post['qr_test_sms_sample'] ?? ''));
    $qrTestSignature = '';
    $qrTestedAt = 0;
    $qrMerchantName = u_substr(trim((string)($post['qr_merchant_name'] ?? '')), 0, 80);
    if ($qrEnabled) {
        if (!in_array($qrTestMethod, ['bkash', 'nagad', 'rocket'], true)) throw new RuntimeException('Before enabling Bangla QR, select the MFS provider used in the real incoming receipt SMS.');
        if ($qrTestSender === '' || !preg_match('/^[\p{L}0-9._-]{2,40}$/u', $qrTestSender)) throw new RuntimeException('Enter the exact SMS sender ID from the receiving SIM.');
        if (!in_array($qrTestSender, $settings['sms_sender_allowlist'][$qrTestMethod] ?? [], true)) throw new RuntimeException('The QR test sender ID must also be in the selected provider sender allowlist.');

        if ($qrTestSample !== '') {
            if (strlen($qrTestSample) < 20 || strlen($qrTestSample) > 1500) throw new RuntimeException('Paste one real incoming QR payment SMS sample (20–1500 characters) for parser testing.');
            $qrParsed = pb_gateway_parse_sms($qrTestSample);
            if (empty($qrParsed['ok']) || ($qrParsed['transaction_type'] ?? '') !== 'bangla_qr_payment' || ($qrParsed['direction'] ?? '') !== 'credit' || (float)($qrParsed['amount'] ?? 0) <= 0 || trim((string)($qrParsed['txn_id'] ?? '')) === '') {
                throw new RuntimeException('The SMS sample did not parse as a complete incoming Bangla QR payment. Keep QR disabled and verify the actual provider SMS format.');
            }
            $qrTestSignature = hash('sha256', $qrTestMethod . '|' . $qrTestSender . '|' . $qrImage . '|' . $qrMerchantName . '|' . pb_gateway_normalize_sms_digits($qrTestSample));
            $qrTestedAt = time();
        } else {
            // Preserve prior server-side evidence only when all QR identity inputs remain unchanged.
            $oldQr = is_array($existingSettings['bangla_qr'] ?? null) ? $existingSettings['bangla_qr'] : [];
            $sameEvidenceContext = strtolower((string)($oldQr['test_method'] ?? '')) === $qrTestMethod
                && u_lower(trim((string)($oldQr['test_sender_id'] ?? ''))) === $qrTestSender
                && pb_checkout_https_url((string)($oldQr['image_url'] ?? '')) === $qrImage
                && u_substr(trim((string)($oldQr['merchant_name'] ?? '')), 0, 80) === $qrMerchantName;
            $oldSignature = strtolower((string)($oldQr['test_signature'] ?? ''));
            $oldTestedAt = (int)($oldQr['tested_at'] ?? 0);
            if (!$sameEvidenceContext || preg_match('/^[a-f0-9]{64}$/', $oldSignature) !== 1 || $oldTestedAt <= 0) {
                throw new RuntimeException('Paste a real incoming QR payment SMS sample again. A previous test can only be reused when the provider, sender, QR image and merchant name are unchanged.');
            }
            $qrTestSignature = $oldSignature;
            $qrTestedAt = $oldTestedAt;
        }
    }
    $settings['bangla_qr'] = [
        'enabled' => $qrEnabled,
        'mode' => 'static',
        'image_url' => $qrImage,
        'merchant_name' => $qrMerchantName,
        'instructions' => u_substr(trim((string)($post['qr_instructions'] ?? '')), 0, 500),
        'test_method' => $qrEnabled ? $qrTestMethod : '',
        'test_sender_id' => $qrEnabled ? $qrTestSender : '',
        'test_signature' => $qrTestSignature,
        'tested_at' => $qrTestedAt,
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
                'holder_name' => u_substr(trim((string)($post[$method . '_' . $accountType . '_holder_name'] ?? '')), 0, 80),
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
    // Customer phone/email/WhatsApp are deliberately not collected. Merchant support details live on the page profile.
    $customerEmail = '';
    $customerMobile = '';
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
            'home_url' => (string)($settings['home_url'] ?? ''),
            'support_phone' => (string)($settings['support_phone'] ?? ''),
            'support_whatsapp' => (string)($settings['support_whatsapp'] ?? ''),
            'support_email' => (string)($settings['support_email'] ?? ''),
            'payment_note' => (string)$settings['payment_note'],
            'bangla_qr' => is_array($settings['bangla_qr'] ?? null) ? $settings['bangla_qr'] : [],
            
            'verify_sender_number' => false,
            'verify_recipient_sim' => false,
            'wait_seconds' => max(0, min(60, (int)($settings['wait_seconds'] ?? 10))),
            'poll_interval_ms' => max(500, min(3000, (int)($settings['poll_interval_ms'] ?? 500)))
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

function pb_checkout_page(string $token): void {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Content-Type: text/html; charset=utf-8');
    $session = [];
    try { $session = pb_checkout_get_session($token); } catch (Throwable $e) { $session = []; }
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
    $homeUrl = pb_checkout_https_url((string)($snapshot['home_url'] ?? ''));
    $supportPhone = trim((string)($snapshot['support_phone'] ?? ''));
    $supportPhoneHref = preg_replace('/[^0-9+]/', '', $supportPhone);
    $supportWhatsapp = preg_replace('/\D+/', '', (string)($snapshot['support_whatsapp'] ?? ''));
    $supportEmail = trim((string)($snapshot['support_email'] ?? ''));
    $options = is_array($record['available_options'] ?? null) ? $record['available_options'] : [];
    $status = strtolower((string)($record['status'] ?? 'open'));
    $amount = (float)($record['amount'] ?? 0);
    $orderId = (string)($record['order_id'] ?? $record['invoice_id'] ?? '');
    $returnLink = pb_checkout_return_link((string)($record['return_url'] ?? ''), $token, 'success', $orderId);
    $cancelLink = pb_checkout_return_link((string)($record['cancel_url'] ?? ''), $token, 'cancelled', $orderId);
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
        'bkash'=>['name'=>'bKash','sub'=>'মোবাইল ব্যাংকিং · Mobile financial service','logo'=>'bKash','class'=>'bkash'],
        'nagad'=>['name'=>'Nagad','sub'=>'ডিজিটাল ব্যাংকিং · Digital financial service','logo'=>'নগদ','class'=>'nagad'],
        'rocket'=>['name'=>'Rocket','sub'=>'ডাচ্-বাংলা ব্যাংকিং · DBBL Mobile Banking','logo'=>'ROCKET','class'=>'rocket'],
        'bangla_qr'=>['name'=>'Bangla QR','sub'=>'সমর্থিত অ্যাপে QR স্ক্যান করুন','logo'=>'QR','class'=>'qr']
    ];
    $initialNotice = $error;
    if ($initialNotice === '' && $status === 'paid') $initialNotice = 'Payment has been verified by the gateway.';
    elseif ($initialNotice === '' && $status === 'expired') $initialNotice = 'This payment link has expired.';
    elseif ($initialNotice === '' && $status === 'cancelled') $initialNotice = 'This payment was cancelled.';
    elseif ($initialNotice === '' && $status === 'verifying') $initialNotice = 'Verification is already running. We are checking the latest payment status.';
    $expiresAt = (int)($record['expires_at'] ?? 0);
    $description = trim((string)($record['description'] ?? ''));
    ?>
<!doctype html>
<html lang="bn">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f7f8fc"><title><?=h($brand)?> · নিরাপদ পেমেন্ট</title>
<style>
:root{color-scheme:light;--ink:#1e293b;--muted:#6d7f9a;--line:#e7edf6;--soft:#f5f8fc;--blue:#0057d0;--blue-soft:#eaf2ff;--green:#00a884;--red:#d64b5c;--shadow:0 16px 48px rgba(0,55,130,.10)}
*{box-sizing:border-box}html{min-height:100%;background:var(--soft)}body{margin:0;min-height:100vh;min-height:100dvh;background:linear-gradient(180deg,#f4f8ff 0,#f8fafd 55%,#f4f7fb 100%);color:var(--ink);font-family:Inter,"Noto Sans Bengali",system-ui,-apple-system,"Segoe UI",Arial,sans-serif;padding:18px 12px calc(104px + env(safe-area-inset-bottom,0px))}
button,input,select{font:inherit}button{touch-action:manipulation}a{color:inherit}#checkout-root{width:100%;max-width:650px;margin:0 auto;background:#fff;border:1px solid #eaf0f7;border-radius:17px;overflow:hidden;box-shadow:var(--shadow)}
.topbar{height:52px;display:flex;justify-content:space-between;align-items:center;padding:0 16px;background:#fff;border-bottom:1px solid #edf1f7}.home-link,.home-placeholder{width:34px;height:34px;display:grid;place-items:center;border:1px solid #e8eef7;border-radius:10px;color:#71839d;text-decoration:none;background:#fff}.home-link svg{width:17px;height:17px}.cancel-btn{width:34px;height:34px;border:1px solid #f0dfe3;border-radius:10px;background:#fff;color:#c74a5c;font-size:20px;line-height:1;cursor:pointer}.cancel-btn:disabled{opacity:.35;cursor:not-allowed}
.brand-area{display:flex;align-items:center;justify-content:center;gap:14px;padding:22px 18px 16px;text-align:center}.merchant-logo{width:74px;height:74px;border-radius:50%;object-fit:contain;border:1px solid #e6edf7;background:#fff;padding:5px;box-shadow:0 3px 12px #0057d00d}.merchant-mark{width:74px;height:74px;border-radius:50%;display:grid;place-items:center;background:linear-gradient(145deg,#0057d0,#4b83db);color:#fff;font-weight:900;font-size:20px;letter-spacing:-1px}.brand-copy{min-width:0}.merchant-title{font-weight:800;font-size:20px;color:#536984;overflow-wrap:anywhere}.secure-note{margin-top:5px;color:#8b9bb1;font-size:10px;font-weight:700;letter-spacing:.09em;text-transform:uppercase}
.top-tabs{display:flex;justify-content:center;align-items:center;gap:7px;padding:0 12px 18px}.top-tab{display:flex;align-items:center;gap:8px;border:1px solid transparent;background:#fff;color:#71829a;border-radius:11px;padding:9px 13px;font-size:12px;font-weight:750;cursor:pointer}.top-tab svg{width:18px;height:18px;stroke:currentColor;fill:none;stroke-width:1.6}.top-tab.active{background:#f1f6ff;color:var(--blue);border-color:#e3edff}
.method-bar{background:var(--blue);color:#fff;padding:11px 12px;text-align:center;font-size:14px;font-weight:800;letter-spacing:.01em}.content{padding:19px 19px 22px}.tab-content[hidden],.pay-dock[hidden],.terminal-view[hidden]{display:none!important}.amount-card{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:14px 16px;margin-bottom:17px;border-radius:13px;background:#f5f8fd;border:1px solid #eaf0f8}.amount-label{font-size:10px;font-weight:800;color:#8292a9;text-transform:uppercase;letter-spacing:.08em}.amount-value{font-size:25px;font-weight:900;color:var(--blue);white-space:nowrap}.notice{padding:11px 13px;margin:0 0 15px;border:1px solid #e4ebf5;border-radius:11px;background:#f8fbff;color:#56677f;font-size:12px;line-height:1.5}.notice.error{background:#fff6f6;border-color:#f3d9dc;color:#a73748}.notice.success{background:#f0fbf7;border-color:#d2f0e4;color:#087b5d}.notice[hidden]{display:none}
.section-title{display:flex;align-items:center;gap:9px;margin:18px 0 11px;font-size:13px;font-weight:850;color:#33445d}.step-number{width:23px;height:23px;border-radius:8px;background:#eaf2ff;color:var(--blue);display:grid;place-items:center;font-size:11px;font-weight:900}.method-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:11px}.method-card{position:relative;display:flex;align-items:center;gap:10px;min-width:0;min-height:76px;padding:12px;border:1px solid #e4eaf3;border-radius:12px;background:#fff;text-align:left;cursor:pointer;transition:.16s}.method-card:hover,.method-card.selected{border-color:#9bbbe9;box-shadow:0 0 0 3px #0057d00c;background:#f9fbff}.method-logo{width:46px;height:41px;display:grid;place-items:center;border-radius:10px;color:#fff;font-weight:900;font-size:13px;flex:0 0 auto}.method-logo.bkash{background:#e2136e}.method-logo.nagad{background:linear-gradient(140deg,#ed7925,#e84d2c);font-size:16px}.method-logo.rocket{background:#5c2b85;font-size:10px}.method-logo.qr{background:#263d60;font-size:18px}.method-text{min-width:0;display:flex;flex-direction:column;gap:3px}.method-text strong{font-size:13px;color:#33445d}.method-text small{font-size:10px;color:#8b9ab0;line-height:1.35}.method-check{margin-left:auto;width:19px;height:19px;display:grid;place-items:center;border:1px solid #dce4f0;border-radius:50%;font-size:11px;color:transparent;flex:0 0 auto}.method-card.selected .method-check{background:var(--blue);border-color:var(--blue);color:#fff}
.account-area{margin-top:17px}.account-area[hidden],.selected-panel[hidden]{display:none}.account-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.account-choice{border:1px solid #e3eaf4;background:#fff;border-radius:11px;padding:12px;text-align:left;cursor:pointer;min-width:0}.account-choice.selected{border-color:var(--blue);background:#f5f9ff;box-shadow:0 0 0 3px #0057d00d}.account-choice .type{display:block;font-size:10px;color:#8292a9;font-weight:800;letter-spacing:.08em;text-transform:uppercase}.account-choice strong{display:block;margin-top:5px;font-size:14px}.account-choice small{display:block;margin-top:4px;color:#8999ae;font-size:10px;overflow-wrap:anywhere}
.selected-panel{margin-top:16px;padding:15px;border:1px solid #e4ebf6;border-radius:13px;background:#fbfcff}.selected-heading{font-size:14px;font-weight:850;margin:0 0 6px}.instructions{font-size:12px;color:#687b95;line-height:1.6;margin:0 0 11px;white-space:pre-line}.account-holder,.amount-copy-row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 12px;margin:9px 0;border:1px solid #e6edf6;border-radius:10px;background:#f8fafd;font-size:12px;color:#61738c}.account-holder strong,.amount-copy-row strong{color:#263b58}.amount-copy-row{flex-wrap:wrap}.number-row{display:flex;align-items:center;gap:9px;margin:10px 0;padding:11px 12px;border:1px dashed #c8d7ec;border-radius:10px;background:#fff}.number-value{font-size:18px;font-weight:900;color:#243a5a;overflow-wrap:anywhere;flex:1}.copy-btn,.subtle-btn{border:0;border-radius:8px;background:#eaf2ff;color:var(--blue);font-size:11px;font-weight:800;padding:9px 11px;cursor:pointer}.copy-btn.copied{background:#e5f8f0;color:#07815e}.field-label{display:block;margin:12px 0 6px;font-size:11px;font-weight:800;color:#536984}.txn-input,.provider-select{width:100%;height:46px;border:1px solid #dfe7f1;border-radius:10px;background:#fff;padding:0 12px;font-size:15px;color:#26354b;outline:none}.txn-input:focus,.provider-select:focus{border-color:#7ca6df;box-shadow:0 0 0 3px #0057d012}.qr-wrap{display:flex;flex-direction:column;align-items:center;gap:9px;padding:13px;border:1px solid #e5ebf4;background:#fff;border-radius:11px}.qr-wrap[hidden]{display:none}.qr-image{max-width:220px;width:100%;aspect-ratio:1;object-fit:contain;cursor:zoom-in}.qr-actions{display:flex;gap:8px}.summary-merchant{font-weight:800;color:#435b7b;font-size:12px}.live-status{display:flex;gap:10px;align-items:flex-start;margin-top:13px;padding:11px;border-radius:10px;background:#f2f6fc;border:1px solid #e5edf7}.live-status.paid{background:#effaf5;border-color:#d4f0e3}.live-indicator{width:9px;height:9px;border-radius:50%;background:#d6a13f;flex:0 0 auto;margin-top:4px}.live-status.paid .live-indicator{background:var(--green)}.live-copy{display:flex;flex-direction:column;gap:3px}.live-copy strong{font-size:12px}.live-copy span{font-size:11px;line-height:1.45;color:#71819a}.footer{margin-top:17px;text-align:center;font-size:10px;color:#94a2b5;line-height:1.5}
.detail-card{border:1px solid #e6edf6;border-radius:13px;background:#fff;overflow:hidden}.detail-heading{padding:13px 15px;text-align:center;background:#eaf2ff;color:var(--blue);font-weight:850;font-size:13px}.detail-list{padding:5px 15px 12px}.detail-row{display:flex;justify-content:space-between;gap:14px;padding:11px 0;border-bottom:1px solid #edf1f6;font-size:12px}.detail-row:last-child{border-bottom:0}.detail-row span{color:#74869f}.detail-row strong{text-align:right;max-width:62%;overflow-wrap:anywhere;color:#354a67}.detail-row.total strong{color:var(--blue);font-size:15px}.detail-row.status strong{color:var(--blue)}.support-heading{font-weight:850;font-size:15px;margin:2px 0 13px;color:#263a57}.support-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.support-item{display:flex;align-items:center;gap:11px;padding:14px;border:1px solid #e7edf5;border-radius:12px;text-decoration:none;background:#fff;min-width:0}.support-icon{width:34px;height:34px;border-radius:9px;background:#eef4fc;color:#5276a8;display:grid;place-items:center;flex:0 0 auto;font-weight:900}.support-text{display:flex;flex-direction:column;gap:3px;min-width:0}.support-text small{color:#8998ad;font-size:10px}.support-text strong{font-size:11px;color:#334760;overflow-wrap:anywhere}.support-empty{padding:15px;border:1px dashed #dce5f0;border-radius:11px;color:#71839c;font-size:12px;line-height:1.6}.terminal-view{padding:25px 20px;text-align:center}.terminal-mark{width:56px;height:56px;border-radius:50%;display:grid;place-items:center;margin:0 auto 13px;background:#e9f8f1;color:#08966d;font-size:25px;font-weight:900}.terminal-mark.error{background:#fff0f1;color:#c44759}.terminal-title{font-size:19px;font-weight:900;margin:0 0 7px}.terminal-message{font-size:12px;color:#6f8097;line-height:1.6;margin:0 auto;max-width:440px}.terminal-actions{margin-top:17px;display:flex;justify-content:center;gap:9px;flex-wrap:wrap}.terminal-actions a,.terminal-actions button{border:1px solid #dce6f2;background:#fff;color:#48617f;padding:10px 15px;border-radius:9px;text-decoration:none;font-size:12px;font-weight:800;cursor:pointer}
.pay-dock{position:fixed;z-index:20;left:0;right:0;bottom:0;padding:10px 12px calc(10px + env(safe-area-inset-bottom,0px));background:rgba(255,255,255,.92);backdrop-filter:blur(13px);border-top:1px solid #e4ebf5}.pay-button{width:100%;max-width:626px;min-height:50px;display:block;margin:0 auto;border:0;border-radius:11px;background:var(--blue);color:#fff;font-weight:850;font-size:15px;box-shadow:0 7px 18px #0057d02b;cursor:pointer}.pay-button:disabled{background:#a7b9d2;box-shadow:none;cursor:not-allowed}.modal{position:fixed;inset:0;z-index:40;background:#12233b80;display:none;align-items:center;justify-content:center;padding:18px}.modal.show{display:flex}.modal-card{width:100%;max-width:390px;background:#fff;border-radius:17px;padding:23px;box-shadow:0 20px 60px #0c1d3740}.modal-card h2{margin:0 0 8px;font-size:19px}.modal-card p{margin:0;color:#71819a;font-size:12px;line-height:1.6}.modal-actions{display:flex;gap:9px;justify-content:flex-end;flex-wrap:wrap;margin-top:18px}.primary-modal,.secondary-modal{border:0;border-radius:9px;padding:11px 14px;font-weight:800;font-size:12px;cursor:pointer}.primary-modal{background:var(--blue);color:#fff}.secondary-modal{background:#edf2f8;color:#405675}.success-mark{width:48px;height:48px;border-radius:50%;display:grid;place-items:center;background:#e4f8ef;color:#07956c;font-size:25px;margin-bottom:13px}.qr-modal-card{max-width:480px;text-align:center}.qr-modal-card img{max-width:100%;max-height:65vh;object-fit:contain}
@media(min-width:700px){body{padding-top:34px;padding-bottom:34px}#checkout-root{border-radius:18px}.content{padding:22px 25px 24px}.pay-dock{position:static;background:transparent;backdrop-filter:none;border-top:1px solid #edf1f7;padding:14px 19px 18px}.pay-button{max-width:none}}
@media(max-width:430px){body{padding-left:0;padding-right:0;padding-top:0}#checkout-root{border-left:0;border-right:0;border-radius:0;min-height:100vh;box-shadow:none}.brand-area{padding-top:18px}.merchant-title{font-size:18px}.content{padding:16px 13px 20px}.method-grid{gap:8px}.method-card{padding:10px;gap:8px}.method-logo{width:40px;height:38px}.support-grid{grid-template-columns:1fr}.detail-row{font-size:11px}}
@media(prefers-reduced-motion:reduce){*{scroll-behavior:auto!important;transition:none!important;animation:none!important}}
</style>
</head>
<body>
<div id="checkout-root">
  <div class="topbar">
    <?php if ($homeUrl !== ''): ?><a class="home-link" href="<?=h($homeUrl)?>" aria-label="Merchant home" rel="noopener noreferrer"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m3 10 9-7 9 7"/><path d="M5 9.5V21h14V9.5M9 21v-7h6v7"/></svg></a><?php else: ?><span class="home-placeholder" aria-hidden="true"><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8"><path d="m3 10 9-7 9 7M5 9.5V21h14V9.5M9 21v-7h6v7"/></svg></span><?php endif; ?>
    <button type="button" class="cancel-btn" id="openCancel" aria-label="Cancel payment" <?=($status!=='open')?'disabled':''?>>×</button>
  </div>
  <div class="brand-area">
    <?php if ($logo !== ''): ?><img class="merchant-logo" src="<?=h($logo)?>" alt="<?=h($brand)?>" referrerpolicy="no-referrer"><?php else: ?><div class="merchant-mark">PAY</div><?php endif; ?>
    <div class="brand-copy"><div class="merchant-title"><?=h($brand)?></div><div class="secure-note">Secure payment · BDT</div></div>
  </div>
  <nav class="top-tabs" aria-label="Checkout information tabs">
    <button type="button" class="top-tab" data-tab="supportSection"><svg viewBox="0 0 24 24"><path d="M4 13v-2a8 8 0 0 1 16 0v2"/><path d="M4 13h2v6H5a2 2 0 0 1-2-2v-2a2 2 0 0 1 1-2Zm16 0h-2v6h1a2 2 0 0 0 2-2v-2a2 2 0 0 0-1-2ZM17 20h-5"/></svg><span>সহায়তা · Support</span></button>
    <button type="button" class="top-tab" data-tab="transactionsSection"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M12 11v6m0-10h.01"/></svg><span>বিস্তারিত · Details</span></button>
  </nav>
  <div class="method-bar">মোবাইল ব্যাংকিং · Mobile Banking</div>
  <section class="content tab-content" id="mobile_banking">
    <div class="amount-card"><div><div class="amount-label">মোট পরিশোধযোগ্য · Total payable · BDT</div><div class="secure-note">সঠিক পরিমাণ পাঠান · Pay the exact amount</div></div><div class="amount-value">৳<?=h(money($amount))?></div></div>
    <?php if ($initialNotice !== ''): ?><div class="notice <?=in_array($status,['expired','cancelled'],true)||$error!==''?'error':($status==='paid'?'success':'') ?>" id="pageNotice"><?=h($initialNotice)?></div><?php else: ?><div class="notice" id="pageNotice" hidden></div><?php endif; ?>
    <div class="section-title"><span class="step-number">1</span><span>পেমেন্ট মাধ্যম নির্বাচন করুন · Choose payment method</span></div>
    <div class="method-grid" id="methodGrid">
      <?php foreach ($availableMethods as $method=>$unused): $meta=$providerMeta[$method]; ?>
        <button type="button" class="method-card" data-method="<?=h($method)?>"><span class="method-logo <?=h($meta['class'])?>"><?=h($meta['logo'])?></span><span class="method-text"><strong><?=h($meta['name'])?></strong><small><?=h($meta['sub'])?></small></span><span class="method-check">✓</span></button>
      <?php endforeach; ?>
    </div>
    <?php if (!$availableMethods): ?><div class="notice error">কোনো পেমেন্ট মাধ্যম চালু নেই। মার্চেন্টের সঙ্গে যোগাযোগ করুন।</div><?php endif; ?>
    <div class="account-area" id="accountArea" hidden>
      <div class="section-title"><span class="step-number">2</span><span>টাকা গ্রহণের অ্যাকাউন্ট নির্বাচন করুন · Select receiving account</span></div>
      <div class="account-grid" id="accountGrid">
        <?php foreach ($options as $option): if (!is_array($option)) continue; $method=(string)($option['method']??''); $isQr=$method==='bangla_qr'; $number=(string)($option['number']??''); $last4=$number!==''?substr(preg_replace('/\D/','',$number),-4):''; ?>
          <button type="button" class="account-choice" data-method="<?=h($method)?>" data-account-id="<?=h((string)$option['id'])?>"><span class="type"><?=$isQr?'বাংলা QR · QR payment':(($option['account_type']??'')==='personal'?'পার্সোনাল · PERSONAL':'এজেন্ট · AGENT')?></span><strong><?=$isQr?'QR স্ক্যান করে পেমেন্ট করুন':'টাকা গ্রহণের অ্যাকাউন্ট'?></strong><small><?=$isQr?'স্ট্যাটিক মার্চেন্ট QR':($last4!==''?'শেষ ৪ ডিজিট •••• '.h($last4):'এই অ্যাকাউন্ট নির্বাচন করুন')?></small></button>
        <?php endforeach; ?>
      </div>
    </div>
    <section class="selected-panel" id="selectedPanel" hidden>
      <div class="section-title" style="margin:0 0 10px"><span class="step-number">3</span><span>পেমেন্ট সম্পন্ন করুন · Complete your payment</span></div>
      <h2 class="selected-heading" id="selectedTitle">Selected account</h2>
      <p class="instructions" id="paymentInstruction"><?=h((string)($snapshot['payment_note'] ?? 'এই পেজে দেখানো সঠিক পরিমাণ পাঠিয়ে TrxID লিখুন।'))?></p>
      <div class="account-holder" id="accountHolderRow" hidden><span>অ্যাকাউন্টের নাম · Account name</span><strong id="accountHolderName"></strong></div>
      <div class="number-row" id="recipientNumberRow" hidden><span class="number-value" id="recipientNumber"></span><button type="button" class="copy-btn" id="copyNumber">নম্বর কপি · Copy number</button></div>
      <div class="amount-copy-row"><span>পরিশোধযোগ্য · Payable: <strong>৳<?=h(money($amount))?></strong></span><button type="button" class="copy-btn" id="copyAmount">পরিমাণ কপি · Copy amount</button></div>
      <div class="qr-wrap" id="qrWrap" hidden><img id="qrImage" class="qr-image" alt="Merchant payment QR code" loading="eager"><div class="summary-merchant" id="qrMerchantName"></div><div class="qr-actions"><button type="button" class="subtle-btn" id="zoomQr">QR বড় করে দেখুন · Zoom QR</button><button type="button" class="subtle-btn" id="saveQr">ছবি সংরক্ষণ · Save image</button></div><label class="field-label" for="qrProvider" style="width:100%;text-align:left">কোন অ্যাপ দিয়ে পেমেন্ট করেছেন? · Which payment app?</label><select class="provider-select" id="qrProvider"><option value="">পেমেন্ট অ্যাপ নির্বাচন করুন</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="rocket">Rocket</option></select></div>
      <p class="instructions" id="amountInstruction">Pay exactly ৳<?=h(money($amount))?> to the selected account.</p>
      <label class="field-label" for="txnId">ট্রানজেকশন আইডি · Transaction ID (TrxID)</label><input class="txn-input" id="txnId" type="text" maxlength="100" placeholder="রসিদ থেকে TrxID লিখুন / Enter transaction ID" autocomplete="off" autocapitalize="characters" spellcheck="false">
      <div class="live-status" id="liveStatus" aria-live="polite"><span class="live-indicator"></span><div class="live-copy"><strong id="liveTitle">পেমেন্টের তথ্যের অপেক্ষায়</strong><span id="liveMessage">পেমেন্ট মাধ্যম ও অ্যাকাউন্ট নির্বাচন করে TrxID লিখুন।</span></div></div>
    </section>
    <div class="footer">সার্ভারে যাচাই সম্পন্ন হলে তবেই পেমেন্ট সফল হবে। · Secure server-side verification; never share your PIN or OTP.</div>
  </section>
  <section class="content tab-content" id="supportSection" hidden>
    <h2 class="support-heading">সহায়তা প্রয়োজন? · Need any help?</h2>
    <div class="support-grid">
      <?php if ($supportPhone !== ''): ?><a class="support-item" href="tel:<?=h($supportPhoneHref)?>"><span class="support-icon">☎</span><span class="support-text"><small>Call merchant support</small><strong><?=h($supportPhone)?></strong></span></a><?php endif; ?>
      <?php if ($supportWhatsapp !== ''): ?><a class="support-item" href="https://wa.me/<?=h($supportWhatsapp)?>" target="_blank" rel="noopener noreferrer"><span class="support-icon">W</span><span class="support-text"><small>WhatsApp support</small><strong><?=h($supportWhatsapp)?></strong></span></a><?php endif; ?>
      <?php if ($supportEmail !== ''): ?><a class="support-item" href="mailto:<?=h($supportEmail)?>"><span class="support-icon">@</span><span class="support-text"><small>Email merchant support</small><strong><?=h($supportEmail)?></strong></span></a><?php endif; ?>
      <?php if ($homeUrl !== ''): ?><a class="support-item" href="<?=h($homeUrl)?>" rel="noopener noreferrer"><span class="support-icon">⌂</span><span class="support-text"><small>Merchant website</small><strong><?=h((string)(parse_url($homeUrl,PHP_URL_HOST) ?: $brand))?></strong></span></a><?php endif; ?>
    </div>
    <?php if ($supportPhone==='' && $supportWhatsapp==='' && $supportEmail==='' && $homeUrl===''): ?><div class="support-empty">মার্চেন্ট এখনো সহায়তার তথ্য যোগ করেননি। পেমেন্টের রসিদ সংরক্ষণ করুন এবং পেজে PAID না দেখানো পর্যন্ত অপেক্ষা করুন।</div><?php endif; ?>
    <p class="footer">এই Checkout আপনার ফোন নম্বর, ইমেইল, WhatsApp বা ব্যাংকিং PIN/OTP চায় না।</p>
  </section>
  <section class="content tab-content" id="transactionsSection" hidden>
    <div class="detail-card"><div class="detail-heading">লেনদেনের বিবরণ · Transaction Details</div><div class="detail-list">
      <div class="detail-row"><span>পেমেন্ট গ্রহীতা · Invoice to</span><strong><?=h($brand)?></strong></div>
      <div class="detail-row"><span>অর্ডার / ইনভয়েস আইডি · Order / Invoice ID</span><strong><?=h($orderId!==''?$orderId:'—')?></strong></div>
      <?php if ($customerName!==''): ?><div class="detail-row"><span>গ্রাহক · Customer</span><strong><?=h($customerName)?></strong></div><?php endif; ?>
      <?php if ($externalUserId!==''): ?><div class="detail-row"><span>ইউজার আইডি · User ID</span><strong><?=h($externalUserId)?></strong></div><?php endif; ?>
      <div class="detail-row"><span>পরিমাণ · Amount</span><strong>৳<?=h(money($amount))?></strong></div>
      <div class="detail-row total"><span>মোট পরিশোধযোগ্য · Total payable</span><strong>৳<?=h(money($amount))?></strong></div>
      <div class="detail-row status"><span>পেমেন্ট অবস্থা · Payment status</span><strong id="detailStatus"><?=h(strtoupper($status))?></strong></div>
      <div class="detail-row"><span>মেয়াদ শেষ · Expires</span><strong id="expiryText" data-expires="<?=h((string)$expiresAt)?>"><?=$expiresAt>0?h(date('d M Y, H:i',(int)$expiresAt)):'—'?></strong></div>
      <div class="detail-row"><span>যাচাইকৃত TrxID · Verified TrxID</span><strong id="detailTxn"><?=h((string)($record['verified_txn_id'] ?? '—'))?></strong></div>
    </div></div>
    <p class="footer">এই পেজে PAID না দেখানো পর্যন্ত পেমেন্ট সম্পন্ন হয়েছে বলে ধরে নেবেন না।</p>
  </section>
  <section class="terminal-view" id="terminalState" <?=in_array($status,['paid','expired','cancelled'],true)?'':'hidden'?> aria-live="polite">
    <div class="terminal-mark <?=in_array($status,['expired','cancelled'],true)?'error':''?>" id="terminalMark"><?=$status==='paid'?'✓':'!'?></div>
    <h1 class="terminal-title" id="terminalTitle"><?=$status==='paid'?'Payment successful':($status==='expired'?'Payment link expired':'Payment cancelled')?></h1>
    <p class="terminal-message" id="terminalMessage"><?=$status==='paid'?'The gateway has confirmed this transaction.':($status==='expired'?'This payment link has expired. Please create a new payment from the merchant website or bot.':'This payment session was cancelled.')?></p>
    <div class="terminal-actions"><a id="terminalReturn" href="<?=h($returnLink)?>" <?=($status==='paid' && $returnLink!=='')?'':'hidden'?>>Continue to merchant</a><button type="button" id="terminalDetails">View payment details</button></div>
  </section>
  <div class="pay-dock" id="payDock" <?=($status==='open'||$status==='verifying')?'':'hidden'?>><button type="button" class="pay-button" id="verifyPayment" disabled>৳<?=h(money($amount))?> · পেমেন্ট যাচাই করুন</button></div>
</div>
<div class="modal" id="cancelModal"><div class="modal-card"><h2>Cancel this payment?</h2><p>The payment session will be cancelled only if the gateway has not already marked it as paid.</p><div class="modal-actions"><button class="secondary-modal" type="button" id="keepPayment">Continue payment</button><button class="primary-modal" type="button" id="confirmCancel" style="background:#c83e56">Cancel session</button></div></div></div>
<div class="modal" id="successModal" role="dialog" aria-modal="true" aria-labelledby="successTitle"><div class="modal-card"><div class="success-mark">✓</div><h2 id="successTitle">Payment successful</h2><p id="successMessage">The gateway has confirmed your payment.</p><div class="modal-actions"><button class="primary-modal" type="button" id="continueMerchant" <?= $returnLink===''?'hidden':'' ?>>Continue to merchant</button><button class="secondary-modal" type="button" id="closeSuccess" <?= $returnLink!==''?'hidden':'' ?>>Done</button></div></div></div>
<div class="modal" id="qrModal" role="dialog" aria-modal="true" aria-label="Zoomed payment QR"><div class="modal-card qr-modal-card"><img id="qrZoomImage" alt="Zoomed merchant payment QR"><div class="modal-actions"><button type="button" class="secondary-modal" id="closeQr">Close</button><button type="button" class="primary-modal" id="saveQrLarge">Save QR image</button></div></div></div>
<script>
(function(){
'use strict';
var sessionId=<?=json_encode($token,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
var pollIntervalMs=<?=max(500,min(3000,(int)($snapshot['poll_interval_ms']??500)))?>;
var verifyWaitSeconds=<?=max(0,min(60,(int)($snapshot['wait_seconds']??10)))?>;
var options=<?=$optionsJson?>;
var initialStatus=<?=json_encode($status,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
var returnLinkUrl=<?=json_encode($returnLink,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
var cancelLink=<?=json_encode($cancelLink,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
var methodGrid=document.getElementById('methodGrid'),accountArea=document.getElementById('accountArea'),selectedPanel=document.getElementById('selectedPanel');
var accountButtons=[].slice.call(document.querySelectorAll('.account-choice'));
var verifyButton=document.getElementById('verifyPayment'),notice=document.getElementById('pageNotice');
var selectedMethod='',selected=null,pollTimer=null,pollCount=0,polling=false,statusOnlyRetry=false,verifyRequestInFlight=false,paidShown=false,expiresAt=Number((document.getElementById('expiryText')||{}).dataset&&document.getElementById('expiryText').dataset.expires||0);
var optionMap={};options.forEach(function(o){optionMap[o.id]=o;});
var paymentResourceUrl=window.location.pathname+window.location.search;
var checkoutActionHeader='X-PB-Checkout-Action';
function showNotice(message,kind){notice.hidden=false;notice.className='notice'+(kind?' '+kind:'');notice.textContent=message;}
function setLive(title,message,kind){var el=document.getElementById('liveStatus');el.className='live-status'+(kind?' '+kind:'');document.getElementById('liveTitle').textContent=title;document.getElementById('liveMessage').textContent=message;}
var tabButtons=[].slice.call(document.querySelectorAll('.top-tab'));
function showTab(tabId){document.querySelectorAll('.tab-content').forEach(function(node){node.hidden=node.id!==tabId;});tabButtons.forEach(function(btn){btn.classList.toggle('active',btn.getAttribute('data-tab')===tabId);});}
tabButtons.forEach(function(btn){btn.addEventListener('click',function(){showTab(btn.getAttribute('data-tab'));});});
function showTerminal(status){var terminal=document.getElementById('terminalState');var paymentNav=document.querySelector('.method-bar');var paymentTab=document.querySelector('[data-tab="mobile_banking"]');var payDock=document.getElementById('payDock');var title=document.getElementById('terminalTitle');var message=document.getElementById('terminalMessage');var mark=document.getElementById('terminalMark');var returnButton=document.getElementById('terminalReturn');if(!terminal)return;terminal.hidden=false;if(paymentNav)paymentNav.hidden=true;if(payDock)payDock.hidden=true;if(paymentTab)paymentTab.hidden=true;mark.className='terminal-mark'+(status==='paid'?'':' error');mark.textContent=status==='paid'?'✓':'!';title.textContent=status==='paid'?'Payment successful':(status==='expired'?'Payment link expired':'Payment cancelled');message.textContent=status==='paid'?'The gateway has confirmed this transaction.':(status==='expired'?'This payment link has expired. Please create a new payment from the merchant website or bot.':'This payment session was cancelled.');if(returnButton){returnButton.hidden=!(status==='paid'&&!!returnLinkUrl);}}
function showPaymentTab(){showTab('mobile_banking');}
var terminalDetails=document.getElementById('terminalDetails');if(terminalDetails)terminalDetails.addEventListener('click',function(){showTab('transactionsSection');document.getElementById('terminalState').hidden=true;});
function setSummaryStatus(value){var el=document.getElementById('summaryStatus');if(el){el.textContent=String(value||'UNKNOWN').toUpperCase();el.className='summary-status'+(value==='paid'?' paid':'');}var detail=document.getElementById('detailStatus');if(detail)detail.textContent=String(value||'UNKNOWN').toUpperCase();}
function copyValue(value,button){var finish=function(){if(button){var old=button.textContent;button.textContent='Copied ✓';button.classList.add('copied');setTimeout(function(){button.textContent=old;button.classList.remove('copied');},1500);}showNotice('Copied to clipboard.','success');};
 if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(value).then(finish).catch(function(){fallback();});}else fallback();
 function fallback(){var input=document.createElement('textarea');input.value=value;input.setAttribute('readonly','');input.style.position='fixed';input.style.opacity='0';document.body.appendChild(input);input.select();var ok=false;try{ok=document.execCommand('copy');}catch(e){}document.body.removeChild(input);if(ok)finish();else showNotice('Copy was blocked. Select and copy the number manually.','error');}}
function updateVerifyButtonState(){if(!verifyButton||paidShown||verifyRequestInFlight)return;if(statusOnlyRetry){verifyButton.disabled=false;verifyButton.textContent='স্ট্যাটাস দেখুন · Check Status';return;}var txn=(document.getElementById('txnId').value||'').trim();var validTxn=/^[A-Z0-9_-]{4,100}$/i.test(txn);var qrReady=!selected||selected.method!=='bangla_qr'||!!document.getElementById('qrProvider').value;verifyButton.disabled=initialStatus!=='open'||!selected||!validTxn||!qrReady;verifyButton.textContent='৳<?=h(money($amount))?> · পেমেন্ট যাচাই করুন';}
function selectMethod(method){if(verifyRequestInFlight||paidShown)return;selectedMethod=method;selected=null;statusOnlyRetry=false;selectedPanel.hidden=true;accountArea.hidden=false;document.getElementById('txnId').value='';document.getElementById('qrProvider').value='';verifyButton.disabled=true;verifyButton.textContent='৳<?=h(money($amount))?> · পেমেন্ট যাচাই করুন';accountButtons.forEach(function(btn){var visible=btn.getAttribute('data-method')===method;btn.hidden=!visible;btn.classList.remove('selected');});methodGrid.querySelectorAll('.method-card').forEach(function(btn){btn.classList.toggle('selected',btn.getAttribute('data-method')===method);});var first=accountButtons.find(function(btn){return btn.getAttribute('data-method')===method;});if(first){setLive('গ্রহণের অ্যাকাউন্ট নির্বাচন করুন','Personal বা Agent account নির্বাচন করুন। নির্বাচিত নম্বর নিচে দেখানো হবে।','');}else{accountArea.hidden=true;setLive('সক্রিয় অ্যাকাউন্ট নেই','এই পেমেন্ট মাধ্যমে কোনো গ্রহণের অ্যাকাউন্ট সেট করা নেই। অন্য মাধ্যম নির্বাচন করুন।','error');}}
function selectAccount(accountId,button){if(verifyRequestInFlight||paidShown)return;var previousId=selected?selected.id:'';selected=optionMap[accountId]||null;if(!selected)return;if(previousId!==selected.id){document.getElementById('txnId').value='';statusOnlyRetry=false;}accountButtons.forEach(function(btn){btn.classList.toggle('selected',btn===button);});selectedPanel.hidden=false;
 var isQr=selected.method==='bangla_qr';
 document.getElementById('selectedTitle').textContent=selected.method_name+' · '+(isQr?'Bangla QR':String(selected.account_type||'').toUpperCase());
 var holderRow=document.getElementById('accountHolderRow');holderRow.hidden=isQr||!selected.holder_name;document.getElementById('accountHolderName').textContent=selected.holder_name||'';
 document.getElementById('paymentInstruction').textContent=selected.instructions||<?=json_encode((string)($snapshot['payment_note']??'Send the exact amount shown above.'),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>;
 var numberRow=document.getElementById('recipientNumberRow'),qrWrap=document.getElementById('qrWrap');numberRow.hidden=isQr;qrWrap.hidden=!isQr;
 if(isQr){var img=document.getElementById('qrImage');img.src=selected.qr_image_url;img.dataset.qrUrl=selected.qr_image_url;document.getElementById('qrMerchantName').textContent=selected.qr_merchant_name||'Confirm the merchant name in your payment app';document.getElementById('amountInstruction').textContent='Enter exactly ৳<?=h(money($amount))?> after scanning this merchant QR.';document.getElementById('qrProvider').value='';}
 else{document.getElementById('recipientNumber').textContent=selected.number||'';document.getElementById('amountInstruction').textContent='Send exactly ৳<?=h(money($amount))?> to this '+String(selected.account_type||'').toUpperCase()+' account.';}
 updateVerifyButtonState();
 document.getElementById('txnId').focus({preventScroll:true});setLive('পেমেন্ট অ্যাকাউন্ট নির্বাচন হয়েছে','সঠিক পরিমাণ পাঠিয়ে রসিদ থেকে TrxID লিখুন।','');
}
if(methodGrid){methodGrid.addEventListener('click',function(event){var button=event.target.closest('[data-method]');if(button)selectMethod(button.getAttribute('data-method'));});}
accountButtons.forEach(function(button){button.addEventListener('click',function(){selectAccount(button.getAttribute('data-account-id'),button);});});
document.getElementById('txnId').addEventListener('input',updateVerifyButtonState);document.getElementById('qrProvider').addEventListener('change',updateVerifyButtonState);
var copyButton=document.getElementById('copyNumber');if(copyButton)copyButton.addEventListener('click',function(){if(selected&&!selected.qr_image_url)copyValue(String(selected.number||''),copyButton);});
var copyAmountButton=document.getElementById('copyAmount');if(copyAmountButton)copyAmountButton.addEventListener('click',function(){copyValue('<?=h(number_format($amount,2,'.',''))?>',copyAmountButton);});
function statusRequest(){var headers={'Accept':'application/json'};headers[checkoutActionHeader]='status';return fetch(paymentResourceUrl,{method:'GET',cache:'no-store',headers:headers}).then(function(response){return response.json().then(function(data){return {http:response.status,data:data||{}};});});}
function stopPolling(){polling=false;if(pollTimer){clearTimeout(pollTimer);pollTimer=null;}}
function restoreVerifyButton(){if(paidShown)return;updateVerifyButtonState();if(!statusOnlyRetry)verifyButton.textContent='৳<?=h(money($amount))?> · আবার যাচাই করুন';}
function pauseStatusPolling(){stopPolling();if(paidShown)return;if(verifyRequestInFlight){setLive('যাচাই অনুরোধ চলছে','সার্ভারের যাচাই অনুরোধটি শেষ হলে ফলাফল দেখানো হবে।','checking');return;}statusOnlyRetry=true;verifyButton.disabled=false;verifyButton.textContent='স্ট্যাটাস দেখুন · Check Status';setLive('এখনো নিশ্চিত হয়নি','পেমেন্টের চূড়ান্ত অবস্থা পাওয়া যায়নি। আবার চাপলে শুধু সার্ভারের status দেখা হবে; নতুন payment request যাবে না।','checking');}
function confirmPaidAndReturn(){if(!returnLinkUrl)return;statusRequest().then(function(result){if(result.http===200&&result.data.status==='paid'){window.location.assign(returnLinkUrl);}else{setLive('Payment confirmed','Merchant return is paused until the server status is confirmed as PAID.','paid');}}).catch(function(){setLive('Payment confirmed','Could not re-check server status yet. Use Continue to merchant to retry; the page will not redirect until PAID is confirmed.','paid');});}
function showPaid(data){if(paidShown)return;paidShown=true;statusOnlyRetry=false;stopPolling();verifyButton.disabled=true;setSummaryStatus('paid');var detailTxn=document.getElementById('detailTxn');if(detailTxn&&data&&data.txn_id)detailTxn.textContent=data.txn_id;showTerminal('paid');var msg='Order '+(data&&data.order_id?data.order_id:'')+' has been confirmed.';if(data&&data.txn_id)msg+=' Transaction ID: '+data.txn_id+'.';document.getElementById('successMessage').textContent=msg;document.getElementById('successModal').classList.add('show');if(returnLinkUrl){setTimeout(confirmPaidAndReturn,2400);}}
function handleStatus(data){if(!data||!data.status)return false;setSummaryStatus(data.status);if(data.status==='paid'){showPaid(data);return true;}if(data.status==='expired'||data.status==='cancelled'){stopPolling();statusOnlyRetry=false;verifyButton.disabled=true;showTerminal(data.status);return true;}if(data.status==='verifying'||data.status==='processing'){setLive('Verifying transaction','Matching the TxnID, provider, amount and incoming SMS record.','checking');return false;}return false;}
function startPolling(maxSeconds){stopPolling();polling=true;pollCount=0;var max=Math.max(1,Math.ceil((maxSeconds||60)/Math.max(500,pollIntervalMs)));var tick=function(){if(!polling)return;pollCount++;statusRequest().then(function(result){if(result.http===200){var done=handleStatus(result.data);if(done)stopPolling();}else if(result.http===429){setLive('স্ট্যাটাস দেখা হচ্ছে','সার্ভার সাময়িকভাবে অনুরোধ সীমিত করেছে; আবার চেষ্টা হবে।','checking');}else if(result.http>=500){setLive('সংযোগে সমস্যা','সার্ভার সাময়িকভাবে পাওয়া যাচ্ছে না; আবার চেষ্টা হবে।','checking');}}).catch(function(){setLive('পুনরায় সংযোগ হচ্ছে','সার্ভারের উত্তর অপেক্ষা করা হচ্ছে।','checking');}).finally(function(){if(!polling)return;if(pollCount>=max){pauseStatusPolling();return;}pollTimer=setTimeout(tick,Math.max(500,pollIntervalMs));});};tick();}

function saveQr(url){if(!url)return;var filename='payment-qr-'+String(<?=json_encode($orderId,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT)?>||'checkout').replace(/[^a-z0-9_-]/gi,'-')+'.png';fetch(url,{mode:'cors',credentials:'omit',cache:'no-store'}).then(function(response){if(!response.ok)throw new Error('QR download failed');return response.blob();}).then(function(blob){var objectUrl=URL.createObjectURL(blob);var a=document.createElement('a');a.href=objectUrl;a.download=filename;document.body.appendChild(a);a.click();a.remove();setTimeout(function(){URL.revokeObjectURL(objectUrl);},1500);showNotice('QR image saved.','success');}).catch(function(){window.open(url,'_blank','noopener');showNotice('The QR host blocked direct download. The image was opened in a new tab; use your browser Save image option.','error');});}
var qrImage=document.getElementById('qrImage'),qrModal=document.getElementById('qrModal');
function openQr(){if(!qrImage.src)return;document.getElementById('qrZoomImage').src=qrImage.src;qrModal.classList.add('show');}
document.getElementById('zoomQr').addEventListener('click',openQr);qrImage.addEventListener('click',openQr);document.getElementById('closeQr').addEventListener('click',function(){qrModal.classList.remove('show');});
document.getElementById('saveQr').addEventListener('click',function(){saveQr(qrImage.dataset.qrUrl||qrImage.src);});document.getElementById('saveQrLarge').addEventListener('click',function(){saveQr(qrImage.dataset.qrUrl||qrImage.src);});
document.getElementById('openCancel').addEventListener('click',function(){document.getElementById('cancelModal').classList.add('show');});document.getElementById('keepPayment').addEventListener('click',function(){document.getElementById('cancelModal').classList.remove('show');});
document.getElementById('confirmCancel').addEventListener('click',function(){var b=this;b.disabled=true;fetch(paymentResourceUrl,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-PB-Checkout-Action':'cancel'},body:JSON.stringify({})}).then(function(r){return r.json().then(function(d){return {http:r.status,data:d||{}};});}).then(function(r){document.getElementById('cancelModal').classList.remove('show');if(r.data.ok){setSummaryStatus('cancelled');verifyButton.disabled=true;showTerminal('cancelled');if(cancelLink)window.location.assign(cancelLink);}else{showNotice(r.data.message||'Could not cancel this payment.','error');} }).catch(function(){showNotice('Network error while cancelling this payment.','error');}).finally(function(){b.disabled=false;});});
verifyButton.addEventListener('click',function(){
 if(paidShown||verifyRequestInFlight)return;
 if(statusOnlyRetry){statusOnlyRetry=false;verifyButton.disabled=true;verifyButton.textContent='স্ট্যাটাস দেখা হচ্ছে…';setLive('পেমেন্টের অবস্থা দেখা হচ্ছে','আগের একই session-এর server status পরীক্ষা হচ্ছে। নতুন payment request তৈরি হবে না।','checking');startPolling(90);return;}
 if(!selected){showNotice('প্রথমে একটি পেমেন্ট অ্যাকাউন্ট নির্বাচন করুন।','error');showPaymentTab();return;}
 var txn=(document.getElementById('txnId').value||'').trim().toUpperCase();
 if(!/^[A-Z0-9_-]{4,100}$/.test(txn)){showNotice('রসিদে থাকা সঠিক TrxID লিখুন (৪–১০০ অক্ষর)।','error');document.getElementById('txnId').focus();return;}
 var payload={account_id:selected.id,txn_id:txn};
 if(selected.method==='bangla_qr'){var provider=document.getElementById('qrProvider').value;if(!provider){showNotice('QR payment-এর provider নির্বাচন করুন।','error');return;}payload.qr_provider=provider;}
 verifyRequestInFlight=true;statusOnlyRetry=false;verifyButton.disabled=true;verifyButton.textContent='যাচাই হচ্ছে…';setLive('লেনদেন যাচাই হচ্ছে','নিরাপদভাবে সার্ভারে TrxID পাঠানো হচ্ছে।','checking');
 var pollSeconds=Math.min(120,Math.max(45,verifyWaitSeconds+45));startPolling(pollSeconds);
 fetch(paymentResourceUrl,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-PB-Checkout-Action':'verify'},body:JSON.stringify(payload)})
 .then(function(response){return response.json().then(function(data){return {http:response.status,data:data||{}};});})
 .then(function(result){
   verifyRequestInFlight=false;if(paidShown)return;var data=result.data||{};
   if(data.status===true&&data.result==='success'){
     statusOnlyRetry=true;setLive('লেনদেন মিলে গেছে','সার্ভারের final PAID status নিশ্চিত করা হচ্ছে।','checking');startPolling(90);return;
   }
   if(['paid','expired','cancelled'].indexOf(String(data.result||''))>=0){handleStatus({status:data.result,txn_id:data.txn_id,order_id:data.order_id});return;}
   if(['processing','verifying'].indexOf(String(data.result||''))>=0){statusOnlyRetry=true;setLive('যাচাই চলছে','লেনদেনের তথ্য পাওয়া গেছে। চূড়ান্ত status-এর জন্য অপেক্ষা করুন।','checking');startPolling(90);return;}
   // A final validation error must restore a NEW verification attempt; never leave status-only mode latched.
   statusOnlyRetry=false;stopPolling();restoreVerifyButton();
   var msg=data.message||'এই TrxID এখনো যাচাই করা যায়নি।';
   if(data.result==='not_found')msg='লেনদেন পাওয়া যায়নি। TrxID ঠিক আছে কি না দেখুন এবং SMS sync হওয়ার জন্য অপেক্ষা করুন।';
   if(data.result==='duplicate')msg='এই TrxID অন্য একটি সফল payment-এ ব্যবহার হয়েছে।';
   if(data.result==='mismatch')msg='Amount, provider বা account মিলছে না। পেমেন্টের রসিদ আবার যাচাই করুন।';
   showNotice(msg,'error');setLive('যাচাই সম্পন্ন হয়নি',msg,'error');
 })
 .catch(function(){verifyRequestInFlight=false;statusOnlyRetry=false;stopPolling();restoreVerifyButton();showNotice('নেটওয়ার্ক বা সার্ভার সমস্যা। সংযোগ পরীক্ষা করে আবার চেষ্টা করুন।','error');setLive('যাচাই বিঘ্নিত','সার্ভারের বৈধ উত্তর পাওয়া যায়নি। এই পেজ payment-কে PAID দেখায়নি।','error');});
});
document.getElementById('continueMerchant').addEventListener('click',confirmPaidAndReturn);document.getElementById('closeSuccess').addEventListener('click',function(){document.getElementById('successModal').classList.remove('show');});
if(expiresAt>0){var expiryNode=document.getElementById('expiryText');function updateExpiry(){var left=expiresAt-Math.floor(Date.now()/1000);if(left<=0){expiryNode.textContent='Expired';if(initialStatus==='open'){setSummaryStatus('expired');verifyButton.disabled=true;}return;}var m=Math.floor(left/60),s=left%60;expiryNode.textContent=m+'m '+String(s).padStart(2,'0')+'s left';}updateExpiry();setInterval(updateExpiry,1000);}
if(initialStatus==='paid'){verifyButton.disabled=true;showTerminal('paid');setLive('Checking paid status','Confirming the saved paid status before merchant return.','checking');statusRequest().then(function(r){if(r.http===200&&r.data.status==='paid')showPaid(r.data);else{setLive('Payment status needs confirmation','The gateway did not confirm PAID yet. No merchant redirect was made. Rechecking the server status.','error');startPolling(90);}}).catch(function(){setLive('Payment status needs confirmation','Could not confirm the paid state from the server. No merchant redirect was made. Rechecking the server status.','error');startPolling(90);});}
else if(initialStatus==='verifying'){showPaymentTab();setLive('Verification in progress','We are checking the current server-side verification status.','checking');startPolling(90);}
else if(initialStatus==='expired'||initialStatus==='cancelled'){verifyButton.disabled=true;showTerminal(initialStatus);}
else {showPaymentTab();}
})();
</script>
</body></html>
<?php
    exit;
}
