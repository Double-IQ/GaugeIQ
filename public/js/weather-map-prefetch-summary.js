(() => {
 const label=document.getElementById('weatherMapPrefetchLabel');
 const tiles=document.getElementById('weatherMapPrefetchTiles');
 const strip=document.getElementById('weatherMapPrefetchStrip');
 if(!label||!tiles||!strip)return;

 const time=value=>{
  const d=new Date(value);
  if(!value||Number.isNaN(d.getTime()))return '';
  const p=new Intl.DateTimeFormat('en-GB',{timeZone:'Africa/Johannesburg',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'}).formatToParts(d);
  const g=t=>p.find(x=>x.type===t)?.value||'';
  return g('year')+'/'+g('month')+'/'+g('day')+', '+g('hour')+':'+g('minute')+':'+g('second');
 };

 // Refresh the actual upstream tile count while a prefetch is actively running.
 let pollHandle=null;
 let firstLoad=true;
 async function loadSnapshot(){
  if(firstLoad){
   strip.classList.remove('is-error','is-running');
   label.textContent='Prefetch status · checking…';
   tiles.textContent='—/—';
  }
  try{
   const response=await fetch('api/weather-map-prefetch-status.php',{cache:'no-store'});
   if(!response.ok)throw new Error('HTTP '+response.status);
   const data=await response.json();
   const progress=Number(data.progress_tiles ?? data.downloaded_tiles);
   const total=Number(data.progress_total ?? data.total_downloads);
   tiles.textContent=Number.isFinite(progress)&&Number.isFinite(total)
    ? progress.toLocaleString()+'/'+total.toLocaleString()
    : '—/—';

   const stage=String(data.stage||'').trim();
   if(data.status==='complete'){
    label.textContent='Prefetch completed · '+(time(data.finished_at)||'time unavailable')+' SAST';
   }else if(data.status==='failed'){
    label.textContent='Prefetch failed · '+(time(data.finished_at)||time(data.updated_at)||'time unavailable')+' SAST';
    strip.classList.add('is-error');
   }else if(data.status==='running'){
    label.textContent='Prefetch '+(stage?stage.replace(/\b\w/g,c=>c.toUpperCase()):'running')+' · '+(time(data.started_at)||'in progress')+' SAST';
    strip.classList.add('is-running');
   }else if(data.status==='flushed'){
    label.textContent='Prefetch flushed · awaiting new run';
   }else{
    label.textContent='Prefetch status · no run recorded';
   }
   firstLoad=false;
   if(data.status==='running'){
    if(pollHandle===null)pollHandle=setInterval(loadSnapshot,2500);
   }else if(pollHandle!==null){
    clearInterval(pollHandle);
    pollHandle=null;
   }
  }catch(error){
   label.textContent='Prefetch status check failed'+(error&&error.message?' · '+error.message:'');
   tiles.textContent='—/—';
   strip.classList.add('is-error');
   if(pollHandle!==null){clearInterval(pollHandle);pollHandle=null;}
  }
 }

 loadSnapshot();
})();