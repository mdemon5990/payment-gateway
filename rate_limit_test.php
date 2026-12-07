<?php
declare(strict_types=1);
require_once __DIR__.'/rate_limit.php';
$dir=sys_get_temp_dir().'/pb-rate-test-'.bin2hex(random_bytes(5));if(!mkdir($dir,0700,true)){fwrite(STDERR,"cannot create test dir\n");exit(1);}
$a=hash('sha256','key-a');$b=hash('sha256','key-b');$errors=[];
for($i=0;$i<10;$i++){ $r=pb_token_bucket_rate_limit('test',$a,60,60,6000,$dir);if(empty($r['available'])||empty($r['allowed']))$errors[]='initial burst should pass'; }
$r=pb_token_bucket_rate_limit('test',$a,60,60,6000,$dir);if(empty($r['available'])||!empty($r['allowed']))$errors[]='rate should throttle over burst';
$r=pb_token_bucket_rate_limit('test',$b,60,60,6000,$dir);if(empty($r['allowed']))$errors[]='per-key buckets should be isolated';
$r=pb_token_bucket_rate_limit('cap',$a,99999,6000,6000,$dir);if((int)$r['limit']!==6000||(int)$r['burst']!==1000)$errors[]='hard cap should clamp at 6000 with burst 1000';
// Simulate 20 devices sharing one PBU key. Each device sends five batch requests.
$shared=hash('sha256','twenty-device-shared-pbu');
for($device=1;$device<=20;$device++)for($batch=1;$batch<=5;$batch++){
    $r=pb_token_bucket_rate_limit('twenty-devices',$shared,6000,6000,6000,$dir);
    if(empty($r['available'])||empty($r['allowed'])){$errors[]='20-device shared-key batch simulation was unexpectedly throttled';break 2;}
}
foreach(glob($dir.'/*')?:[] as $f)@unlink($f);@rmdir($dir);
if($errors){fwrite(STDERR,implode("\n",$errors)."\n");exit(1);}echo "PASS: token bucket, throttling, per-key isolation, 6000/min hard cap, and 20-device shared-key burst (100 batch requests).\n";
