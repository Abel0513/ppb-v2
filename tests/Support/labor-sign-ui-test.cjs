const assert=require('node:assert/strict'), vm=require('node:vm'), fs=require('node:fs');
const source=fs.readFileSync('public/assets/ppb/labor-sign.js','utf8');
const tick=()=>new Promise(r=>setImmediate(r));
async function fixture(hash='a'.repeat(64),fail=false,submitPath=null){
 const requests=[], draws=[];let url=submitPath || '/labor-sign#'+hash;
 const nodes={};for(const id of ['laborCanvas','laborForm','laborClear','laborSubmit','laborMessage']) nodes[id]={hidden:id==='laborForm',disabled:false,textContent:'',events:{},addEventListener(t,f){this.events[t]=f;}};
 nodes.laborForm.dataset={submit:submitPath};
 const ctx={beginPath(){},moveTo(){},lineTo(...p){draws.push(p);},stroke(){},clearRect(){draws.length=0;}};
 nodes.laborCanvas.getContext=()=>ctx;nodes.laborCanvas.setPointerCapture=()=>{};nodes.laborCanvas.getBoundingClientRect=()=>({left:0,top:0,width:320,height:320/3});
 const window={location:{hash:'#'+hash,pathname:'/labor-sign'},history:{replaceState(a,b,path){url=path;}},confirm:()=>true};
 vm.runInNewContext(source,{document:{getElementById:id=>nodes[id],querySelector:()=>({content:'synthetic-csrf'})},window,fetch:async(path,options)=>{
  assert.equal(url,submitPath || '/labor-sign');assert.ok(!path.includes(hash));assert.equal(options.referrerPolicy,'no-referrer');assert.equal(options.credentials,'same-origin');assert.equal(options.headers['X-CSRF-TOKEN'],'synthetic-csrf');
  requests.push({path,body:JSON.parse(options.body)});
  return {ok:!(fail&&path.endsWith('submit')),json:async()=>({ok:true,message:fail?'synthetic failure':'簽名已完成，謝謝。'})};
 },console});await tick();await tick();
 const e=(x,y,type='touch')=>({pointerId:1,pointerType:type,button:0,clientX:x,clientY:y,preventDefault(){}});
 const draw=()=>{nodes.laborCanvas.events.pointerdown(e(20,50));nodes.laborCanvas.events.pointermove(e(120,30));nodes.laborCanvas.events.pointermove(e(230,80));nodes.laborCanvas.events.pointerup(e(230,80));};
 const submit=async()=>{await nodes.laborForm.events.submit({preventDefault(){}});await tick();};
 return {nodes,requests,draws,draw,submit};
}
(async()=>{
 let f=await fixture();assert.equal(f.nodes.laborForm.hidden,false);assert.equal(f.requests[0].body.sign_token,'a'.repeat(64));
 await f.submit();assert.equal(f.requests.length,1);f.draw();assert.ok(f.draws.length>0);
 f.nodes.laborClear.events.click();assert.equal(f.draws.length,0);await f.submit();assert.equal(f.requests.length,1);
 f.draw();await f.submit();assert.equal(f.requests.length,2);assert.ok(f.requests[1].body.strokes[0].length>=2);assert.equal(f.nodes.laborForm.hidden,true);assert.equal(f.nodes.laborMessage.textContent,'簽名已完成，謝謝。');
 await f.submit();assert.equal(f.requests.length,2);
 f=await fixture('fake');assert.equal(f.nodes.laborForm.hidden,true);assert.equal(f.requests.length,0);
 f=await fixture('b'.repeat(64),true);f.draw();await f.submit();assert.equal(f.nodes.laborSubmit.disabled,false);assert.equal(f.nodes.laborForm.hidden,false);assert.equal(f.nodes.laborMessage.textContent,'synthetic failure');
 f=await fixture('no-fragment',false,'/labor-report/staff/42/sign');
 assert.equal(f.nodes.laborForm.hidden,false);assert.equal(f.requests.length,0);
 f.draw();await f.submit();assert.equal(f.requests.length,1);assert.equal(f.requests[0].path,'/labor-report/staff/42/sign');
 console.log('PASS signature mobile coordinates / touch / clear / empty / submit / duplicate / invalid token / failed save');
})().catch(e=>{console.error(e);process.exit(1);});
