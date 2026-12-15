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
$assert(str_contains($index, "const APP_BACKEND_VERSION = '4.9.2';"), 'backend version is updated');
$assert(str_contains($index, "\$path === '/pay'"), 'GET customer payment URL resolves to the query-style checkout route');
$assert(str_contains((string)file_get_contents(__DIR__ . '/htaccess.conf'), 'RewriteRule ^pay/?$ index.php [QSA,L]'), 'Apache rewrite sends the same payment URL to the PHP router');
$assert(str_contains($checkout, "return rtrim(\$baseUrl, '/') . '/pay?trackingNumber=' . rawurlencode(\$token)"), 'all new payments return one stable GET URL');
$assert(str_contains($index, "\$publicBaseUrl.'/pay?trackingNumber={trackingNumber}'"), 'Admin exposes universal payment URL pattern');
$assert(str_contains($index, 'id="backendBuildMarker">BACKEND v4.9.2') && str_contains($index, 'PUBLIC URL READY') && str_contains($index, 'PUBLIC URL REQUIRED'), 'Admin displays the deployed release marker and public URL status');
$assert(str_contains($index, 'Generated Payment URLs') && str_contains($index, 'Copy URL') && str_contains($index, 'Check / Open'), 'Admin lists actual generated payment URLs with copy/open actions');
$assert(str_contains($index, 'Use the same Payment URL anywhere') && str_contains($index, "\$payment['payment_url']"), 'Admin shows the returned payment_url for website, app and Telegram integration');
$assert(str_contains($index, 'Payment Links') && str_contains($index, 'Legacy Settings'), 'Admin navigation exposes Payment Links separately from legacy settings');
$assert(!str_contains($index, '<code>/api/geteway/checkout/redirect?pp_id=') && !str_contains($index, '<code>/checkout/{slug}/{pp_id}</code>'), 'Admin no longer promotes separate redirect or slug-based links as primary customer URLs');
$assert(str_contains($index, 'X-PB-Checkout-Action: verify') && str_contains($index, 'X-PB-Checkout-Action: status'), 'Admin endpoint catalogue documents same-link status and verification');
$assert(str_contains($index, 'if ($paymentAction === \'verify\')') && str_contains($index, 'if ($paymentAction === \'cancel\')'), 'same URL dispatches POST verification and cancellation');
$assert(str_contains($index, 'if ($requestMethod === \'GET\' && $paymentAction === \'status\')'), 'same URL dispatches GET status');
$assert(str_contains($geteway, "'checkout_url' => (string)\$created['payment_url']") && str_contains($geteway, "'payment_url' => (string)\$created['payment_url']"), 'Create Payment returns the same full customer URL in payment_url and checkout_url');
$assert(str_contains($geteway, 'function geteway_api_checkout_redirect(): void'), 'legacy redirect remains available for compatibility');
$assert(str_contains($checkout, 'var paymentResourceUrl=window.location.pathname+window.location.search') && str_contains($checkout, 'fetch(paymentResourceUrl'), 'checkout browser uses the same URL for subsequent requests');
$assert(str_contains($guide, 'Telegram inline button') && str_contains($guide, '`payment_url`'), 'developer guide shows Telegram payment_url usage');
$assert(!str_contains($index, 'PAYMENT GATEWAY · SINGLE PHP ADMIN + API · FIREBASE RTDB · NO SQL'), 'unwanted technical tagline is absent');
$assert(str_contains($index, 'if (in_array($tab, [\'payments\',\'pages\'], true))'), 'Payment Links page loads recent generated payment sessions');
$assert(str_contains($index, "'endpoints'=>'⌘'") && str_contains($index, "'geteway'=>'৳'"), 'all Admin navigation tabs have icons and do not emit undefined-key warnings');
$assert(str_contains($index, "'payment_url_ready' => \$paymentUrlReady"), 'health endpoint reports whether a public customer payment URL can be created');
$assert(str_contains($index, 'Public customer Payment URL is not configured') && str_contains($index, 'PB_PUBLIC_BASE_URL'), 'Admin explains missing public payment URL configuration');
$assert(!str_contains($index, '<meta http-equiv="refresh"') && !preg_match('/setInterval\s*\([^;]*location\.(?:reload|assign)/', $index), 'Admin has no timed or periodic full-page refresh');
$assert(!str_contains($index, 'id="reportPeriodSelect" onchange="this.form.submit()"'), 'Admin report filter does not force a full-page refresh before Apply is clicked');
echo 'PASS: ' . $checks . ' single payment URL, Admin visibility, Telegram usage and route assertions.' . PHP_EOL;
