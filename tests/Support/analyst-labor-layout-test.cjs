const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
const path=require('node:path');
const htmlPath=process.argv[2];
if(!htmlPath) throw new Error('Usage: node analyst-labor-layout-test.cjs rendered-dialog.html|tabs-dir [evidence-dir]');
const evidenceDir=process.argv[3];
if(evidenceDir) fs.mkdirSync(evidenceDir,{recursive:true});
(async()=>{
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH || '/usr/bin/chromium',headless:true,ignoreDefaultArgs:['--hide-scrollbars'],args:['--no-sandbox']});
    // LABOR_LAYOUT_DIR=/tmp/tabs vendor/bin/phpunit --filter test_labor_dialog_has_a_shared_host
    // Pass that existing directory to exercise all three rendered list pages.
    const tabs=fs.statSync(htmlPath).isDirectory()?['analyst','admin','temporary']:['standalone'];
    const results=[];
    for(const tab of tabs) for(const [width,height] of [[1920,1080],[1440,900],[1366,768],[1280,720],[580,800],[550,800],[420,800],[400,800],[320,640]]){
        const standalone=tab==='standalone';
        const html=fs.readFileSync(standalone?htmlPath:path.join(htmlPath,tab+'.html'),'utf8');
        const page=await browser.newPage({viewport:{width,height}});
        let uploaded=false;
        const posts=[];
        let rejectUpload=false;
        await page.route('**/*',async route=>{
            if (route.request().method()==='POST') {
                posts.push(route.request());
                return route.fulfill({status:rejectUpload?422:200,json:{message:'圖片已上傳。'}});
            }
            const asset=new URL(route.request().url()).pathname;
            if (['/assets/ppb/ppb-admin-csda-source.css','/assets/ppb/analyst-labor-details.js'].includes(asset) && !standalone)
                return route.fulfill({path:path.join(__dirname,'../../public',asset)});
            if(route.request().url().endsWith('/images/front'))return route.fulfill({status:200,contentType:'image/png',body:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=','base64')});
            if(route.request().url().endsWith('/images/back'))return route.fulfill({status:404});
            if(route.request().url().endsWith('/labor-details'))return route.fulfill({status:200,contentType:'application/json',body:JSON.stringify({details:{name:'元',phone:'',identity_number:'',registered_address:'',mailing_address:'',account:'',payment_method:'',nationality:''},front_uploaded:uploaded,back_uploaded:uploaded})});
            await route.abort();
        });
        await page.setContent(html);
        const open=page.locator(standalone?'#analystLaborOpen':'[data-analyst-labor]').first();
        await open.click();
        await page.waitForFunction(()=>!document.getElementById('analystLaborSave').disabled);
        const measure=()=>{
            const dialog=document.getElementById('analystLaborDialog');
            const body=document.querySelector('.analyst-labor-fields') || dialog;
            const rect=el=>{const r=el.getBoundingClientRect();return {left:r.left,top:r.top,right:r.right,bottom:r.bottom,width:r.width,height:r.height};};
            return {dialog:rect(dialog),body:rect(body),scrollTop:body.scrollTop,scrollHeight:body.scrollHeight,clientHeight:body.clientHeight,save:rect(document.getElementById('analystLaborSave')),close:rect(document.getElementById('analystLaborClose')),name:document.getElementById('labor-name').value};
        };
        const first=await page.evaluate(measure);
        assert(Math.abs(first.dialog.width-Math.min(660,width*0.92))<1,`${tab} at ${width}: ${first.dialog.width}px`);
        for(const key of ['save','close']){
            assert(first[key].top>=first.dialog.top && first[key].bottom<=first.dialog.bottom,`${width}x${height} ${key} clipped`);
            assert(first[key].left>=0 && first[key].right<=width && first[key].bottom<=height,`${width}x${height} ${key} outside viewport`);
            assert(first[key].height>=30,`${key} has no usable height`);
        }
        assert.equal(first.scrollTop,0,'opening scrolled field area');assert.equal(first.name,'元');
        assert.equal(await page.locator('#labor-account-field').isVisible(),false);
        for (const side of ['front','back']) {
            assert.equal(await page.locator('#labor-image-'+side).isVisible(),false);
            assert.equal(await page.locator('#labor-placeholder-'+side).isVisible(),true);
        }
        await page.selectOption('#labor-payment_method','bank');
        const layout=await page.evaluate(()=>{
            const body=document.querySelector('.analyst-labor-fields');
            const inputs=[...document.querySelectorAll('.analyst-labor-grid .field')];
            return {overflow:body.scrollWidth>body.clientWidth, fields:inputs.map(input=>{
                const {x,y,width,height}=input.getBoundingClientRect();
                return {name:input.name,x,y,width,height};
            })};
        });
        assert(!layout.overflow,'field area must not scroll horizontally');
        const f=layout.fields;
        assert.deepEqual(f.map(i=>i.name),['name','phone','identity_number','nationality','registered_address','mailing_address','payment_method','account']);
        if(Math.min(660,width*0.92)<520) {
            for (const [i,field] of f.entries()) {
                assert.equal(field.x,f[0].x);
                if(i)assert(field.y>f[i-1].y+f[i-1].height);
            }
        } else {
            for (const i of [0,2,6]) {
                assert.equal(f[i].y,f[i+1].y);
                assert(f[i+1].x>f[i].x+f[i].width);
            }
            for (const i of [4,5])assert.equal(f[i].width,f[1].x+f[1].width-f[0].x);
        }
        await page.fill('#labor-account','已存帳戶');
        await page.selectOption('#labor-payment_method','cash');
        assert.equal(await page.locator('#labor-account').isVisible(),false);
        assert.equal(await page.locator('#analystLaborForm').evaluate(form=>new FormData(form).get('account')),'已存帳戶');
        await page.locator('.analyst-labor-fields').evaluate(el=>{el.scrollTop=0;});
        if(evidenceDir) await page.screenshot({path:path.join(evidenceDir,`${tab}-dialog-${width}x${height}.png`)});
        if (width===400) {
            const gutter=await page.locator('.analyst-labor-fields').evaluate(el=>{
                el.scrollTop=(el.scrollHeight-el.clientHeight)/2;
                const edge=el.getBoundingClientRect().right;
                const right=Math.max(...Array.from(el.children,c=>c.getBoundingClientRect().right));
                return {gap:edge-right,bar:el.offsetWidth-el.clientWidth,scroll:el.scrollTop};
            });
            assert(gutter.scroll>0 && gutter.bar>0 && gutter.gap>=gutter.bar+8,'reserve a clear scrollbar lane');
            if(evidenceDir) await page.screenshot({path:path.join(evidenceDir,`${tab}-mid-scroll.png`)});
        }
        await page.locator('.analyst-labor-fields').evaluate(el=>{el.scrollTop=el.scrollHeight;});
        const last=await page.evaluate(measure);
        assert.deepEqual(first.save,last.save,'save moved while fields scrolled');assert.deepEqual(first.close,last.close,'close moved while fields scrolled');
        if (width===400 || width===1920) {
            const pickFile=async(side,key)=>{
                const button=page.locator('label.action[for=labor-'+side+']');
                const [chooser]=await Promise.all([
                    page.waitForEvent('filechooser',{timeout:3000}),
                    key ? page.locator('#labor-'+side).press(key) : button.click()
                ]);
                assert.equal(await chooser.element().getAttribute('id'),'labor-'+side);
                await chooser.setFiles([]);
            };
            for (const side of ['front','back']) assert(await page.locator('#labor-preview-'+side).isDisabled());
            await pickFile('front');
            await pickFile('back','Enter');
            await pickFile('front','Space');
            const front=page.locator('#labor-front');
            const back=page.locator('#labor-back');
            const png={name:'sample.png',mimeType:'image/png',buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=','base64')};
            await front.setInputFiles({...png,buffer:Buffer.alloc(5*1024*1024+1)});
            await page.locator('#labor-message-front').filter({hasText:'超過'}).waitFor();
            assert.equal(await front.inputValue(),'');
            await front.setInputFiles({...png,buffer:Buffer.from('not an image')});
            await page.locator('#labor-message-front').filter({hasText:'僅接受'}).waitFor();
            assert.equal(await front.inputValue(),'');
            assert.equal(posts.length,0);
            await front.setInputFiles([]);
            assert.equal(await page.locator('#labor-message-front').textContent(),'尚未上傳正面');
            await page.fill('#labor-phone','0912345678');
            await front.setInputFiles(png);
            await page.locator('#labor-image-front').waitFor({state:'visible',timeout:3000});
            assert.equal(await page.locator('#labor-placeholder-front').isVisible(),false);
            assert.match(await page.locator('#labor-image-front').getAttribute('src'),/images\/front$/);
            assert.equal(posts.length,1);
            assert.match(posts[0].url(),/images\/front$/);
            const body=posts[0].postDataBuffer().toString();
            assert.match(body,/name="front"/);
            assert.doesNotMatch(body,/name="phone"|name="back"/);
            assert.equal(await page.inputValue('#labor-phone'),'0912345678');
            rejectUpload=true;
            await back.setInputFiles(png);
            await page.locator('#labor-message-back').filter({hasText:'上傳失敗'}).waitFor();
            assert.equal(await back.inputValue(),'');
            assert.equal(await page.locator('#labor-image-front').isVisible(),true);
            await front.setInputFiles({...png,buffer:Buffer.from('bad')});
            await page.locator('#labor-clear-front').click();
            await page.locator('#labor-image-front').waitFor({state:'visible',timeout:3000});
            const preview=page.locator('#labor-preview-front');
            const zoom=page.locator('#laborZoom');
            let choosers=0;
            page.on('filechooser',()=>choosers++);
            for (const key of [null,'Enter','Space']) {
                if(key) await preview.press(key); else await preview.click();
                await zoom.waitFor({state:'visible',timeout:3000});
                assert.equal(await page.locator('#laborZoomImage').getAttribute('src'),await page.locator('#labor-image-front').getAttribute('src'));
                if (key) await page.click('#laborZoomClose'); else await page.keyboard.press('Escape');
                await zoom.waitFor({state:'hidden',timeout:3000});
                assert(await page.locator('#analystLaborDialog').isVisible());
            }
            assert.equal(choosers,0);
            assert.equal(posts.length,2);
        }
        await page.click('#analystLaborClose');await page.waitForFunction(()=>!document.getElementById('analystLaborDialog').open);
        uploaded=true;
        await open.click();
        await page.locator('#labor-image-front').waitFor({state:'visible',timeout:3000});
        await page.getByText('圖片載入失敗，請重新上傳').waitFor({state:'visible',timeout:3000});
        assert.equal(await page.locator('#labor-image-back').isVisible(),false);
        assert.equal(await page.locator('#labor-placeholder-front').isVisible(),false);
        assert.equal((await page.evaluate(measure)).scrollTop,0);
        await page.click('#analystLaborClose');
        uploaded=false;
        await open.click();
        await page.waitForFunction(()=>!document.getElementById('analystLaborSave').disabled);
        assert.equal(await page.locator('#labor-message-back').textContent(),'尚未上傳反面');
        assert.equal(await page.locator('#labor-image-front').getAttribute('src'),null);
        results.push({tab,viewport:`${width}x${height}`,...first,scrolledTo:last.scrollTop});await page.close();
    }
    if(evidenceDir) fs.writeFileSync(path.join(evidenceDir,'results.json'),JSON.stringify(results,null,2));
    console.log(JSON.stringify(results,null,2));await browser.close();
})().catch(error=>{console.error(error);process.exit(1);});
