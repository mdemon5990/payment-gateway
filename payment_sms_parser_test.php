<?php




define('PB_BOOTSTRAPPED', true);
$GLOBALS['PB_TEST_FB'] = [];
function u_lower(string $value): string { return strtolower($value); }
function u_substr(string $value, int $start, ?int $length = null): string { return function_exists('mb_substr') ? mb_substr($value, $start, $length, 'UTF-8') : ($length === null ? substr($value, $start) : substr($value, $start, $length)); }
function fb_get(string $path) { return $GLOBALS['PB_TEST_FB'][$path] ?? null; }
require_once __DIR__ . '/checkout.php';

$fixtures = [
    ['bKash','You have received Tk 500.00 from 01712345678. Fee Tk 0.00. Balance Tk 1,500.00. TrxID B1A2C3D4E5 at 02/12/2026 21:30.','send_money','credit',500.00,'B1A2C3D4E5'],
    ['bKash','You have received payment Tk 1,200.00 from 01812345678. Ref 1234. Fee Tk 0.00. Balance Tk 5,000.00. TrxID B9X8Y7Z6W5 at 02/12/2026 21:30.','payment_received','credit',1200.00,'B9X8Y7Z6W5'],
    ['bKash','Cash In Tk 2,000.00 from 01912345678 successful. Fee Tk 0.00. Balance Tk 7,000.00. TrxID B5K4L3M2N1 at 02/12/2026 21:30.','cash_in','credit',2000.00,'B5K4L3M2N1'],
    ['bKash','Cash Out Tk 1,000.00 from 01612345678 successful. Fee Tk 14.90. Balance Tk 6,000.00. TrxID B7P8Q9R0S1 at 02/12/2026 21:30.','cash_out','credit',1000.00,'B7P8Q9R0S1'],
    ['bKash','You have received Bangla QR payment Tk 350.00 from 01712345678. Fee Tk 0.00. Balance Tk 6,350.00. TrxID B2M3N4O5P6 at 02/12/2026 21:30.','bangla_qr_payment','credit',350.00,'B2M3N4O5P6'],
    ['NAGAD','Money Received. Amount: Tk 500.00 Sender: 01712345678 Ref: N/A TxnID: 72A1B2C3 Balance: Tk 2,500.00 02/12/2026 21:30','send_money','credit',500.00,'72A1B2C3'],
    ['NAGAD','Payment Received. Amount: Tk 1,200.00 Customer: 01812345678 Ref: Order101 TxnID: 72X9Y8Z7 Balance: Tk 3,700.00 02/12/2026 21:30','payment_received','credit',1200.00,'72X9Y8Z7'],
    ['NAGAD','Cash In Received. Amount: Tk 2,000.00 Uddokta: 01912345678 TxnID: 72M4N5O6 Balance: Tk 5,700.00 02/12/2026 21:30','cash_in','credit',2000.00,'72M4N5O6'],
    ['NAGAD','Cash Out Received. Amount: Tk 1,000.00 Customer: 01612345678 Comm: Tk 4.10 TxnID: 72P1Q2R3 Balance: Tk 4,700.00 02/12/2026 21:30','cash_out','credit',1000.00,'72P1Q2R3'],
    ['NAGAD','Bangla QR Payment Received. Amount: Tk 450.00 Customer: 01712345678 TxnID: 72K8L9M0 Balance: Tk 5,150.00 02/12/2026 21:30','bangla_qr_payment','credit',450.00,'72K8L9M0'],
    ['DBBL','Tk500.00 received from A/C:017123456785 Fee:Tk0.00 Your A/C Balance: Tk1,500.00 TxnId:4512369870 Date:02-DEC-26 09:30:15 pm','send_money','credit',500.00,'4512369870'],
    ['DBBL','Payment Tk1,200.00 received from A/C:018123456782 Ref:1234 Your A/C Balance: Tk2,700.00 TxnId:4512369871 Date:02-DEC-26 09:30:15 pm','payment_received','credit',1200.00,'4512369871'],
    ['DBBL','Cash-In Tk2,000.00 from A/C:019123456789 successful. Your A/C Balance: Tk4,700.00 TxnId:4512369872 Date:02-DEC-26 09:30:15 pm','cash_in','credit',2000.00,'4512369872'],
    ['DBBL','Cash-Out Tk1,000.00 from A/C:016123456781 successful. Your A/C Balance: Tk3,700.00 TxnId:4512369873 Date:02-DEC-26 09:30:15 pm','cash_out','credit',1000.00,'4512369873'],
    ['DBBL','Bangla QR Payment Tk300.00 received from A/C:017123456785 Your A/C Balance: Tk4,000.00 TxnId:4512369874 Date:02-DEC-26 09:30:15 pm','bangla_qr_payment','credit',300.00,'4512369874'],
];
$failures = [];
foreach ($fixtures as $i => $fixture) {
    $parsed = pb_gateway_parse_sms($fixture[1]);
    $passed = !empty($parsed['ok'])
        && ($parsed['transaction_type'] ?? '') === $fixture[2]
        && ($parsed['direction'] ?? '') === $fixture[3]
        && abs((float)($parsed['amount'] ?? 0) - $fixture[4]) < 0.001
        && ($parsed['txn_id'] ?? '') === $fixture[5];
    if (!$passed) $failures[] = 'Fixture ' . ($i + 1) . ' failed: ' . json_encode($parsed, JSON_UNESCAPED_UNICODE);
}


$debit = pb_gateway_parse_sms('You have sent Tk 500.00 to 01712345678. TrxID DEBIT1234 at 02/12/2026 21:30.');
if (empty($debit['ok']) || ($debit['direction'] ?? '') !== 'debit') $failures[] = 'Explicit debit was not detected safely.';
$ambiguous = pb_gateway_parse_sms('Cash Out Tk 500.00 successful. TrxID AMBIG1234 at 02/12/2026 21:30.');
if (!empty($ambiguous['ok']) || ($ambiguous['direction'] ?? '') !== 'unknown') $failures[] = 'Ambiguous Cash-Out was incorrectly accepted.';
$otp = pb_gateway_parse_sms('Your OTP is 123456. TrxID FAKE1234 Tk 500');
if (!empty($otp['ok'])) $failures[] = 'Sensitive OTP SMS was not rejected.';


$GLOBALS['PB_TEST_FB']['settings/hosted_checkout'] = [
    'sms_sender_allowlist' => ['bkash'=>['bKash','16247'],'nagad'=>['NAGAD','16167'],'rocket'=>['DBBL','16216']]
];
$profileOneSettings = pb_checkout_defaults();
$profileOneSettings['enabled'] = true;
$profileOneSettings['sms_sender_allowlist']['bkash'][] = 'CUSTOMBKS';
$profileOneSettings['sms_sender_allowlist']['bkash'][] = 'AMBIGUOUS';
$profileTwoSettings = pb_checkout_defaults();
$profileTwoSettings['enabled'] = true;
$profileTwoSettings['sms_sender_allowlist']['nagad'][] = 'AMBIGUOUS';
$GLOBALS['PB_TEST_FB']['checkout_profiles'] = [
    'profile-one-0001'=>['enabled'=>true,'settings'=>$profileOneSettings],
    'profile-two-0002'=>['enabled'=>true,'settings'=>$profileTwoSettings],
    'profile-disabled'=>['enabled'=>false,'settings'=>$profileOneSettings]
];
if (pb_checkout_sender_method('bkash') !== 'bkash') $failures[] = 'Exact bKash sender allowlist match failed.';
if (pb_checkout_sender_method('NAGAD') !== 'nagad') $failures[] = 'Exact Nagad sender allowlist match failed.';
if (pb_checkout_sender_method('CUSTOMBKS') !== 'bkash') $failures[] = 'Sender ID configured only on a Checkout Page was not mapped.';
if (pb_checkout_sender_method('AMBIGUOUS') !== '') $failures[] = 'A sender ID mapped to two providers was incorrectly trusted.';
if (pb_checkout_sender_method('Fake-bKash') !== '') $failures[] = 'Non-allowlisted sender was trusted.';


$config = pb_checkout_defaults();
$config['methods']['bkash']['enabled'] = true;
$config['methods']['bkash']['accounts']['personal'] = ['enabled'=>true,'label'=>'PERSONAL','number'=>'01711111111','collector_sim_number'=>'01711111111','instructions'=>'','sort_order'=>20];
$config['methods']['nagad']['enabled'] = true;
$config['methods']['nagad']['accounts']['agent'] = ['enabled'=>true,'label'=>'AGENT','number'=>'01822222222','collector_sim_number'=>'01822222222','instructions'=>'','sort_order'=>10];
$config['bangla_qr'] = ['enabled'=>true,'mode'=>'static','image_url'=>'https://example.com/merchant-qr.png','merchant_name'=>'Test Merchant','instructions'=>'Scan to pay','sort_order'=>30,'provider_sms_validation'=>['bkash'=>[],'nagad'=>[],'rocket'=>[]]];
$options = pb_checkout_clean_options($config);
if (count($options) !== 2) $failures[] = 'Bangla QR was exposed before real provider SMS samples were validated.';
foreach (['bkash'=>'bkash','nagad'=>'nagad','rocket'=>'dbbl'] as $provider=>$senderId) {
    $config['sms_sender_allowlist'][$provider] = [$senderId];
    $config['bangla_qr']['provider_sms_validation'][$provider] = ['verified'=>true,'sender_id'=>$senderId,'parser_version'=>'sms-v1'];
}
$options = pb_checkout_clean_options($config);
if (count($options) !== 3 || ($options[0]['id'] ?? '') !== 'nagad_agent' || ($options[1]['id'] ?? '') !== 'bkash_personal' || ($options[2]['id'] ?? '') !== 'bangla_qr') {
    $failures[] = 'Validated Static QR option did not appear in the correct display order.';
}
$validationReady = pb_checkout_qr_sms_validation_ready($config['bangla_qr'], $config['sms_sender_allowlist']);
if (!$validationReady) $failures[] = 'All-provider SMS validation gate should pass when all three senders are validated.';
$changedAllow = $config['sms_sender_allowlist']; $changedAllow['bkash'] = ['new-sender'];
if (pb_checkout_qr_sms_validation_ready($config['bangla_qr'], $changedAllow)) $failures[] = 'QR stayed enabled after its validated sender was removed from the allowlist.';

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    echo 'FAILED: ' . count($failures) . " test(s); SMS fixtures: " . count($fixtures) . "\n";
    exit(1);
}
echo 'PASS: ' . count($fixtures) . ' SMS fixtures, debit/ambiguous/OTP guards, exact sender allowlist, and provider-validated QR enablement.' . PHP_EOL;
