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
    header('Allow: POST');
    respond(['ok'=>false,'message'=>'Use POST to start a diagnostic.'],405);
}

$root=dirname(__DIR__,2);
$lockDir=$root.'/storage/locks';
$logDir=$root.'/storage/logs';
foreach([$lockDir,$logDir] as $dir) {
    if(!is_dir($dir)&&!@mkdir($dir,0750,true)&&!is_dir($dir)) {
        respond(['ok'=>false,'message'=>'GaugeIQ storage is unavailable.'],500);
    }
}

$statePath=$lockDir.'/hsaf-ftp-diagnostic-state.json';
$logPath=$logDir.'/hsaf-ftp-diagnostic.log';
$lock=@fopen($lockDir.'/hsaf-ftp-diagnostic-start.lock','c');
if($lock===false||!flock($lock,LOCK_EX)) {
    respond(['ok'=>false,'message'=>'Could not lock the diagnostic queue.'],500);
}

$state=is_file($statePath)?json_decode((string)@file_get_contents($statePath),true):null;
if(is_array($state)&&($state['status']??'')==='running') {
    flock($lock,LOCK_UN); fclose($lock);
    respond(['ok'=>true,'status'=>'running','message'=>'A diagnostic is already running. Refresh status in a moment.']);
}

$runner=$root.'/cron/hsaf-ftp-diagnostic.sh';
if(!is_file($runner)||!is_executable('/bin/bash')||!function_exists('proc_open')) {
    flock($lock,LOCK_UN); fclose($lock);
    respond(['ok'=>false,'message'=>'Server diagnostic support is unavailable (bash or PHP proc_open is disabled).'],500);
}

$now=gmdate('Y-m-d\\TH:i:s\\Z');
$tmp=$statePath.'.tmp.'.getmypid();
@file_put_contents($tmp,json_encode(['status'=>'starting','exit_code'=>null,'started_at'=>$now,'finished_at'=>'']),LOCK_EX);
@rename($tmp,$statePath);
@file_put_contents($logPath,'['.$now."] H-SAF FTP diagnostic request accepted.\\n",LOCK_EX);

// Do not detach this process. Shared-hosting PHP workers commonly terminate
// detached children at the end of the request, leaving the state stuck at
// "starting". Run it within this request so the browser receives a real result.
@set_time_limit(180);
@ini_set('max_execution_time','180');
$process=@proc_open(
    ['/bin/bash','-c','GAUGEIQ_H60B_DIAGNOSTIC_ONLY=1 exec /bin/bash "$1"','gaugeiq-ftp-test',$runner],
    [0=>['pipe','r'],1=>['file',$logPath,'a'],2=>['file',$logPath,'a']],
    $pipes,
    $root
);

if(!is_resource($process)) {
    $finished=gmdate('Y-m-d\\TH:i:s\\Z');
    @file_put_contents($statePath,json_encode(['status'=>'failed','exit_code'=>1,'started_at'=>$now,'finished_at'=>$finished]),LOCK_EX);
    @file_put_contents($logPath,"Could not launch the H-SAF diagnostic runner.\\n",FILE_APPEND|LOCK_EX);
    flock($lock,LOCK_UN); fclose($lock);
    respond(['ok'=>false,'status'=>'failed','message'=>'GaugeIQ could not launch the diagnostic runner. Check the diagnostic output below.'],500);
}
if(isset($pipes[0])&&is_resource($pipes[0])) fclose($pipes[0]);
$exitCode=@proc_close($process);

$final=is_file($statePath)?json_decode((string)@file_get_contents($statePath),true):null;
if(!is_array($final)||!in_array(($final['status']??''),['success','failed'],true)) {
    $finished=gmdate('Y-m-d\\TH:i:s\\Z');
    $final=['status'=>'failed','exit_code'=>is_int($exitCode)?$exitCode:1,'started_at'=>$now,'finished_at'=>$finished];
    @file_put_contents($statePath,json_encode($final),LOCK_EX);
    @file_put_contents($logPath,"Diagnostic runner exited without publishing a final status. Exit code: ".(string)$exitCode."\\n",FILE_APPEND|LOCK_EX);
}

flock($lock,LOCK_UN); fclose($lock);
$success=($final['status']??'')==='success';
respond([
    'ok'=>true,
    'status'=>(string)$final['status'],
    'message'=>$success?'H-SAF FTP authentication and directory listing succeeded.':'The H-SAF diagnostic finished; inspect the reported failure.',
    'exit_code'=>$final['exit_code']??null
]);
