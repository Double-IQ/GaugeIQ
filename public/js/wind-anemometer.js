import * as THREE from 'https://unpkg.com/three@0.180.0/build/three.module.js';

(() => {
  'use strict';
  const roots = document.querySelectorAll('.wind-anemometer-3d');
  roots.forEach(root => {
    const canvas = root.querySelector('canvas');
    if (!canvas) return;
    const speed = Math.max(0, Number(root.dataset.windSpeed) || 0);
    const gustValue = root.dataset.windGust === '' ? null : Number(root.dataset.windGust);
    const gust = Number.isFinite(gustValue) ? Math.max(speed, gustValue) : null;
    const gustDelta = gust === null ? 0 : Math.max(0, gust - speed);
    let renderer;
    try {
      renderer = new THREE.WebGLRenderer({canvas, antialias:true, alpha:true, powerPreference:'low-power'});
    } catch (error) {
      root.classList.add('anem-3d-unavailable');
      return;
    }
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 1.6));
    renderer.setClearColor(0x06182b, 0);
    renderer.outputColorSpace = THREE.SRGBColorSpace;
    renderer.toneMapping = THREE.ACESFilmicToneMapping;
    renderer.toneMappingExposure = 1.25;

    const scene = new THREE.Scene();
    const camera = new THREE.PerspectiveCamera(37, 1, 0.1, 50);
    camera.position.set(3.95, 4.47, 6.19);
    camera.lookAt(0, 0.72, 0);
    scene.add(new THREE.HemisphereLight(0xf3f6fa, 0x26313d, 2.0));
    const key = new THREE.DirectionalLight(0xffffff, 3.0);
    key.position.set(-4, 7, 5); scene.add(key);
    const rim = new THREE.DirectionalLight(0xc5d0dc, 2.4);
    rim.position.set(5, 3, -4); scene.add(rim);

    const silver = new THREE.MeshStandardMaterial({color:0xbfc7d0,metalness:.9,roughness:.22});
    const bright = new THREE.MeshStandardMaterial({color:0xf0f3f6,metalness:.82,roughness:.18});
    const darkMetal = new THREE.MeshStandardMaterial({color:0x59636f,metalness:.92,roughness:.26});
    const cupMat = new THREE.MeshStandardMaterial({color:0xc5cbd2,metalness:.78,roughness:.24,transparent:true,opacity:.86,side:THREE.DoubleSide});
    const wireMat = new THREE.LineBasicMaterial({color:0xf4f6f8,transparent:true,opacity:.95});

    const ground = new THREE.Group(); scene.add(ground);
    const ringMat = new THREE.MeshBasicMaterial({color:0x9ba8b6,transparent:true,opacity:.48});
    [1.55,1.28,.92].forEach((r,i)=>{
      const ring = new THREE.Mesh(new THREE.TorusGeometry(r,.008,5,96),ringMat);
      ring.rotation.x = Math.PI/2; ring.position.y=.055+i*.002; ground.add(ring);
    });
    const tickMat = new THREE.LineBasicMaterial({color:0xb3bdc8,transparent:true,opacity:.62});
    for(let i=0;i<48;i++){
      const a=i*Math.PI*2/48, r1=1.42, r2=i%4===0?1.58:1.49;
      const geo=new THREE.BufferGeometry().setFromPoints([
        new THREE.Vector3(Math.cos(a)*r1,.06,Math.sin(a)*r1),
        new THREE.Vector3(Math.cos(a)*r2,.06,Math.sin(a)*r2)
      ]);
      ground.add(new THREE.Line(geo,tickMat));
    }
    const mast = new THREE.Mesh(new THREE.CylinderGeometry(.055,.075,.92,16),darkMetal);
    mast.position.y=.51; scene.add(mast);
    const foot = new THREE.Mesh(new THREE.CylinderGeometry(.28,.34,.14,32),darkMetal);
    foot.position.y=.12; scene.add(foot);
    const collar = new THREE.Mesh(new THREE.TorusGeometry(.105,.025,8,32),bright);
    collar.rotation.x=Math.PI/2; collar.position.y=.94; scene.add(collar);

    const rotor = new THREE.Group(); rotor.position.y=1.0; scene.add(rotor);
    const hub = new THREE.Mesh(new THREE.SphereGeometry(.14,24,18),bright); rotor.add(hub);
    const hubRing = new THREE.Mesh(new THREE.TorusGeometry(.145,.018,8,32),silver);
    rotor.add(hubRing);
    const armGeo = new THREE.CylinderGeometry(.035,.055,1.12,10);
    for(let i=0;i<3;i++){
      const angle=i*Math.PI*2/3;
      const arm=new THREE.Mesh(armGeo,silver);
      arm.rotation.z=Math.PI/2; arm.rotation.y=-angle;
      arm.position.set(Math.cos(angle)*.61,0,Math.sin(angle)*.61);
      rotor.add(arm);
      const brace=new THREE.Mesh(new THREE.CylinderGeometry(.012,.018,.5,8),bright);
      brace.rotation.z=Math.PI/2; brace.rotation.y=-angle;
      brace.position.set(Math.cos(angle)*.28,.035,Math.sin(angle)*.28); rotor.add(brace);

      const cupGroup=new THREE.Group();
      cupGroup.position.set(Math.cos(angle)*1.18,0,Math.sin(angle)*1.18);
      // A real concave half-shell with a raised rim and visible inner wire structure.
      const bowl=new THREE.Mesh(new THREE.SphereGeometry(.29,24,16,0,Math.PI,0,Math.PI/2),cupMat);
      bowl.rotation.y=angle+Math.PI/2; cupGroup.add(bowl);
      const lip=new THREE.Mesh(new THREE.TorusGeometry(.285,.018,8,32),bright);
      lip.rotation.x=Math.PI/2; cupGroup.add(lip);
      const innerRibs=new THREE.Group();
      for(let j=0;j<7;j++){
        const a=-Math.PI/2+j*Math.PI/6;
        const pts=[new THREE.Vector3(0,0,0),new THREE.Vector3(Math.cos(a)*.27,Math.sin(a)*.27,0)];
        const line=new THREE.Line(new THREE.BufferGeometry().setFromPoints(pts),wireMat);
        innerRibs.add(line);
      }
      cupGroup.add(innerRibs);
      const cupBack=new THREE.Mesh(new THREE.SphereGeometry(.27,18,12,0,Math.PI,Math.PI/2,Math.PI/2),darkMetal);
      cupBack.rotation.y=angle+Math.PI/2; cupGroup.add(cupBack);
      rotor.add(cupGroup);
    }

    const bearing = new THREE.Mesh(new THREE.CylinderGeometry(.09,.12,.13,24),darkMetal);
    bearing.position.y=-.095; rotor.add(bearing);
    const core = new THREE.Mesh(new THREE.SphereGeometry(.065,20,16),bright);
    core.position.y=.02; rotor.add(core);

    const resize=()=>{
      const w=Math.max(1,root.clientWidth),h=Math.max(1,root.clientHeight);
      renderer.setSize(w,h,false); camera.aspect=w/h; camera.updateProjectionMatrix();
    };
    const observer=new ResizeObserver(resize); observer.observe(root); resize();
    const reduced=window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const baseRate = speed<=.2?0:Math.min(28,Math.max(1.4,speed*.42));
    const gustRate = Math.min(8, gustDelta*.34);
    if (gustDelta >= 5) root.classList.add('has-wind-gust');
    const clock=new THREE.Clock();
    let frame=0;
    const draw=()=>{
      frame=requestAnimationFrame(draw);
      const dt=Math.min(clock.getDelta(),.05);
      if(!reduced && baseRate>0) {
        const pulse = gustRate > 0 ? Math.max(0, Math.sin(clock.elapsedTime * 1.7)) ** 5 : 0;
        rotor.rotation.y += dt * (baseRate + gustRate * pulse);
        if (gustRate > 0) core.material.emissiveIntensity = .45 + pulse * .55;
      }
      renderer.render(scene,camera);
    };
    // Render only while the anemometer is visible and the tab is active.
    // Wind speed/gust values are static inputs, so no background loop is needed.
    let sceneVisible=false;
    const syncAnimation=()=>{
      const shouldRun=sceneVisible&&!document.hidden;
      if(shouldRun&&!frame) frame=requestAnimationFrame(draw);
      else if(!shouldRun&&frame){cancelAnimationFrame(frame);frame=0;}
    };
    const visibilityObserver='IntersectionObserver' in window
      ? new IntersectionObserver(entries=>{
          sceneVisible=entries.some(entry=>entry.isIntersecting);
          syncAnimation();
        },{threshold:.01})
      : null;
    if(visibilityObserver) visibilityObserver.observe(root);
    else sceneVisible=true;
    document.addEventListener('visibilitychange',syncAnimation);
    syncAnimation();
    window.addEventListener('pagehide',()=>{
      cancelAnimationFrame(frame);
      document.removeEventListener('visibilitychange',syncAnimation);
      if(visibilityObserver) visibilityObserver.disconnect();
      observer.disconnect();
      renderer.dispose();
    },{once:true});
  });
})();
