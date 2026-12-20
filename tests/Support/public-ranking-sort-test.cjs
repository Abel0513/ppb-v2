const fs=require('fs'),vm=require('vm'),assert=require('assert');
const code=fs.readFileSync('resources/js/analyst-performance.js','utf8');
const classes=(initial='')=>({values:new Set(initial.split(' ').filter(Boolean)),add(v){this.values.add(v)},remove(v){this.values.delete(v)},contains(v){return this.values.has(v)}});
const headers=['month_rate','month_record','recent10_rate','recent10_record','bonus_record','bonus_rate'].map(key=>({key,classList:classes(key==='month_rate'?'sort-desc':''),getAttribute(){return key},addEventListener(type,fn){this.click=()=>fn.call(this)}}));
let rows=[],tabs=[];const requests=[];
const body={dataset:{monthsUrl:'/months',analystsUrl:'/data'}};
const tbody={html:'',get innerHTML(){return this.html},set innerHTML(html){this.html=html;rows=[...html.matchAll(/<tr\b([^>]*)>([\s\S]*?)<\/tr>/g)].map(m=>({html:m[0],attrs:Object.fromEntries([...m[1].matchAll(/(data-[\w-]+)="([^"]*)"/g)].map(a=>[a[1],a[2]])),name:(m[2].match(/analyst-name">([^<]*)/)||[])[1],cells:Array((m[2].match(/<td\b/g)||[]).length),getAttribute(k){return this.attrs[k]}}))},querySelectorAll(){return rows},appendChild(row){rows.splice(rows.indexOf(row),1);rows.push(row)}};
const tabContainer={set innerHTML(html){this.html=html;tabs=[...html.matchAll(/<div class="tab([^"]*)"(?: data-month="([^"]*)")?>(.*?)<\/div>/g)].map(m=>({classList:classes(m[1]),month:m[2],getAttribute(){return this.month},addEventListener(type,fn){this.click=()=>fn.call(this)}}))},get innerHTML(){return this.html}};
const table={querySelectorAll(){return headers},querySelector(selector){return headers.find(h=>selector.includes('"'+h.key+'"'))}};
let loaded;const context={document:{body,getElementById(id){return {tableBody:tbody,tabsContainer:tabContainer,analystTable:table}[id]},querySelectorAll(){return tabs},createElement(tag){return {href:'',get outerHTML(){return '<'+tag+' href="'+this.href+'">'+this.html+'</'+tag+'>'},set textContent(s){this.html=String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')},get innerHTML(){return this.html}}}},window:{addEventListener(type,fn){loaded=fn}},XMLHttpRequest:class{open(method,url,async){assert.equal(method,'GET');assert.equal(async,true);this.url=url}send(){requests.push(this)}respond(data,status=200){this.status=status;this.responseText=JSON.stringify(data);this.onload()}}};
vm.createContext(context);vm.runInContext(code,context);
assert.equal(context.currentSort.column,'month_rate');assert.equal(context.currentSort.direction,'desc');assert(headers[0].classList.contains('sort-desc'));
[44,45,54,55].forEach((r,i)=>assert.equal(context.getRateClass(r),['rate-low','rate-mid','rate-mid','rate-high'][i]));
const record=(name,rate,win=1,lose=1)=>({id:name,name,month_rate:rate,month_win:win,month_lose:lose,recent10_rate:rate,recent10_win:win,recent10_lose:lose,bonus_rate:rate,bonus_win:win,bonus_lose:lose});
loaded();assert.equal(requests[0].url,'/months');requests.shift().respond({code:1,data:[{value:'2026-12',label:'2026/12月'},{value:'2026-11',label:'2026/11月'}]});assert(tabs[0].classList.contains('active'));assert.equal(requests[0].url,'/data?month=2026-12');
requests.shift().respond({code:1,data:[record('B',45,2),record('A',55,3),record('N',null,null,null)]});assert.deepEqual(rows.map(r=>r.name),['A','B','N']);assert(tbody.html.includes('class="win"'));assert(tbody.html.includes('class="lose"'));assert(tbody.html.includes('未分析'));assert(tbody.html.includes('未達10場'));
headers[0].click();assert.deepEqual(rows.map(r=>r.name),['B','A','N']);assert(headers[0].classList.contains('sort-asc'));
headers[1].click();assert.equal(context.currentSort.direction,'desc');assert.deepEqual(rows.map(r=>r.name),['A','B','N']);
tabs[1].click();assert.equal(requests[0].url,'/data?month=2026-11');assert(tabs[1].classList.contains('active'));requests.shift().respond({code:1,data:[record('B',45,2),record('A',55,3)]});assert.deepEqual(rows.map(r=>r.name),['A','B']);assert.equal(context.currentSort.column,'month_record');
for(const key of ['month_rate','month_record','recent10_rate','recent10_record','bonus_record','bonus_rate'])for(const direction of ['asc','desc']){context.renderTable([record('N',null,null,null),record('Low',40,1),record('High',60,5)]);context.sortTable(key,direction);assert.equal(rows[2].name,'N');assert.equal(rows[0].name,direction==='asc'?'Low':'High')}
for(const key of ['recent10_record','bonus_record'])for(const direction of ['asc','desc']){context.renderTable([record('Zero',0,0,10),record('One',10,1,9)]);context.sortTable(key,direction);assert.deepEqual(rows.map(r=>r.name),['One','Zero'])}
context.renderTable([record('TieFirst',50,2,9),record('TieSecond',50,2,1)]);context.sortTable('month_record','desc');assert.deepEqual(rows.map(r=>r.name),['TieFirst','TieSecond']);
context.renderTable([record('ZeroZero',null,0,0),record('One',10,1,9)]);context.sortTable('month_record','asc');assert.equal(rows[1].name,'ZeroZero');
context.renderTable([record('<img src=x onerror=bad()>',55)]);assert(tbody.html.includes('&lt;img'));assert(!tbody.html.includes('<img'));
context.renderTable([]);assert(tbody.html.includes('本月無資料'));
context.loadAvailableMonths();requests.shift().respond({code:1,data:[]});assert(tbody.html.includes('無可用月份資料'));
context.loadMonthData('2026-12');requests.shift().respond({code:0,msg:'test'});assert(tbody.html.includes('載入失敗：test'));
context.loadMonthData('2026-12');requests.shift().onerror();assert(tbody.html.includes('載入失敗，請稍後再試'));
console.log('Legacy ranking JS: AJAX/tabs/render/styles/sort/nulls/zero-win/stability/escaping PASS');

context.isLogin=true;context.renderTable([{...record('<b>Safe</b>',55),stats_url:'/admin/evaluations/v2/107'}]);assert(tbody.html.includes('<a href="/admin/evaluations/v2/107">&lt;b&gt;Safe&lt;/b&gt;</a>'));
context.isLogin=false;context.renderTable([{...record('Guest',55),stats_url:'/admin/evaluations/legacy/4'}]);assert(!tbody.html.includes('<a '));

body.dataset.selectedMonth='2026-11';
context.loadAvailableMonths();
requests.shift().respond({code:1,data:[{value:'2026-12',label:'12月'},{value:'2026-11',label:'11月'}]});
assert(tabs[1].classList.contains('active'));
assert.equal(requests[0].url,'/data?month=2026-11');
requests.shift().respond({code:1,data:[]});
assert(tbody.html.includes('colspan="7"'));
for (const load of [context.loadAvailableMonths,context.loadMonthData]) {
    load('2026-11');
    requests.shift().respond({},503);
    assert(tbody.html.includes('colspan="7"') && tbody.html.includes('失敗'));
}
assert(!code.includes('colspan="6"'));
