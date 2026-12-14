<?php
declare(strict_types=1);
define('PB_BOOTSTRAPPED', true);
require_once __DIR__ . '/checkout.php';
require_once __DIR__ . '/geteway.php';

$checks = 0;
$assert = static function (bool $ok, string $name) use (&$checks): void {
    $checks++;
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$name}\n");
        exit(1);
    }
};

$assert(geteway_order_id(['order_id' => 'ORD-1']) === 'ORD-1', 'top-level order_id');
$assert(geteway_order_id(['invoice_id' => 'INV-2']) === 'INV-2', 'invoice_id alias');
$assert(geteway_order_id(['metadata' => ['order_id' => 'META-3']]) === 'META-3', 'metadata order_id');

$normalized = geteway_normalize_create_body([
    'amount' => 100,
    'full_name' => 'Test Customer',
    'email_address' => 'test@example.com',
    'mobile_number' => '+8801712345678',
    'order_id' => 'ORDER-4',
    'return_url' => 'https://merchant.example/return',
    'metadata' => ['product' => 'Basic']
]);
$assert($normalized['customer_name'] === 'Test Customer', 'full_name mapping');
$assert($normalized['customer_email'] === '', 'customer email is intentionally discarded');
$assert($normalized['customer_mobile'] === '', 'customer mobile is intentionally discarded');
$assert(!isset($normalized['email_address']) && !isset($normalized['mobile_number']), 'legacy contact aliases are removed');
$assert($normalized['user_id'] === '', 'user_id is never inferred from order_id');
$withUser = geteway_normalize_create_body(['amount'=>100,'order_id'=>'ORDER-4','user_id'=>'USER-4']);
$assert($withUser['user_id'] === 'USER-4', 'explicit merchant user_id is preserved');
$assert($normalized['metadata']['order_id'] === 'ORDER-4', 'metadata order_id filled');
$assert($normalized['cancel_url'] === 'https://merchant.example/return', 'cancel_url defaults to return_url');

$assert(geteway_status_name(['status' => 'paid']) === 'completed', 'paid status mapping');
$assert(geteway_status_name(['status' => 'open']) === 'pending', 'open status mapping');
$assert(geteway_status_name(['status' => 'verifying']) === 'pending', 'verifying status mapping');
$assert(geteway_status_name(['status' => 'cancelled']) === 'cancelled', 'cancelled status mapping');

$token = str_repeat('a', 64);
$assert(geteway_payment_path($token) === 'geteway_payments/' . hash('sha256', $token), 'payment path hash');
$assert(geteway_refund_path($token) === 'geteway_refunds/' . hash('sha256', $token), 'refund path hash');

$result = geteway_payment_result(['record' => [
    'payment_id' => $token,
    'order_id' => 'ORDER-5',
    'external_user_id' => 'USER-5',
    'amount' => 250,
    'currency' => 'BDT',
    'status' => 'paid',
    'verified_method' => 'nagad',
    'verified_txn_id' => 'NAGAD1234',
    'created_at' => 100,
    'expires_at' => 200,
    'verified_at' => 150
]]);
$assert($result['status'] === 'completed', 'payment response status');
$assert($result['pp_id'] === $token, 'payment response pp_id');
$assert($result['method'] === 'nagad', 'payment response method');
$assert($result['txn_id'] === 'NAGAD1234', 'payment response txn_id');


$successLink = pb_checkout_return_link('https://merchant.example/return?source=shop#complete', $token, 'success', 'ORDER-9');
$successParts = parse_url($successLink);
$successQuery = [];
parse_str((string)($successParts['query'] ?? ''), $successQuery);
$assert(($successQuery['payment_status'] ?? '') === 'success', 'success return state');
$assert(($successQuery['pp_id'] ?? '') === $token, 'success return pp_id');
$assert(($successQuery['order_id'] ?? '') === 'ORDER-9', 'success return order_id');
$assert(($successParts['fragment'] ?? '') === 'complete', 'success return fragment preserved');
$cancelLink = pb_checkout_return_link('https://merchant.example/cancel', $token, 'cancelled', 'ORDER-9');
$cancelParts = parse_url($cancelLink);
$cancelQuery = [];
parse_str((string)($cancelParts['query'] ?? ''), $cancelQuery);
$assert(($cancelQuery['payment_status'] ?? '') === 'cancelled', 'cancel return state');
$assert(($cancelQuery['pp_id'] ?? '') === $token, 'cancel return pp_id');

$module = file_get_contents(__DIR__ . '/geteway.php');
$assert(is_string($module) && strpos($module, 'payment.' . 'themedokan.com') === false, 'no third-party provider domain');
$assert(strpos((string)$module, 'api/' . 'deshi' . 'pay/') === false, 'no old provider namespace');
$assert(strpos((string)$module, 'api/geteway/create-payment') !== false, 'own Geteway route exists');

$index = file_get_contents(__DIR__ . '/index.php');
$assert(is_string($index) && strpos($index, 'api/' . 'deshi' . 'pay/') === false, 'old provider route absent');
$assert(strpos((string)$index, 'api/geteway/create-payment') !== false, 'Admin documents own Geteway API');

$docker = file_get_contents(__DIR__ . '/Dockerfile');
$assert(is_string($docker) && strpos($docker, 'COPY geteway.php /var/www/html/geteway.php') !== false, 'Docker copies Geteway module');
$assert(strpos((string)$docker, 'deshi' . 'pay.php') === false, 'Docker has no old relay module');

echo "OK: {$checks} Geteway tests passed.\n";
