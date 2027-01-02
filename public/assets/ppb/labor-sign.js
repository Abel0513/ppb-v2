/* No analytics/storage. Bearer token stays in the fragment only until its session exchange. */
(() => {
  'use strict';
  const canvas=document.getElementById('laborCanvas'), form=document.getElementById('laborForm');
  const clear=document.getElementById('laborClear'), submit=document.getElementById('laborSubmit'), message=document.getElementById('laborMessage');
  const ctx=canvas.getContext('2d'), strokes=[];
  let active=null, pointer=null, busy=true;
  ctx.lineWidth=3; ctx.lineCap='round'; ctx.lineJoin='round'; ctx.strokeStyle='#000';
  const announce=text=>{message.textContent=text;};
  const point=e=>{const r=canvas.getBoundingClientRect();return [Math.max(0,Math.min(899,Math.round((e.clientX-r.left)*900/r.width))),Math.max(0,Math.min(299,Math.round((e.clientY-r.top)*300/r.height)))];};
  const lock=value=>{busy=value; canvas.inert=value; clear.disabled=value; submit.disabled=value;};
  const finish=e=>{if(e.pointerId!==pointer)return;active=null;pointer=null;};
  canvas.addEventListener('pointerdown',e=>{
    if(busy || pointer!==null || strokes.length>=64 || (e.pointerType==='mouse'&&e.button!==0))return;
    e.preventDefault(); pointer=e.pointerId; canvas.setPointerCapture(pointer); active=[point(e)]; strokes.push(active);
    ctx.beginPath();ctx.moveTo(...active[0]);
  });
  canvas.addEventListener('pointermove',e=>{
    if(busy || e.pointerId!==pointer || !active)return;
    e.preventDefault(); const p=point(e), prev=active[active.length-1];
    if(Math.hypot(p[0]-prev[0],p[1]-prev[1])<2)return;
    if(strokes.reduce((n,s)=>n+s.length,0)>=3000){announce('簽名筆畫過多，請清除後重簽。');return;}
    active.push(p);ctx.lineTo(...p);ctx.stroke();
  });
  ['pointerup','pointercancel','lostpointercapture'].forEach(type=>canvas.addEventListener(type,finish));
  clear.addEventListener('click',()=>{if(busy)return;strokes.length=0;active=null;pointer=null;ctx.clearRect(0,0,900,300);announce('已清除，請重新簽名。');});
  async function post(path,data){
    const res=await fetch(path,{method:'POST',credentials:'same-origin',cache:'no-store',referrerPolicy:'no-referrer',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},body:JSON.stringify(data)});
    const result=await res.json().catch(()=>({}));
    if(!res.ok)throw new Error(result.errors?Object.values(result.errors).flat()[0]:(result.message||'目前無法完成，請稍後再試。'));
    return result;
  }
  form.addEventListener('submit',async e=>{
    e.preventDefault();if(busy)return;
    const paths=strokes.filter(s=>s.length>=2);
    if(!paths.length){announce('請先在簽名區手寫簽名。');return;}
    if(!window.confirm('確認送出這份簽名？送出後無法再修改。'))return;
    active=null;pointer=null;lock(true);document.getElementById('profileOpen').disabled=true;announce('簽名儲存中，請稍候…');
    try{const result=await post(form.dataset.submit || '/labor-sign/submit',{strokes:paths});form.hidden=true;strokes.length=0;ctx.clearRect(0,0,900,300);announce(result.message);}
    catch(error){announce(error.message);document.getElementById('profileOpen').disabled=false;lock(false);}
  });
  async function start(url) {
    form.hidden=false;
    announce('');
    if (!url || !window.signerProfile) { announce('無法核對勞報資料，請重新開啟連結。'); return; }
    await window.signerProfile(url,(ready,path)=>{
      if(path) form.dataset.submit=path;
      if(strokes.length) { strokes.length=0; ctx.clearRect(0,0,900,300); }
      lock(!ready);
    });
  }
  (async()=>{
    if(form.dataset.submit){await start(form.dataset.profile);return;}
    let token=window.location.hash.slice(1);
    window.history.replaceState(null,'',window.location.pathname);
    if(!/^[a-f0-9]{64}$/.test(token)){announce('簽名連結無效，請從 LINE 訊息中的連結重新開啟。');return;}
    try{const result=await post('/labor-sign/open',{sign_token:token});token='';await start(result.profile);}
    catch(error){token='';announce(error.message);}
  })();
})();
