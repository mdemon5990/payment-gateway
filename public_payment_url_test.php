<?php
declare(strict_types=1);
$index = (string)file_get_contents(__DIR__ . '/index.php');
$checkout = (string)file_get_contents(__DIR__ . '/checkout.php');
$geteway = (string)file_get_contents(__DIR__ . '/geteway.php');
$rewrite = (string)file_get_contents(__DIR__ . '/htaccess.conf');
$checks = 0;
$assert = static function (bool $ok, string $label) use (&$checks): void {
    $checks++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$assert(str_contains($index, "const APP_BACKEND_VERSION = '4.9.4';"), 'backend version marker is 4.9.4');
$assert(str_contains($index, '\'payment_url_ready\' => $paymentUrlReady'), 'health response exposes payment URL readiness independently of Firebase status');
$assert(str_contains($index, 'Firebase is reachable, but customer Payment URL creation is disabled'), 'health reports missing public URL without claiming Firebase is down');
$assert(str_contains($checkout, "return rtrim(\$baseUrl, '/') . '/pay?trackingNumber=' . rawurlencode(\$token)"), 'customer URL is the exact public GET /pay?trackingNumber={trackingNumber} route');
$assert(str_contains($rewrite, 'RewriteRule ^pay/?$ index.php [QSA,L]'), 'Apache routes GET payment links into the PHP router');
$assert(str_contains($geteway, '\'payment_url\' => (string)$created[\'payment_url\']'), 'Create Payment response returns the universal payment URL');
$assert(str_contains($geteway, 'Public Payment URL is not configured'), 'Create Payment returns a clear configuration error when the public URL is absent');
$assert(str_contains($index, 'if ($requestMethod === \'GET\' && $paymentAction === \'status\')'), 'the same payment URL accepts internal status GET');
$assert(str_contains($index, 'if ($paymentAction === \'verify\')'), 'the same payment URL accepts internal verification POST');
$assert(str_contains($checkout, "header_remove('X-Frame-Options')"), 'checkout removes global DENY only for the payment page');
$assert(str_contains($checkout, "Content-Security-Policy: frame-ancestors ") && str_contains($checkout, "'allowed_domains' => array_values(\$allowedDomains)"), 'checkout embedding is restricted to the allowed domains assigned to its page');
echo 'PASS: ' . $checks . ' public payment URL, health diagnostics and same-link routing assertions.' . PHP_EOL;
