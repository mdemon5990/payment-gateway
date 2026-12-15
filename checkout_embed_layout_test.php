<?php
declare(strict_types=1);
$checkout = (string)file_get_contents(__DIR__ . '/checkout.php');
$index = (string)file_get_contents(__DIR__ . '/index.php');
$checks = 0;
$assert = static function (bool $ok, string $label) use (&$checks): void {
    $checks++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$assert(str_contains($index, "header('X-Frame-Options: DENY')"), 'Admin and other app routes keep the global anti-framing header');
$assert(str_contains($checkout, "header_remove('X-Frame-Options')"), 'only the hosted checkout removes the global DENY header');
$assert(str_contains($checkout, 'Content-Security-Policy: frame-ancestors '), 'checkout sends a frame-ancestors policy');
$assert(str_contains($checkout, '\'allowed_domains\' => array_values($allowedDomains)'), 'new sessions snapshot the page allowed-domain list');
$assert(str_contains($checkout, "fb_get('checkout_profiles/' . \$profileIdForFrame)"), 'older sessions safely reload their checkout page allowed-domain list');
$assert(str_contains($checkout, "'https://' . \$frameDomain"), 'only HTTPS allowed-domain origins can embed checkout');
$assert(str_contains($checkout, '<div class="order-id-strip">') && str_contains($checkout, 'অর্ডার আইডি'), 'real checkout displays the order ID at the top');
$assert(!str_contains($checkout, '<aside class="checkout-card summary-card">'), 'order details side panel is removed');
$assert(!str_contains($checkout, 'ইউজার আইডি') && !str_contains($checkout, 'পেমেন্ট রেফারেন্স') && !str_contains($checkout, 'অর্ডারের বিবরণ'), 'checkout hides the unrequested customer, user and reference fields');
$assert(str_contains($checkout, '[hidden]{display:none!important}') && str_contains($checkout, '.qr-wrap[hidden]{display:none!important}'), 'QR-only controls cannot appear when their section is hidden');
$assert(str_contains($checkout, 'var isQr=selected.method===\'bangla_qr\';') && str_contains($checkout, 'qrWrap.hidden=!isQr;'), 'QR section is shown only for Bangla QR account selection');
$assert(str_contains($index, 'Allowed website domains for embedded checkout'), 'Admin tells the merchant where to register the embedding domain');
$assert(str_contains($index, 'PB_PUBLIC_BASE_URL=https://payment-gateway.go.altare.global'), 'Admin shows the intended public gateway domain configuration');
$assert(str_contains($checkout, "if (\$isAdminPreview) {\n        header('X-Frame-Options: DENY');"), 'Admin preview remains blocked from external framing');
$assert(str_contains($checkout, "if (!\$isAdminPreview): ?><div class=\"amount-box\""), 'Admin preview has no fake amount or placeholder total');
$assert(!str_contains($checkout, 'অর্ডার তৈরি হলে পরিমাণ দেখা যাবে') && !str_contains($checkout, 'class="amount-value">—'), 'fake preview total text and dash are removed');
$assert(str_contains($checkout, "id=\"amountInstruction\"<?= \$isAdminPreview ? ' hidden' : '' ?>") && str_contains($checkout, 'if(adminPreview){amountInstruction.hidden=true;'), 'preview does not invent zero-amount instructions after account selection');
echo 'PASS: ' . $checks . ' checkout framing, order summary, QR visibility and integration assertions.' . PHP_EOL;
