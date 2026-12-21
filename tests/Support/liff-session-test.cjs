// Run the actual LIFF request and submission helpers with a rotated session. No network.
const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
const blade = fs.readFileSync('resources/views/ppb/line/portal.blade.php','utf8');
const source = blade.slice(blade.indexOf('async function postWithSession'), blade.indexOf('const localDrafts='));
const csrf = {value:'old'}, button = {}, alerts = [], calls = [];
const form = {dataset:{viewer:'same',tokenUrl:'/token'},action:'/submit',querySelector:()=>csrf};
const draft = {text:'草稿',request_id:'unique',revision_token:'revision',file:{name:'demo.txt'}};
class FormData {
    constructor(){ Object.assign(this,draft); }
    set(key,value){this[key]=value;}
}
const response = (status, body) => ({status,ok:status===200,json:async()=>body});
let queue, reloads=0;
const context = {form, FormData, alert:m=>alerts.push(m), document:{getElementById:()=>button}, location:{reload(){reloads++;}},
    async fetch(url,options) {
        calls.push([url,options.headers['X-CSRF-TOKEN'],typeof options.body==='string'?options.body:{...options.body}]);
        return queue.shift();
    }};
vm.runInNewContext(source,context);
(async()=>{
    const expired=response(419), refreshed=response(200,{token:'new',viewer:'same'});
    queue=[expired,refreshed,response(200,{code:200})];
    assert.equal(await context.sendManuscript(),true);
    assert.equal(reloads,1);
    assert.deepEqual(calls.map(c=>c[0]),['/submit','/token','/submit']);
    assert.equal(calls[0][1],'old');
    assert.equal(calls[2][1],'new');
    assert.deepEqual(calls[2][2],{...draft,_token:'new'});
    assert.equal(calls[0][2].file,calls[2][2].file);
    for (const responses of [[expired,refreshed,expired],[expired,response(200,{viewer:'different',token:'other'})],[expired,response(403)]]) {
        calls.length=0;queue=responses;
        const count=queue.length;
        assert.equal(await context.sendManuscript(),false);
        assert.equal(calls.length,count);
        assert.equal(csrf.value,'new');
        assert.equal(form.inert,false);
        assert.equal(button.disabled,false);
        assert.match(alerts.at(-1),/保留/);
        assert.equal(reloads,1);
    }
    queue=[expired,response(200,{viewer:'same',token:'fresh'}),response(200,{saved:true})];
    const body=JSON.stringify(draft);
    assert.equal((await context.postWithSession('/autosave',{body})).status,200);
    assert.deepEqual(calls.at(-1),['/autosave','fresh',body]);
    console.log('LIFF session rotation, same-owner replay, bounded retry and preserved files PASS');
})().catch(e=>{console.error(e);process.exitCode=1;});
