const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
const path=require('node:path');
const htmlPath=process.argv[2];
if(!htmlPath) throw new Error('Usage: node analyst-labor-layout-test.cjs rendered-dialog.html [evidence-dir]');
const evidenceDir=process.argv[3];
if(evidenceDir) fs.mkdirSync(evidenceDir,{recursive:true});
(async()=>{
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH || '/usr/bin/chromium',headless:true,args:['--no-sandbox']});
    const html=fs.readFileSync(htmlPath,'utf8');
    const results=[];
    for(const [width,height] of [[1440,900],[1366,768],[1280,720],[420,800]]){
        const page=await browser.newPage({viewport:{width,height}});
        await page.route('**/*',async route=>{
            if(route.request().url().endsWith('/labor-details'))return route.fulfill({status:200,contentType:'application/json',body:JSON.stringify({details:{name:'元',phone:'',identity_number:'',registered_address:'',mailing_address:'',account:'',payment_method:'',nationality:''},front_uploaded:false,back_uploaded:false})});
            await route.abort();
        });
        await page.setContent(html);
        await page.click('#analystLaborOpen');
        await page.waitForFunction(()=>!document.getElementById('analystLaborSave').disabled);
        const measure=()=>{
            const dialog=document.getElementById('analystLaborDialog');
            const body=document.querySelector('.analyst-labor-fields') || dialog;
            const rect=el=>{const r=el.getBoundingClientRect();return {left:r.left,top:r.top,right:r.right,bottom:r.bottom,width:r.width,height:r.height};};
            return {dialog:rect(dialog),body:rect(body),scrollTop:body.scrollTop,scrollHeight:body.scrollHeight,clientHeight:body.clientHeight,save:rect(document.getElementById('analystLaborSave')),close:rect(document.getElementById('analystLaborClose')),name:document.getElementById('labor-name').value};
        };
        const first=await page.evaluate(measure);
        for(const key of ['save','close']){
            assert(first[key].top>=first.dialog.top && first[key].bottom<=first.dialog.bottom,`${width}x${height} ${key} clipped`);
            assert(first[key].left>=0 && first[key].right<=width && first[key].bottom<=height,`${width}x${height} ${key} outside viewport`);
            assert(first[key].height>=30,`${key} has no usable height`);
        }
        assert.equal(first.scrollTop,0,'opening scrolled field area');assert.equal(first.name,'元');
        assert(first.scrollHeight>first.clientHeight,'field area should scroll');
        if(evidenceDir) await page.screenshot({path:path.join(evidenceDir,`analyst-dialog-${width}x${height}.png`)});
        await page.locator('.analyst-labor-fields').evaluate(el=>{el.scrollTop=el.scrollHeight;});
        const last=await page.evaluate(measure);
        assert.deepEqual(first.save,last.save,'save moved while fields scrolled');assert.deepEqual(first.close,last.close,'close moved while fields scrolled');
        await page.click('#analystLaborClose');await page.waitForFunction(()=>!document.getElementById('analystLaborDialog').open);
        results.push({viewport:`${width}x${height}`,...first,scrolledTo:last.scrollTop});await page.close();
    }
    if(evidenceDir) fs.writeFileSync(path.join(evidenceDir,'results.json'),JSON.stringify(results,null,2));
    console.log(JSON.stringify(results,null,2));await browser.close();
})().catch(error=>{console.error(error);process.exit(1);});
