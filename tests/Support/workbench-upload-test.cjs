// dashboard.tpl modal flow against synthetic DOM/fetch; no network or LINE identity.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const elements=new Map(),requests=[],alerts=[];let responseView='',responseOkay=true,responseMessage='已保存 V2';
function el(id){if(!elements.has(id))elements.set(id,{value:'',style:{},files:[],className:'',textContent:'',classList:{add(){},remove(){},toggle(){}},addEventListener(){}});return elements.get(id);}
class Form {constructor(){this.values={};}append(k,v){this.values[k]=v;}}
let publication_warning=null,status='published',reloads=0,flushOk=true;
const context={window:{flushPendingAutosaves:async()=>flushOk},FormData:Form,crypto:{randomUUID:()=> 'synthetic-uuid'},alert:m=>alerts.push(m),location:{reload(){reloads++}},
 document:{body:{dataset:{assignedUploadUrl:'/liff/longtext',standaloneUpload:'/liff/longtext/standalone'}},getElementById:el,querySelector:()=>({content:'synthetic-csrf'}),querySelectorAll:()=>[]},
 async fetch(url,o){requests.push({url,...o});return {ok:responseOkay,async json(){return {publication_warning,status,publication_status:status,code:responseOkay?200:400,msg:responseMessage,view:responseView};}}}};
vm.createContext(context);vm.runInContext(fs.readFileSync('public/assets/ppb/workbench-legacy.js','utf8'),context);
(async()=>{
 context.openUploadModal({dataset:{pickId:'11',revision:'synthetic-revision',matchup:'A@B'}});el('modal-long-text').value='原文\n\n保留段落';
 await context.submitUpload();assert.equal(requests[0].url,'/liff/longtext');assert.deepEqual(requests[0].body.values,{mode:'text',text:'原文\n\n保留段落',pick_id:'11',revision_token:'synthetic-revision',request_id:'synthetic-uuid'});assert.equal(requests[0].headers['X-CSRF-TOKEN'],'synthetic-csrf');assert.equal(alerts.at(-1),'稿件已儲存，官網已發布。');
 context.openUploadModal({dataset:{pickId:'12',revision:'next',matchup:'A@B'}});context.switchModalTab('file');const file={name:'synthetic.docx'};el('modal-file-input').files=[file];await context.submitUpload();assert.equal(requests[1].body.values.file,file);assert.equal(requests[1].body.values.mode,'file');
 context.openLongTextModal();await context.submitLongText();assert.equal(alerts.at(-1),'請選擇文章分類');assert.equal(requests.length,2);
 el('lt-category').value='117';await context.submitLongText();assert.equal(alerts.at(-1),'請選擇作者');assert.equal(requests.length,2);
 el('lt-author').value='3';el('lt-long-text').value='獨立長文';await context.submitLongText();assert.equal(requests[2].url,'/liff/longtext/standalone');assert.equal(requests[2].body.values.author_analyst_id,'3');assert.equal(requests[2].body.values.category,'117');
 assert.equal(alerts.at(-1),'稿件已儲存，官網已發布。');
 responseView='https://csdatw.com/123';await context.submitLongText();assert.equal(alerts.at(-1),'稿件已儲存，官網已發布。\n\n文章連結：\nhttps://csdatw.com/123');
 responseView='';await context.submitLongText();assert.equal(alerts.at(-1),'稿件已儲存，官網已發布。');
 responseOkay=false;responseMessage='只支援 docx / odt / txt / pdf';context.openUploadModal({dataset:{pickId:'13',revision:'next',matchup:'A@B'}});el('modal-long-text').value='測試';await context.submitUpload();assert.equal(alerts.at(-1),'上傳失敗：只支援 docx / odt / txt / pdf');
 assert.equal(reloads,2);
 responseOkay=true;flushOk=false;
 for (const [value,label] of [['submitted','官網待發布'],['pending','官網待發布'],['failed','官網發布失敗'],['uncertain','尚未確認'],[null,'尚未確認']]) {
     status=value;context.openUploadModal({dataset:{pickId:'11'}});el('modal-long-text').value='有內容';
     await context.submitUpload();assert.ok(alerts.at(-1).includes(label));assert.match(alerts.at(-1),/仍有短文/);
 }
 assert.equal(reloads,2);
 context.openUploadModal({dataset:{pickId:'11'}});el('modal-long-text').value='有內容';
 publication_warning='長文已儲存，尚未設定 WordPress 作者帳號。';
 await context.submitUpload();assert.ok(alerts.at(-1).includes(publication_warning));
 publication_warning=null;
 context.openUploadModal({dataset:{pickId:'11'}});el('modal-long-text').value='有內容';
 for (const code of [502,504,419]) {
     context.fetch=async()=>({status:code,ok:false,async json(){throw new SyntaxError('HTML');}});
     await context.submitUpload();assert.ok(alerts.at(-1).includes(code===419?'重新登入':String(code)));assert.equal(el('modal-submit-btn').disabled,false);
 }
 // A late response must not touch the new instance, even if the same button is reused.
 const open=id=>{context.openUploadModal({dataset:{pickId:id}});el('modal-long-text').value='場次'+id;};
 let resolveA,resolveB;
 context.fetch=()=>new Promise(resolve=>{resolveA=resolve;});
 const success={ok:true,json:async()=>({code:200,publication_status:'published'})};
 flushOk=true;
 open('A');const first=context.submitUpload();
 open('B');assert.equal(el('modal-submit-btn').disabled,false);
 context.fetch=()=>new Promise(resolve=>{resolveB=resolve;});
 const second=context.submitUpload(),before=alerts.length;
 resolveA(success);await first;
 assert.equal(el('modal-submit-btn').disabled,true);
 assert.equal(el('modal-long-text').value,'場次B');
 assert.equal(alerts.length,before);assert.equal(reloads,2);
 let flush,started;
 const waiting=new Promise(resolve=>{started=resolve;});
 context.window.flushPendingAutosaves=()=>new Promise(resolve=>{flush=resolve;started();});
 resolveB(success);await waiting;
 open('C');flush(true);await second;
 assert.equal(reloads,2);assert.equal(alerts.length,before);
 assert.equal(el('modal-long-text').value,'場次C');
 for(const r of requests){for(const key of ['line_id','analyst_id','author_id','url'])assert.equal(r.body.values[key],undefined);}
 console.log('Workbench modals: text/file, revision/UUID/CSRF, category/author guards, no client identity PASS');
})().catch(e=>{console.error(e);process.exitCode=1;});
