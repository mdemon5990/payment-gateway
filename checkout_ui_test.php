<?php
declare(strict_types=1);

$checkout = (string)file_get_contents(__DIR__ . '/checkout.php');
$admin = (string)file_get_contents(__DIR__ . '/index.php');
$routes = (string)file_get_contents(__DIR__ . '/geteway.php');
$assertions = 0;
$assert = static function (bool $ok, string $label) use (&$assertions): void {
    $assertions++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};

// Reference-layout contract: header, brand, support/details tabs, provider strip,
// account choices and a sticky mobile payment action.
$assert(str_contains($checkout, '<div class="topbar">') && str_contains($checkout, 'id="openCancel"'), 'checkout has the reference top bar and cancel action');
$assert(str_contains($checkout, 'class="brand-area"') && str_contains($checkout, 'class="merchant-logo"'), 'checkout has dynamic merchant brand and logo');
$assert(str_contains($checkout, 'data-tab="supportSection"') && str_contains($checkout, 'data-tab="transactionsSection"'), 'support and details tabs are present');
$assert(str_contains($checkout, 'মোবাইল ব্যাংকিং · Mobile Banking') && str_contains($checkout, 'id="mobile_banking"'), 'blue mobile banking section is present');
$assert(str_contains($checkout, 'data-method="<?=h($method)?>"') && str_contains($checkout, 'class="account-choice"'), 'provider and receiving-account cards are rendered from page settings');
$assert(str_contains($checkout, 'id="payDock"') && str_contains($checkout, 'position:fixed'), 'mobile payment action stays fixed at the bottom');
$assert(str_contains($checkout, 'id="accountHolderName"') && str_contains($checkout, 'id="copyNumber"') && str_contains($checkout, 'id="copyAmount"'), 'receiver holder name and copy actions are available');
$assert(str_contains($checkout, 'id="qrProvider"') && str_contains($checkout, 'id="zoomQr"') && str_contains($checkout, 'id="saveQr"'), 'static QR option includes provider selection and image controls');
$assert(str_contains($checkout, 'id="terminalState"') && str_contains($checkout, "showTerminal('paid')") && str_contains($checkout, "showTerminal(initialStatus)") && str_contains($checkout, "showTerminal('cancelled')"), 'paid, expired and cancelled have distinct terminal views');
$assert(str_contains($checkout, 'এই Checkout আপনার ফোন নম্বর, ইমেইল, WhatsApp') && str_contains($checkout, 'never share your PIN or OTP'), 'checkout explains privacy and warns against PIN/OTP sharing');

// Same URL serves the rendered page, status polling, verify and cancel actions.
$assert(str_contains($checkout, 'var paymentResourceUrl=window.location.pathname+window.location.search'), 'checkout derives its own unique payment URL for actions');
$assert(str_contains($checkout, "headers[checkoutActionHeader]='status'") && str_contains($checkout, "'X-PB-Checkout-Action':'verify'") && str_contains($checkout, "'X-PB-Checkout-Action':'cancel'"), 'status, verify and cancel are routed through the same payment URL');
$assert(!str_contains($checkout, "fetch('/api/checkout/verify'") && !str_contains($checkout, "fetch('/api/checkout/public-status?session_id='"), 'customer page does not depend on separate public status/verify URLs');
$assert(str_contains($checkout, 'verifyRequestInFlight') && str_contains($checkout, 'statusOnlyRetry=false;stopPolling();restoreVerifyButton();'), 'verify requests are de-duplicated and final errors permit a fresh attempt');
$assert(str_contains($checkout, 'function updateVerifyButtonState()') && str_contains($checkout, 'document.getElementById(\'txnId\').addEventListener(\'input\',updateVerifyButtonState)') && str_contains($checkout, 'var validTxn=/^[A-Z0-9_-]{4,100}$/i.test(txn)'), 'verify stays disabled until a valid TrxID is entered');
$assert(str_contains($checkout, 'var qrReady=!selected||selected.method!==\'bangla_qr\'||!!document.getElementById(\'qrProvider\').value'), 'QR verify stays disabled until a provider is selected');
$assert(str_contains($checkout, "headers[checkoutActionHeader]='status'") && str_contains($checkout, 'statusOnlyRetry=true;verifyButton.disabled=false;'), 'retry action checks existing session state rather than creating another payment');
$assert(str_contains($checkout, 'pollIntervalMs=<?=max(500,min(3000,(int)($snapshot[\'poll_interval_ms\']??500)))?>') && str_contains($checkout, 'verifyWaitSeconds=<?=max(0,min(60,(int)($snapshot[\'wait_seconds\']??10)))?>'), 'checkout polling values come from the immutable page snapshot');
$assert(str_contains($checkout, 'window.location.assign(returnLinkUrl)') && str_contains($checkout, "result.data.status==='paid'"), 'merchant return is permitted only after a server-confirmed paid state');
$assert(str_contains($checkout, '@media(min-width:700px)') && str_contains($checkout, '@media(max-width:430px)'), 'responsive phone and desktop layouts are present');
$assert(str_contains($checkout, '\'support_phone\' => (string)') && str_contains($checkout, '\'support_whatsapp\' => (string)') && str_contains($checkout, '\'support_email\' => (string)'), 'merchant support information is copied into each session snapshot');
$assert(str_contains($checkout, "'home_url'") && str_contains($checkout, "'available_options'") && str_contains($checkout, '$options'), 'brand home link and configured receiving accounts are snapshotted per payment');

// Admin controls and merchant integration.
$assert(str_contains($admin, 'class="page-editor"') && str_contains($admin, 'name="brand_name"') && str_contains($admin, 'name="logo_url"'), 'Admin can edit checkout brand and logo per page');
$assert(str_contains($admin, 'name="home_url"') && str_contains($admin, 'name="support_phone"') && str_contains($admin, 'name="support_whatsapp"') && str_contains($admin, 'name="support_email"'), 'Admin can edit home and merchant support contacts');
$assert(str_contains($admin, '<?=h($accountType)?>_number') && str_contains($admin, '<?=h($accountType)?>_holder_name'), 'Admin can update Personal/Agent receiver names and numbers');
$assert(str_contains($admin, 'SMS sender IDs (comma separated)') && str_contains($admin, 'Validate real provider SMS samples before enabling this option') && str_contains($admin, 'name="qr_test_sms_sample"') && str_contains($admin, 'name="qr_test_sender_id"'), 'Admin can maintain provider sender allowlists and sees QR validation warning');
$assert(str_contains($admin, 'class="page-index"') && str_contains($admin, 'Edit logo, numbers &amp; methods'), 'Admin lists independently editable checkout pages');
$assert(str_contains($admin, 'api/geteway/test-request') && str_contains($admin, 'X-PB-Checkout-Action: status'), 'Admin shows API test and live checkout status instructions');
$assert(str_contains($routes, "api/geteway/transaction-status") && str_contains($routes, 'payment_url'), 'Merchant API creates a unique customer payment URL and status endpoint');
$assert(str_contains($routes, 'checkout_page is required'), 'shared API key must select the intended checkout profile');

// Customer contact data is discarded; only merchant support contacts remain page configuration.
$assert(str_contains($routes, 'customer_email') && str_contains($routes, 'customer_mobile') && str_contains($routes, 'unset($body'), 'legacy customer phone/email fields are discarded at the API boundary');
$assert(!str_contains($checkout, "'customer_email' => \$customerEmail") && !str_contains($checkout, "'customer_mobile' => \$customerMobile"), 'checkout session snapshot does not store customer contact fields');

echo 'PASS: ' . $assertions . ' checkout reference UI, verification state, page editor, privacy and merchant API assertions.' . PHP_EOL;
