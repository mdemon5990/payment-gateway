<?php
declare(strict_types=1);
$admin = (string)file_get_contents(__DIR__ . '/index.php');
$checkout = (string)file_get_contents(__DIR__ . '/checkout.php');
$assertions = 0;
$assert = static function (bool $ok, string $label) use (&$assertions): void {
    $assertions++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$assert(str_contains($admin, "'preview']") && str_contains($admin, "if (\$tab === 'preview')"), 'preview route is an Admin tab');
$assert(str_contains($admin, "if (empty(\$_SESSION['admin']) || !hash_equals"), 'Admin preview remains behind authenticated session and CSRF-protected Admin');
$assert(str_contains($admin, "preg_match('/^[a-z0-9_-]{8,48}$/', \$previewId)"), 'preview page id is strictly validated');
$assert(str_contains($admin, 'pb_checkout_page($previewToken, $previewRecord)'), 'preview uses the real Checkout renderer');
$assert(str_contains($admin, "'amount' => 0.0") && str_contains($admin, "'order_id' => ''") && str_contains($admin, "'external_user_id' => ''"), 'preview has no fake amount, invoice or user identity');
$assert(!str_contains($admin, "'external_user_id' => 'ADMIN-PREVIEW'") && !str_contains($admin, "'customer_name' => 'Preview Customer'"), 'fake customer and admin preview identity are removed');
$assert(str_contains($admin, 'Live Preview · Secure') && str_contains($admin, 'page_id='), 'Admin page list has profile-specific preview link');
$assert(str_contains($checkout, 'function pb_checkout_page(string $token, ?array $previewRecord = null): void'), 'checkout renderer supports no-write design preview');
$assert(str_contains($checkout, 'if ($session && !$isAdminPreview)'), 'preview bypasses Firebase session reconciliation');
$assert(str_contains($checkout, "<?= \$isAdminPreview ? ' preview-layout' : '' ?>"), 'preview uses a clean single-column customer layout');
$assert(str_contains($checkout, "if (!\$isAdminPreview): ?><div class=\"amount-box\""), 'preview does not invent a total amount');
$assert(!str_contains($checkout, '<aside class="checkout-card summary-card">'), 'order detail side panel is removed from the customer checkout layout');
$assert(!str_contains($checkout, 'ADMIN LIVE PREVIEW') && !str_contains($checkout, 'Admin-only checkout design preview'), 'preview-only banner and disclaimer are removed from checkout renderer');
$assert(str_contains($checkout, "\$isAdminPreview||\$status!=='open'||!\$options"), 'Verify remains disabled in preview');
$assert(str_contains($checkout, 'if(adminPreview)return;'), 'Verify request is a no-op in preview');
$assert(str_contains($checkout, '.preview-layout .verify-btn:disabled{opacity:1'), 'disabled preview button retains the live Checkout visual style');
echo 'PASS: ' . $assertions . ' Admin-only, no-fake-data, no-write Live Preview assertions.' . PHP_EOL;
