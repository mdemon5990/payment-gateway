<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$backend = __DIR__;
$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    $checks++;
    if (!$condition) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$index = (string)file_get_contents($backend . '/index.php');
$geteway = (string)file_get_contents($backend . '/geteway.php');
$checkout = (string)file_get_contents($backend . '/checkout.php');
$webhooks = (string)file_get_contents($backend . '/merchant_webhooks.php');
$htaccess = (string)file_get_contents($backend . '/htaccess.conf');
$docker = (string)file_get_contents($backend . '/Dockerfile');
$rules = json_decode((string)file_get_contents($backend . '/Firebase_LOCKED_RULES.json'), true);
$postman = json_decode((string)file_get_contents($backend . '/Geteway_Postman_Collection.json'), true);

foreach ([
    'api/geteway/create-payment', 'api/geteway/verify-payment', 'api/geteway/status',
    'api/geteway/transaction-status', 'api/geteway/v2/transaction-status',
    'api/geteway/cancel-payment', 'api/geteway/refund-payment', 'api/geteway/checkout/redirect'
] as $route) $assert(strpos($geteway, $route) !== false, 'route ' . $route . ' is registered');
$assert(strpos($checkout, 'checkout_profiles/') !== false, 'checkout reads Firebase page profiles');
$assert(strpos($checkout, 'checkout_profile_slug') !== false, 'sessions snapshot checkout slug');
$assert(strpos($checkout, 'page_snapshot') !== false, 'sessions snapshot page branding and options');
$assert(strpos($index, 'checkout_profiles') !== false, 'Admin handles Firebase checkout profile data');
$assert(strpos($index, 'allowed_domains') !== false, 'Admin domain allowlist exists');
$assert(strpos($index, 'PBM') !== false, 'Admin creates PBM merchant keys');
$assert(strpos($index, 'Checkout API · Integration guide &amp; examples') !== false, 'Checkout Pages shows a built-in API integration guide');
$assert(strpos($index, 'PAYMENT_GATEWAY_PBM_KEY') !== false, 'Checkout API guide uses a server-side environment key');
$assert(strpos($index, 'X-API-Key') !== false, 'Checkout API guide documents merchant authentication');
$assert(strpos($index, "\$needVerifyKeys = in_array(\$tab, ['overview','api','monitor','pages'], true);") !== false, 'Monitor tab loads its verification-key statistics');
$assert(strpos($index, "fb_query('checkout_webhooks'") !== false, 'Payments page batches webhook history rather than loading one Firebase request per session');
$assert(strpos($index, 'Optional. If not a valid Bangladesh mobile number') !== false, 'Optional invalid collector SIM input does not block Hosted Checkout configuration');
$assert(strpos($webhooks, 'X-PB-Signature') !== false, 'merchant webhook is HMAC signed');
$assert(strpos($webhooks, 'checkout_webhooks') !== false, 'webhook has Firebase outbox');
$assert(strpos($htaccess, 'checkout/([a-z0-9]') !== false, 'page-specific checkout rewrite exists');
$assert(strpos($docker, 'COPY geteway.php') !== false, 'Docker copies first-party Geteway API');
$assert(strpos($docker, 'deshipay') === false, 'Docker does not include third-party relay');
$assert(strpos($geteway, 'payment.themedokan.com') === false, 'Geteway module has no external payment provider');
$assert(strpos($geteway, 'api/deshipay') === false, 'old provider API namespace removed');
$assert(is_array($rules) && (($rules['rules']['.read'] ?? null) === false) && (($rules['rules']['.write'] ?? null) === false), 'Firebase client rules remain locked');
$assert(file_exists($backend . '/INTEGRATION_GUIDE_BN.md'), 'integration guide exists');
$assert(is_array($postman) && ($postman['info']['schema'] ?? '') === 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json', 'Postman collection is valid');
$guide = (string)file_get_contents($backend . '/API_GUIDE_BN.md');
foreach (['Developer Tools / Postman','Checkout Pages','WordPress','WHMCS','Laravel','SMM Panel','Merchant IPN','transaction-status','v2/transaction-status'] as $needle) $assert(stripos($guide, $needle) !== false, 'API guide contains ' . $needle);

echo 'PASS: ' . $checks . ' multi-site Gateway platform source checks.' . PHP_EOL;
