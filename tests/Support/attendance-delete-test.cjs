const fs=require('fs'),vm=require('vm'),assert=require('assert');
const source=fs.readFileSync('public/assets/ppb/ppb-attendance.js','utf8');
for(const scenario of ['success','legacy','404','422','403','419','503','500','json','network']){
 let boot,xhr,uuid=0,events=[];
 const cls={active:false,add(c){assert.equal(c,'show');this.active=true},remove(c){assert.equal(c,'show');this.active=false;events.push('close')}};
 const cancel={},confirm={disabled:false},button={dataset:{attendanceDelete:JSON.stringify({source:'v2',subject_type:'v2',subject_id:'4',game_id:'7'})}},modal={dataset:{url:'/delete',csrf:'synthetic'},classList:cls,querySelector(q){return q==='[data-cancel]'?cancel:confirm}};
 button.addEventListener=(e,fn)=>button.click=fn;
 const context={document:{addEventListener(e,fn){boot=fn},getElementById(){return modal},querySelectorAll(){return [button]}},crypto:{randomUUID(){return 'synthetic-'+(++uuid)}},location:{reload(){assert(!cls.active,'closeModal must precede reload');events.push('reload')}},alert:m=>{assert(!cls.active,'closeModal must precede alert');events.push(m)},XMLHttpRequest:class{constructor(){xhr=this}open(method,url){assert.equal(method,'POST');assert.equal(url,'/delete')}setRequestHeader(k,v){if(k==='X-CSRF-TOKEN')assert.equal(v,'synthetic')}send(data){this.payload=JSON.parse(data)}}};
 vm.createContext(context);vm.runInContext(source,context);boot();button.click();assert(cls.active);confirm.onclick.call(confirm);assert(confirm.disabled);assert.equal(xhr.payload.request_id,'synthetic-1');
 if(scenario==='network')xhr.onerror();else{
  xhr.status=['success','legacy','json'].includes(scenario)?200:Number(scenario);
  xhr.responseText=scenario==='json'?'bad':JSON.stringify(scenario==='success'?{status:1}:{status:0,msg:scenario==='legacy'?'舊資料轉入後才能刪除':scenario==='404'?'資料不存在':scenario==='422'?'缺少參數':'must not display HTTP internals'});xhr.onload();
 }
 assert(!confirm.disabled);assert(!cls.active);assert.equal(events[0],'close');
 assert.equal(events[1],scenario==='success'?'reload':scenario==='legacy'?'舊資料轉入後才能刪除':scenario==='404'?'資料不存在':scenario==='422'?'缺少參數':'刪除失敗');
 button.click();modal.onclick({target:modal});assert(!cls.active);button.click();cancel.onclick();assert(!cls.active);
}
console.log('attendance deletion close-before-alert/reload / HTTP messages / network / cancel PASS');
