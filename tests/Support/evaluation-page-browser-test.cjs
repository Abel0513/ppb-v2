// Synthetic rendered document only; no external requests or real records.
const fs=require('fs'),assert=require('assert'),{chromium}=require('playwright');
(async()=>{const browser=await chromium.launch({executablePath:'/usr/bin/chromium',headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
try{const page=await browser.newPage(),errors=[],posts=[];page.on('pageerror',e=>errors.push(e.message));
const html=fs.readFileSync(process.argv[2],'utf8');await page.route('**/*',r=>{
 const u=new URL(r.request().url());if(u.pathname==='/synthetic')return r.fulfill({contentType:'text/html',body:html});
 if(u.pathname.endsWith('/months'))return r.fulfill({contentType:'application/json',body:JSON.stringify({code:1,msg:'成功',data:[{value:'2026-05',label:'2026/5月'},{value:'2026-03',label:'2026/3月'}]})});
 if(u.pathname.endsWith('/saveEvaluation')||u.pathname.endsWith('/saveRating')){assert.equal(r.request().method(),'POST');assert(r.request().headers()['x-csrf-token']);const p=new URLSearchParams(r.request().postData());assert(p.get('request_id'));assert.equal(p.get('revision'),'0');assert.equal(p.get('source_sha256'),'a'.repeat(64));posts.push(p);return r.fulfill({contentType:'application/json',body:JSON.stringify({code:0,msg:'Synthetic rejection'})});}
 if(u.pathname.endsWith('/rating'))return r.fulfill({contentType:'application/json',body:JSON.stringify({code:0,msg:'尚無評鑑資料'})});return r.abort();
});page.on('dialog',d=>d.dismiss());await page.goto('https://v2.csdatw.xyz/synthetic');await page.waitForFunction(()=>document.querySelectorAll('.tab').length===2);assert.equal(await page.locator('.tab.active').innerText(),'2026/5月');
await page.evaluate(()=>openMonthlyEvaluationModal());assert(await page.locator('#monthlyEvaluationModal').evaluate(e=>e.classList.contains('active')));await page.evaluate(()=>saveMonthlyEvaluation({preventDefault(){}}));await page.waitForFunction(()=>true);await page.waitForTimeout(100);assert.equal(posts.length,1);
await page.evaluate(()=>{closeMonthlyEvaluationModal();currentPickId='legacy:77';savePickRating();});await page.waitForTimeout(100);assert.equal(posts.length,2);assert.equal(posts[1].get('pick_id'),'legacy:77');assert.notEqual(posts[0].get('request_id'),posts[1].get('request_id'));assert.deepEqual(errors,[]);console.log('PASS old inline JS: month tabs, modal, both POSTs, CSRF, unique UUID, revision/hash, no JS errors');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exit(1);});
