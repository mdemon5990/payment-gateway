<?php
declare(strict_types=1);
define('PB_BOOTSTRAPPED', true);

function pb_checkout_normalize_bd_mfs_number(string $value): string {
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if (str_starts_with($digits, '880') && strlen($digits) === 13) $digits = '0' . substr($digits, 3);
    return preg_match('/^01[3-9][0-9]{8}$/', $digits) ? $digits : '';
}
function pb_checkout_https_url(string $url): string {
    $parts = parse_url($url);
    return is_array($parts) && strtolower((string)($parts['scheme'] ?? '')) === 'https' && !empty($parts['host']) ? $url : '';
}
function pb_checkout_clean_options(array $settings): array {
    if (empty($settings['enabled'])) return [];
    return !empty($settings['methods']) ? [['id'=>'bkash-personal','method'=>'bkash']] : [];
}
require_once __DIR__ . '/geteway.php';

$assertions = 0;
$assert = static function (bool $ok, string $label) use (&$assertions): void {
    $assertions++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$profile = [
    'id'=>'test-shop-0001', 'name'=>'Test Shop', 'slug'=>'test-shop',
    'enabled'=>true, 'allowed_domains'=>['merchant.example'],
    'settings'=>['enabled'=>true,'methods'=>['bkash'=>['enabled'=>true]]]
];
$key = ['hash'=>str_repeat('a',64),'record'=>['webhook_secret_cipher'=>'encrypted-secret']];
$payload = [
    'order_id'=>'ORDER-TEST-001','user_id'=>'USER-TEST-001','amount'=>'125.00','currency'=>'BDT',
    'full_name'=>'Test Customer','mobile_number'=>'+8801712345678','email_address'=>'ignored@example.com',
    'return_url'=>'https://merchant.example/return','cancel_url'=>'https://merchant.example/cancel',
    'webhook_url'=>'https://merchant.example/webhook','metadata'=>['environment'=>'dry-run']
];
$result = geteway_validate_test_request($payload, $key, $profile);
$assert($result['ok'] === true, 'valid sample request passes dry-run validation');
$missingUser = $payload; unset($missingUser['user_id']);
$missingUserResult = geteway_validate_test_request($missingUser, $key, $profile);
$assert($missingUserResult['ok'] === false && in_array('user_id', $missingUserResult['failed_checks'], true), 'merchant must explicitly send the authenticated website user ID');
$assert($result['would_create_payment'] === false && $result['payment_session_writes'] === 0, 'dry-run creates no payment session or payment-index writes');
$assert(($result['checks']['customer_contact_fields_discarded'] ?? false) === true, 'customer phone and email fields are discarded');
$normalizedPayload = geteway_normalize_create_body($payload);
$assert(($normalizedPayload['customer_mobile'] ?? 'x') === '' && ($normalizedPayload['customer_email'] ?? 'x') === '', 'submitted contact values are discarded before checkout');
$assert(($result['checks']['domain_return_url'] ?? false) === true, 'return URL host matches assigned page domain');
$assert(($result['checks']['domain_webhook_url'] ?? false) === true, 'webhook URL host matches assigned page domain');

$badAmount = $payload; $badAmount['amount'] = '0';
$r = geteway_validate_test_request($badAmount, $key, $profile);
$assert($r['ok'] === false && in_array('amount', $r['failed_checks'], true), 'zero amount is rejected');
$badUrl = $payload; $badUrl['return_url'] = 'http://merchant.example/return';
$r = geteway_validate_test_request($badUrl, $key, $profile);
$assert($r['ok'] === false && in_array('return_url', $r['failed_checks'], true), 'non-HTTPS return URL is rejected');
$badDomain = $payload; $badDomain['return_url'] = 'https://evil.example/return';
$r = geteway_validate_test_request($badDomain, $key, $profile);
$assert($r['ok'] === false && in_array('domain_return_url', $r['failed_checks'], true), 'return URL outside assigned domain is rejected');
$badMobile = $payload; $badMobile['mobile_number'] = 'SIM 1';
$r = geteway_validate_test_request($badMobile, $key, $profile);
$assert($r['ok'] === true, 'legacy customer mobile field is ignored rather than collected or validated');
$noWebhookSecret = ['hash'=>str_repeat('b',64),'record'=>[]];
$r = geteway_validate_test_request($payload, $noWebhookSecret, $profile);
$assert($r['ok'] === false && in_array('webhook_url', $r['failed_checks'], true), 'webhook URL requires a configured webhook secret');
$disabledProfile = $profile; $disabledProfile['settings']['enabled'] = false;
$r = geteway_validate_test_request($payload, $key, $disabledProfile);
$assert($r['ok'] === false && in_array('hosted_checkout_enabled', $r['failed_checks'], true), 'disabled checkout page fails dry-run');
$noMethod = $profile; $noMethod['settings']['methods'] = [];
$r = geteway_validate_test_request($payload, $key, $noMethod);
$assert($r['ok'] === false && in_array('payment_method_available', $r['failed_checks'], true), 'page with no enabled payment account fails dry-run');

echo 'PASS: ' . $assertions . ' safe Geteway dry-run validation assertions.' . PHP_EOL;
