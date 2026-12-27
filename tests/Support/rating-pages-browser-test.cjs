// Optional browser regression; HTML is emitted by RatingPagePresentationTest using synthetic data only.
const fs=require('fs'),assert=require('assert'),{chromium}=require('playwright');
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.PPB_TEST_CHROMIUM||'/usr/bin/chromium',headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
 try {for(const name of ['index','salary','rating']){
 const detail=name==='index'?'#shortPickDetailContent':'#detailContent';
 const html=fs.readFileSync(`${process.argv[2]}/${name}.html`,'utf8'),page=await browser.newPage(),errors=[],requests=[];
 page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/*',async r=>{const u=new URL(r.request().url());requests.push(u.pathname);
 if(u.pathname==='/synthetic')return r.fulfill({contentType:'text/html',body:html});
 if(u.pathname.includes('/details/')){assert.equal(r.request().method(),'GET');assert.equal(u.searchParams.get('analyst_id'),'v2:7');assert.equal(u.searchParams.get('month'),'2026-11');}
 if(u.pathname.includes('/details/'))return r.fulfill({contentType:'application/json',body:JSON.stringify({code:1,month:'2026-11',analyst:'Synthetic',totalPay:100,lateTotal:-50,absentTotal:-100,rows:[]})});
 return r.abort();});
 await page.goto('http://localhost/synthetic');
 assert.equal(await page.locator('#tableBody tr').count(),1);
 await page.locator('#searchName').fill('absent');await page.evaluate(()=>doSearch());assert.equal(await page.locator('#tableBody tr:visible').count(),0);
 if(name!=='rating')assert.equal((await page.locator('tfoot tr td').allTextContents())[name==='salary'?7:6].trim(),'750');
 await page.evaluate(()=>resetSearch());assert.equal(await page.locator('#tableBody tr:visible').count(),1);
 if(name!=='salary'){await page.locator('#searchRank').selectOption('B');await page.evaluate(()=>doSearch());assert.equal(await page.locator('#tableBody tr:visible').count(),0);await page.evaluate(()=>resetSearch());await page.locator('#searchChange').selectOption('升級');await page.evaluate(()=>doSearch());assert.equal(await page.locator('#tableBody tr:visible').count(),1);await page.evaluate(()=>resetSearch());assert(await page.locator('#updateLatestRatingBtn').isDisabled());await page.evaluate(()=>updateLatestMonthlyRating());assert.equal(await page.locator('.score-low').count(),1);}
 if(name!=='rating'){for(const fn of ['openShortPickDetail','openLongPickDetail','openVideoDetail','openAbsenceDetail']){
 await page.evaluate(f=>window[f]('v2:7','Synthetic'),fn);await page.waitForTimeout(30);
 }assert.equal(requests.filter(u=>u.includes('/details/')).length,4);await page.evaluate(()=>renderShortPickRows([{gameNo:'G3',gameNoUnverified:true}]));assert.equal(await page.locator(detail+' .col-game[title]').getAttribute('title'),'待查證：賽事編號來源');await page.evaluate(()=>renderShortPickRows([{gameNo:'G001',gameNoUnverified:false}]));assert.equal(await page.locator(detail+' td.col-game').textContent(),'G001');assert.equal(await page.locator(detail+' td.col-game[title]').count(),0);}
 assert(!requests.some(u=>u.includes('rebuild')));assert.deepEqual(errors,[]);
 await page.close();console.log(`PASS ${name}: filters, totals, disabled action, modal GET, no JS errors`);
 }
 // Cold per-row fetch, zero display conversion, and failure state through the real inline script.
 for(const fail of [false,true]){const page=await browser.newPage();let html=fs.readFileSync(`${process.argv[2]}/index.html`,'utf8');
 html=html.replace(/data-initial="([^"]+)"/,(_,encoded)=>{const data=JSON.parse(encoded.replace(/&quot;/g,'"').replace(/&amp;/g,'&'));data._loading=true;data._reload=true;return `data-initial="${JSON.stringify(data).replace(/"/g,'&quot;')}"`;});
 await page.route('**/*',r=>r.request().url().endsWith('/synthetic')?r.fulfill({contentType:'text/html',body:html}):r.request().url().includes('/summary/')?r.fulfill({status:fail?500:200,contentType:'application/json',body:JSON.stringify({cells:{short:null,late:-50,absent:-100,long:400,video:400,total:650,rating:'D',next_rating:'C',score_0:59,score_1:60,score_2:0}})}):r.abort());
 await page.goto('http://localhost/synthetic');await page.waitForFunction(f=>document.querySelector('#tableBody tr').payState===(f?'failed':'ready'),fail);
 const texts=await page.locator('#tableBody tr td').allTextContents();assert.equal(texts[1].trim(),fail?'讀取失敗':'0');if(!fail)assert.equal(texts[9].trim(),'無資料');await page.close();console.log(`PASS progressive ${fail?'failure':'success'}`);
 }
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exit(1);});
