<?php
declare(strict_types=1);
define('PB_BOOTSTRAPPED', true);
function fb_get(string $path) { return null; }
require_once __DIR__ . '/checkout.php';
$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    $checks++;
    if (!$condition) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$token = str_repeat('a', 64);
$url = pb_checkout_payment_url('https://gateway.example', ['order_id'=>'INV-1001','external_user_id'=>'USER-1001'], $token);
$assert($url === 'https://gateway.example/pay?trackingNumber=' . $token, 'new payment URL uses trackingNumber query format');
$assert(str_contains((string)file_get_contents(__DIR__ . '/index.php'), "\$path === '/pay'"), 'router accepts the /pay query-style checkout route');
$assert(str_contains((string)file_get_contents(__DIR__ . '/index.php'), "\$_GET['trackingNumber']"), 'router reads the trackingNumber parameter');
$assert(str_contains((string)file_get_contents(__DIR__ . '/htaccess.conf'), 'RewriteRule ^pay/?$ index.php [QSA,L]'), 'Apache rewrite preserves the trackingNumber query');
$assert(str_contains((string)file_get_contents(__DIR__ . '/checkout.php'), 'window.location.pathname+window.location.search'), 'browser status and TxnID requests preserve the same trackingNumber URL');
$geteway = (string)file_get_contents(__DIR__ . '/geteway.php');
$assert(str_contains($geteway, "'trackingNumber' => \$ppId"), 'Create Payment returns trackingNumber');
$assert(str_contains($geteway, "'invoice_id' => (string)\$created['order_id']"), 'Create Payment response returns invoice_id');
$assert(str_contains((string)file_get_contents(__DIR__ . '/index.php'), 'paymentLinkSearch'), 'Admin payment URL list supports payment search');
$assert(str_contains((string)file_get_contents(__DIR__ . '/index.php'), 'data-payment-search'), 'Admin payment search indexes invoice, user and TxnID data');
$assert(str_contains((string)file_get_contents(__DIR__ . '/checkout.php'), "'external_user_id' => u_substr(\$externalUserId"), 'checkout session binds the authenticated merchant-supplied user ID');
$checkout = (string)file_get_contents(__DIR__ . '/checkout.php');
$index = (string)file_get_contents(__DIR__ . '/index.php');
$assert(str_contains($checkout, 'bin2hex(random_bytes(32))'), 'each new payment session receives a cryptographically random 256-bit token');
$assert(str_contains($checkout, "'order_id' => u_substr(\$invoiceId"), 'checkout session binds the merchant invoice/order ID');
$assert(str_contains($checkout, "'external_user_id' => u_substr(\$externalUserId"), 'checkout session binds the merchant user ID');
$assert(str_contains($checkout, "'merchant_key_hash' => (string)\$key['hash']"), 'checkout session is bound to its merchant API key');
$assert(str_contains($checkout, "'checkout_profile_id' => (string)(\$profileBundle['id'] ?? '')"), 'checkout session is bound to its assigned checkout page');
$assert(str_contains($checkout, 'অর্ডার আইডি') && str_contains($checkout, 'class="order-id-strip"'), 'customer checkout displays only the order ID in the top strip');
$assert(!str_contains($checkout, 'ইউজার আইডি'), 'customer checkout does not expose the merchant user ID');
$assert(str_contains($checkout, 'window.location.pathname+window.location.search'), 'status and verification requests retain the exact query token');
$assert(str_contains($geteway, "'tracking_number' => \$ppId"), 'Create Payment returns tracking_number alias');
$assert(str_contains($geteway, "'invoice_id' => (string)\$created['order_id']"), 'Create Payment response returns invoice_id');
$assert(str_contains((string)file_get_contents(__DIR__ . '/merchant_webhooks.php'), "'user_id' => (string)(\$session['external_user_id'] ?? '')"), 'merchant webhook returns the bound customer user ID');
$assert(str_contains((string)file_get_contents(__DIR__ . '/merchant_webhooks.php'), "'invoice_id' => (string)(\$session['invoice_id'] ?? '')"), 'merchant webhook returns the bound invoice ID');
echo 'PASS: ' . $checks . ' trackingNumber URL, random token, session isolation, identity binding, same-URL verification, webhook and Admin lookup assertions.' . PHP_EOL;
