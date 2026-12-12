document.addEventListener('DOMContentLoaded',function(){
 const modal=document.getElementById('deleteModal');if(!modal)return;let target=null;
 document.querySelectorAll('[data-attendance-delete]').forEach(b=>b.addEventListener('click',()=>{target={...JSON.parse(b.dataset.attendanceDelete),request_id:crypto.randomUUID()};modal.classList.add('show');}));
 function close(){modal.classList.remove('show');target=null;}
 modal.querySelector('[data-cancel]').onclick=close;modal.onclick=e=>{if(e.target===modal)close();};
 modal.querySelector('[data-confirm]').onclick=function(){if(!target||this.disabled)return;this.disabled=true;
 const xhr=new XMLHttpRequest();xhr.open('POST',modal.dataset.url);xhr.setRequestHeader('Content-Type','application/json');xhr.setRequestHeader('X-CSRF-TOKEN',modal.dataset.csrf);xhr.setRequestHeader('Accept','application/json');
 // attendanceRecord.tpl:337: close BEFORE reload/alert, including HTTP failures.
 xhr.onload=()=>{close();this.disabled=false;try{const r=JSON.parse(xhr.responseText);if(xhr.status===200&&r.status==1)location.reload();else alert([200,404,422].includes(xhr.status)?(r.msg||'刪除失敗'):'刪除失敗');}catch(e){alert('刪除失敗');}};
 xhr.onerror=()=>{close();this.disabled=false;alert('刪除失敗');};xhr.send(JSON.stringify(target));};
});
