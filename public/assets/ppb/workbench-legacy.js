/* dashboard.tpl:1114-1263; presentation transplanted, requests use existing V2 session/CSRF services. */
let sidebarOpen = true, currentTab = 'text', ltTab = 'text', currentPick = null, uploadRequest = null, standaloneRequest = null;
function toggleSidebar() {
    sidebarOpen = !sidebarOpen;
    for (const [id, cls] of [['sidebar','collapsed'],['sidebarToggle','collapsed'],['mainContent','sidebar-collapsed']]) {
        document.getElementById(id)?.classList.toggle(cls, !sidebarOpen);
    }
}
function switchModalTab(tab) {
    currentTab = tab;
    document.getElementById('panel-text').style.display = tab === 'text' ? 'flex' : 'none';
    document.getElementById('panel-file').style.display = tab === 'file' ? 'block' : 'none';
    for (const t of ['text','file']) document.getElementById('tab-'+t).className = 'tab-btn'+(t===tab?' active':'');
}
let modalInstance = 0;
function beginModal(buttonId) {
    ++modalInstance;
    const submit = document.getElementById(buttonId);
    submit.disabled = false;
    submit.textContent = '確認上傳';
}
function openUploadModal(button) {
    beginModal('modal-submit-btn');
    currentPick = button.dataset; uploadRequest = crypto.randomUUID();
    document.getElementById('modal-matchup').textContent = button.dataset.matchup || '—';
    document.getElementById('modal-long-text').value = '';
    document.getElementById('modal-char').textContent = '0';
    document.getElementById('modal-file-input').value = '';
    document.getElementById('modal-file-name').textContent = '未選擇檔案';
    switchModalTab('text'); document.getElementById('uploadModal').classList.add('show');
}
function closeUploadModal() { ++modalInstance; document.getElementById('uploadModal').classList.remove('show'); currentPick = null; }
function switchLtTab(tab) {
    ltTab = tab;
    document.getElementById('lt-panel-text').style.display = tab === 'text' ? 'block' : 'none';
    document.getElementById('lt-panel-file').style.display = tab === 'file' ? 'block' : 'none';
    for (const t of ['text','file']) document.getElementById('lt-tab-'+t).className = 'lt-tab-btn'+(t===tab?' active':'');
}
function openLongTextModal() {
    beginModal('lt-submit-btn');
    standaloneRequest = crypto.randomUUID();
    document.getElementById('lt-category').value = '';
    document.getElementById('lt-long-text').value = '';
    document.getElementById('lt-char-num').textContent = '0';
    document.getElementById('lt-file-input').value = '';
    document.getElementById('lt-file-name').textContent = '未選擇檔案';
    if (document.getElementById('lt-author')) document.getElementById('lt-author').value = '';
    switchLtTab('text'); document.getElementById('ltModal').classList.add('show');
}
function closeLongTextModal() { ++modalInstance; document.getElementById('ltModal').classList.remove('show'); }
function uploadBody(tab, textId, fileId) {
    const form = new FormData(); form.append('mode', tab);
    if (tab === 'text') {
        const text = document.getElementById(textId).value.trim();
        if (!text) { alert('請輸入分析文內容'); return null; }
        form.append('text', text);
    } else {
        const file = document.getElementById(fileId).files[0];
        if (!file) { alert('請選擇檔案'); return null; }
        form.append('file', file);
    }
    return form;
}
function publicationMessage(status) {
    const message = {
        published: '官網已發布。', submitted: '官網待發布。', pending: '官網待發布。', processing: '官網發布處理中。',
        failed: '官網發布失敗，請聯繫管理員。'
    };
    return '稿件已儲存，' + (message[status] || '官網發布狀態尚未確認，請勿重複上傳。');
}
async function sendUpload(url, body, button, success, failPrefix = '上傳失敗：') {
    const instance = modalInstance;
    button.textContent = '上傳中...'; button.disabled = true;
    try {
        const res = await fetch(url, {method:'POST', credentials:'same-origin', headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content}, body});
        const data = await res.json().catch(() => null);
        if (res.status === 419) throw new Error('登入狀態已更新，請保留稿件並重新登入。');
        if (!res.ok || !(data?.code === 200 || data?.id)) {
            throw new Error(data?.msg || data?.message || '無法確認上傳結果（HTTP ' + res.status + '），請先核對稿件。');
        }
        if (instance === modalInstance) await success(data, instance);
    } catch (e) { if (instance === modalInstance) alert(failPrefix+(e instanceof TypeError ? '連線異常，請先核對稿件。' : e.message)); }
    finally { if (instance === modalInstance) { button.textContent = '確認上傳'; button.disabled = false; } }
}
async function submitUpload() {
    if (!currentPick) { alert('場次錯誤'); return; }
    const body=uploadBody(currentTab,'modal-long-text','modal-file-input'); if (!body) return;
    body.append('pick_id',currentPick.pickId);body.append('revision_token',currentPick.revision);body.append('request_id',uploadRequest);
    await sendUpload(document.body.dataset.assignedUploadUrl,body,document.getElementById('modal-submit-btn'),async (data, instance)=>{
        const saved = await window.flushPendingAutosaves();
        if (instance !== modalInstance) return;
        closeUploadModal();
        alert((data.publication_warning || publicationMessage(data.publication_status)) + (saved ? '' : '\n仍有短文尚未儲存，已保留此頁，請確認各席位提示。'));
        if (saved) location.reload();
    });
}
async function submitLongText() {
    const category=document.getElementById('lt-category').value;
    if (!category) { alert('請選擇文章分類'); return; }
    const author=document.getElementById('lt-author');
    if (author && !author.value) { alert('請選擇作者'); return; }
    const body=uploadBody(ltTab,'lt-long-text','lt-file-input');if (!body) return;
    body.append('category',category);body.append('request_id',standaloneRequest);
    if (author) body.append('author_analyst_id',author.value);
    await sendUpload(document.body.dataset.standaloneUpload,body,document.getElementById('lt-submit-btn'),data=>{
        // dashboard.tpl:1253-1258: only the server-verified article URL, never a fabricated link.
        let message=publicationMessage(data.status);
        if(data.status==='published' && data.view) message+='\n\n文章連結：\n'+data.view;
        alert(message);closeLongTextModal();
    },'失敗：');
}
document.querySelectorAll('[data-long-upload]').forEach(button=>button.addEventListener('click',()=>openUploadModal(button)));
