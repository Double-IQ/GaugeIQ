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
 // Count bytes actually transferred to this browser for satellite-map tiles.
 // transferSize is zero for browser-cache hits, so cached tiles are not counted
 // as new downloads to the phone.
 let phoneDownloadedBytes=0;
 const countedResources=new Set();
 const isSatelliteMapResource=entry=>{
  try{
   const url=new URL(entry.name,window.location.href);
   return url.pathname.endsWith('/api/weather-map-observation-tile.php') ||
    (url.hostname==='tiles.maps.eox.at' && url.pathname.includes('/wmts/'));
  }catch(_){return false;}
 };
 const countResource=entry=>{
  if(!isSatelliteMapResource(entry))return;
  const key=entry.name+'|'+entry.startTime;
  if(countedResources.has(key))return;
  countedResources.add(key);
  const transferred=Number(entry.transferSize)||0;
  if(transferred>0){
   phoneDownloadedBytes+=transferred;
   label.textContent='Phone: '+formatBytes(phoneDownloadedBytes);
  }
 };
 performance.getEntriesByType('resource').forEach(countResource);
 if('PerformanceObserver' in window){
  try{
   const observer=new PerformanceObserver(list=>list.getEntries().forEach(countResource));
   observer.observe({type:'resource',buffered:true});
  }catch(_){
   try{
    const observer=new PerformanceObserver(list=>list.getEntries().forEach(countResource));
    observer.observe({entryTypes:['resource']});
   }catch(__){}
  }
 }
 label.textContent='Phone: '+formatBytes(phoneDownloadedBytes);
 // Tile progress and service health still describe the server prefetch job;
 // the data figure is measured independently on this phone.
 let pollHandle=null;
 let firstLoad=true;
 async function loadSnapshot(){
  if(firstLoad)tiles.setAttribute('aria-label','Cloud, rain and lightning feed status');
  try{
   const response=await fetch('api/weather-map-prefetch-status.php',{cache:'no-store'});
   if(!response.ok)throw new Error('HTTP '+response.status);
   const data=await response.json();
   const progress=Number(data.progress_tiles ?? data.downloaded_tiles);
   const total=Number(data.progress_total ?? data.total_downloads);
   // The tile-progress counter position is now occupied by feed-status dots.
   tiles.setAttribute('data-prefetch-progress',Number.isFinite(progress)&&Number.isFinite(total)?progress+'/'+total:'unknown');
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
   if(data.status==='failed')strip.classList.add('is-error');
   else if(data.status==='running')strip.classList.add('is-running');
   firstLoad=false;
   if(data.status==='running'){
    if(pollHandle===null)pollHandle=setInterval(loadSnapshot,2500);
   }else if(pollHandle!==null){clearInterval(pollHandle);pollHandle=null;}
  }catch(error){
   tiles.setAttribute('data-prefetch-progress','unavailable');
   strip.classList.remove('is-running');strip.classList.add('is-error');
   if(serverStatus){serverStatus.dataset.prefetchDelay='true';serverStatus.classList.remove('is-online','is-offline','is-checking','is-loading');serverStatus.classList.add('is-delay');serverStatus.textContent='DELAY';}
   if(pollHandle!==null){clearInterval(pollHandle);pollHandle=null;}
  }
 }
 loadSnapshot();
})();