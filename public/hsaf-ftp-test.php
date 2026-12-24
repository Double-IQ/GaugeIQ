<?php
declare(strict_types=1);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");

$gaugeRoot = dirname(__DIR__);
$stateFile = $gaugeRoot.'/storage/locks/hsaf-ftp-diagnostic-state.json';
$logFile = $gaugeRoot.'/storage/logs/hsaf-ftp-diagnostic.log';
$diagnosticState = is_file($stateFile) ? json_decode((string)@file_get_contents($stateFile), true) : null;
if (!is_array($diagnosticState)) $diagnosticState = ['status'=>'idle'];
$diagnosticStatus = (string)($diagnosticState['status'] ?? 'idle');
$diagnosticOutput = is_file($logFile) ? (string)@file_get_contents($logFile) : '';
if (strlen($diagnosticOutput) > 12000) $diagnosticOutput = substr($diagnosticOutput, -12000);
$statusLabels = [
    'idle' => 'READY TO TEST',
    'starting' => 'DIAGNOSTIC STARTING',
    'running' => 'DIAGNOSTIC RUNNING',
    'success' => 'CONNECTION SUCCESSFUL',
    'failed' => 'CONNECTION FAILED'
];
$statusDetails = [
    'idle' => 'Start a server-side test of H-SAF authentication and the H60B directory listing.',
    'starting' => 'The server has accepted the test and is starting the diagnostic runner.',
    'running' => 'The server is testing the H-SAF account and checking the H60B directory.',
    'success' => 'The H-SAF account authenticated and the H60B directory was listed.',
    'failed' => 'The server test finished with an error. The output below identifies the failure.'
];
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GaugeIQ · H-SAF FTP Test</title>
<style>
:root{color-scheme:dark;background:#07131d;color:#e5eef5;font:15px/1.55 system-ui,-apple-system,sans-serif}
*{box-sizing:border-box}body{margin:0;padding:22px 15px}main{max-width:820px;margin:auto}
small{color:#8eabba;font-weight:700;letter-spacing:.16em}h1{font-size:27px;margin:8px 0 18px}
section{border:1px solid #294052;border-radius:13px;background:#0d1d2a;padding:18px}
#state{font-size:16px;font-weight:800;color:#f4c66b}#state.success{color:#45d6a0}#state.failed{color:#ff9b9b}
p{color:#a9bac8}.meta{font-size:12px;color:#8eabba}
button{border:0;border-radius:9px;background:#1b9b83;color:white;font-weight:800;padding:12px 17px;font-size:14px}
button:disabled{opacity:.5}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#040b12;border-radius:9px;padding:14px;color:#d8e7f4;font:12px/1.6 ui-monospace,monospace;min-height:100px}
</style></head><body><main>
<small>GAUGEIQ · LIVE SERVER TEST</small><h1>H-SAF FTP connectivity</h1>
<section>
<div id="state" class="<?php echo $diagnosticStatus === 'success' ? 'success' : ($diagnosticStatus === 'failed' ? 'failed' : ''); ?>"><?php echo htmlspecialchars($statusLabels[$diagnosticStatus] ?? 'STATUS UNKNOWN', ENT_QUOTES, 'UTF-8'); ?></div>
<p id="detail"><?php echo htmlspecialchars($statusDetails[$diagnosticStatus] ?? 'The diagnostic status is not recognised.', ENT_QUOTES, 'UTF-8'); ?></p>
<form id="run-form" method="post" action="api/hsaf-ftp-test-start.php"><button id="run" type="submit">Run FTP test</button></form>
<pre id="output"><?php echo htmlspecialchars($diagnosticOutput !== '' ? $diagnosticOutput : 'No diagnostic output recorded yet.', ENT_QUOTES, 'UTF-8'); ?></pre>
<p class="meta">Tests authenticated FTP access and H60B directory listing only. Credentials are never displayed. Results are saved in GaugeIQ System logs.</p>
</section></main>
<script>
(function(){
 const state=document.getElementById('state'),detail=document.getElementById('detail'),output=document.getElementById('output'),run=document.getElementById('run'),form=document.getElementById('run-form');
 let timer=null;
 function show(data){
  const s=data.status||'unknown';
  state.textContent=s==='running'||s==='starting'?'DIAGNOSTIC RUNNING':s==='success'?'CONNECTION SUCCESSFUL':s==='failed'?'CONNECTION FAILED':s==='idle'?'READY TO TEST':'STATUS UNAVAILABLE';
  state.className=s==='success'?'success':s==='failed'?'failed':'';
  detail.textContent=s==='running'?'The server is testing the H-SAF account and checking the H60B directory.':s==='success'?'The H-SAF account authenticated and the H60B directory was listed.':s==='failed'?'The server test finished with an error. The output below identifies the failure.':(data.message||'Start a fresh server-side FTP test.');
  const raw=data.output||'No output recorded yet.';
  // Diagnostic timestamps are stored in UTC (Z); display them in the
  // browser as South African Standard Time without changing the log file.
  output.textContent=raw.replace(/\\[(\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2})Z\\]/g,function(match,stamp){
   const d=new Date(stamp+'Z');
   return '['+new Intl.DateTimeFormat('en-ZA',{timeZone:'Africa/Johannesburg',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'}).format(d)+' SAST]';
  });
  run.disabled=s==='running'||s==='starting';
  run.textContent=run.disabled?'Test running…':s==='success'||s==='failed'?'Run again':'Run FTP test';
  if(s==='running'||s==='starting'){if(!timer)timer=setInterval(poll,2500);}
  else if(timer){clearInterval(timer);timer=null;}
 }
 async function poll(){
  try{const r=await fetch('api/hsaf-ftp-test-status.php',{cache:'no-store'});show(await r.json());}
  catch(e){state.textContent='STATUS CHECK TEMPORARILY UNAVAILABLE';detail.textContent='The server-side test is not cancelled. Retry the status check.';}
 }
 form.addEventListener('submit',async function(event){
  event.preventDefault();
  run.disabled=true;state.textContent='STARTING DIAGNOSTIC…';detail.textContent='Starting the FTP test on the server.';
  try{const r=await fetch(form.action,{method:'POST',cache:'no-store',headers:{'Accept':'application/json'}});const d=await r.json();if(!r.ok||!d.ok)throw new Error(d.message||'Could not start diagnostic.');await poll();}
  catch(e){state.textContent='COULD NOT START';state.className='failed';detail.textContent=e.message;run.disabled=false;}
 });
 poll();
})();
</script></body></html>