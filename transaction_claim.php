<?php
declare(strict_types=1);

function pb_verification_claim_path(string $txnId): string {
    return 'verification_txn_claims/' . hash('sha256', strtoupper(trim($txnId)));
}

function pb_verification_claim_consumed(array $record): bool {
    return !empty($record['verification_consumed']) || in_array(strtolower((string)($record['status'] ?? '')), ['used', 'success', 'verified', 'refunded'], true);
}

function pb_verification_claim_acquire(string $txnId, array $candidate, string $requestId): array {
    $path = pb_verification_claim_path($txnId);
    $candidateKey = strtolower((string)($candidate['key'] ?? ''));
    if (!preg_match('/^[a-f0-9]{64}$/', $candidateKey)) throw new RuntimeException('Invalid canonical transaction key for verification claim.');
    $claim = [
        'txn_id' => strtoupper(trim($txnId)),
        'method' => strtolower((string)($candidate['record']['method'] ?? '')),
        'transaction_key' => $candidateKey,
        'request_id' => $requestId,
        'status' => 'processing',
        'claimed_at' => time()
    ];
    if (fb_create_only($path, $claim)) return ['acquired' => true, 'path' => $path, 'claim' => $claim];
    $read = fb_request('GET', $path, null, ['X-Firebase-ETag: true']);
    if ($read['code'] < 200 || $read['code'] >= 300) throw new RuntimeException('Could not read the global TxnID verification claim.');
    $existing = is_array($read['json']) ? $read['json'] : [];
    if (!$existing) {
        if (fb_create_only($path, $claim)) return ['acquired' => true, 'path' => $path, 'claim' => $claim];
        $read = fb_request('GET', $path, null, ['X-Firebase-ETag: true']);
        if ($read['code'] < 200 || $read['code'] >= 300 || !is_array($read['json'])) throw new RuntimeException('Global TxnID claim changed while acquiring it.');
        $existing = $read['json'];
    }
    $claimedAt = (int)($existing['claimed_at'] ?? 0);
    if ($claimedAt > 0 && time() - $claimedAt >= 180) {
        $oldKey = strtolower((string)($existing['transaction_key'] ?? ''));
        $oldRequest = (string)($existing['request_id'] ?? '');
        $oldConsumed = false;
        if (preg_match('/^[a-f0-9]{64}$/', $oldKey)) {
            $oldRecord = fb_get('payment_transactions/' . $oldKey);
            if (is_array($oldRecord)) {
                $oldConsumed = pb_verification_claim_consumed($oldRecord)
                    || ($oldRequest !== '' && hash_equals((string)($oldRecord['verification_claim_id'] ?? ''), $oldRequest));
            }
        }
        if (!$oldConsumed) {
            $etag = (string)($read['headers']['etag'] ?? '');
            if ($etag !== '') {
                $deleted = fb_request('DELETE', $path, null, ['If-Match: ' . $etag]);
                if ($deleted['code'] >= 200 && $deleted['code'] < 300) {
                    if (fb_create_only($path, $claim)) return ['acquired' => true, 'path' => $path, 'claim' => $claim];
                    $read = fb_request('GET', $path, null, ['X-Firebase-ETag: true']);
                    if ($read['code'] >= 200 && $read['code'] < 300 && is_array($read['json'])) $existing = $read['json'];
                }
            }
        }
    }
    return ['acquired' => false, 'path' => $path, 'claim' => $existing];
}

function pb_verification_claim_release_owned(string $path, string $requestId): bool {
    $read = fb_request('GET', $path, null, ['X-Firebase-ETag: true']);
    if ($read['code'] < 200 || $read['code'] >= 300 || !is_array($read['json'])) return false;
    if (!hash_equals((string)($read['json']['request_id'] ?? ''), $requestId)) return false;
    $etag = (string)($read['headers']['etag'] ?? '');
    if ($etag === '') return false;
    $deleted = fb_request('DELETE', $path, null, ['If-Match: ' . $etag]);
    return $deleted['code'] >= 200 && $deleted['code'] < 300;
}

function pb_verification_claim_finalize(string $path, string $requestId): void {
    $read = fb_request('GET', $path, null, ['X-Firebase-ETag: true']);
    if ($read['code'] < 200 || $read['code'] >= 300 || !is_array($read['json'])) throw new RuntimeException('Verification claim finalization lookup failed.');
    $claim = $read['json'];
    if (!hash_equals((string)($claim['request_id'] ?? ''), $requestId)) throw new RuntimeException('Verification claim ownership changed.');
    $claim['status'] = 'consumed';
    $claim['consumed_at'] = time();
    $etag = (string)($read['headers']['etag'] ?? '');
    if ($etag === '') throw new RuntimeException('Verification claim ETag is missing.');
    $write = fb_request('PUT', $path, $claim, ['If-Match: ' . $etag]);
    if ($write['code'] < 200 || $write['code'] >= 300) throw new RuntimeException('Verification claim finalization was rejected.');
}
