const fs=require('fs'),vm=require('vm'),assert=require('assert');
function classes(){return {v:new Set,add(...s){s.forEach(x=>this.v.add(x))},remove(...s){s.forEach(x=>this.v.delete(x))},toggle(s,on){on?this.v.add(s):this.v.delete(s)},contains(s){return this.v.has(s)}}}
// Execute the ported legacy modal, including XHR load/save, not a copy of its math.
{
 const nodes={},alerts=[],requests=[],toggles=[];
 const node=id=>nodes[id]??=( {textContent:'',style:{},classList:classes(),getAttribute(k){return this.attrs?.[k]},querySelectorAll(){return toggles},insertAdjacentHTML(where,html){this.tag=html}} );
 const context={document:{getElementById:node,querySelectorAll:()=>toggles,querySelector:()=>({value:'synthetic-csrf'})},alert:m=>alerts.push(m),console,crypto:{randomUUID:()=> 'synthetic-uuid'},XMLHttpRequest:class{constructor(){requests.push(this)}open(method,url){this.method=method;this.url=url}setRequestHeader(){}send(body){this.body=body}}};vm.createContext(context);vm.runInContext(fs.readFileSync('public/assets/ppb/ppb-schedule-dialogs.js','utf8'),context);
 const trigger={getAttribute:k=>({'data-pick-id':'7','data-game-id':'G21','data-matchup':'Away@Home','data-game-info':'2026/12/01 11:00 ｜ 讓分 -5','data-analyst-name':'Synthetic','data-recommend':'<script>unsafe</script>','data-type':'bonus','data-rating-url':'/rating'}[k])};
 context.openRating({getAttribute:()=>0});assert.equal(alerts.pop(),'此分析師尚未指派');
 context.openRating(trigger);assert(node('ratingMask').classList.contains('show'));assert.equal(node('ratingGameBadge').textContent,'G21');assert.equal(node('ratingAnalystMeta').textContent,'推薦：<script>unsafe</script> ');assert(node('ratingAnalystMeta').tag.includes('BONUS'));assert(!node('ratingAnalystMeta').tag.includes('unsafe'));
 let xhr=requests.at(-1);xhr.responseText=JSON.stringify({sections:{delivery:0,compliance:30,professional:0},average:10,pick:{_source_type:'v2',_source_id:20,score_delivery_time:0,score_word_count:60,score_typos:0},save_url:'/save',revision:2,month:'2026-12',source_sha256:'a'.repeat(64)});xhr.onload();assert.equal(context.ratingData.submitTime,0);assert.equal(context.ratingData.typo,0);assert.equal(context.ratingData.wordCount,60);
 // Old getRating (ADM:2173-2206): no pick, or every score 0, means 尚無評鑑資料 -> resetRating defaults 60/60/90 = 70.
 const zeroPick={_source_type:'v2',_source_id:21,score_delivery_time:0,score_word_count:0,score_format:0,score_typos:0,score_semantic_clarity:0,score_reference_accuracy:0,score_logic_consistency:0,score_language_appropriateness:0,score_professional_bonus:0};
 for(const unrated of [{sections:null,average:null,pick:zeroPick,save_url:'/save'},{sections:null,average:null,pick:null,save_url:null},{pick:null}]){
   context.ratingData.typo=5;xhr.responseText=JSON.stringify(unrated);xhr.onload();
   assert.equal(node('section1-score').textContent,60);assert.equal(node('section2-score').textContent,60);assert.equal(node('section3-score').textContent,90);assert.equal(node('ratingTotal').textContent,70);
   assert.equal(context.ratingData.submitTime,60);assert.equal(context.ratingData.wordCount,60);assert.equal(context.ratingData.typo,20);
 }
 // Saved rating with some zeros keeps those zeros (sections non-null).
 xhr.responseText=JSON.stringify({sections:{delivery:0,compliance:20,professional:10},pick:{_source_type:'v2',_source_id:22,score_delivery_time:0,score_word_count:40,score_format:0,score_typos:10,score_semantic_clarity:0,score_reference_accuracy:0,score_logic_consistency:0,score_language_appropriateness:0,score_professional_bonus:0}});xhr.onload();
 assert.equal(context.ratingData.submitTime,0);assert.equal(context.ratingData.formatRule,0);assert.equal(node('section2-score').textContent,20);assert.equal(node('ratingTotal').textContent,10);
 // Bonus-only negative rating counts as rated.
 xhr.responseText=JSON.stringify({sections:{delivery:0,compliance:0,professional:-3},pick:{...zeroPick,score_professional_bonus:-3}});xhr.onload();assert.equal(context.ratingData.bonus,-3);assert.equal(context.ratingData.submitTime,0);
 // Restore the rated receipt used by the save checks below.
 xhr.responseText=JSON.stringify({sections:{delivery:0,compliance:30,professional:0},pick:{_source_type:'v2',_source_id:20,score_delivery_time:0,score_word_count:60,score_typos:0},save_url:'/save',revision:2,month:'2026-12',source_sha256:'a'.repeat(64)});xhr.onload();
 for(let i=0;i<30;i++)context.adjustBonus(-1);assert.equal(context.ratingData.bonus,-10);assert(node('rating-bonus').classList.contains('negative'));for(let i=0;i<30;i++)context.adjustBonus(1);assert.equal(context.ratingData.bonus,10);
 context.resetRating();assert.equal(node('section2-score').textContent,60);assert.equal(node('section3-score').textContent,90);assert.equal(node('ratingTotal').textContent,70);
 for(const [total,color] of [[80,'#16a34a'],[79,'#3b82f6'],[60,'#3b82f6'],[59,'#dc2626']]){context.ratingData={submitTime:total*3,wordCount:0,formatRule:0,typo:0,clarity:0,reference:0,logic:0,wording:0,bonus:0};context.updateAllScores();assert.equal(node('ratingTotal').style.color,color)}
 const toggle={getAttribute:k=>k==='data-key'?'typo':'10',parentElement:{querySelectorAll:()=>[toggle]},classList:classes()};context.setToggle(toggle);assert.equal(context.ratingData.typo,10);assert(toggle.classList.contains('active'));
 context.saveRating();xhr=requests.at(-1);assert.equal(xhr.method,'POST');assert.equal(xhr.url,'/save');assert.equal(new URLSearchParams(xhr.body).get('revision'),'2');assert.equal(new URLSearchParams(xhr.body).get('schedule_scope'),'rating');xhr.status=409;xhr.responseText=JSON.stringify({message:'來源資料已變更，請重新讀取後再評鑑。'});xhr.onload();assert.equal(alerts.pop(),'儲存失敗：來源資料已變更，請重新讀取後再評鑑。');
 context.saveRating();xhr=requests.at(-1);xhr.status=200;xhr.responseText='{"revision":3}';xhr.onload();assert(alerts.pop().startsWith('評鑑已儲存！\n平均分：'));assert(!node('ratingMask').classList.contains('show'));
 assert.equal(context.pickScore(0,60),0);assert.equal(context.pickScore(null,60),60);
}
// Execute old analyst-list searching, resetting, sort toggling and null ordering.
{
 const rows=[['Alice','B','45','60'],['Bob','S','',''],['Carol','A','55','70']].map(([name,rank,rate,score])=>({style:{},getAttribute:k=>({'data-name':name,'data-rank':rank,'data-month-rate':rate,'data-total-score':score}[k])}));
 const input={value:''},select={value:''},body={querySelectorAll:()=>rows,appendChild(row){rows.splice(rows.indexOf(row),1);rows.push(row)}};
 const ths=['month_rate','total_score','rank_label'].map(col=>({textContent:col+' ⇅',getAttribute:()=>col,addEventListener(e,fn){this.click=fn}}));
 const document={querySelectorAll:q=>q==='.tab'?[]:q==='#tableBody tr'?rows:ths,getElementById:id=>({searchName:input,searchRank:select,tableBody:body}[id]),querySelector:q=>ths.find(t=>q.includes('"'+t.getAttribute()+'"'))};
 let js=fs.readFileSync('resources/views/ppb/legacy-admin/analyst-list.blade.php','utf8').split('<script>')[1].split('</script>')[0].replace('@json($currentMonth)','"2026-12"').replace(/\{\{ route\('ppb.analyst-list.page'\) \}\}/g,'/list/page');
 const c={document,window:{location:{}},console};vm.createContext(c);vm.runInContext(js,c);
 input.value='ali';c.doSearch();assert.equal(rows[0].style.display,'');assert.equal(rows[1].style.display,'none');c.resetSearch();assert(rows.every(r=>r.style.display===''));
 ths[0].click.call(ths[0]);assert.deepEqual(rows.map(r=>r.getAttribute('data-name')),['Carol','Alice','Bob']);assert(ths[0].textContent.endsWith('▼'));ths[0].click.call(ths[0]);assert.deepEqual(rows.map(r=>r.getAttribute('data-name')),['Alice','Carol','Bob']);assert(ths[0].textContent.endsWith('▲'));
 ths[2].click.call(ths[2]);assert.deepEqual(rows.map(r=>r.getAttribute('data-rank')),['S','A','B']);
}
// Execute original client-side video month switching.
{
 const tabs=['2026-12','2026-11'].map(month=>({dataset:{month},classList:classes(),addEventListener(e,fn){this.click=fn}}));const sections=tabs.map(t=>({dataset:t.dataset,classList:classes()}));
 const js=fs.readFileSync('resources/views/ppb/legacy-admin/videos.blade.php','utf8').split('<script>')[1].split('  const people')[0];vm.runInNewContext(js,{document:{querySelectorAll:q=>q==='.tab'?tabs:sections}});tabs[1].click();assert(sections[1].classList.contains('active'));assert(!sections[0].classList.contains('active'));
}
// Owner review: monthly initiative is 0..5; only per-pick bonus permits negatives.
// Execute the actual two functions from the single-page Blade (not copied clamp logic).
{
 const source=fs.readFileSync('resources/views/ppb/evaluations/show.blade.php','utf8');
 const c={monthlyRatingData:{initiative:0},pickRatingData:{bonus:0},updateMonthlyScores(){},updatePickScores(){},document:{getElementById:()=>({textContent:'',classList:classes()})}};
 vm.createContext(c);
 for(const fn of ['adjustMonthlyInitiative','adjustPickBonus']){
  const actual=source.match(new RegExp('function '+fn+'\\(delta\\) \\{[\\s\\S]*?\\n        \\}'));
  assert(actual,'actual Blade function must exist: '+fn);vm.runInContext(actual[0],c);
 }
 for(let i=0;i<20;i++)c.adjustMonthlyInitiative(-1);assert.equal(c.monthlyRatingData.initiative,0);
 for(let i=0;i<20;i++)c.adjustMonthlyInitiative(1);assert.equal(c.monthlyRatingData.initiative,5);
 c.adjustMonthlyInitiative(-1);assert.equal(c.monthlyRatingData.initiative,4);
 for(let i=0;i<30;i++)c.adjustPickBonus(-1);assert.equal(c.pickRatingData.bonus,-10);
 for(let i=0;i<30;i++)c.adjustPickBonus(1);assert.equal(c.pickRatingData.bonus,10);
 c.adjustPickBonus(-1);assert.equal(c.pickRatingData.bonus,9);
}
console.log('batch3b modal XHR/zero/default/toggle/bonus/colors/conflict + analyst search/sort + video tabs PASS');
