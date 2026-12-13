// Execute the shipped dashboard JS with a fake DOM/clock. No browser or external request.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
let clock=0,serial=0;const timers=new Map(),requests=[];
function field(value){return {value,listeners:{},addEventListener(k,f){this.listeners[k]=f;}};}
function form(id){return {dataset:{pickId:id},action:'/synthetic-autosave',rec:field('推薦'+id),body:field('分析'+id),status:{textContent:''},querySelector(s){return s==='[name="recommend_pick"]'?this.rec:s==='[name="short_analysis"]'?this.body:s==='[data-save-status]'?this.status:{value:'synthetic-csrf'};},addEventListener(){}};}
const forms=[form('3'),form('4')];
const context={Map,Promise,Error,document:{querySelectorAll(s){return s==='[data-workbench-autosave]'?forms:[];},getElementById(){return null;},querySelector(){return null;}},
setTimeout(f,ms){assert.ok(ms===800||ms===2000);const id=++serial;timers.set(id,{at:clock+ms,f});return id;},clearTimeout(id){timers.delete(id);},
async fetch(url,o){assert.equal(url,'/synthetic-autosave');requests.push(JSON.parse(o.body));return {ok:true,async json(){return {saved:true};}};}};
vm.runInNewContext(fs.readFileSync('public/assets/ppb/workbench-autosave.js','utf8'),context);
async function tick(now){clock=now;for(const [id,t] of timers)if(t.at<=clock){timers.delete(id);t.f();}for(let i=0;i<15;i++)await Promise.resolve();}
(async()=>{forms[0].rec.listeners.input();await tick(400);forms[1].body.listeners.input();await tick(799);assert.equal(requests.length,0);await tick(800);assert.equal(requests.length,1);assert.equal(requests[0].pick_id,'3');assert.equal(requests[0].short_analysis,'分析3');await tick(1200);assert.equal(requests.length,2);assert.equal(requests[1].pick_id,'4');assert.equal(requests[1].recommend_pick,'推薦4');assert.equal(forms[0].status.textContent,'✓ 已儲存');assert.equal(forms[1].status.textContent,'✓ 已儲存');console.log('D18 dashboard: independent forms, exact 800ms, both official fields and saved states PASS');})().catch(e=>{console.error(e);process.exitCode=1;});
