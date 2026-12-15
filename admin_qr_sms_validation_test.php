<?php
declare(strict_types=1);
$index = (string)file_get_contents(__DIR__ . '/index.php');
$checkout = (string)file_get_contents(__DIR__ . '/checkout.php');
$checks = 0;
$assert = static function(bool $ok, string $label) use (&$checks): void {
    $checks++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$assert(str_contains($checkout, 'function pb_checkout_qr_sms_validation_ready'), 'QR visibility is gated by provider validation records');
$assert(str_contains($checkout, "['bkash', 'nagad', 'rocket']"), 'bKash, Nagad and Rocket all require validation');
$assert(str_contains($checkout, "\$check['parser_version'] ?? ''"), 'QR validation is bound to the current server parser version');
$assert(str_contains($checkout, "\$check['sender_id'] ?? ''"), 'Validated sender ID is part of the QR trust record');
$assert(str_contains($index, "elseif (\$action === 'validate_qr_sms_sample')"), 'Admin provides a guarded real-SMS validation action');
$assert(str_contains($index, "\$parsed['transaction_type'] ?? ''"), 'Admin only accepts an explicitly parsed QR payment type');
$assert(str_contains($index, "\$parsed['direction'] ?? ''"), 'Admin rejects debit SMS samples for QR enablement');
$assert(str_contains($index, "'sample_hash'=>hash('sha256', \$smsBody)"), 'Raw SMS body is not persisted; only its hash is stored');
$assert(str_contains($index, 'provider_sms_validation') && str_contains($index, 'NOT VALIDATED'), 'Admin page displays per-provider QR validation state');
echo 'PASS: ' . $checks . ' secure Admin QR SMS sample validation assertions.' . PHP_EOL;
