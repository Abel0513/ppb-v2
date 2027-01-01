// D18 / DSH:1265-1303: execute the real Blade autosave block with a controlled clock, no HTTP.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const view=fs.readFileSync('resources/views/ppb/line/portal.blade.php','utf8');
let source=view.slice(view.indexOf('const AUTOSAVE_DEBOUNCE_MS='));source=source.slice(0,source.indexOf('\n@endif'));
source=source.replace(/\{\{ Illuminate\\Support\\Js::from\(route\('ppb.line.upload.autosave'\)\) \}\}/,"'/synthetic-autosave'");
let clock=0,next=0,fail=false;const timers=new Map(),requests=[],status={textContent:''},revision={value:''};
const file={value:'first.docx'};
const submissions=[],button={},reset={};
const select={value:'3',options:[{value:'3'},{value:'4'}]},rec={value:' 第一推 ',listeners:{},addEventListener(k,f){this.listeners[k]=f;}},text={value:' 第一段\n\n第二段 ',listeners:{},addEventListener(k,f){this.listeners[k]=f;}};
const context={postWithSession:(url,o)=>context.fetch(url,o),sendManuscript:async()=>{context.form.submit();return true;},Map,Promise,Error,TypeError,select,rec,text,picks:[{pick_id:3},{pick_id:4}],form:{addEventListener(k,f){this[k+'Handler']=f;},submit(){assert.equal(select.disabled,false);submissions.push([select.value,revision.value,text.value]);},querySelector(q){if(q.includes('reset'))return reset;return {value:'synthetic-csrf'};}},document:{getElementById(id){return id==='file-input'?file:id==='submit-button'?button:id==='draft-status'?status:revision;}},
setTimeout(f,ms){assert.equal(ms,800);const id=++next;timers.set(id,{at:clock+ms,f});return id;},clearTimeout(id){timers.delete(id);},
async fetch(url,o){assert.equal(url,'/synthetic-autosave');requests.push(JSON.parse(o.body));return {ok:!fail,async json(){return fail?{message:'測試失敗'}:{saved:true,revision_token:'synthetic-revision'};}};}};
const local=view.split('\n').find(line=>line.startsWith('const localDrafts='));
vm.runInNewContext(local+'\n'+source,context);
async function tick(now){clock=now;for(const [id,t] of timers)if(t.at<=clock){timers.delete(id);t.f();}for(let i=0;i<15;i++)await Promise.resolve();}
(async()=>{
context.count=()=>{};select.listeners={};select.addEventListener=(k,f)=>select.listeners[k]=f;
const selectionLine=view.split('\n').find(line=>line.startsWith("select?.addEventListener('change'"));
vm.runInNewContext(selectionLine,context);
rec.listeners.input();await tick(400);
select.value='4';select.listeners.change();assert.equal(file.value,'');select.value='3';select.listeners.change();
assert.equal(rec.value,' 第一推 ');assert.equal(text.value,' 第一段\n\n第二段 ');
select.value='4';rec.value='第二推';text.value='第二稿';text.listeners.input();
await tick(799);assert.equal(requests.length,0);await tick(800);assert.equal(requests.length,1);assert.equal(requests[0].pick_id,'3');assert.equal(requests[0].short_analysis,' 第一段\n\n第二段 ');
await tick(1199);assert.equal(requests.length,1);await tick(1200);assert.equal(requests.length,2);assert.equal(requests[1].pick_id,'4');assert.equal(requests[1].recommend_pick,'第二推');assert.equal(status.textContent,'✓ 已儲存');
fail=true;rec.value='';text.value='';text.listeners.input();await tick(2000);assert.equal(requests[2].recommend_pick,'');assert.equal(requests[2].short_analysis,'');assert.equal(status.textContent,'✗ 測試失敗');
// Review: execute the actual selection handler with a stale draft present.
context.picks[0]={pick_id:3,recommend_pick:'正式推薦',short_analysis:'正式稿\n\n第二段',revision_token:'official',draft:{recommend_pick:'錯誤舊草稿',short_analysis:'不得蓋回'}};
select.value='3';select.listeners.change();
assert.equal(rec.value,'正式推薦');assert.equal(text.value,'正式稿\n\n第二段');fail=false;text.value+='!';text.listeners.input();await tick(2800);
assert.equal(requests.at(-1).recommend_pick,'正式推薦');assert.equal(requests.at(-1).short_analysis,'正式稿\n\n第二段!');
assert.equal(requests.at(-1).revision_token,'official');
context.fetch=async()=>({ok:false,status:403,async json(){throw new SyntaxError('HTML');}});
text.listeners.input();await tick(3600);assert.match(status.textContent,/請重新登入/);
const submit=()=>context.form.submitHandler({preventDefault(){}});
await submit();
assert.match(status.textContent,/尚未送出/);
assert.equal(submissions.length,0);
assert.equal(button.disabled,false);
assert.equal(text.value,'正式稿\n\n第二段!');
// An open assignment belonging to someone else stays local until explicit takeover.
context.picks.push({pick_id:5,revision_token:'offer',is_substitute:1,can_autosave:false});
select.value='5';select.listeners.change();
rec.value='代班推薦';text.value='代班內容';text.listeners.input();
select.value='3';select.listeners.change();select.value='5';select.listeners.change();
assert.equal(text.value,'代班內容');assert.equal(rec.value,'代班推薦');
assert.equal(timers.size,0);
assert.equal(revision.value,'offer');
await submit();
assert.deepEqual(submissions.pop(),['5','offer','代班內容']);
vm.runInNewContext('submitting=false',context);
select.value='3';select.listeners.change();
let finish;
context.fetch=()=>new Promise(resolve=>{finish=resolve;});
text.listeners.input();await tick(4400);
const failed=submit();
finish({ok:false,status:409,async json(){return {message:'版本已過期'};}});
await failed;
assert.equal(submissions.length,0);
assert.match(status.textContent,/版本已過期.*尚未送出/);
// A network rejection blocks the waiting attempt only. Retrying needs no further typing.
context.fetch=async()=>{throw new TypeError('offline');};
text.listeners.input();await tick(5200);
assert.match(status.textContent,/連線失敗/);
context.fetch=()=>new Promise(resolve=>{finish=resolve;});
await submit();assert.equal(submissions.pop()[2],text.value);
vm.runInNewContext('submitting=false',context);
clock=4400;
text.listeners.input();await tick(5200);
text.value='最後修訂';text.listeners.input();
const waiting=submit();await submit();await tick(6000);
assert.equal(submissions.length,0);
assert.equal(timers.size,0);
finish({ok:true,async json(){return {saved:true,revision_token:'new-token'};}});
await waiting;
assert.deepEqual(submissions,[['3','new-token','最後修訂']]);
// Only one retry, with the same input. An unsuccessful retry leaves the text intact.
const attempts=[];
context.fetch=async(url,o)=>{
    attempts.push(JSON.parse(o.body));
    return {ok:false,status:409,async json(){return {retry_revision_token:'newer',message:'衝突'};}};
};
text.value='保留這段';text.listeners.input();await tick(6800);await tick(6801);
assert.equal(attempts.length,2);
assert.deepEqual(attempts[1],{...attempts[0],revision_token:'newer'});
assert.equal(text.value,'保留這段');
assert.match(status.textContent,/衝突/);
// Native reset selects the preselected long article after dispatching reset.
const resetStart=view.indexOf("form.addEventListener('reset'");
const resetSource=view.slice(resetStart,view.indexOf("@if($page!=='upload')",resetStart)).replace(/@if.*@endif/,'');
context.mode=()=>{};context.Event=class {};
let afterReset;
context.setTimeout=f=>{afterReset=f;};
select.dispatchEvent=()=>select.listeners.change();
vm.runInNewContext(resetSource,context);
context.form.resetHandler();
select.value='3';revision.value='';text.value='';afterReset();
assert.equal(revision.value,'new-token');
assert.equal(text.value,'正式稿\n\n第二段!');
console.log('D18 autosave: 800ms boundary, independent assignment timers, both fields, blank save, success/error statuses PASS');
})().catch(e=>{console.error(e);process.exitCode=1;});
