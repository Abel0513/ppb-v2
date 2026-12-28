<!doctype html>
<html lang="zh-Hant"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer"><title>CSDA 薪資單據</title>
@include('ppb.partials.favicon')
<style>
*{box-sizing:border-box}body{font:16px system-ui;color:#1e293b;background:#f4f6fa;margin:0}
main{max-width:520px;margin:5vh auto;padding:22px;background:white;border-radius:16px}
main.reading{max-width:1000px;margin:0 auto;padding:12px}
header{display:flex;align-items:center;gap:10px;color:#203e74;font-size:20px}
img{width:50px;height:50px;object-fit:contain}h1{font-size:22px}
button{cursor:pointer;font:inherit;border:0;border-radius:9px;padding:12px}
header button{margin-left:auto;background:#edf1fa;color:#203e74}
nav button{display:block;width:100%;margin:14px 0;background:#294887;color:white}
iframe{width:100%;height:calc(100dvh - 140px);min-height:380px;border:0}
[hidden],[role=status]:empty{display:none}
</style></head><body>
<main><header><img src="{{ asset('Public/ui/images/LOGO3.png') }}" alt=""><strong>CSDA</strong>
<button id="back" type="button" hidden>返回單據選單</button></header>
<h1 hidden></h1><p role="status">正在核對連結…</p>
<nav hidden><button id="reward">薪資單</button><button id="labor">勞報單</button><button id="sign">簽名</button></nav>
<iframe title="單據內容" hidden></iframe></main>
<script>
(() => {
    const main=document.querySelector('main'), status=document.querySelector('[role=status]');
    const heading=document.querySelector('h1');
    const nav=document.querySelector('nav'), frame=document.querySelector('iframe'), back=document.getElementById('back');
    let [token,kind]=location.hash.slice(1).split('.');
    let resume=token?null:new URLSearchParams(location.search).get('resume');
    let blob, generation=0;
    history.replaceState(null,'',location.pathname+(resume?'?resume='+encodeURIComponent(resume):''));
    const error = async res => {
        const body=await res.json().catch(()=>({}));
        const reasons={403:'連結無效或授權已變更。',404:'找不到這份單據。',410:'連結已過期。',419:'工作階段已過期，請重新整理。',429:'操作過於頻繁，請稍候再試。'};
        return res.status<500 && /[\u3400-\u9fff]/.test(body.message||'') ? body.message :
            reasons[res.status] || '單據服務暫時無法回應（HTTP '+res.status+'）。';
    };
    async function menu(initial=false) {
        const current=++generation;
        main.classList.remove('reading');
        frame.hidden=true;
        frame.contentWindow.location.replace('about:blank');
        if(blob) URL.revokeObjectURL(blob);
        back.hidden=true;
        heading.hidden=true;
        status.textContent='正在核對連結…';
        nav.hidden=true;
        if(!resume && !token){status.textContent='網址裡沒有憑證，請開啟收到的完整網址。';return;}
        try {
            const res=await fetch(@json(route('ppb.staff-doc.open',[],false)),{
                method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':@json(csrf_token())},
                body:JSON.stringify(resume?{resume}:{token})
            });
            if(!res.ok){status.textContent=await error(res);return;}
            const data=await res.json();
            if(current!==generation)return;
            resume=data.resume;
            token='';
            history.replaceState(null,'',location.pathname+'?resume='+resume);
            status.textContent=data.name+'　'+data.month;
            for(const button of nav.querySelectorAll('button')){
                button.hidden=!data.urls[button.id];
                button.onclick=()=>read(button,data.urls[button.id]);
            }
            nav.hidden=false;
            if(initial && ['reward','labor','sign'].includes(kind) && data.urls[kind]) document.getElementById(kind).click();
        } catch {status.textContent='無法連線到單據服務，請檢查網路並重新整理。';}
    }
    async function read(button,url) {
        const current=++generation;
        main.classList.add('reading');
        nav.hidden=true;
        back.hidden=false;
        heading.textContent=button.textContent;
        heading.hidden=false;
        status.textContent='';
        try {
            if(button.id==='sign'){
                frame.contentWindow.location.replace(url);
            } else {
                const res=await fetch(url,{headers:{Accept:'application/json, application/pdf'}});
                if(!res.ok){status.textContent=await error(res);return;}
                const pdf=await res.blob();
                if(current!==generation)return;
                if(pdf.type!=='application/pdf'){status.textContent='未取得 PDF，請返回選單重新核對授權。';return;}
                blob=URL.createObjectURL(pdf);
                frame.contentWindow.location.replace(blob);
            }
            frame.hidden=false;
        } catch {status.textContent='單據下載中斷，請檢查網路後再試。';}
    }
    back.onclick=()=>menu();
    menu(true);
})();
</script></body></html>
