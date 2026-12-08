<?php

define('PB_BOOTSTRAPPED', true);
function u_lower(string $value): string { return strtolower($value); }
function u_substr(string $value, int $start, ?int $length = null): string { return function_exists('mb_substr') ? mb_substr($value, $start, $length, 'UTF-8') : ($length === null ? substr($value, $start) : substr($value, $start, $length)); }
function fb_get(string $path) { return null; }
require_once __DIR__ . '/checkout.php';

$cases = [
    ['01712345678', '01712345678'],
    ['+8801712345678', '01712345678'],
    ['+880 1712-345678', '01712345678'],
    ['00880 1712 345678', '01712345678'],
    ['০১৭১২৩৪৫৬৭৮', '01712345678'],
    ['SIM 1: +880 1712-345678', '01712345678'],
    ['SIM 2 - 017 1234 5678', '01712345678'],
    ['SIM 1', ''],
    ['01212345678', ''],
    ['12345', '']
];
$failures = [];
foreach ($cases as $i => $case) {
    $actual = pb_checkout_normalize_bd_mfs_number($case[0]);
    if ($actual !== $case[1]) $failures[] = 'Number fixture ' . ($i + 1) . ' expected ' . $case[1] . ' got ' . $actual;
}
$post = [
    'checkout_enabled' => '1',
    'nagad_enabled' => '1',
    'nagad_personal_enabled' => '1',
    'nagad_personal_number' => '০১৭ ১২৩৪৫৬৭৮',
    'nagad_personal_collector_sim_number' => 'SIM 1: +880 1712-345678'
];
try {
    $saved = pb_checkout_save_from_post($post);
    $account = $saved['methods']['nagad']['accounts']['personal'];
    if (($account['number'] ?? '') !== '01712345678') $failures[] = 'Nagad recipient number was not normalized.';
    if (($account['collector_sim_number'] ?? '') !== '01712345678') $failures[] = 'Nagad collector SIM number was not normalized.';
} catch (Throwable $e) {
    $failures[] = 'Valid Nagad checkout settings were rejected: ' . $e->getMessage();
}
$post['nagad_personal_collector_sim_number'] = 'SIM 1';
try {
    $saved = pb_checkout_save_from_post($post);
    if (($saved['methods']['nagad']['accounts']['personal']['collector_sim_number'] ?? '') !== '') $failures[] = 'Invalid optional collector SIM value was not cleared.';
} catch (Throwable $e) {
    $failures[] = 'Invalid optional collector SIM value blocked Hosted Checkout: ' . $e->getMessage();
}
if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo 'PASS: 10 BD MFS number formats and Nagad optional collector SIM settings.' . PHP_EOL;
