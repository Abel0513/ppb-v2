const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const ids = ['analystLaborOpen','analystLaborDialog','analystLaborForm','analystLaborError','analystLaborSave','analystLaborStatus','analystLaborClose','analystLaborStatusClose','labor-image-front','labor-image-back'];
const nodes = Object.fromEntries(ids.map(id => [id, {hidden: false, dataset:{}, events:{}, hasAttribute(){return false;}, addEventListener(e,cb){this.events[e]=cb;},showModal(){this.open=true;},close(){this.open=false; this.events.close?.();},removeAttribute(a){delete this[a];}}]));
const fields = Object.fromEntries(['name','phone','identity_number','registered_address','mailing_address','account','payment_method','nationality'].map(k=>[k,{value:'',type:'text'}]));
const form = nodes.analystLaborForm;
form.dataset={readUrl:'/read',saveUrl:'/save'};
form.elements={namedItem:key=>fields[key]};
form.reset=()=>{for(const f of Object.values(fields))f.value='';};
for (const side of ['front','back']) nodes[`labor-image-${side}`].dataset.url=`/images/${side}`;
let stored={name:'元',phone:'',account:'',payment_method:''};let uploads=false;let calls=[];
const context={document:{getElementById:id=>nodes[id],querySelectorAll:()=>[]},FormData:class{constructor(){this.data=Object.fromEntries(Object.entries(fields).map(([k,f])=>[k,f.value]));}},fetch:async(url,opts)=>{
    calls.push([url,opts]);
    if(url==='/save'){stored=opts.body.data;uploads=true;return {ok:true,json:async()=>({message:'勞報資料已儲存。'})};}
    return {ok:true,json:async()=>({details:stored,front_uploaded:uploads,back_uploaded:uploads})};
}};
vm.runInNewContext(fs.readFileSync('public/assets/ppb/analyst-labor-details.js','utf8'),context);
(async()=>{
    await nodes.analystLaborOpen.events.click();assert.equal(nodes.analystLaborDialog.open,true);assert.equal(fields.name.value,'元');
    fields.phone.value='0912345678';fields.account.value='銀行 帳號';fields.nationality.value='foreign_183';
    await form.events.submit({preventDefault(){}});assert.equal(nodes.analystLaborDialog.open,false);assert.equal(nodes.analystLaborStatus.open,true);
    nodes.analystLaborStatusClose.events.click();assert.equal(nodes.analystLaborStatus.open,false);
    await nodes.analystLaborOpen.events.click();assert.equal(fields.phone.value,'0912345678');assert.equal(fields.account.value,'銀行 帳號');assert.equal(fields.nationality.value,'foreign_183');
    assert.equal(nodes['labor-image-front'].src,'/images/front');assert.equal(nodes['labor-image-back'].src,'/images/back');
    assert.equal(nodes['labor-image-front'].hidden,false);assert.equal(nodes['labor-image-back'].hidden,false);
    nodes.analystLaborClose.events.click();assert.equal(nodes.analystLaborDialog.open,false);
    assert.deepEqual(calls.map(c=>c[0]),['/read','/save','/read']);console.log('PASS dialog open/save/status/reopen, independent image labels and URLs');
})().catch(e=>{console.error(e);process.exitCode=1;});
