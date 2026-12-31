const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const node=()=>({hidden:false,dataset:{},events:{},addEventListener(e,fn){this.events[e]=fn;},showModal(){this.open=true;},close(){this.open=false;this.events.close?.();},removeAttribute(a){delete this[a];}});
const ids=['laborZoom','laborZoomTitle','laborZoomImage','laborZoomClose','analystLaborDialog','analystLaborForm','analystLaborFields','analystLaborError','analystLaborSave','analystLaborStatus','analystLaborMessage','analystLaborClose','analystLaborStatusClose','labor-image-front','labor-image-back','labor-account-field','labor-placeholder-front','labor-placeholder-back','labor-message-front','labor-message-back'];
for (const side of ['front','back']) ids.push('labor-preview-'+side,'labor-'+side,'labor-filename-'+side,'labor-clear-'+side,'labor-progress-'+side);
const nodes=Object.fromEntries(ids.map(k=>[k,node()]));
const fields=Object.fromEntries(['name','phone','identity_number','registered_address','mailing_address','account','payment_method','nationality'].map(k=>[k,{value:'',type:'text'}]));
fields.payment_method.addEventListener=(event,fn)=>{fields.payment_method[event]=fn;};
const form=nodes.analystLaborForm;form.elements={namedItem:k=>fields[k]};form.reset=()=>Object.values(fields).forEach(f=>f.value='');
const openers=[7,8].map(id=>Object.assign(node(),{dataset:{readUrl:`/read/${id}`,saveUrl:`/save/${id}`,frontUrl:`/images/${id}/front`,backUrl:`/images/${id}/back`},hasAttribute:k=>k==='data-analyst-labor'}));
const profiles={7:{name:'元',payment_method:'bank',account:'已存帳戶',nationality:'domestic'},8:{name:'子乃花',nationality:'foreign_183'}};
let pending7=null,delay7=false;const calls=[];
const context={document:{getElementById:k=>nodes[k]||null,querySelectorAll:()=>openers},FormData:class{delete(key){delete this.data[key];}constructor(){this.data=Object.fromEntries(Object.entries(fields).map(([k,v])=>[k,v.value]));}},fetch:async(url,options)=>{
    calls.push(url);const id=Number(url.split('/').pop());
    if(url.startsWith('/save/')){profiles[id]=options.body.data;return {ok:true,json:async()=>({message:'已儲存'})};}
    const value={ok:true,json:async()=>({details:{...profiles[id]},front_uploaded:true,back_uploaded:true})};
    if(id===7&&delay7)return new Promise(resolve=>pending7=()=>resolve(value));
    return value;
}};
vm.runInNewContext(fs.readFileSync('public/assets/ppb/analyst-labor-details.js','utf8'),context);
(async()=>{
    await openers[0].events.click();assert.equal(fields.name.value,'元');assert.equal(nodes['labor-image-front'].src,'/images/7/front');
    assert.equal(nodes['labor-account-field'].hidden,false);
    const staleError=nodes['labor-image-back'].onerror;
    nodes.analystLaborClose.events.click();await openers[1].events.click();assert.equal(fields.name.value,'子乃花');assert.equal(nodes['labor-image-back'].src,'/images/8/back');
    nodes['labor-image-back'].onload();staleError();
    assert.equal(nodes['labor-image-back'].hidden,false);
    assert.equal(nodes['labor-account-field'].hidden,true);assert.equal(fields.account.value,'');
    fields.phone.value='0987654321';await form.events.submit({preventDefault(){}});assert.equal(profiles[8].phone,'0987654321');assert.equal(profiles[7].phone,undefined);
    nodes.analystLaborStatusClose.events.click();
    delay7=true;const slow=openers[0].events.click();nodes.analystLaborClose.events.click();await openers[1].events.click();pending7();await slow;
    assert.equal(fields.name.value,'子乃花','late previous-row response must not replace current profile');assert.equal(form.dataset.saveUrl,'/save/8');
    assert.deepEqual(calls,['/read/7','/read/8','/save/8','/read/7','/read/8']);
    console.log('PASS correct row URLs, private reads, independent saves and stale-response rejection');
})().catch(e=>{console.error(e);process.exitCode=1;});
