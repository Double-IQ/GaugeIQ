<?php
declare(strict_types=1);
$wantsHtml = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html') !== false;
function respond(array $data, int $code = 200): never {
    global $wantsHtml;
    if ($wantsHtml) {
        $started = !empty($data['ok']) ? '1' : '0';
        $message = rawurlencode((string)($data['message'] ?? ''));
        header('Location: ../hsaf-ftp-test.php?started='.$started.'&message='.$message, true, 303);
        exit;
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); respond(['ok'=>false,'message'=>'Use POST to start a diagnostic.'],405);
}
$root=dirname(__DIR__,2); $lockDir=$root.'/storage/locks'; $logDir=$root.'/storage/logs';
foreach([$lockDir,$logDir] as $dir) if(!is_dir($dir)&&!@mkdir($dir,0750,true)&&!is_dir($dir)){
    respond(['ok'=>false,'message'=>'GaugeIQ storage is unavailable.'],500);
}
$statePath=$lockDir.'/hsaf-ftp-diagnostic-state.json';
$lock=@fopen($lockDir.'/hsaf-ftp-diagnostic-start.lock','c');
if($lock===false||!flock($lock,LOCK_EX)){
    respond(['ok'=>false,'message'=>'Could not lock the diagnostic queue.'],500);
}
$state=is_file($statePath)?json_decode((string)@file_get_contents($statePath),true):null;
if(is_array($state)&&($state['status']??'')==='running'){
    flock($lock,LOCK_UN); fclose($lock);
    respond(['ok'=>true,'status'=>'running','message'=>'Diagnostic is already running.']);
}
$lastStart=is_array($state)?strtotime((string)($state['started_at']??'')):false;
if($lastStart!==false&&$lastStart>time()-60&&in_array(($state['status']??''),['starting','success','failed'],true)){
    flock($lock,LOCK_UN); fclose($lock);
    respond(['ok'=>true,'status'=>(string)$state['status'],'message'=>'A recent diagnostic is already available.']);
}
$runner=$root.'/cron/hsaf-ftp-diagnostic.sh';
if(!is_file($runner)||!is_executable('/bin/bash')||!function_exists('proc_open')){
    flock($lock,LOCK_UN); fclose($lock);
    respond(['ok'=>false,'message'=>'Background diagnostic support is unavailable on this server.'],500);
}
$now=gmdate('Y-m-d\TH:i:s\Z');
$tmp=$statePath.'.tmp.'.getmypid();
@file_put_contents($tmp,json_encode(['status'=>'starting','exit_code'=>null,'started_at'=>$now,'finished_at'=>'']),LOCK_EX);
@rename($tmp,$statePath);
@unlink($logDir.'/hsaf-ftp-diagnostic.log');
$command='nohup /bin/bash '.escapeshellarg($runner).' >/dev/null 2>&1 </dev/null &';
$process=@proc_open(['/bin/bash','-c',$command],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$root);
if(!is_resource($process)){
    @file_put_contents($statePath,json_encode(['status'=>'failed','exit_code'=>1,'started_at'=>$now,'finished_at'=>gmdate('Y-m-d\TH:i:s\Z')]),LOCK_EX);
    flock($lock,LOCK_UN); fclose($lock);
    respond(['ok'=>false,'message'=>'GaugeIQ could not start the background diagnostic.'],500);
}
foreach($pipes as $pipe) if(is_resource($pipe)) fclose($pipe);
@proc_close($process);
flock($lock,LOCK_UN); fclose($lock);
respond(['ok'=>true,'status'=>'starting','message'=>'H-SAF diagnostic started on the server.']);
