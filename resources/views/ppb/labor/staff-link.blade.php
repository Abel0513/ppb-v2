<!doctype html>
<html lang="zh-Hant"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer"><title>CSDA 薪資單據</title>
@include('ppb.partials.favicon')
<style>
*{box-sizing:border-box}body{font:16px system-ui;color:#1e293b;background:#f4f6fa;margin:0}
main{max-width:520px;margin:5vh auto;padding:22px;background:white;border-radius:16px}
@media(max-width:600px){main{margin-top:0;border-top-left-radius:0;border-top-right-radius:0}}
main.reading{max-width:1000px;margin:0 auto;padding:12px}
main.reading .labor-brand{margin:10px}
.document-title{display:flex;align-items:center;justify-content:space-between;gap:12px;white-space:nowrap}
h1{font-size:22px;margin:14px 0}
#download{display:inline-block;padding:10px 14px;border-radius:9px;background:#294887;color:white;text-decoration:none;margin-bottom:12px}
#pages canvas{display:block;width:100%;height:auto;margin-bottom:12px;box-shadow:0 0 0 1px #dbe2ee}
button{cursor:pointer;font:inherit;border:0;border-radius:9px;padding:12px}
nav button,#back{background:#294887;color:white}
nav button{display:block;width:100%;margin:14px 0}
#back{padding:7px 12px;font-size:14px;line-height:20px}
iframe{width:100%;height:calc(100dvh - 220px);min-height:380px;border:0}
[hidden],[role=status]:empty{display:none!important}
</style></head><body>
<main>
@include('ppb.labor.association-header')
<div class="document-title">
    <h1 hidden></h1>
    <button id="back" type="button" hidden>返回單據選單</button>
</div>
<p role="status">正在核對連結…</p>
<nav hidden><button id="reward">薪資單</button><button id="labor">勞報單</button><button id="sign">簽名</button></nav>
<div id="pages"></div>
<a id="download" hidden download>下載 PDF</a>
<iframe title="單據內容" hidden></iframe></main>
<script>
(() => {
    const main=document.querySelector('main'), status=document.querySelector('[role=status]');
    const heading=document.querySelector('h1');
    const nav=document.querySelector('nav'), frame=document.querySelector('iframe'), back=document.getElementById('back');
    let [token,kind]=location.hash.slice(1).split('.');
    let resume=token?null:new URLSearchParams(location.search).get('resume');
    const pages=document.getElementById('pages'), download=document.getElementById('download');
    let pdfTask, generation=0;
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
        if(pdfTask) {
            pdfTask.destroy().catch(()=>{});
            pdfTask=null;
        }
        pages.replaceChildren();
        if(download.href) URL.revokeObjectURL(download.href);
        download.removeAttribute('href');
        download.hidden=true;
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
                frame.hidden=false;
                return;
            }
            status.textContent='正在載入單據…';
            const res=await fetch(url,{headers:{Accept:'application/json, application/pdf'}});
            if(!res.ok){
                const message=await error(res);
                if(current===generation) status.textContent=message;
                return;
            }
            const pdf=await res.blob();
            if(current!==generation)return;
            if(pdf.type!=='application/pdf'){status.textContent='未取得 PDF，請返回選單重新核對授權。';return;}
            download.href=URL.createObjectURL(pdf);
            download.download=button.textContent+'.pdf';
            download.hidden=false;
            const js=await import('/assets/pdfjs-4.10.38/pdf.min.js');
            js.GlobalWorkerOptions.workerSrc='/assets/pdfjs-4.10.38/pdf.worker.min.js';
            const data=await pdf.arrayBuffer();
            if(current!==generation)return;
            pdfTask=js.getDocument({data,isEvalSupported:false});
            const doc=await pdfTask.promise;
            for(let i=1;i<=doc.numPages;i++){
                const page=await doc.getPage(i);
                if(current!==generation)return;
                const width=pages.clientWidth*Math.min(window.devicePixelRatio || 1,2);
                const viewport=page.getViewport({scale:width/page.getViewport({scale:1}).width});
                const canvas=document.createElement('canvas');
                canvas.width=Math.ceil(viewport.width);
                canvas.height=Math.ceil(viewport.height);
                canvas.setAttribute('aria-label',button.textContent+' 第 '+i+' 頁');
                await page.render({canvasContext:canvas.getContext('2d'),viewport}).promise;
                if(current!==generation)return;
                pages.append(canvas);
                page.cleanup();
                status.textContent='';
            }
        } catch {
            if(current===generation) status.textContent=download.hidden
                ? '單據下載中斷，請檢查網路後再試。' : '無法完整顯示單據，請下載 PDF 查看。';
        }
    }
    back.onclick=()=>menu();
    menu(true);
})();
</script></body></html>
