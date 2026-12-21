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
const select = {value:'2', options:[{value:'2',textContent:'B【待發布】'}], dispatchEvent(){}};
const localDrafts = new Map(), request = {};
const context = {form, FormData, select, localDrafts, modeInput:null, Event:class {}, alert:m=>alerts.push(m), document:{getElementById:()=>button}, location:{reload(){reloads++;}},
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
    // A is unsent, only B may be posted. The server issues a new id for the next submission.
    form.querySelector = q => q.includes('request_id') ? request : csrf;
    for (const pending of [{short_analysis:'長文草稿'}, {short_analysis:'代班稿',recommend_pick:'推薦'}]) {
        select.value='2';
        draft.pick_id='2';
        localDrafts.set('1',pending);
        localDrafts.set('2',{short_analysis:'正式送出'});
        queue=[response(200,{code:200,msg:'上傳成功！',next_request_id:'new-id'})];
        calls.length=0;
        await context.sendManuscript();
        assert.equal(calls.length,1);
        assert.equal(calls[0][2].pick_id,'2');
        assert.equal(reloads,1);
        assert.equal(localDrafts.get('1'),pending);
        assert.equal(localDrafts.has('2'),false);
        assert.equal(request.defaultValue,'new-id');
        assert.equal(form.inert,false);
        assert.equal(button.disabled,false);
    }
    context.select=null;
    form.remove=()=>{};
    for(const [status,view,label,visible] of [
        ['published','https://csdatw.com/123','已發布',true],
        ['published','https://csdatw.com.invalid/123','已發布',false],
        ['published','','已發布',false], ['submitted','','待發布',false],
        ['uncertain','https://csdatw.com/123','請勿重複上傳',false],
        ['processing','','處理中',false], ['failed','','發布失敗',false]
    ]) {
        const nodes={'submit-button':button,'article-link':{hidden:true},'publication-message':{},'standalone-result':{hidden:true}};
        context.document.getElementById=id=>nodes[id];
        queue=[response(200,{id:5,status,view})];
        await context.sendManuscript();
        assert.equal(nodes['standalone-result'].hidden,false);
        assert.ok(nodes['publication-message'].textContent.includes(label));
        assert.equal(nodes['article-link'].hidden,!visible);
        if(visible)assert.equal(nodes['article-link'].href,view);
    }
    console.log('LIFF session rotation, same-owner replay, bounded retry and preserved files PASS');
})().catch(e=>{console.error(e);process.exitCode=1;});
