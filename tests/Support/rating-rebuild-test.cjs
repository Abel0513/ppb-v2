const fs=require('fs'),vm=require('vm'),assert=require('assert');
let script=fs.readFileSync('resources/views/ppb/rating/rebuild-script.blade.php','utf8').replace(/<\/?script>/g,'').replace(/\{\{[^]*?\}\}/g,'"/synthetic"');
for(const type of ['cancel','http','json','code','success','network']){
 let calls=0,alerts=[],headers={},btn={disabled:false,innerText:''},ctx={document:{getElementById:()=>btn},confirm:t=>{assert.equal(t,'確定要更新最新月份的分析師評級嗎？');return type!=='cancel'},alert:m=>alerts.push(m),window:{location:{}},XMLHttpRequest:function(){calls++;this.open=(m,u)=>assert.equal(m,'POST');this.setRequestHeader=(k,v)=>headers[k]=v;this.send=()=>{assert(btn.disabled);assert.equal(btn.innerText,'更新中...');if(type==='network')return this.onerror();this.status=type==='http'?409:200;this.responseText=type==='json'?'bad':JSON.stringify(type==='code'?{code:0,msg:'衝突'}:{code:1,msg:'重新計算評級完成'});this.onload();};}};
 vm.createContext(ctx);vm.runInContext(script,ctx);ctx.updateLatestMonthlyRating();
 if(type==='cancel'){assert.equal(calls,0);continue;}assert.equal(calls,1);assert(!btn.disabled);assert.equal(btn.innerText,'更新當月評級');assert(headers['X-CSRF-TOKEN']);
 assert.equal(alerts[0],({http:'更新失敗，HTTP 狀態：409',json:'更新失敗：回傳格式錯誤',code:'衝突',success:'重新計算評級完成',network:'更新失敗：網路錯誤'})[type]);if(type==='success')assert.equal(ctx.window.location.href,'/synthetic');
}
console.log('rating rebuild browser branches PASS');
