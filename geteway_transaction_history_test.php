<?php
declare(strict_types=1);

class HistoryResponse extends RuntimeException {
    public int $httpStatus;
    public array $payload;
    public function __construct(int $status, array $payload) {
        parent::__construct('Captured API response');
        $this->httpStatus = $status;
        $this->payload = $payload;
    }
}

$GLOBALS['HISTORY_TEST_DATA'] = [];
$GLOBALS['HISTORY_TEST_WRITES'] = [];
$GLOBALS['HISTORY_TEST_QUERY'] = [];
$GLOBALS['HISTORY_TEST_ROWS'] = [];
function pb_checkout_json(int $status, array $data): void { throw new HistoryResponse($status, $data); }
function header_value(string $name): string { return strtoupper($name) === 'X-API-KEY' ? 'PBM_HISTORY_TEST' : ''; }
function verification_key_record(string $raw): array {
    if ($raw !== 'PBM_HISTORY_TEST') throw new RuntimeException('Unexpected API key');
    return ['hash'=>str_repeat('a', 64),'record'=>[
        'active'=>true,'merchant_api_enabled'=>true,'checkout_profile_ids'=>['shop-one-0001','shop-two-0002'],
        'rate_limit_per_min'=>6000
    ]];
}
function enforce_key_rate_limit(string $scope, string $hash, int $limit, int $default, string $label): void {}
function fb_get(string $path): array {
    $node = $GLOBALS['HISTORY_TEST_DATA'];
    foreach (explode('/', trim($path, '/')) as $part) {
        if (!is_array($node) || !array_key_exists($part, $node)) return [];
        $node = $node[$part];
    }
    return is_array($node) ? $node : [];
}
function fb_query(string $path, array $query): array {
    $GLOBALS['HISTORY_TEST_QUERY'] = ['path'=>$path,'query'=>$query];
    return $GLOBALS['HISTORY_TEST_ROWS'];
}
function fb_create_only(string $path, array $record): bool {
    $GLOBALS['HISTORY_TEST_WRITES'][$path] = $record;
    return true;
}
function fb_write(string $method, string $path, $record, float $timeoutSeconds = 12.0): void {
    $GLOBALS['HISTORY_TEST_WRITES'][$path] = array_merge($GLOBALS['HISTORY_TEST_WRITES'][$path] ?? [], (array)$record);
}
function pb_checkout_settings(string $profileId = ''): array {
    return $GLOBALS['HISTORY_TEST_DATA']['checkout_profiles'][$profileId]['settings'] ?? ['enabled'=>true];
}
require_once __DIR__ . '/geteway.php';

$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    $checks++;
    if (!$condition) { fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL); exit(1); }
};

$GLOBALS['HISTORY_TEST_DATA']['checkout_profiles'] = [
    'shop-one-0001'=>['id'=>'shop-one-0001','slug'=>'shop-one','name'=>'Shop One','enabled'=>true,'settings'=>['enabled'=>true]],
    'shop-two-0002'=>['id'=>'shop-two-0002','slug'=>'shop-two','name'=>'Shop Two','enabled'=>true,'settings'=>['enabled'=>true]]
];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['limit'=>'20'];
try { geteway_api_transaction_history(); $missingSelectorRejected = false; } catch (HistoryResponse $response) { $missingSelectorRejected = $response->httpStatus === 422; }
$assert($missingSelectorRejected, 'multi-page history requires an assigned checkout_page selector');
$base = '1797000000_';
$GLOBALS['HISTORY_TEST_ROWS'] = [
    $base . str_repeat('a',64)=>['merchant_key_hash'=>str_repeat('a',64),'checkout_profile_id'=>'shop-one-0001','order_id'=>'ORDER-1','user_id'=>'USER-1','amount'=>100,'currency'=>'BDT','status'=>'pending','payment_status'=>'open','created_at'=>1797000000],
    '1797000001_' . str_repeat('b',64)=>['merchant_key_hash'=>str_repeat('a',64),'checkout_profile_id'=>'shop-one-0001','order_id'=>'ORDER-2','user_id'=>'USER-2','amount'=>200,'currency'=>'BDT','status'=>'completed','payment_status'=>'paid','payment_method'=>'bkash','transaction_id'=>'BKS123456','created_at'=>1797000001],
    '1797000002_' . str_repeat('c',64)=>['merchant_key_hash'=>str_repeat('a',64),'checkout_profile_id'=>'shop-one-0001','order_id'=>'ORDER-3','user_id'=>'USER-3','amount'=>300,'currency'=>'BDT','status'=>'pending','payment_status'=>'open','created_at'=>1797000002],
    '1797000003_' . str_repeat('d',64)=>['merchant_key_hash'=>str_repeat('a',64),'checkout_profile_id'=>'shop-two-0002','order_id'=>'OTHER-1','user_id'=>'OTHER-USER','amount'=>400,'currency'=>'BDT','status'=>'completed','payment_status'=>'paid','created_at'=>1797000003]
];

$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['checkout_page'=>'shop-one','limit'=>'2'];
try { geteway_api_transaction_history(); } catch (HistoryResponse $response) { $first = $response; }
$assert(isset($first) && $first->httpStatus === 200, 'history endpoint returns HTTP 200');
$assert(($first->payload['count'] ?? 0) === 2, 'history returns requested page size');
$assert(($first->payload['items'][0]['order_id'] ?? '') === 'ORDER-3', 'history is newest first');
$assert(($first->payload['items'][1]['order_id'] ?? '') === 'ORDER-2', 'history keeps the next newest matching page record');
$assert(($first->payload['has_more'] ?? false) === true, 'page-scoped history excludes another assigned page and detects older records');
$assert(($GLOBALS['HISTORY_TEST_QUERY']['path'] ?? '') === 'merchant_payment_history/' . str_repeat('a',64) . '/shop-one-0001', 'history query is isolated by PBM key and Checkout Page');
$assert(($GLOBALS['HISTORY_TEST_QUERY']['query']['orderBy'] ?? '') === '"$key"', 'history query uses stable chronological Firebase keys');

$_GET = ['checkout_page'=>'shop-one','limit'=>'1'];
try { geteway_api_transaction_history(); } catch (HistoryResponse $response) { $second = $response; }
$assert(($second->payload['items'][0]['order_id'] ?? '') === 'ORDER-3', 'history cursor page begins at newest record');
$assert(($second->payload['has_more'] ?? false) === true, 'history indicates older records remain');
$cursor = (string)($second->payload['next_cursor'] ?? '');
$assert((bool)preg_match('/^[0-9]{10}_[a-f0-9]{64}$/', $cursor), 'history returns a safe opaque cursor');
$_GET = ['checkout_page'=>'shop-one','limit'=>'2','before'=>$cursor];
try { geteway_api_transaction_history(); } catch (HistoryResponse $response) { $third = $response; }
$assert(($GLOBALS['HISTORY_TEST_QUERY']['query']['endAt'] ?? '') === '"' . $cursor . '"', 'history uses cursor pagination rather than reading full history');
$assert(count($third->payload['items'] ?? []) === 2 && ($third->payload['items'][0]['order_id'] ?? '') === 'ORDER-2', 'next history page does not repeat cursor record or leak other page records');

$path = geteway_merchant_history_path(str_repeat('f',64), 'shop-one-0001');
$assert($path === 'merchant_payment_history/' . str_repeat('f',64) . '/shop-one-0001', 'merchant history index path is PBM/page scoped');
$entry = geteway_merchant_history_entry_key(1797000000, str_repeat('1',64));
$assert((bool)preg_match('/^[0-9]{10}_[a-f0-9]{64}$/', $entry), 'history entry keys are lexicographically time-sortable');
$writePpId = str_repeat('e',64);
geteway_write_merchant_history(['merchant_key_hash'=>str_repeat('f',64),'checkout_profile_id'=>'shop-one-0001','checkout_profile_slug'=>'shop-one','order_id'=>'ORDER-WRITE','user_id'=>'USER-WRITE','amount'=>450,'currency'=>'BDT','status'=>'completed','payment_status'=>'paid','verified_method'=>'bkash','verified_txn_id'=>'BKS123456','created_at'=>1797000005,'verified_at'=>1797000010], $writePpId);
$writtenPath = geteway_merchant_history_path(str_repeat('f',64),'shop-one-0001') . '/' . geteway_merchant_history_entry_key(1797000005,$writePpId);
$writtenRecord = $GLOBALS['HISTORY_TEST_WRITES'][$writtenPath] ?? [];
$assert(($writtenRecord['user_id'] ?? '') === 'USER-WRITE' && ($writtenRecord['status'] ?? '') === 'completed', 'history index stores merchant user and verified status');
$assert(!array_key_exists('pp_id',$writtenRecord) && !array_key_exists('session_token',$writtenRecord), 'history index never stores plaintext payment/session token');
$normalized = geteway_normalize_create_body(['order_id'=>'ORDER-9']);
$assert(($normalized['user_id'] ?? '') === '', 'missing external user ID is not silently replaced with order ID');

$routes = (string)file_get_contents(__DIR__ . '/index.php');
$geteway = (string)file_get_contents(__DIR__ . '/geteway.php');
$assert(strpos($geteway, "api/geteway/transaction-history") !== false, 'transaction history route is registered');
$assert(strpos($routes, "merchant_payment_history") !== false || strpos($geteway, "merchant_payment_history") !== false, 'merchant history index is present in backend');
$assert(strpos($routes, "'merchant_payment_history','system_logs'") !== false, 'Admin Firebase Data tab allows transaction history node');

echo 'PASS: ' . $checks . ' merchant transaction-history, multi-page isolation, pagination and explicit user identity assertions.' . PHP_EOL;
