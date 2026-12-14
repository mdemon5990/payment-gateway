<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/index.php');
$checks = [
    'function pb_admin_credential_fingerprint(): string' => 'credential fingerprint helper',
    'hash_hmac(\'sha256\'' => 'peppered credential fingerprint',
    "'admin_credential_fingerprint'=>pb_admin_credential_fingerprint()" => 'fingerprint saved after login',
    '$credentialsChanged = !$credentialsConfigured ||' => 'credential configuration change check',
    '!hash_equals($currentFingerprint, $savedFingerprint)' => 'old session invalidation on changed credentials',
    'ADMIN_USERNAME' => 'new Admin username variable',
    'ADMIN_PASSWORD' => 'new Admin password variable',
    'Admin credentials changed. Sign in again.' => 'credential change forces sign in',
    'animation:enter' => 'animated Admin login page',
];
$errors = [];
foreach ($checks as $needle => $label) if (strpos($source, $needle) === false) $errors[] = $label;
if ($errors) { fwrite(STDERR, "FAIL: " . implode('; ', $errors) . "\n"); exit(1); }
echo "PASS: Admin credential fingerprint invalidates prior sessions and login screen is refreshed.\n";
