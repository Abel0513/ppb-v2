window.signerProfile = async function (url, setReady) {
  const dialog = document.querySelector('#profileDialog'), edit = dialog.querySelector('form');
  const open = document.querySelector('#profileOpen'), close = document.querySelector('#profileClose');
  const state = document.querySelector('#profileState'), warning = document.querySelector('#profileWarning');
  const error = document.querySelector('#profileError'), fields = edit.elements;
  const faces = [...edit.querySelectorAll('[data-side]')];
  let revision, busy = false, uploads = new Set();
  async function request(body, side = '') {
    const response = await fetch(url + side, {
      method: body ? 'POST' : 'GET', body, credentials: 'same-origin', cache: 'no-store',
      headers: {'Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content}
    });
    if (!response.ok) {
      if (response.status === 409) throw new Error('資料已變更，請關閉後重新開啟核對。');
      if (response.status === 422) throw new Error('格式不符，請確認欄位或圖片格式。');
      throw new Error('無法核對資料，請稍後重試或重新開啟連結。');
    }
    return response.json();
  }
  function status(result) {
    const ready = result.missing.length === 0;
    state.textContent = ready ? '勞報資料已完善' : '資料尚未完整';
    state.classList.toggle('complete', ready);
    warning.hidden = ready;
    warning.querySelector('div').textContent = ready ? '' : '尚缺：' + result.missing.join('、');
    setReady(ready, result.submit);
  }
  function payment() { fields.account.parentElement.hidden = fields.payment_method.value !== 'bank'; }
  fields.payment_method.onchange = payment;
  function preview(face, exists) {
    const img = face.querySelector('img'), note = face.querySelector('span');
    img.hidden = !exists;
    note.textContent = exists ? '已上傳' : '尚未上傳';
    img.onerror = () => { img.hidden = true; note.textContent = '無法預覽圖片，請重試。'; };
    if (exists) img.src = url + '/' + face.dataset.side + '?v=' + Date.now();
    else img.removeAttribute('src');
  }
  function lock(value) {
    busy = value;
    close.disabled = edit.querySelector('button[type=submit]').disabled = busy || uploads.size > 0;
    edit.querySelectorAll('input[type=file]').forEach(input => {
      input.disabled = busy || uploads.has(input.closest('.face'));
    });
  }
  async function check() {
    open.disabled = true;
    const data = new FormData();
    data.set('action', 'check');
    try { status(await request(data)); }
    catch { state.textContent = '核對失敗，請重試'; setReady(false); }
    finally { open.disabled = false; }
  }
  open.onclick = async () => {
    open.disabled = true;
    try {
      const result = await request();
      revision = result.revision;
      for (const [key, value] of Object.entries(result.details)) fields[key].value = value;
      payment();
      faces.forEach(face => preview(face, result.images.includes(face.dataset.side)));
      error.textContent = '';
      dialog.showModal();
      edit.scrollTop = 0;
      edit.querySelector('.profileFields').scrollTop = 0;
    } catch (e) { state.textContent = e.message; setReady(false); }
    finally { open.disabled = false; }
  };
  close.onclick = () => dialog.close();
  dialog.oncancel = e => { if (busy || uploads.size) e.preventDefault(); };
  dialog.onclose = () => {
    edit.reset();
    faces.forEach(face => preview(face, false));
    if (revision) check();
  };
  for (const face of faces) {
    for (const input of face.querySelectorAll('input')) input.onchange = async () => {
      const file = input.files[0], note = face.querySelector('span');
      if (!file) return;
      input.value = '';
      if (!['image/png','image/jpeg'].includes(file.type) || file.size > 5242880) {
        note.textContent = '請選擇 5 MiB 以內的 JPEG 或 PNG。';
        return;
      }
      uploads.add(face);
      lock(false);
      setReady(false);
      note.textContent = '上傳中…';
      const data = new FormData();
      data.set(face.dataset.side, file);
      try {
        await request(data, '/' + face.dataset.side);
        preview(face, true);
      } catch { note.textContent = '上傳失敗，請重新選擇圖片。'; }
      finally { uploads.delete(face); lock(false); }
    };
  }
  edit.onsubmit = async e => {
    e.preventDefault();
    if (busy || uploads.size) return;
    lock(true);
    error.textContent = '儲存中…';
    try {
      const data = new FormData(edit);
      data.set('revision', revision);
      const result = await request(data);
      status(result);
      revision = null;
      dialog.close();
    } catch (e) { error.textContent = e.message; }
    finally { lock(false); }
  };
  await check();
};
