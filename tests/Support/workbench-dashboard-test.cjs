// Execute the shipped dashboard JS with a fake DOM/clock. No browser or external request.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
let clock=0,serial=0;const timers=new Map(),requests=[];
function field(value){return {value,listeners:{},addEventListener(k,f){this.listeners[k]=f;}};}
function form(id){return {dataset:{pickId:id,revision:'initial'},action:'/synthetic-autosave',rec:field('推薦'+id),body:field('分析'+id),status:{textContent:''},querySelector(s){return s==='[name="recommend_pick"]'?this.rec:s==='[name="short_analysis"]'?this.body:s==='[data-save-status]'?this.status:{value:'synthetic-csrf'};},addEventListener(){}};}
const forms=[form('3'),form('4')];
const events={};const listen=(name,fn)=>events[name]=fn;
const context={Map,Promise,Error,window:{addEventListener:listen},document:{addEventListener:listen,querySelectorAll(s){return s==='[data-workbench-autosave]'?forms:[];},getElementById(){return null;},querySelector(){return null;}},
setTimeout(f,ms){assert.ok(ms===800||ms===2000);const id=++serial;timers.set(id,{at:clock+ms,f});return id;},clearTimeout(id){timers.delete(id);},
async fetch(url,o){assert.equal(url,'/synthetic-autosave');requests.push(JSON.parse(o.body));return {ok:true,async json(){return {saved:true,revision_token:'next'};}};}};
vm.runInNewContext(fs.readFileSync('public/assets/ppb/workbench-autosave.js','utf8'),context);
async function tick(now){clock=now;for(const [id,t] of timers)if(t.at<=clock){timers.delete(id);t.f();}for(let i=0;i<15;i++)await Promise.resolve();}
(async()=>{forms[0].rec.listeners.input();await tick(400);forms[1].body.listeners.input();await tick(799);assert.equal(requests.length,0);await tick(800);assert.equal(requests.length,1);assert.equal(requests[0].pick_id,'3');assert.equal(requests[0].short_analysis,'分析3');await tick(1200);assert.equal(requests.length,2);assert.equal(requests[1].pick_id,'4');assert.equal(requests[1].recommend_pick,'推薦4');assert.equal(forms[0].status.textContent,'✓ 已儲存');assert.equal(forms[1].status.textContent,'✓ 已儲存');assert.equal(requests[0].revision_token,'initial');
context.fetch=async(url,o)=>{assert.equal(JSON.parse(o.body).revision_token,'next');return {ok:false,status:403,async json(){throw new SyntaxError('HTML');}};};
forms[0].rec.listeners.input();await tick(2000);assert.match(forms[0].status.textContent,/請重新登入/);
context.fetch=async()=>({ok:true,async json(){throw new SyntaxError('HTML');}});
forms[1].rec.listeners.input();await tick(2800);assert.match(forms[1].status.textContent,/儲存失敗/);
const flush=context.window.flushPendingAutosaves;
assert.equal(await flush(),false);
context.fetch=async(url,o)=>({ok:JSON.parse(o.body).pick_id==='4',async json(){return {saved:true,revision_token:'later'};}});
assert.equal(await flush(),false);
assert.match(forms[0].status.textContent,/儲存失敗/);
assert.equal(forms[1].status.textContent,'✓ 已儲存');
let finish, warned=false;
context.fetch=async(url,o)=>{requests.push(JSON.parse(o.body));assert.ok(o.keepalive);return new Promise(resolve=>finish=resolve);};
forms[0].body.value='最後一句';forms[0].body.listeners.input();
events.beforeunload({preventDefault(){warned=true;}});
assert.ok(warned);
assert.equal(requests.at(-1).short_analysis,'最後一句');
const waiting=flush();
forms[0].body.value='更新';forms[0].body.listeners.input();
context.fetch=async(url,o)=>{const data=JSON.parse(o.body);assert.equal(data.revision_token,'fresh');assert.equal(data.short_analysis,'更新');return {ok:true,async json(){return {saved:true,revision_token:'final'};}};};
finish({ok:true,async json(){return {saved:true,revision_token:'fresh'};}});
assert.equal(await waiting,true);
assert.equal(forms[0].dataset.revision,'final');
events.beforeunload({preventDefault(){assert.fail('clean form');}});
const retried=[];
forms[0].dataset.retryToken='baseline';
context.fetch=async(url,o)=>{
    retried.push(JSON.parse(o.body));
    if(retried.length===1)return {ok:false,status:409,async json(){return {retry_revision_token:'renewed'};}};
    return {ok:true,async json(){return {saved:true,revision_token:'saved',retry_token:'new-baseline'};}};
};
forms[0].body.listeners.input();
assert.equal(await flush(),true);
assert.equal(retried.length,2);
assert.deepEqual(retried[1],{...retried[0],revision_token:'renewed'});
assert.equal(forms[0].dataset.retryToken,'new-baseline');
assert.equal(forms[0].dataset.revision,'saved');
console.log('D18 dashboard: independent forms, exact 800ms, both official fields and saved states PASS');})().catch(e=>{console.error(e);process.exitCode=1;});
