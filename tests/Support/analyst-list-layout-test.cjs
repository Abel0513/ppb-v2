const {chromium}=require('playwright');
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const dir=process.argv[2],evidence=process.argv[3];if(!dir)throw new Error('Usage: node analyst-list-layout-test.cjs rendered-dir [evidence-dir]');
if(evidence)fs.mkdirSync(evidence,{recursive:true});
(async()=>{
    const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH||'/usr/bin/chromium',headless:true,args:['--no-sandbox']});
    const indexHtml=fs.readFileSync(path.join(dir,'analyst-list-index.html'),'utf8');
    const editHtml=fs.readFileSync(path.join(dir,'analyst-list-edit.html'),'utf8');
    const savedHtml=fs.readFileSync(path.join(dir,'analyst-list-saved.html'),'utf8');
    const origin='https://v2.csdatw.xyz',start=origin+'/admin/analysts?filter=all&page=1';const results=[];
    for(const [width,height] of [[1440,900],[1366,768],[1280,720],[1920,1080],[2511,1440],[2560,1440],[420,800]]){
        const page=await browser.newPage({viewport:{width,height}});let updated=false,writes=0;
        let switches=0;
        await page.route('**/*',async route=>{
            const request=route.request(),url=new URL(request.url());
            if(url.origin!==origin)return route.abort();
            if(url.pathname.startsWith('/assets/')||url.pathname.startsWith('/Public/')){
                const file=path.join('public',url.pathname);if(fs.existsSync(file))return route.fulfill({path:file});return route.abort();
            }
            if(url.pathname==='/admin/analysts')return route.fulfill({contentType:'text/html',body:updated?indexHtml.replace('<strong>洛老師</strong>','<strong>洛老師更新</strong>'):indexHtml});
            if(url.pathname==='/admin/analysts/8/schedule-visibility'){
                assert.equal(request.method(),'PATCH');
                assert(request.headers()['x-csrf-token']);
                assert.deepEqual(request.postDataJSON(),{schedule_visible:switches===0});
                switches++;
                return route.fulfill({status:switches===1?200:422,json:{schedule_visible:true}});
            }
            if(url.pathname==='/admin/analysts/7/edit')return route.fulfill({contentType:'text/html',body:editHtml});
            if(url.pathname==='/admin/analysts/7'&&request.method()==='POST'){
                const form=new URLSearchParams(request.postData());assert.equal(form.get('modal'),'1');assert.equal(form.get('_method'),'PUT');assert.equal(form.get('name'),'洛老師更新');
                updated=true;writes++;return route.fulfill({contentType:'text/html',body:savedHtml});
            }
            const labor=url.pathname.match(/^\/admin\/analysts\/(7|8)\/labor-details$/);
            if(labor)return route.fulfill({contentType:'application/json',body:JSON.stringify({details:{name:labor[1]==='7'?'洛老師':'神宗一郎',phone:'',identity_number:'',registered_address:'',mailing_address:'',account:'',payment_method:'',nationality:''},front_uploaded:false,back_uploaded:false})});
            return route.abort();
        });
        await page.goto(start);
        const overview=await page.locator('#analystBindingTable').evaluate(table=>{
            const box=el=>{const r=el.getBoundingClientRect();return {x:r.x,y:r.y,right:r.right,bottom:r.bottom,width:r.width,height:r.height};};
            const scroll=table.parentElement;
            const textBox=el=>{const range=document.createRange();range.selectNodeContents(el);return range.getBoundingClientRect();};
            const rows=Array.from(table.tBodies[0].rows).map(row=>({id:row.cells[0].textContent.trim(),nameWidth:box(row.cells[1]).width,lineNameWidth:box(row.cells[5]).width, nameGap:textBox(row.cells[2]).left-textBox(row.cells[1]).right,lineGap:textBox(row.cells[6]).left-textBox(row.cells[5]).right,actionBounds:box(row.cells[7]),bindingTextRight:textBox(row.cells[6]).right,otherGaps:Array.from({length:6},(_,i)=>textBox(row.cells[i+1]).left-textBox(row.cells[i]).right),buttons:Array.from(row.cells[row.cells.length-1].querySelectorAll('button')).map(b=>({text:b.textContent.trim(),...box(b)}))}));
            return {headers:Array.from(table.tHead.rows[0].cells).map(c=>c.textContent.trim()),scrollLeft:scroll.scrollLeft,scrollWidth:scroll.scrollWidth,clientWidth:scroll.clientWidth,bounds:box(scroll),table:box(table),columns:Array.from(table.tHead.rows[0].cells).map(c=>box(c).width),rows};
        });
        assert.deepEqual(overview.headers,['ID','姓名','身份','賽事排班顯示','資料操作','LINE 顯示名稱','綁定狀態','LINE 操作']);
        const bound=overview.rows.find(row=>row.id==='#8');assert.deepEqual(bound.buttons.map(b=>b.text),['換綁','解除綁定']);
        assert.deepEqual(await page.locator('#analystBindingTable tbody tr:first-child .person-tools button').allTextContents(), ['勞報資料','編輯']);
        assert.equal(overview.scrollLeft,0);
        assert(overview.scrollWidth<=overview.clientWidth+1);
        if(width===420) assert.equal(await page.locator('#analystBindingTable tbody tr').first().evaluate(row=>getComputedStyle(row).display),'grid');
        if(width>=1280){
            assert(Math.abs(overview.table.width-overview.clientWidth)<=1,`${width} table must fill the card`);
            assert(Math.abs(bound.buttons[0].x-(bound.actionBounds.x+10))<=1,`${width} actions must start at the left padding`);
            const bindingGap=bound.buttons[0].x-bound.bindingTextRight;
            assert(bindingGap<=Math.max(...bound.otherGaps)+8,`${width} binding-to-action gap must not be an outlier`);
            assert(overview.scrollWidth<=overview.clientWidth+1,`${width} overview requires horizontal scrolling`);
            for(const b of bound.buttons){assert(b.x>=overview.bounds.x&&b.right<=overview.bounds.right+.1,`${width} ${b.text} is clipped before interaction`);}
            for(let i=1;i<bound.buttons.length;i++){
                const a=bound.buttons[i-1],b=bound.buttons[i];
                assert(b.x-a.right>=7.9||b.y-a.bottom>=7.9,`${width} actions touch or overlap`);
            }
        }
        assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'page must not overflow horizontally');
        if(evidence)await page.screenshot({path:path.join(evidence,`overview-${width}x${height}.png`)});

        const toggle=page.locator('[data-schedule-url$="/8/schedule-visibility"]');
        assert.equal(await toggle.isChecked(),false);
        await toggle.click();
        await page.waitForFunction(()=>document.querySelector('[data-schedule-url$="/8/schedule-visibility"]').defaultChecked);
        assert.equal(await toggle.isChecked(),true);
        const warning=page.waitForEvent('dialog');
        page.once('dialog',dialog=>dialog.accept());
        await toggle.click();
        assert.match((await warning).message(),/無法確認/);
        assert.equal(await toggle.isChecked(),true);
        assert.equal(switches,2);
        assert.equal(page.url(),start);
        for(const [id,name] of [[7,'洛老師'],[8,'神宗一郎']]){
            await page.locator(`[data-analyst-labor][data-read-url$="/${id}/labor-details"]`).click();
            await page.waitForFunction(()=>!document.getElementById('analystLaborSave').disabled);
            assert.equal(await page.locator('#labor-name').inputValue(),name);assert.equal(page.url(),start);
            if(id===7&&evidence)await page.screenshot({path:path.join(evidence,`labor-${width}x${height}.png`)});
            await page.locator('#analystLaborClose').click();
        }
        await page.locator('[data-analyst-edit*="/7/edit"]').click();
        const frame=page.frameLocator('#analystEditFrame');await frame.locator('#name').waitFor();assert.equal(page.url(),start);
        assert.equal(await frame.locator('#name').inputValue(),'洛老師');
        assert.equal(await frame.locator('#analystLaborOpen').count(),0);
        const save=frame.locator('button[type="submit"]'),cancel=frame.locator('#analystEditCancel');
        const rects={save:await save.boundingBox(),cancel:await cancel.boundingBox(),name:await frame.locator('#name').boundingBox(),status:await frame.locator('#status').boundingBox()};
        const d=await page.locator('#analystEditDialog').boundingBox();
        for(const key of ['save','cancel']){const r=rects[key];assert(r.y>=d.y&&r.y+r.height<=d.y+d.height+.1,`${width} ${key} clipped`);assert(r.y+r.height<=height&&r.x+r.width<=width,`${width} ${key} outside viewport`);assert(r.height>=30);}
        if(width>640)assert.equal(rects.name.y,rects.status.y,'name and status must share desktop row');else assert(rects.status.y>rects.name.y);
        const scrollTop=await frame.locator('.analyst-profile-fields').evaluate(el=>el.scrollTop);assert.equal(scrollTop,0);
        if(evidence)await page.screenshot({path:path.join(evidence,`edit-${width}x${height}.png`)});
        await frame.locator('.analyst-profile-fields').evaluate(el=>el.scrollTop=el.scrollHeight);
        assert.deepEqual(await save.boundingBox(),rects.save,'footer moved while fields scrolled');
        await cancel.click();await page.waitForFunction(()=>!document.getElementById('analystEditDialog').open);assert.equal(page.url(),start);assert.equal(writes,0);
        await page.locator('[data-analyst-edit*="/7/edit"]').click();await frame.locator('#name').waitFor();
        await page.locator('#analystEditDismiss').click();await page.waitForFunction(()=>!document.getElementById('analystEditDialog').open);assert.equal(writes,0);
        if(width===1440){
            await page.locator('[data-analyst-edit*="/7/edit"]').click();await frame.locator('#name').waitFor();await frame.locator('#name').fill('洛老師更新');
            await save.click();await page.waitForFunction(()=>Array.from(document.querySelectorAll('table strong')).some(el=>el.textContent==='洛老師更新'));assert.equal(page.url(),start);assert.equal(writes,1);
        }
        results.push({viewport:`${width}x${height}`,overview,dialog:d,save:rects.save,cancel:rects.cancel,parallel:width>640,initialScrollTop:scrollTop});await page.close();
    }
    if(evidence)fs.writeFileSync(path.join(evidence,'results.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));await browser.close();
})().catch(e=>{console.error(e);process.exit(1);});
