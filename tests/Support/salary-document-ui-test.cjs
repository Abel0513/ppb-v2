const assert=require('node:assert/strict');const fs=require('node:fs');const vm=require('node:vm');
const source=fs.readFileSync('public/assets/ppb/salary-document-link.js','utf8');
async function run(token,ok=true,network=false){
 const message={textContent:''},link={hidden:true};const requests=[];let cleaned=false;
 const context={document:{getElementById:id=>id==='salaryLinkMessage'?message:link,querySelector:()=>({content:'csrf'})},location:{hash:'#'+token,pathname:'/labor-salary'},history:{replaceState:()=>{cleaned=true}},fetch:async(url,options)=>{requests.push({url,options});if(network)throw new Error('offline');return {ok}},console};
 vm.runInNewContext(source,context);await new Promise(resolve=>setImmediate(resolve));
 assert.ok(cleaned);return {message,link,requests};
}
(async()=>{
 let result=await run('a'.repeat(64));assert.equal(result.link.hidden,false);assert.equal(result.requests.length,1);
 let r=result.requests[0];assert.equal(r.url,'/labor-salary/open');assert.equal(r.options.method,'POST');assert.equal(r.options.cache,'no-store');assert.equal(r.options.referrerPolicy,'no-referrer');assert.equal(r.options.headers['X-CSRF-TOKEN'],'csrf');assert.equal(JSON.parse(r.options.body).document_token,'a'.repeat(64));
 for(const [ok,network] of [[false,false],[true,true]]){result=await run('b'.repeat(64),ok,network);assert.equal(result.link.hidden,true);assert.ok(result.message.textContent);assert.ok(!result.message.textContent.includes('b'.repeat(64)));}
 result=await run('invalid');assert.equal(result.requests.length,0);assert.equal(result.link.hidden,true);
 console.log('PASS salary-link JS: fragment removed, CSRF exchange, no token URL/storage, invalid/expired/network failures closed');
})().catch(error=>{console.error(error);process.exitCode=1});
