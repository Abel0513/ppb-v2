(function(){
    'use strict';
    const dialog=document.getElementById('laborSignatureHistory');if(!dialog)return;
    const content=document.getElementById('laborSignatureHistoryContent'),previous=document.getElementById('laborHistoryPrevious'),next=document.getElementById('laborHistoryNext'),pageLabel=document.getElementById('laborHistoryPage');
    let source=null,current=1,last=1,sequence=0;
    const node=(tag,text)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
    async function load(page){
        const ticket=++sequence;previous.disabled=next.disabled=true;content.replaceChildren(node('p','載入中...'));pageLabel.textContent='';
        try{
            const url=new URL(source,location.href);url.searchParams.set('page',page);
            const response=await fetch(url,{credentials:'same-origin',headers:{Accept:'application/json'},cache:'no-store'});
            if(!response.ok)throw Error('簽名紀錄讀取失敗，請關閉後再試。');const data=await response.json();if(ticket!==sequence)return;
            document.getElementById('laborSignatureHistoryTitle').textContent=data.analyst+'｜'+data.salary_month+' 簽名紀錄';
            current=data.page;last=data.last_page;pageLabel.textContent='共 '+data.total+' 筆 / 第 '+current+' 頁';content.replaceChildren();
            if(!data.ready)content.append(node('p','簽名紀錄資料表尚未建立，請依 migration 閘門處理。'));
            else if(!data.events.length){
                if(data.current_signed_at)content.append(node('p','既有簽名時間：'+data.current_signed_at+'（來自原簽署紀錄）'));
                content.append(node('p','沒有簽名事件紀錄；既有簽名當時的 IP 與裝置未記錄，未補造。'));
            }
            data.events.forEach(event=>{
                const article=node('article'),dl=node('dl');
                [['簽名時間',event.signed_at],['IP',event.ip_address||'未提供'],['裝置資訊',event.user_agent||'未提供']].forEach(([label,value])=>{dl.append(node('dt',label),node('dd',value));});
                article.append(dl);const details=node('details');details.append(node('summary','檔案核對資訊'));
                details.append(node('p','事件 #'+event.id+'／勞報版本 '+event.report_revision),node('p','簽名 PNG SHA-256：'+event.signature_sha256),node('p','已簽 PDF SHA-256：'+event.signed_sha256));article.append(details);content.append(article);
            });
            previous.disabled=current<=1;next.disabled=current>=last;
        }catch(error){if(ticket===sequence)content.replaceChildren(node('p',error.message));}
    }
    document.querySelectorAll('[data-labor-signatures]').forEach(button=>button.addEventListener('click',()=>{source=button.dataset.laborSignatures;document.getElementById('laborSignatureHistoryTitle').textContent='簽名紀錄';dialog.showModal();load(1);}));
    previous.addEventListener('click',()=>{if(current>1)load(current-1);});next.addEventListener('click',()=>{if(current<last)load(current+1);});
    dialog.querySelectorAll('[data-history-close]').forEach(button=>button.addEventListener('click',()=>{sequence++;dialog.close();}));dialog.addEventListener('cancel',()=>{sequence++;});
})();
