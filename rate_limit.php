<?php
declare(strict_types=1);
/**
 * Per-key token bucket. flock() serializes updates across Apache workers in one
 * Docker container. This is intentionally fail-closed. For multiple replicas,
 * replace this file store with shared Redis/Valkey to get one global bucket.
 */
function pb_token_bucket_rate_limit(string $scope, string $keyHash, int $requestedLimit=0, int $defaultLimit=6000, int $maxLimit=6000, ?string $directory=null): array {
    $maxLimit=max(10,min(6000,$maxLimit));
    $defaultLimit=max(10,min($maxLimit,$defaultLimit));
    $limit=$requestedLimit>0?max(10,min($maxLimit,$requestedLimit)):$defaultLimit;
    if(!preg_match('/^[a-f0-9]{64}$/i',$keyHash)) return ['available'=>false,'allowed'=>false,'limit'=>$limit,'remaining'=>0,'retry_after'=>1,'burst'=>0];
    $scope=preg_replace('/[^a-z0-9_-]/i','',$scope)?:'api';
    $dir=$directory?:sys_get_temp_dir();
    $file=rtrim($dir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'pb_rl_'.$scope.'_'.substr(strtolower($keyHash),0,40).'.json';
    $fp=@fopen($file,'c+');
    if(!$fp)return ['available'=>false,'allowed'=>false,'limit'=>$limit,'remaining'=>0,'retry_after'=>1,'burst'=>0];
    if(!@flock($fp,LOCK_EX)){fclose($fp);return ['available'=>false,'allowed'=>false,'limit'=>$limit,'remaining'=>0,'retry_after'=>1,'burst'=>0];}
    $now=microtime(true);$state=json_decode((string)stream_get_contents($fp),true);
    $rate=$limit/60.0;$burst=min($limit,max(10,(int)ceil($limit/6.0)));
    if(!is_array($state)||!isset($state['tokens'],$state['updated_at'])||!is_numeric($state['tokens'])||!is_numeric($state['updated_at']))$tokens=(float)$burst;
    else {$tokens=max(0.0,min((float)$burst,(float)$state['tokens']));$elapsed=max(0.0,min(3600.0,$now-(float)$state['updated_at']));$tokens=min((float)$burst,$tokens+$elapsed*$rate);}
    $allowed=$tokens>=1.0;if($allowed)$tokens-=1.0;
    $retry=$allowed?0:max(1,(int)ceil((1.0-$tokens)/max(0.000001,$rate)));
    $json=json_encode(['tokens'=>round($tokens,6),'updated_at'=>$now,'limit'=>$limit],JSON_UNESCAPED_SLASHES);
    rewind($fp);ftruncate($fp,0);$written=is_string($json)?fwrite($fp,$json):false;fflush($fp);@flock($fp,LOCK_UN);fclose($fp);
    if($written===false)return ['available'=>false,'allowed'=>false,'limit'=>$limit,'remaining'=>0,'retry_after'=>1,'burst'=>$burst];
    return ['available'=>true,'allowed'=>$allowed,'limit'=>$limit,'remaining'=>max(0,(int)floor($tokens)),'retry_after'=>$retry,'burst'=>$burst];
}
