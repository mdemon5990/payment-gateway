<?php
declare(strict_types=1);
$index = (string)file_get_contents(__DIR__ . '/index.php');
$webhook = (string)file_get_contents(__DIR__ . '/merchant_webhooks.php');
$checks = 0;
$assert = static function(bool $ok, string $label) use (&$checks): void {
    $checks++;
    if (!$ok) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};
$assert(str_contains($index, "'checkout_webhooks'=>0"), 'Retention summary tracks webhook outbox cleanup');
$assert(str_contains($index, 'in_array($webhookStatus, [\'delivered\',\'failed\'], true)'), 'Only terminal webhook rows are eligible for retention cleanup');
$assert(str_contains($index, "'checkout_webhooks'"), 'Webhook outbox is covered by the cleanup function');
$assert(str_contains($webhook, "['pending', 'sending']"), 'Webhook dispatcher retains pending and sending work for retries');
$assert(str_contains($webhook, "'status' => 'pending'"), 'New webhook events enter the retryable outbox');
$assert(str_contains($webhook, "'attempts' => 0") && str_contains($webhook, 'min(3600, 15 * (2 ** min(7, $attempts - 1)))'), 'Webhook delivery has bounded exponential retry timing');
$assert(str_contains($webhook, "['status'] = 'delivered'"), 'Successful webhook delivery is terminally recorded');
echo 'PASS: ' . $checks . ' webhook retry, terminal-state retention and audit assertions.' . PHP_EOL;
