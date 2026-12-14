<?php
declare(strict_types=1);
define('PB_BOOTSTRAPPED', true);
$GLOBALS['PB_PROFILE_TEST_DATA'] = [];
function u_lower(string $value): string { return strtolower($value); }
function u_substr(string $value, int $start, ?int $length = null): string { return $length === null ? substr($value, $start) : substr($value, $start, $length); }
function fb_get(string $path) {
    $node = $GLOBALS['PB_PROFILE_TEST_DATA'];
    foreach (explode('/', trim($path, '/')) as $part) {
        if (!is_array($node) || !array_key_exists($part, $node)) return null;
        $node = $node[$part];
    }
    return $node;
}
require_once __DIR__ . '/checkout.php';
require_once __DIR__ . '/geteway.php';
require_once __DIR__ . '/merchant_webhooks.php';

$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    $checks++;
    if (!$condition) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};

$settings = pb_checkout_defaults();
$settings['enabled'] = true;
$settings['brand_name'] = 'Shop One';
$settings['home_url'] = 'https://shop.example.com';
$settings['support_phone'] = '01712345678';
$settings['support_whatsapp'] = '8801712345678';
$settings['support_email'] = 'help@shop.example.com';
$settings['methods']['bkash']['enabled'] = true;
$settings['methods']['bkash']['accounts']['personal']['enabled'] = true;
$settings['methods']['bkash']['accounts']['personal']['number'] = '01712345678';
$settings['methods']['bkash']['accounts']['personal']['holder_name'] = 'Shop One';
$GLOBALS['PB_PROFILE_TEST_DATA']['checkout_profiles']['shop-one-01'] = [
    'id' => 'shop-one-01', 'name' => 'Shop One', 'slug' => 'shop-one', 'enabled' => true,
    'allowed_domains' => ['shop.example.com', 'WWW.SHOP.EXAMPLE.COM.'], 'settings' => $settings
];
$GLOBALS['PB_PROFILE_TEST_DATA']['checkout_profiles']['shop-two-02'] = [
    'id' => 'shop-two-02', 'name' => 'Shop Two', 'slug' => 'shop-two', 'enabled' => false,
    'allowed_domains' => ['shop-two.example.com'], 'settings' => $settings
];
$GLOBALS['PB_PROFILE_TEST_DATA']['settings']['hosted_checkout'] = $settings;

$bundle = geteway_profile_for_key(['hash' => str_repeat('a', 64), 'record' => ['checkout_profile_id' => 'shop-one-01']]);
$assert($bundle['id'] === 'shop-one-01', 'merchant key resolves its bound profile');
$assert($bundle['slug'] === 'shop-one', 'profile slug returned');
$assert($bundle['name'] === 'Shop One', 'profile name returned');
$assert(in_array('shop.example.com', $bundle['allowed_domains'], true), 'allowed domain preserved');
$assert(in_array('www.shop.example.com', $bundle['allowed_domains'], true), 'domain lowercased and trailing dot removed');
$assert(count(pb_checkout_clean_options($bundle['settings'])) === 1, 'page exposes only its enabled bKash account');
$assert(pb_checkout_clean_options($bundle['settings'])[0]['number'] === '01712345678', 'page-specific receiving number loaded');
$assert(pb_checkout_clean_options($bundle['settings'])[0]['holder_name'] === 'Shop One', 'page-specific receiving account holder name loaded');
$assert($bundle['settings']['home_url'] === 'https://shop.example.com', 'page-specific home URL loaded');
$assert($bundle['settings']['support_phone'] === '01712345678' && $bundle['settings']['support_whatsapp'] === '8801712345678' && $bundle['settings']['support_email'] === 'help@shop.example.com', 'page-specific merchant support contacts loaded');
$token = str_repeat('a', 64);
$assert(pb_checkout_payment_url('https://gateway.example', ['checkout_profile_slug' => 'shop-one'], $token) === 'https://gateway.example/pay?trackingNumber=' . $token, 'all new page profiles return the trackingNumber GET payment URL');
$assert(pb_checkout_payment_url('https://gateway.example', [], $token) === 'https://gateway.example/pay?trackingNumber=' . $token, 'legacy profile checkout also returns the universal trackingNumber URL');

$disabledRejected = false;
try { geteway_profile_for_key(['hash' => str_repeat('b', 64), 'record' => ['checkout_profile_id' => 'shop-two-02']]); }
catch (DomainException $e) { $disabledRejected = true; }
$assert($disabledRejected, 'disabled checkout page rejects new API payment creation');


$thirdSettings = $settings;
$thirdSettings['brand_name'] = 'Third Website';
$thirdSettings['methods']['bkash']['accounts']['personal']['number'] = '01812345678';
$GLOBALS['PB_PROFILE_TEST_DATA']['checkout_profiles']['shop-three-03'] = [
    'id' => 'shop-three-03', 'name' => 'Third Website', 'slug' => 'third-site', 'enabled' => true,
    'allowed_domains' => ['third.example.com'], 'settings' => $thirdSettings
];
$sharedKey = ['hash' => str_repeat('e', 64), 'record' => ['checkout_profile_ids' => ['shop-one-01', 'shop-three-03']]];
$sharedOne = geteway_profile_for_key($sharedKey, ['checkout_page' => 'shop-one']);
$sharedThree = geteway_profile_for_key($sharedKey, ['checkout_page' => 'third-site']);
$assert($sharedOne['id'] === 'shop-one-01', 'one shared PBM key selects first assigned page by slug');
$assert($sharedThree['id'] === 'shop-three-03', 'one shared PBM key selects second assigned page by slug');
$assert($sharedThree['settings']['brand_name'] === 'Third Website', 'shared key loads the selected page branding');
$assert($sharedThree['settings']['methods']['bkash']['accounts']['personal']['number'] === '01812345678', 'shared key loads the selected page receiving number');
$assert($sharedThree['settings']['brand_name'] === 'Third Website', 'one merchant key does not leak branding between pages');
$orderPathA = pb_checkout_merchant_order_index_path(str_repeat('e', 64), 'TOPUP-1', 'shop-one-01', true);
$orderPathB = pb_checkout_merchant_order_index_path(str_repeat('e', 64), 'TOPUP-1', 'shop-three-03', true);
$legacyOrderPath = pb_checkout_merchant_order_index_path(str_repeat('e', 64), 'TOPUP-1');
$assert($orderPathA !== $orderPathB, 'same order ID on separate Checkout Pages uses separate idempotency index paths');
$assert($legacyOrderPath === 'merchant_orders/' . str_repeat('e', 64) . '/' . hash('sha256', 'TOPUP-1'), 'one-page and legacy order index path remains backward compatible');
$singlePageModernKey = ['hash'=>str_repeat('f',64),'record'=>['checkout_profile_ids'=>['shop-one-01']]];
$singlePageBundle = geteway_profile_for_key($singlePageModernKey);
$assert($singlePageBundle['id'] === 'shop-one-01', 'modern one-page key resolves its assigned page');
$singlePageModernPath = pb_checkout_merchant_order_index_path(str_repeat('f',64), 'TOPUP-1', 'shop-one-01', true);
$assert($singlePageModernPath !== pb_checkout_merchant_order_index_path(str_repeat('f',64), 'TOPUP-1'), 'modern page assignments keep page-scoped order index even with one assigned page');
$statusSelectorRequired = false;
try { geteway_find_session_by_order($sharedKey, 'TOPUP-1'); } catch (InvalidArgumentException $e) { $statusSelectorRequired = strpos($e->getMessage(), 'checkout_page is required') !== false; }
$assert($statusSelectorRequired, 'v1 invoice status lookup rejects ambiguous shared-key page selection');
$assert(strpos((string)file_get_contents(__DIR__ . '/index.php'), 'catch (InvalidArgumentException $e)') !== false, 'API route maps invalid page selector to a client validation response');
$missingSelectorRejected = false;
try { geteway_profile_for_key($sharedKey); }
catch (InvalidArgumentException $e) { $missingSelectorRejected = strpos($e->getMessage(), 'checkout_page is required') !== false; }
$assert($missingSelectorRejected, 'shared key requires explicit checkout_page when multiple pages are assigned');
$unassignedSelectorRejected = false;
try { geteway_profile_for_key($sharedKey, ['checkout_page' => 'shop-two']); }
catch (InvalidArgumentException $e) { $unassignedSelectorRejected = true; }
$assert($unassignedSelectorRejected, 'shared key cannot select a page that is not assigned');
$disabledWithSharedKeyRejected = false;
try { geteway_profile_for_key($sharedKey, ['checkout_page' => 'shop-two']); }
catch (InvalidArgumentException $e) { $disabledWithSharedKeyRejected = true; }
$assert($disabledWithSharedKeyRejected, 'disabled or unassigned pages are not selectable through shared key');

$legacy = geteway_profile_for_key(['hash' => str_repeat('c', 64), 'record' => []]);
$assert(!empty($legacy['legacy']), 'unbound legacy key keeps global checkout compatibility');
$assert(($legacy['settings']['brand_name'] ?? '') === 'Shop One', 'legacy settings fallback loaded');

$payload = pb_checkout_webhook_payload([
    'order_id' => 'ORDER-1', 'invoice_id' => 'ORDER-1', 'amount' => 450,
    'verified_txn_id' => 'NAGAD123456', 'verified_method' => 'nagad',
    'verified_at' => 1790000000, 'description' => 'Test order',
    'metadata' => ['reference' => 'REF-1'], 'external_user_id' => 'USER-1',
    'session_hash_hint' => 'abcdef123456'
], str_repeat('d', 64));
$assert(($payload['type'] ?? '') === 'payment.paid', 'webhook event type');
$assert(($payload['invoice_number'] ?? '') === 'ORDER-1', 'flat invoice number included');
$assert(($payload['trx_status'] ?? '') === 'Success', 'flat transaction status included');
$assert(($payload['trx_id'] ?? '') === 'NAGAD123456', 'flat transaction id included');
$assert((float)($payload['trx_amount'] ?? 0) === 450.0, 'flat amount included');
$assert(($payload['payment_method'] ?? '') === 'nagad', 'flat method included');
$assert(!array_key_exists('customer_email', $payload) && !array_key_exists('customer_mobile', $payload), 'paid webhook omits customer email and phone fields');

$qrSavePost = [
    'qr_enabled' => '1',
    'qr_image_url' => 'https://example.com/real-merchant-qr.png',
    'qr_merchant_name' => 'QR Test Merchant',
    'qr_test_method' => 'bkash',
    'qr_test_sender_id' => 'bKash',
    'bkash_sms_senders' => 'bKash,16247',
    'qr_test_sms_sample' => 'You have received Bangla QR payment Tk 350.00 from 01712345678. TrxID QR123456 at 02/12/2026 21:30.'
];
$qrSavedSettings = pb_checkout_save_from_post($qrSavePost);
$assert(!empty($qrSavedSettings['bangla_qr']['enabled']), 'QR can be enabled only after the incoming provider SMS sample passes server parser validation');
$assert(($qrSavedSettings['bangla_qr']['test_method'] ?? '') === 'bkash' && ($qrSavedSettings['bangla_qr']['test_sender_id'] ?? '') === 'bkash', 'QR sample test records the selected provider and allowlisted exact sender ID');
$assert(strlen((string)($qrSavedSettings['bangla_qr']['test_signature'] ?? '')) === 64 && !array_key_exists('test_sms_sample', $qrSavedSettings['bangla_qr']), 'QR sample test stores a hash, not raw SMS body');
$reuseQrPost = $qrSavePost;
unset($reuseQrPost['qr_test_sms_sample']);
$reuseQrPost['support_phone'] = '01700000000';
$qrReusedSettings = pb_checkout_save_from_post($reuseQrPost, $qrSavedSettings);
$assert(($qrReusedSettings['bangla_qr']['test_signature'] ?? '') === ($qrSavedSettings['bangla_qr']['test_signature'] ?? '') && (int)($qrReusedSettings['bangla_qr']['tested_at'] ?? 0) === (int)($qrSavedSettings['bangla_qr']['tested_at'] ?? 0), 'unrelated Admin edits preserve existing server-side QR test evidence');
$changedQrPost = $reuseQrPost;
$changedQrPost['qr_image_url'] = 'https://example.com/changed-qr.png';
$changedQrRejected = false;
try { pb_checkout_save_from_post($changedQrPost, $qrSavedSettings); } catch (RuntimeException $e) { $changedQrRejected = strpos($e->getMessage(), 'Paste a real incoming QR payment SMS sample again') !== false; }
$assert($changedQrRejected, 'changing QR image invalidates prior parser test evidence and requires a fresh sample');
$GLOBALS['PB_PROFILE_TEST_DATA']['checkout_profiles']['qr-valid01'] = ['enabled'=>true, 'settings'=>$qrSavedSettings];
$qrLoadedSettings = pb_checkout_settings('qr-valid01');
$assert(!empty($qrLoadedSettings['bangla_qr']['enabled']), 'verified QR configuration remains enabled when loaded for a new Checkout Page session');
$legacyQrSettings = pb_checkout_defaults();
$legacyQrSettings['bangla_qr']['enabled'] = true;
$legacyQrSettings['bangla_qr']['image_url'] = 'https://example.com/old-qr.png';
$GLOBALS['PB_PROFILE_TEST_DATA']['checkout_profiles']['qr-legacy01'] = ['enabled'=>true, 'settings'=>$legacyQrSettings];
$legacyQrLoaded = pb_checkout_settings('qr-legacy01');
$assert(empty($legacyQrLoaded['bangla_qr']['enabled']), 'pre-existing QR config without parser test evidence is disabled safely');
$badQrPost = $qrSavePost;
$badQrPost['qr_test_sms_sample'] = 'Money received. Amount Tk 350.00. TrxID NOTQR123';
$badQrRejected = false;
try { pb_checkout_save_from_post($badQrPost); } catch (RuntimeException $e) { $badQrRejected = strpos($e->getMessage(), 'did not parse as a complete incoming Bangla QR payment') !== false; }
$assert($badQrRejected, 'QR cannot be enabled with an SMS sample that is not parsed as incoming Bangla QR credit');

$admin = file_get_contents(__DIR__ . '/index.php');
$routes = file_get_contents(__DIR__ . '/geteway.php');
$rewrite = file_get_contents(__DIR__ . '/htaccess.conf');
$assert(strpos((string)$admin, 'create_checkout_page') !== false, 'Admin can create checkout pages');
$assert(strpos((string)$admin, 'update_checkout_page') !== false, 'Admin can update checkout pages');
$assert(strpos((string)$admin, 'toggle_checkout_page') !== false, 'Admin can enable or disable checkout pages');
$assert(strpos((string)$admin, 'bind_merchant_key_page') !== false, 'PBM key can be assigned to a checkout page');
$assert(strpos((string)$admin, 'checkout_profile_ids[]') !== false, 'Admin supports assigning one PBM key to multiple pages');
$assert(strpos((string)$admin, 'checkout_page') !== false, 'Admin documents the per-request Checkout Page selector');
$assert(strpos((string)$routes, 'checkout_page is required') !== false, 'API rejects ambiguous selection when multiple pages are assigned');
$assert(strpos((string)$admin, 'Checkout Pages') !== false, 'Admin has Checkout Pages management view');
$assert(str_contains((string)$admin, 'name="support_phone"') && str_contains((string)$admin, 'name="support_whatsapp"') && str_contains((string)$admin, 'name="support_email"'), 'Admin page editor can change merchant support numbers and contacts');
$assert(str_contains((string)$admin, '<?=h($accountType)?>_number') && str_contains((string)$admin, '<?=h($accountType)?>_holder_name'), 'Admin can update receiver numbers for each provider/account type');
$assert(strpos((string)$routes, "api/geteway/transaction-status") !== false, 'v1 transaction-status route exists');
$assert(strpos((string)$routes, "api/geteway/v2/transaction-status") !== false, 'v2 transaction-status route exists');
$assert(strpos((string)$routes, "api/geteway/cancel-payment") !== false, 'cancel-payment route exists');
$assert(strpos((string)$rewrite, 'checkout/([a-z0-9]') !== false, 'Apache rewrite supports page-specific checkout path');

echo 'PASS: ' . $checks . ' checkout profile, multi-site, webhook and route assertions.' . PHP_EOL;
