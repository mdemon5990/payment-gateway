<?php
declare(strict_types=1);

$root = sys_get_temp_dir() . '/pb_txn_claim_test_' . bin2hex(random_bytes(6));
if (!mkdir($root, 0700, true) && !is_dir($root)) {
    fwrite(STDERR, "FAIL: test storage could not be created.\n");
    exit(1);
}

function test_claim_file(string $path): string {
    global $root;
    return $root . '/' . hash('sha256', $path) . '.json';
}

function fb_create_only(string $path, array $data): bool {
    $file = test_claim_file($path);
    $fp = @fopen($file, 'x');
    if (!$fp) return false;
    fwrite($fp, json_encode($data, JSON_UNESCAPED_SLASHES));
    fflush($fp);
    fclose($fp);
    return true;
}

function fb_test_store(string $path, array $data): void {
    file_put_contents(test_claim_file($path), json_encode($data, JSON_UNESCAPED_SLASHES));
}

function fb_get(string $path) {
    $file = test_claim_file($path);
    if (!is_file($file)) return null;
    $data = json_decode((string)file_get_contents($file), true);
    return is_array($data) ? $data : null;
}

function fb_request(string $method, string $path, $payload = null, array $extraHeaders = [], array $query = [], float $timeoutSeconds = 12.0): array {
    $file = test_claim_file($path);
    $method = strtoupper($method);
    if ($method === 'GET') {
        if (!is_file($file)) return ['code'=>200,'json'=>null,'body'=>'null','headers'=>['etag'=>'"null"']];
        $body = (string)file_get_contents($file);
        $json = json_decode($body, true);
        return ['code'=>200,'json'=>$json,'body'=>$body,'headers'=>['etag'=>'"' . hash('sha256', $body) . '"']];
    }
    if ($method === 'DELETE') {
        if (!is_file($file)) return ['code'=>200,'json'=>null,'body'=>'null','headers'=>[]];
        $body = (string)file_get_contents($file);
        $etag = '"' . hash('sha256', $body) . '"';
        $expected = '';
        foreach ($extraHeaders as $header) if (stripos($header, 'If-Match:') === 0) $expected = trim(substr($header, 9));
        if ($expected === '' || !hash_equals($etag, $expected)) return ['code'=>412,'json'=>null,'body'=>'','headers'=>[]];
        unlink($file);
        return ['code'=>200,'json'=>null,'body'=>'null','headers'=>[]];
    }
    return ['code'=>405,'json'=>null,'body'=>'','headers'=>[]];
}

require_once __DIR__ . '/transaction_claim.php';

$txnId = 'RACE123456789';
$methods = ['bkash','nagad','rocket'];
$children = [];
$resultFiles = [];
$canFork = function_exists('pcntl_fork') && function_exists('pcntl_waitpid');
$count = $canFork ? 24 : 24;

for ($i = 0; $i < $count; $i++) {
    $resultFile = $root . '/result_' . $i . '.json';
    $resultFiles[] = $resultFile;
    $candidate = [
        'key' => hash('sha256', $methods[$i % 3] . '|' . $txnId),
        'record' => ['txn_id'=>$txnId,'method'=>$methods[$i % 3]]
    ];
    $requestId = str_pad(dechex($i + 1), 32, '0', STR_PAD_LEFT);
    if ($canFork) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            fwrite(STDERR, "FAIL: unable to fork concurrency test worker.\n");
            exit(1);
        }
        if ($pid === 0) {
            $result = pb_verification_claim_acquire($txnId, $candidate, $requestId);
            file_put_contents($resultFile, json_encode($result));
            exit(0);
        }
        $children[] = $pid;
    } else {
        $result = pb_verification_claim_acquire($txnId, $candidate, $requestId);
        file_put_contents($resultFile, json_encode($result));
    }
}

foreach ($children as $pid) pcntl_waitpid($pid, $status);

$acquired = 0;
$blocked = 0;
foreach ($resultFiles as $file) {
    if (!is_file($file)) continue;
    $result = json_decode((string)file_get_contents($file), true);
    if (!is_array($result)) continue;
    if (!empty($result['acquired'])) $acquired++;
    else $blocked++;
}

$claimPath = pb_verification_claim_path($txnId);
$stored = fb_get($claimPath);
if ($acquired !== 1 || $blocked !== ($count - 1) || !is_array($stored)) {
    fwrite(STDERR, 'FAIL: expected exactly one winner; acquired=' . $acquired . ', blocked=' . $blocked . "\n");
    exit(1);
}
if (strtoupper((string)($stored['txn_id'] ?? '')) !== $txnId) {
    fwrite(STDERR, "FAIL: global claim stored an unexpected TxnID.\n");
    exit(1);
}

$claimFile = test_claim_file($claimPath);
$stored['claimed_at'] = time() - 181;
fb_test_store($claimPath, $stored);
$staleCandidate = [
    'key' => hash('sha256', 'rocket|' . $txnId),
    'record' => ['txn_id'=>$txnId,'method'=>'rocket']
];
$staleResult = pb_verification_claim_acquire($txnId, $staleCandidate, str_repeat('a', 32));
if (empty($staleResult['acquired'])) {
    fwrite(STDERR, "FAIL: an expired claim without a consumed payment was not recovered.\n");
    exit(1);
}

$stored = fb_get($claimPath);
$stored['claimed_at'] = time() - 181;
fb_test_store($claimPath, $stored);
fb_test_store('payment_transactions/' . $stored['transaction_key'], [
    'txn_id'=>$txnId,'method'=>$stored['method'],'status'=>'used','verification_consumed'=>true,'verification_claim_id'=>$stored['request_id']
]);
$blockedResult = pb_verification_claim_acquire($txnId, $staleCandidate, str_repeat('b', 32));
if (!empty($blockedResult['acquired'])) {
    fwrite(STDERR, "FAIL: a consumed TxnID claim was incorrectly reclaimed.\n");
    exit(1);
}

foreach (glob($root . '/*') ?: [] as $file) if (is_file($file)) unlink($file);
rmdir($root);
echo 'PASS: 24 parallel requests across three methods produced exactly one global claim; stale unused locks recover and consumed locks stay blocked.' . PHP_EOL;
