@php
$progressFields=$page === 'index' ? ['short_analysis','late_amount','absent_amount','long_analysis','video_fee','total_salary','rank_next','rank_current','rating_change','score_current','score_prev1','score_prev2'] : ($page === 'salary' ? ['short_analysis','late_amount','absent_amount','long_analysis','video_fee','other_amount','total_salary'] : ['rank_next','rank_current','rating_change','score_current','score_prev1','score_prev2']);
@endphp
<script>
// V2 read-only summary wiring. The legacy filter and modal functions above remain inline.
(function () {
    const fields = @json($progressFields);
    const map = {short_analysis:'short',late_amount:'late',absent_amount:'absent',long_analysis:'long',video_fee:'video',total_salary:'total',rank_next:'next_rating',rank_current:'rating',score_current:'score_0',score_prev1:'score_1',score_prev2:'score_2'};
    const salaryOther = @json($page === 'salary');
    const zeroFloor = @json($currentMonth >= \App\Services\Ppb\Labor\PayrollMonths::ZERO_PAY_FROM);
    const salaryTotal = row => {
        const amount = row.baseSalary + row.otherAmount;
        return zeroFloor ? Math.max(0, amount) : amount;
    };
    const payFields = ['short_analysis','late_amount','absent_amount','long_analysis','video_fee',...(salaryOther?['other_amount']:[]),'total_salary'];
    const rows = Array.from(document.querySelectorAll('#tableBody tr[data-summary-url]'));
    const totals = () => {
        const footer = document.querySelector('tfoot tr'); if (!footer) return;
        payFields.forEach((field,i) => {
            const cell = footer.cells[i+1];
            cell.textContent = field!=='other_amount'&&rows.some(r=>r.payState==='failed')?'讀取失敗':(field!=='other_amount'&&rows.some(r=>r.payState==='loading')?'載入中...':String(rows.reduce((sum,r)=>sum+(parseInt(r.payValues[field],10)||0),0)));
            cell.classList.toggle('total-negative', Number(cell.textContent)<0);
        });
    };
    const render = (row, values, state) => {
        row.payValues=values; row.payState=state;
        values.rank_next=['S','A','B','C','D'].includes(values.rank_next)?values.rank_next:'-';values.rank_current=['S','A','B','C','D'].includes(values.rank_current)?values.rank_current:'-';
        const order={S:4,A:3,B:2,C:1}, next=values.rank_next, current=values.rank_current;
        values.rating_change=!order[next]||!order[current]?'無資料':(order[next]>order[current]?'升級':(order[next]<order[current]?'降級':'維持'));
        values.rating_change_class={'升級':'change-up','降級':'change-down','維持':'change-stay','無資料':'change-none'}[values.rating_change];
        row.dataset.rank=current;row.dataset.change=values.rating_change;
        fields.forEach((field,i)=>{
            const cell=row.cells[i+1], span=cell.querySelector('span'), target=span||cell;
            if(state!=='ready'&&field!=='other_amount'){target.textContent=state==='failed'?'讀取失敗':'載入中...';return;}
            if(field.startsWith('rank_')) {cell.innerHTML='<span class="'+(['S','A','B','C','D'].includes(values[field])?'rank-text':'rank-empty')+'"></span>';cell.firstElementChild.textContent=['S','A','B','C','D'].includes(values[field])?values[field]:'-';}
            else if(field==='rating_change'){target.textContent=values.rating_change;target.className='change-status '+values.rating_change_class;}
            else {const number=parseInt(values[field],10)||0;target.textContent=number;target.classList.toggle('amount-negative',number<0&&!field.startsWith('score_'));target.classList.toggle('score-low',field.startsWith('score_')&&number>0&&number<60);}
        });totals();
    };
    rows.forEach(row=>{row.payState='loading';row.payValues={};});
    const queue=[];
    rows.forEach(row=>{
        const item=JSON.parse(row.dataset.initial);
        row.otherAmount=Number(item.other_amount)||0;
        row.baseSalary=Number(item.signed_base)||0;
        render(row,item,item._failed?'failed':(item._loading?'loading':'ready'));
        if(item._reload)queue.push(row);
    });
    let active=0;
    const pump=()=>{while(active<4&&queue.length){const row=queue.shift();active++;
        fetch(row.dataset.summaryUrl,{headers:{Accept:'application/json'},credentials:'same-origin'}).then(r=>{if(!r.ok)throw Error();return r.json();}).then(data=>{
            const values={};
            Object.entries(map).forEach(([old,key])=>values[old]=data.cells[key]);
            if(salaryOther){
                row.baseSalary=Number(data.cells.signed_base)||0;
                values.other_amount=row.otherAmount;
                values.total_salary=salaryTotal(row);
            }
            render(row,values,'ready');
        }).catch(()=>render(row,row.payValues,'failed')).finally(()=>{active--;pump();});
    }};pump();
    if(salaryOther)window.addEventListener('ppb-salary-other-updated',event=>{
        const row=rows.find(r=>JSON.parse(r.dataset.initial).subject_key===event.detail.key);if(!row)return;
        row.otherAmount=Number(event.detail.total)||0;
        render(row,{...row.payValues,other_amount:row.otherAmount,total_salary:salaryTotal(row)},row.payState);
    });
})();
</script>
