<?php
declare(strict_types=1);
$index = (string)file_get_contents(__DIR__ . '/index.php');
$geteway = (string)file_get_contents(__DIR__ . '/geteway.php');
$checkout = (string)file_get_contents(__DIR__ . '/checkout.php');
$guide = (string)file_get_contents(__DIR__ . '/API_GUIDE_BN.md');
$checks = 0;
$assert = static function(bool $ok, string $label) use (&$checks): void {
    $checks++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$assert(str_contains($index, "const APP_BACKEND_VERSION = '4.8.6';"), 'backend version is updated');
$assert(str_contains($geteway, "api/geteway/checkout/redirect") || str_contains($geteway, "api/geteway/checkout/redirect"), 'GET redirect route is registered');
$assert(str_contains($geteway, 'function geteway_api_checkout_redirect(): void'), 'GET redirect handler exists');
$assert(str_contains($geteway, "header('Location: ' . pb_checkout_payment_url"), 'redirect sends customer to the generated hosted checkout page');
$assert(str_contains($index, "\$getUrl=\$publicBaseUrl.'/api/geteway/checkout/redirect?pp_id={pp_id}'"), 'Checkout Page admin exposes GET API URL pattern');
$assert(str_contains($index, 'Copy GET API') && str_contains($index, 'Copy HTML Pay Button'), 'Admin exposes copyable GET URL and HTML button');
$assert(str_contains($index, 'GET</td><td><code>/api/geteway/checkout/redirect?pp_id=...</code>'), 'API catalogue documents GET method');
$assert(str_contains($guide, 'PBM secret কখনো HTML/JavaScript'), 'documentation keeps the PBM key out of public frontend links');
$assert(!str_contains($index, 'location.reload();}},10000'), 'forced 10-second admin full-page refresh removed');
$assert(!str_contains($index, 'PAYMENT GATEWAY · SINGLE PHP ADMIN + API · FIREBASE RTDB · NO SQL'), 'technical tagline footer removed');
$assert(!str_contains($index, '<div class="sidebottom">Firebase RTDB'), 'redundant database sidebar text removed');
$assert(!str_contains($index, '<h2>System information</h2>'), 'internal system-information panel removed from visible settings');
$assert(str_contains($index, "^/checkout/([a-z0-9][a-z0-9-]{1,47})/([a-f0-9]{64})/?$"), 'customer checkout URL remains directly routable');
$assert(str_contains($checkout, "return \$baseUrl . '/checkout/' . rawurlencode(\$slug) . '/' . \$token"), 'session returns a page-specific GET URL');
echo 'PASS: ' . $checks . ' GET checkout link, Admin refresh and UI cleanup assertions.' . PHP_EOL;
