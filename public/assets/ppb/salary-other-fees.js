(function () {
    'use strict';
    const dialog=document.getElementById('salaryOtherDialog');if(!dialog)return;
    const status=document.getElementById('salaryOtherStatus'),rows=document.getElementById('salaryOtherRows'),add=document.getElementById('salaryOtherAdd');
    const canManage=dialog.dataset.canManage==='1';let current=null,sequence=0,busy=false;
    const node=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
    const notify=total=>window.dispatchEvent(new CustomEvent('ppb-salary-other-updated',{detail:{key:current.key,total}}));
    async function request(method,body,id) {
        const url=new URL(current.url,location.href);if(id)url.pathname=url.pathname.replace(/\/$/,'')+'/'+id;
        url.searchParams.set('month',currentMonth);
        const response=await fetch(url,{method,credentials:'same-origin',headers:{Accept:'application/json',...(body?{'Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content}:{})},...(body?{body:JSON.stringify(body)}:{})});
        const data=await response.json();
        if(!response.ok)throw Error(Object.values(data.errors||{}).flat().join('\n')||data.message||'操作失敗，請稍後再試。');
        return data;
    }
    function entry(row) {
        const form=node('form');form.className='other-entry';
        const field=(title,type,value)=>{const input=node('input');input.setAttribute('aria-label',title);input.type=type;input.value=value;form.append(input);return input;};
        const title=field('項目名稱','text',row?.title||'');title.required=true;title.maxLength=150;title.setAttribute('list','payrollTitles');
        const amount=field('金額','number',row?.amount??'');amount.required=true;amount.step='1';amount.min='-999999999';amount.max='999999999';
        const label=node('div'),include=node('input');label.className='other-check';include.type='checkbox';include.setAttribute('aria-label','計入勞報');include.checked=row?.include_in_labor??true;label.append(include);form.append(label);
        [title,amount,include].forEach(input=>input.disabled=!canManage);
        if(canManage) {
            const actions=node('div');actions.className='other-actions';const save=node('button',row?'儲存修改':'新增項目');save.className='btn btn-primary';save.type='submit';actions.append(save);
            if(row){const remove=node('button','刪除');remove.type='button';remove.className='btn btn-light';remove.addEventListener('click',()=>{if(confirm('確定刪除這筆其他費用？'))mutate('DELETE',{revision:row.revision},row.id);});actions.append(remove);}
            form.append(actions);
            form.addEventListener('submit',e=>{e.preventDefault();if(form.reportValidity())mutate(row?'PATCH':'POST',{title:title.value,amount:amount.value,include_in_labor:include.checked,...(row?{revision:row.revision}:{})},row?.id);});
        }
        return form;
    }
    function render(data){rows.replaceChildren(...data.rows.map(entry));add.replaceChildren(...(canManage?[entry(null)]:[]));document.getElementById('salaryOtherTotal').textContent=data.total;notify(data.total);}
    async function mutate(method,body,id){
        if(busy)return;busy=true;let saved=false;dialog.querySelectorAll('button,input').forEach(n=>{if(!n.hasAttribute('data-other-close'))n.disabled=true;});
        try{const data=await request(method,body,id);render(data);saved=true;status.textContent='已儲存。報酬單與勞報不會自動更新，請依既有規則重新產生。';}
        catch(error){status.textContent=error.message;}
        finally{busy=false;dialog.querySelectorAll('button,input').forEach(n=>n.disabled=!canManage&&!n.hasAttribute('data-other-close'));if(saved&&method==='POST'&&dialog.open)add.querySelector('input[type=text]').focus();}
    }
    async function open(trigger){
        if(busy)return;const ticket=++sequence;current={url:trigger.dataset.otherUrl,key:trigger.dataset.otherKey};
        document.getElementById('salaryOtherTitle').textContent=trigger.dataset.otherName+'｜其他費用';status.textContent='載入中...';rows.replaceChildren();add.replaceChildren();document.getElementById('salaryOtherTotal').textContent='0';dialog.showModal();
        try{const data=await request('GET');if(ticket!==sequence)return;render(data);status.textContent=canManage?'未勾選「計入勞報」的項目仍會計入合計薪資與報酬單。':'目前為唯讀權限。';}catch(error){if(ticket===sequence)status.textContent=error.message;}
    }
    document.querySelectorAll('[data-other-url]').forEach(trigger=>{trigger.addEventListener('click',()=>open(trigger));trigger.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();open(trigger);}});});
    dialog.querySelectorAll('[data-other-close]').forEach(button=>button.addEventListener('click',()=>{sequence++;dialog.close();}));
    dialog.addEventListener('cancel',()=>{sequence++;});
})();
