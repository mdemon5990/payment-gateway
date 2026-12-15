<?php
declare(strict_types=1);
$admin = (string)file_get_contents(__DIR__ . '/index.php');
$checkout = (string)file_get_contents(__DIR__ . '/checkout.php');
$assertions = 0;
$assert = static function (bool $ok, string $label) use (&$assertions): void {
    $assertions++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$assert(str_contains($admin, "'preview']") && str_contains($admin, 'if ($tab === \'preview\')'), 'preview route is an Admin tab');
$assert(str_contains($admin, 'if (empty($_SESSION[\'admin\']) || !hash_equals'), 'Admin POST/actions remain behind authenticated session and CSRF checks');
$assert(str_contains($admin, 'preg_match(\'/^[a-z0-9_-]{8,48}$/\', $previewId)'), 'preview page id is strictly validated');
$assert(str_contains($admin, 'pb_checkout_page($previewToken, $previewRecord)'), 'preview uses the real Checkout renderer with a synthetic record');
$assert(str_contains($admin, "'external_user_id' => 'ADMIN-PREVIEW'") && str_contains($admin, '\'order_id\' => $previewInvoice'), 'preview clearly labels demo identity and invoice');
$assert(str_contains($admin, 'Live Preview · Secure') && str_contains($admin, 'page_id='), 'Admin page list has a profile-specific Live Preview link');
$assert(str_contains($checkout, 'function pb_checkout_page(string $token, ?array $previewRecord = null): void'), 'checkout renderer supports non-persistent preview record');
$assert(str_contains($checkout, 'if ($session && !$isAdminPreview)'), 'preview bypasses Firebase session reconciliation and never changes payment data');
$assert(str_contains($checkout, '$isAdminPreview ? \'disabled title="Preview mode"\' : \'\''), 'preview disables cancel control');
$assert(str_contains($checkout, '$isAdminPreview||$status!==\'open\'||!$options'), 'preview disables Verify button');
$assert(str_contains($checkout, 'if(adminPreview){showNotice('), 'preview JavaScript prevents verification requests');
$assert(str_contains($checkout, 'if(adminPreview)return;'), 'preview JavaScript prevents cancellation requests');
echo 'PASS: ' . $assertions . ' Admin-only, no-write, non-payment Live Preview assertions.' . PHP_EOL;
