<?php
declare(strict_types=1);
$index = (string)file_get_contents(__DIR__ . '/index.php');
$geteway = (string)file_get_contents(__DIR__ . '/geteway.php');
$checkout = (string)file_get_contents(__DIR__ . '/checkout.php');
$guide = (string)file_get_contents(__DIR__ . '/API_GUIDE_BN.md');
$assertions = 0;
$assert = static function (bool $ok, string $label) use (&$assertions): void {
    $assertions++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$assert(str_contains($checkout, 'random_bytes(32)'), 'Hosted Checkout creates a 256-bit random token server-side');
$assert(str_contains($checkout, "'merchant_key_hash' => (string)\$key['hash']"), 'session is bound to its creating merchant key');
$assert(str_contains($checkout, "'external_user_id' => u_substr(\$externalUserId"), 'session is bound to the merchant user id');
$assert(str_contains($checkout, "'order_id' => u_substr(\$invoiceId"), 'session is bound to a unique invoice/order id');
$assert(str_contains($geteway, 'merchant_api_enabled'), 'Hosted Checkout requires a Merchant/PBM key');
$assert(str_contains($index, "if (!empty(\$keyRecord['merchant_api_enabled']) && !\$isHostedCheckout)"), 'PBM keys cannot be used as legacy PBV verification keys');
$assert(str_contains($index, "if (\$apiKey === '') \$apiKey = trim((string)(\$input['apikey'] ?? ''));"), 'legacy PBV GET API supports header-first authentication with query/body compatibility');
$assert(str_contains($guide, 'POST /api/geteway/create-payment') && str_contains($guide, 'GET /api/verify'), 'both old GET verification and new Hosted Checkout are documented separately');
$assert(str_contains($guide, 'secret PBM/PBV key রাখবেন না'), 'guide explicitly forbids putting secret keys in URLs');
$assert(str_contains($guide, 'নিরাপদ `/key` endpoint নেই'), 'guide rejects a secret-key path endpoint');
echo 'PASS: ' . $assertions . ' PBV/PBM separation, random tracking token and API key exposure checks.' . PHP_EOL;
