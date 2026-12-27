const assert=require('node:assert/strict');const fs=require('node:fs');const vm=require('node:vm');
const source=fs.readFileSync('public/assets/ppb/salary-document-link.js','utf8');
async function run(token,ok=true,network=false,jsonOk=true,base='/labor-salary'){
 const message={textContent:''},panel={hidden:true,dataset:{documentBase:base}},requests=[],navigation=[];let cleaned=false;let release;
 const gate=new Promise(resolve=>{release=resolve});
 const context={document:{getElementById:id=>id==='salaryLinkError'?panel:message,querySelector:()=>({content:'csrf'})},location:{hash:'#'+token,pathname:base,replace:url=>navigation.push(url)},history:{replaceState:()=>{cleaned=true}},fetch:async(url,options)=>{assert.ok(cleaned);requests.push({url,options});await gate;if(network)throw new Error('offline');return {ok,json:async()=>({ok:jsonOk})}},console};
 vm.runInNewContext(source,context);
 if(/^[a-f0-9]{64}$/.test(token)){assert.equal(panel.hidden,true);assert.equal(message.textContent,'');assert.deepEqual(navigation,[]);}
 release();await new Promise(resolve=>setImmediate(resolve));
 assert.ok(cleaned);return {message,panel,requests,navigation};
}
(async()=>{
 let result=await run('a'.repeat(64));assert.deepEqual(result.navigation,['/labor-salary/document']);assert.equal(result.requests.length,1);
 assert.equal(result.panel.hidden,true);let r=result.requests[0];assert.equal(r.url,'/labor-salary/open');assert.equal(r.options.method,'POST');assert.equal(r.options.cache,'no-store');assert.equal(r.options.referrerPolicy,'no-referrer');assert.equal(r.options.headers['X-CSRF-TOKEN'],'csrf');assert.equal(JSON.parse(r.options.body).document_token,'a'.repeat(64));
 for(const [ok,network,jsonOk] of [[false,false,true],[true,true,true],[true,false,false]]){result=await run('b'.repeat(64),ok,network,jsonOk);assert.deepEqual(result.navigation,[]);assert.equal(result.panel.hidden,false);assert.ok(result.message.textContent);assert.ok(!result.message.textContent.includes('b'.repeat(64)));}
 result=await run('invalid');assert.equal(result.panel.hidden,false);assert.ok(result.message.textContent);assert.equal(result.requests.length,0);assert.deepEqual(result.navigation,[]);
 for(const base of ['/labor-salary','/labor-report']){
  const token=base==='/labor-report'?Buffer.from('synthetic-readonly-capability').toString('base64'):'c'.repeat(64);
  result=await run(token,true,false,true,base);assert.deepEqual(result.navigation,[base+'/document']);assert.equal(result.requests[0].url,base+'/open');assert.equal(result.panel.hidden,true);assert.equal(JSON.parse(result.requests[0].options.body).document_token,token);
  result=await run(token,false,false,true,base);assert.deepEqual(result.navigation,[]);assert.equal(result.panel.hidden,false);
 }
 result=await run('bad$token',true,false,true,'/labor-report');assert.equal(result.requests.length,0);assert.equal(result.panel.hidden,false);
 console.log('PASS salary-link JS: single-click protected PDF navigation, fragment removed, CSRF exchange, invalid/expired/network/invalid-JSON closed');
})().catch(error=>{console.error(error);process.exitCode=1});
