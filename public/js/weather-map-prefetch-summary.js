(() => {
 const label=document.getElementById('weatherMapPrefetchLabel');
 const tiles=document.getElementById('weatherMapPrefetchTiles');
 const strip=document.getElementById('weatherMapPrefetchStrip');
 const serverStatus=document.getElementById('map-server-status');
 if(!label||!tiles||!strip)return;

 const formatBytes=value=>{
  const bytes=Math.max(0,Number(value)||0);
  if(bytes<1024)return bytes.toLocaleString()+' B';
  if(bytes<1024*1024)return (bytes/1024).toFixed(1)+' KB';
  if(bytes<1024*1024*1024)return (bytes/(1024*1024)).toFixed(2)+' MB';
  return (bytes/(1024*1024*1024)).toFixed(2)+' GB';
 };

 // Refresh the actual upstream tile count while a prefetch is actively running.
 let pollHandle=null;
 let firstLoad=true;
 async function loadSnapshot(){
  if(firstLoad){
   tiles.textContent='Tiles: —/—';
   label.textContent='Data: —';
  }
  try{
   const response=await fetch('api/weather-map-prefetch-status.php',{cache:'no-store'});
   if(!response.ok)throw new Error('HTTP '+response.status);
   const data=await response.json();
   const progress=Number(data.progress_tiles ?? data.downloaded_tiles);
   const total=Number(data.progress_total ?? data.total_downloads);
   tiles.textContent='Tiles: '+(Number.isFinite(progress)&&Number.isFinite(total)
    ? progress.toLocaleString()+'/'+total.toLocaleString()
    : '—/—');
   label.textContent='Data: '+formatBytes(data.downloaded_bytes);

   // Recalculate the state on every response so stale colours never persist.
   strip.classList.remove('is-error','is-running');
   const prefetchFailed=data.status==='failed';
   if(serverStatus){
    serverStatus.dataset.prefetchDelay=prefetchFailed?'true':'false';
    serverStatus.classList.toggle('is-delay',prefetchFailed);
    if(prefetchFailed){serverStatus.classList.remove('is-online','is-offline','is-checking','is-loading');serverStatus.textContent='DELAY';}
    else if(serverStatus.dataset.prefetchDelay==='false'){
     const mapState=serverStatus.dataset.mapState||'loading';
     serverStatus.classList.remove('is-online','is-offline','is-checking','is-loading');
     serverStatus.classList.add('is-'+mapState);
     serverStatus.textContent=mapState==='online'?'Online':mapState==='offline'?'Observation tiles unavailable':'Loading…';
    }
   }
   if(data.status==='failed'){
    strip.classList.add('is-error');
   }else if(data.status==='running'){
    strip.classList.add('is-running');
   }
   firstLoad=false;
   if(data.status==='running'){
    if(pollHandle===null)pollHandle=setInterval(loadSnapshot,2500);
   }else if(pollHandle!==null){
    clearInterval(pollHandle);
    pollHandle=null;
   }
  }catch(error){
   tiles.textContent='Tiles: —/—';
   label.textContent='Data: —';
   strip.classList.remove('is-running');
   strip.classList.add('is-error');
   if(serverStatus){serverStatus.dataset.prefetchDelay='true';serverStatus.classList.remove('is-online','is-offline','is-checking','is-loading');serverStatus.classList.add('is-delay');serverStatus.textContent='DELAY';}
   if(pollHandle!==null){clearInterval(pollHandle);pollHandle=null;}
  }
 }

 loadSnapshot();
})();