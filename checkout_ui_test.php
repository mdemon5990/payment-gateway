<?php
declare(strict_types=1);

$checkout = (string)file_get_contents(__DIR__ . '/checkout.php');
$admin = (string)file_get_contents(__DIR__ . '/index.php');
$assertions = 0;
$assert = static function (bool $ok, string $label) use (&$assertions): void {
    $assertions++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$assert(str_contains($checkout, "'bkash'=>['name'=>'bKash'") && str_contains($checkout, "'nagad'=>['name'=>'Nagad'") && str_contains($checkout, "'rocket'=>['name'=>'Rocket'"), 'checkout offers all supported MFS providers');
$assert(str_contains($checkout, 'Personal') && str_contains($checkout, 'Agent'), 'checkout supports distinct Personal and Agent accounts');
$assert(str_contains($checkout, 'Copied ✓') && str_contains($checkout, 'navigator.clipboard.writeText'), 'copy action confirms clipboard success');
$assert(str_contains($checkout, 'QR বড় করে দেখুন') && str_contains($checkout, 'ছবি সংরক্ষণ') && str_contains($checkout, 'saveQrLarge'), 'QR zoom and save actions are available');
$assert(str_contains($checkout, "var paymentResourceUrl=window.location.pathname") && str_contains($checkout, "headers[checkoutActionHeader]='status'"), 'checkout polls live status through the exact customer payment URL');
$assert(str_contains($checkout, "'X-PB-Checkout-Action':'verify'") && str_contains($checkout, "'X-PB-Checkout-Action':'cancel'"), 'verification and cancellation use the same customer payment URL');
$assert(!str_contains($checkout, "fetch('/api/checkout/verify'") && !str_contains($checkout, "fetch('/api/checkout/public-status?session_id='"), 'customer page does not depend on separate verification or status URLs');
$assert(str_contains($checkout, 'Check Status Again') && str_contains($checkout, 'No second payment request will be created'), 'pending checkout can safely recheck status without resubmitting payment');
$assert(str_contains($checkout, "result.data.status==='paid'") && str_contains($checkout, "r.data.status==='paid'") && str_contains($checkout, 'window.location.assign(returnLinkUrl)'), 'merchant return is gated by server-confirmed paid state');
$assert(str_contains($checkout, 'Network/server error') && str_contains($checkout, 'The payment has not been marked paid'), 'verification failure does not display a false success');
$assert(str_contains($checkout, '@media(max-width:760px)') && str_contains($checkout, 'grid-template-columns:minmax(0,1fr)'), 'responsive mobile and desktop layouts are present');
$assert(str_contains($checkout, 'pb_checkout_return_link((string)($record[\'return_url\'] ?? \'\'), $token, \'success\', $orderId)'), 'merchant return URL is prepared for later paid-only redirect');
$assert(str_contains($admin, 'class="page-index"') && str_contains($admin, 'Edit logo, numbers &amp; methods'), 'Admin checkout pages are numbered and individually editable');
$assert(str_contains($admin, "\$publicBaseUrl.'/pay?trackingNumber={trackingNumber}'") && str_contains($admin, 'Generated Payment URLs'), 'Admin shows the one URL pattern and generated customer payment links');
$assert(str_contains($admin, 'api/geteway/test-request') && str_contains($admin, 'X-PB-Checkout-Action: status'), 'Admin documents dry-run and live checkout status endpoints');
$assert(str_contains($admin, 'if ($tab === \'preview\')') && str_contains($admin, 'Live Preview · Secure'), 'Admin provides authenticated Live Preview for each checkout profile');
$assert(str_contains($checkout, '$isAdminPreview ?') && str_contains($checkout, 'var adminPreview='), 'Live Preview is a no-payment mode with payment actions disabled');
$assert(str_contains($checkout, 'var paymentPollIntervalMs=') && str_contains($checkout, 'verifyWaitSeconds'), 'browser polling uses bounded per-page timing settings');
$assert(str_contains($checkout, 'পেমেন্টের মাধ্যম বেছে নিন') && str_contains($checkout, 'অর্ডার আইডি'), 'checkout has Bangla payment heading and the only visible order identifier');
$assert(!str_contains($checkout, 'অর্ডারের বিবরণ') && !str_contains($checkout, 'ইউজার আইডি') && !str_contains($checkout, 'পেমেন্ট রেফারেন্স'), 'customer checkout does not expose the extra order summary fields');
$assert(str_contains($checkout, '[hidden]{display:none!important}') && str_contains($checkout, '.qr-wrap[hidden]{display:none!important}'), 'QR controls remain hidden until the Bangla QR method is selected');
$assert(str_contains($checkout, '--primary:#e2136e') && str_contains($checkout, 'linear-gradient(110deg,#ef2b82,#c41460)'), 'checkout uses the requested pink primary theme');
$assert(!str_contains($checkout, '৳<?=h(money($amount))?>'), 'amount does not duplicate the currency sign because money() already includes ৳');
$assert(str_contains($checkout, '<?=h(money($amount))?>'), 'actual checkout uses the formatted single-currency amount');
echo 'PASS: ' . $assertions . ' checkout UI, paid-return, responsiveness and Admin page assertions.' . PHP_EOL;
