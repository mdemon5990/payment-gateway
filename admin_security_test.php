<?php
declare(strict_types=1);
$source = file_get_contents(__DIR__ . '/index.php');
if (!is_string($source)) { fwrite(STDERR, "FAIL: cannot read index.php\n"); exit(1); }
$checks = [
    "const APP_PACKAGE_NAME = 'Payment.geteway.com';" => 'fixed package name',
    'const API_RATE_LIMIT_HARD_MAX_PER_MINUTE = 6000;' => '6000 hard cap',
    'const API_RATE_LIMIT_DEFAULT_PER_MINUTE = 6000;' => 'verification default',
    'const APP_RATE_LIMIT_DEFAULT_PER_MINUTE = 6000;' => 'app default',
    "function pb_admin_username(): string { return envv('ADMIN_USERNAME'); }" => 'ADMIN_USERNAME ENV',
    "function pb_admin_password(): string { return envv('ADMIN_PASSWORD'); }" => 'ADMIN_PASSWORD ENV',
    '$loginCsrfOk = hash_equals(' => 'login CSRF check',
    "header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');" => 'admin no-store cache',
    "'samesite' => 'Strict'" => 'strict session cookie',
    '($now - $lastSeen) > 1800' => '30 minute idle timeout',
    '($now - $created) > 43200' => '12 hour absolute timeout',
];
$failed = [];
foreach ($checks as $needle => $label) if (strpos($source, $needle) === false) $failed[] = $label;
foreach (["envv('PB_ADMIN_USERNAME'", "envv('PB_ADMIN_PASSWORD'", "envv('PB_ANDROID_PACKAGE_NAME'", "envv('PB_API_MAX_REQUESTS_PER_MINUTE'", "envv('PB_API_DEFAULT_RATE_LIMIT_PER_MINUTE'", "envv('PB_APP_DEFAULT_RATE_LIMIT_PER_MINUTE'"] as $needle) {
    if (strpos($source, $needle) !== false) $failed[] = 'obsolete ENV reference remains: ' . $needle;
}
$dockerignorePath = __DIR__ . '/.dockerignore';
$dockerignore = is_file($dockerignorePath) ? file_get_contents($dockerignorePath) : false;
if (!is_string($dockerignore)) $failed[] = 'missing .dockerignore; the Docker build context must use the approved file allowlist';
elseif (strpos($dockerignore, '!rate_limit.php') === false) $failed[] = '.dockerignore must include rate_limit.php';
if ($failed) { fwrite(STDERR, "FAIL: " . implode('; ', $failed) . "\n"); exit(1); }
echo "PASS: fixed source configuration, ADMIN ENV names, protected Admin session, CSRF, idle expiry and Docker context files.\n";
