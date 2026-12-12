<!DOCTYPE html>
<html lang="zh-Hant">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>影音班表</title>
  <link href="https://fonts.googleapis.com/css2?family=Noto+Sans+TC:wght@400;500;700;900&display=swap" rel="stylesheet">
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }

    :root {
      --bg: #f0f2f7;
      --surface: #ffffff;
      --border: #e4e8f0;
      --text: #1a1f36;
      --text-muted: #8892a4;
      --accent: #3b5bdb;
      --accent-light: #eef2ff;
      --radius: 14px;
      --shadow: 0 2px 12px rgba(0,0,0,0.07);
    }

    body {
      font-family: 'Noto Sans TC', sans-serif;
      background: var(--bg);
      color: var(--text);
      padding: 20px 18px;
      min-height: 100vh;
    }

    .page { max-width: 1100px; margin: 0 auto; }

    .header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-bottom: 16px;
    }

    .title { font-size: 24px; font-weight: 900; letter-spacing: -0.5px; color: var(--text); }
    .title span { color: var(--accent); }

    .btn-add {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 9px 18px;
      border-radius: 10px;
      background: var(--accent);
      border: none;
      color: #fff;
      font-family: inherit;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
      transition: background 0.15s, transform 0.15s;
      box-shadow: 0 4px 14px rgba(59,91,219,0.3);
    }
    .btn-add:hover { background: #2f4bbd; transform: translateY(-1px); }

    .tabs-row {
      display: flex;
      align-items: center;
      gap: 7px;
      margin-bottom: 16px;
      flex-wrap: wrap;
    }

    .tab {
      padding: 6px 14px;
      border-radius: 8px;
      border: 1.5px solid var(--border);
      background: var(--surface);
      color: var(--text-muted);
      font-family: inherit;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
      transition: all 0.15s;
      user-select: none;
    }
    .tab:hover { border-color: #b4c2f8; color: var(--accent); }
    .tab.active { border-color: var(--accent); background: var(--accent-light); color: var(--accent); }

    .grid {
      display: grid;
      grid-template-columns: repeat(2, 1fr);
      gap: 10px;
      align-items: start;
    }

    @media (max-width: 720px) {
      .grid { grid-template-columns: 1fr; }
      body { padding: 12px 10px; }
    }

    .card {
      background: var(--surface);
      border: 1px solid var(--border);
      border-radius: var(--radius);
      overflow: hidden;
      box-shadow: var(--shadow);
      transition: box-shadow 0.2s, transform 0.2s;
      max-width: 100%;
    }
    .card:hover { box-shadow: 0 6px 24px rgba(0,0,0,0.10); transform: translateY(-2px); }

    /* 單筆資料時卡片不撐滿整行 */
    .grid > .card:only-child {
      max-width: 520px;
    }

    .card-head {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 10px 12px;
      border-bottom: 1px solid var(--border);
      background: #fafbfe;
    }

    .card-meta { display: flex; align-items: center; gap: 8px; min-width: 0; }

    .sport-tag {
      flex: 0 0 auto;
      font-size: 11px;
      font-weight: 900;
      padding: 3px 8px;
      border-radius: 6px;
    }
    .sport-tag.nba   { background: #eef2ff; color: #3730a3; }
    .sport-tag.epl   { background: #ecfdf5; color: #065f46; }
    .sport-tag.other { background: #f3f4f6; color: #374151; }

    .card-date {
      font-size: 13px;
      font-weight: 900;
      color: var(--text);
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    .card-actions { display: flex; gap: 4px; flex: 0 0 auto; }

    .action-btn {
      width: 28px;
      height: 28px;
      border-radius: 6px;
      border: 1px solid var(--border);
      background: var(--surface);
      cursor: pointer;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 13px;
      transition: all 0.15s;
    }
    .action-btn.edit:hover { background: #eef2ff; border-color: #c7d2fe; }
    .action-btn.del:hover  { background: #fff1f2; border-color: #fecaca; }

    .card-body { padding: 12px 14px; }

    .section-label {
      font-size: 10px;
      font-weight: 700;
      color: var(--text-muted);
      text-transform: uppercase;
      letter-spacing: 0.6px;
      margin-bottom: 10px;
    }

    .persons {
      display: flex;
      gap: 10px;
      margin-bottom: 10px;
    }

    .person-card {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 4px;
      flex: 1;
    }

    .avatar {
      width: 80px;
      height: 80px;
      border-radius: 50%;
      overflow: hidden;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 15px;
      font-weight: 700;
      flex-shrink: 0;
    }

    .avatar img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      object-position: center top;
      display: block;
    }

    .person-name {
      font-size: 11px;
      font-weight: 700;
      color: var(--text);
      text-align: center;
      width: 100%;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    .person-role { font-size: 10px; color: var(--text-muted); text-align: center; }

    .card-divider { height: 1px; background: var(--border); margin: 10px 0; }

    .editor-row { display: flex; align-items: center; gap: 10px; }

    .editor-avatar {
      width: 45px;
      height: 45px;
      border-radius: 50%;
      overflow: hidden;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 12px;
      font-weight: 700;
      flex-shrink: 0;
    }

    .editor-avatar img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      object-position: center top;
      display: block;
    }

    .editor-info { display: flex; flex-direction: column; gap: 1px; }
    .editor-name { font-size: 13px; font-weight: 700; color: var(--text); }
    .editor-role { font-size: 10px; color: var(--text-muted); }

    .month-section { display: none; }
    .month-section.active { display: block; }

    .empty-msg { text-align: center; padding: 60px 20px; color: var(--text-muted); font-size: 14px; }

    /* ══ Modal ══ */
    .modal-mask {
      position: fixed;
      inset: 0;
      background: rgba(15,20,40,0.5);
      display: none;
      align-items: center;
      justify-content: center;
      z-index: 99999;
      backdrop-filter: blur(3px);
    }
    .modal-mask.show { display: flex; }

    .modal-box {
      width: 520px;
      max-height: 90vh;
      background: #fff;
      border-radius: 16px;
      box-shadow: 0 20px 60px rgba(0,0,0,0.25);
      display: flex;
      flex-direction: column;
      overflow: hidden;
    }

    .modal-box > form {
      display: flex;
      flex-direction: column;
      flex: 1;
      min-height: 0;
      overflow: hidden;
    }

    .modal-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 16px 20px;
      border-bottom: 1px solid var(--border);
      flex-shrink: 0;
    }

    .modal-title { font-size: 16px; font-weight: 900; color: var(--text); }

    .modal-close {
      background: #f3f4f6;
      border: none;
      width: 28px;
      height: 28px;
      border-radius: 6px;
      font-size: 17px;
      cursor: pointer;
      color: var(--text-muted);
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .modal-close:hover { background: #e5e7eb; }

    .modal-body {
      flex: 1;
      overflow-y: auto;
      padding: 18px 20px;
      min-height: 0;
    }
    .modal-body::-webkit-scrollbar { width: 5px; }
    .modal-body::-webkit-scrollbar-thumb { background: #d1d5db; border-radius: 3px; }

    .modal-footer {
      display: flex;
      justify-content: flex-end;
      gap: 9px;
      padding: 14px 20px;
      border-top: 1px solid var(--border);
      flex-shrink: 0;
    }

    .modal-field { display: flex; flex-direction: column; gap: 5px; margin-bottom: 12px; }

    .modal-field label {
      font-size: 11px;
      font-weight: 700;
      color: var(--text-muted);
      text-transform: uppercase;
      letter-spacing: 0.5px;
    }

    .modal-field input,
    .modal-field select {
      width: 100%;
      padding: 8px 11px;
      font-size: 14px;
      font-family: inherit;
      border-radius: 8px;
      border: 1.5px solid var(--border);
      background: #fff;
      color: var(--text);
      outline: none;
      transition: border-color 0.15s;
    }
    .modal-field input:focus,
    .modal-field select:focus {
      border-color: var(--accent);
      box-shadow: 0 0 0 3px rgba(59,91,219,0.1);
    }
    .modal-field input[disabled],
    .modal-field select[disabled] { background: #f9fafb; color: #9ca3af; cursor: not-allowed; }

    .modal-divider {
      font-size: 11px;
      font-weight: 700;
      color: var(--text-muted);
      text-transform: uppercase;
      letter-spacing: 0.6px;
      padding: 6px 0 3px;
      border-top: 1px solid var(--border);
      margin-bottom: 10px;
    }

    .modal-btn {
      height: 36px;
      padding: 0 18px;
      border-radius: 8px;
      border: none;
      font-size: 13px;
      font-weight: 700;
      font-family: inherit;
      cursor: pointer;
      transition: all 0.15s;
    }
    .modal-btn.confirm { background: var(--accent); color: #fff; box-shadow: 0 3px 10px rgba(59,91,219,0.3); }
    .modal-btn.confirm:hover { background: #2f4bbd; }
    .modal-btn.cancel { background: #f3f4f6; color: #6b7280; }
    .modal-btn.cancel:hover { background: #e5e7eb; }

    @media (max-width: 560px) {
      .modal-box { width: calc(100% - 20px); max-height: calc(100vh - 20px); }
      .modal-footer { flex-direction: column-reverse; }
      .modal-btn { width: 100%; }
    }
  </style>
</head>
<body>
<div class="page">

  <div class="header">
    <div class="title">影音<span>班表</span></div>
    @if($canManageVideos)<button class="btn-add" onclick="openAddModal()">＋ 新增班表</button>@endif
  </div>

  <div class="tabs-row" id="tabs">
    @foreach($monthsList as $vo)
      <button class="tab {{ $vo['yearMonth']===$firstMonth?'active':'' }}" data-month="{{ $vo['yearMonth'] }}">{{ $vo['label'] }}</button>
    @endforeach
  </div>

  @foreach($groupedList as $vo)
    <div class="month-section {{ $vo['yearMonth']===$firstMonth?'active':'' }}" data-month="{{ $vo['yearMonth'] }}">
      <div class="grid">
        @foreach($vo['items'] as $item)
          <div class="card">
            <div class="card-head">
              <div class="card-meta">
                <span class="sport-tag {{ strpos(strtolower($item['matchup']),'nba')!==false?'nba':(strpos(strtolower($item['matchup']),'epl')!==false?'epl':'other') }}">
                  {{ $item['matchup'] }}
                </span>
                <span class="card-date">{{ $item['display_date'] }}（{{ $item['schedule_week'] }}）</span>
              </div>
              @if($canManageVideos)<div class="card-actions">
                <button type="button" class="action-btn edit" onclick="openEditModal('{{ $item['id'] }}')">✏️</button>
                <button type="button" class="action-btn del" onclick="deleteSchedule('{{ $item['id'] }}')">🗑️</button>
              </div>@endif
            </div>
            <div class="card-body">
              <div class="section-label">主持人 &amp; 來賓</div>
              <div class="persons">
                <div class="person-card">
                  <div class="avatar" style="background:{{ $analystStyles[$item['host_name']]['background'] ?? '#e0e7ff' }}; color:{{ $analystStyles[$item['host_name']]['color'] ?? '#3730a3' }};">
                    <img src="/Public/ui/images/{{ $item['host_name'] }}.png"
                         alt="{{ $item['host_name'] }}"
                         onerror="this.style.display='none'; this.parentNode.textContent=this.alt.slice(0,2);">
                  </div>
                  <span class="person-name">{{ $item['host_name'] }}</span>
                  <span class="person-role">主持人</span>
                </div>
                @if(!empty($item['guest_1_name']))
                <div class="person-card">
                  <div class="avatar" style="background:{{ $analystStyles[$item['guest_1_name']]['background'] ?? '#f3f4f6' }}; color:{{ $analystStyles[$item['guest_1_name']]['color'] ?? '#374151' }};">
                    <img src="/Public/ui/images/{{ $item['guest_1_name'] }}.png"
                         alt="{{ $item['guest_1_name'] }}"
                         onerror="this.style.display='none'; this.parentNode.textContent=this.alt.slice(0,2);">
                  </div>
                  <span class="person-name">{{ $item['guest_1_name'] }}</span>
                  <span class="person-role">來賓 1</span>
                </div>
                @endif
                @if(!empty($item['guest_2_name']))
                <div class="person-card">
                  <div class="avatar" style="background:{{ $analystStyles[$item['guest_2_name']]['background'] ?? '#f3f4f6' }}; color:{{ $analystStyles[$item['guest_2_name']]['color'] ?? '#374151' }};">
                    <img src="/Public/ui/images/{{ $item['guest_2_name'] }}.png"
                         alt="{{ $item['guest_2_name'] }}"
                         onerror="this.style.display='none'; this.parentNode.textContent=this.alt.slice(0,2);">
                  </div>
                  <span class="person-name">{{ $item['guest_2_name'] }}</span>
                  <span class="person-role">來賓 2</span>
                </div>
                @endif
                @if(!empty($item['guest_3_name']))
                <div class="person-card">
                  <div class="avatar" style="background:{{ $analystStyles[$item['guest_3_name']]['background'] ?? '#f3f4f6' }}; color:{{ $analystStyles[$item['guest_3_name']]['color'] ?? '#374151' }};">
                    <img src="/Public/ui/images/{{ $item['guest_3_name'] }}.png"
                         alt="{{ $item['guest_3_name'] }}"
                         onerror="this.style.display='none'; this.parentNode.textContent=this.alt.slice(0,2);">
                  </div>
                  <span class="person-name">{{ $item['guest_3_name'] }}</span>
                  <span class="person-role">來賓 3</span>
                </div>
                @endif
              </div>
              @if(!empty($item['editor_name']))
              <div class="card-divider"></div>
              <div class="editor-row">
                <div class="editor-avatar" style="background:{{ $analystStyles[$item['editor_name']]['background'] ?? '#fef3c7' }}; color:{{ $analystStyles[$item['editor_name']]['color'] ?? '#92400e' }};">
                  <img src="/Public/ui/images/{{ $item['editor_name'] }}.png"
                       alt="{{ $item['editor_name'] }}"
                       onerror="this.style.display='none'; this.parentNode.textContent=this.alt.slice(0,2);">
                </div>
                <div class="editor-info">
                  <span class="editor-name">{{ $item['editor_name'] }}</span>
                  <span class="editor-role">剪輯師</span>
                </div>
              </div>
              @endif
            </div>
          </div>
        @endforeach
      </div>
    </div>
  @endforeach

  @if(empty($monthsList))
    <div class="empty-msg">尚無班表資料</div>
  @endif

</div>

<!-- 新增 Modal -->
<div class="modal-mask" id="addModal">
  <div class="modal-box">
    <div class="modal-header">
      <span class="modal-title">新增班表</span>
      <button type="button" class="modal-close" onclick="closeAddModal()">×</button>
    </div>
    <form id="addForm" method="post" action="{{ route('ppb.schedule.videos.add') }}">
      @csrf
      <div class="modal-body">
        <div class="modal-field">
          <label>日期</label>
          <input type="date" name="schedule_date" required>
        </div>
        <div class="modal-field">
          <label>週次</label>
          <select name="schedule_week" required>
            <option value="">請選擇週次</option>
            <option value="第一周">第一周</option>
            <option value="第二周">第二周</option>
            <option value="第三周">第三周</option>
            <option value="第四周">第四周</option>
            <option value="第五周">第五周</option>
          </select>
        </div>
        <div class="modal-field">
          <label>推薦賽事</label>
          <input type="text" name="matchup" placeholder="例如：NBA 或 英超" required>
        </div>
        <div class="modal-divider">人員配置</div>
        <div class="modal-field">
          <label>主持人</label>
          <select name="host_name" required>
            <option value="">請選擇主持人</option>
            @foreach($hosts as $host)
              <option value="{{ $host['analyst_name'] }}">{{ $host['analyst_name'] }}</option>
            @endforeach
          </select>
        </div>
        <div class="modal-field">
          <label>來賓 1</label>
          <select name="guest_1_name" required>
            <option value="">請選擇來賓 1</option>
            @foreach($guests as $guest)
              <option value="{{ $guest['analyst_name'] }}">{{ $guest['analyst_name'] }}</option>
            @endforeach
          </select>
        </div>
        <div class="modal-field">
          <label>來賓 2</label>
          <select name="guest_2_name" required>
            <option value="">請選擇來賓 2</option>
            @foreach($guests as $guest)
              <option value="{{ $guest['analyst_name'] }}">{{ $guest['analyst_name'] }}</option>
            @endforeach
          </select>
        </div>
        <div class="modal-field">
          <label>來賓 3</label>
          <select name="guest_3_name" required>
            <option value="">請選擇來賓 3</option>
            @foreach($guests as $guest)
              <option value="{{ $guest['analyst_name'] }}">{{ $guest['analyst_name'] }}</option>
            @endforeach
          </select>
        </div>
        <div class="modal-field">
          <label>剪輯師</label>
          <select name="editor_name" required>
            <option value="">請選擇剪輯人員</option>
            @foreach($editors as $editor)
              <option value="{{ $editor['analyst_name'] }}">{{ $editor['analyst_name'] }}</option>
            @endforeach
          </select>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="modal-btn cancel" onclick="closeAddModal()">取消</button>
        <button type="submit" class="modal-btn confirm">確定新增</button>
      </div>
    </form>
  </div>
</div>

<!-- 編輯 Modal -->
<div class="modal-mask" id="editModal">
  <div class="modal-box">
    <div class="modal-header">
      <span class="modal-title">編輯班表</span>
      <button type="button" class="modal-close" onclick="closeEditModal()">×</button>
    </div>
    <form id="editForm" method="post" action="{{ route('ppb.schedule.videos.edit') }}">
      @csrf
      <input type="hidden" name="id" id="editId">
      <div class="modal-body">
        <div class="modal-field">
          <label>日期（不可修改）</label>
          <input type="date" name="schedule_date" id="editDate" required disabled>
        </div>
        <div class="modal-field">
          <label>週次（不可修改）</label>
          <select name="schedule_week" id="editWeek" required disabled>
            <option value="">請選擇週次</option>
            <option value="第一周">第一周</option>
            <option value="第二周">第二周</option>
            <option value="第三周">第三周</option>
            <option value="第四周">第四周</option>
            <option value="第五周">第五周</option>
          </select>
        </div>
        <div class="modal-field">
          <label>推薦賽事</label>
          <input type="text" name="matchup" id="editMatchup" placeholder="例如：NBA 或 英超" required>
        </div>
        <div class="modal-divider">人員配置</div>
        <div class="modal-field">
          <label>主持人</label>
          <select name="host_name" id="editHost" required>
            <option value="">請選擇主持人</option>
            @foreach($hosts as $host)
              <option value="{{ $host['analyst_name'] }}">{{ $host['analyst_name'] }}</option>
            @endforeach
          </select>
        </div>
        <div class="modal-field">
          <label>來賓 1</label>
          <select name="guest_1_name" id="editGuest1" required>
            <option value="">請選擇來賓 1</option>
            @foreach($guests as $guest)
              <option value="{{ $guest['analyst_name'] }}">{{ $guest['analyst_name'] }}</option>
            @endforeach
          </select>
        </div>
        <div class="modal-field">
          <label>來賓 2</label>
          <select name="guest_2_name" id="editGuest2" required>
            <option value="">請選擇來賓 2</option>
            @foreach($guests as $guest)
              <option value="{{ $guest['analyst_name'] }}">{{ $guest['analyst_name'] }}</option>
            @endforeach
          </select>
        </div>
        <div class="modal-field">
          <label>來賓 3</label>
          <select name="guest_3_name" id="editGuest3" required>
            <option value="">請選擇來賓 3</option>
            @foreach($guests as $guest)
              <option value="{{ $guest['analyst_name'] }}">{{ $guest['analyst_name'] }}</option>
            @endforeach
          </select>
        </div>
        <div class="modal-field">
          <label>剪輯師</label>
          <select name="editor_name" id="editEditor" required>
            <option value="">請選擇剪輯人員</option>
            @foreach($editors as $editor)
              <option value="{{ $editor['analyst_name'] }}">{{ $editor['analyst_name'] }}</option>
            @endforeach
          </select>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="modal-btn cancel" onclick="closeEditModal()">取消</button>
        <button type="submit" class="modal-btn confirm">確定修改</button>
      </div>
    </form>
  </div>
</div>

<script>
  (function () {
    const tabs = document.querySelectorAll('.tab');
    const sections = document.querySelectorAll('.month-section');
    function setActive(m) {
      tabs.forEach(t => t.classList.toggle('active', t.dataset.month === m));
      sections.forEach(s => s.classList.toggle('active', s.dataset.month === m));
    }
    tabs.forEach(t => t.addEventListener('click', () => setActive(t.dataset.month)));
  })();

  const people = @json($people);
  const revisions = @json($videoRevisions);
  const receiptUrls = @json($receiptUrls);
  const csrf = @json(csrf_token());
  var editReceipt = null;
  async function videoBody(form, editing) {
    const body=new FormData(form);
    let url;
    if(editing) url=editReceipt.receipt_url;
    else { const person=people.find(p=>p.analyst_name===body.get('guest_1_name') && [0,1].includes(p.type)); if(!person)throw new Error('請填寫所有必填欄位'); url=receiptUrls[person.key]+'?month='+body.get('schedule_date').slice(0,7); }
    const response=await fetch(url,{headers:{Accept:'application/json'}});const receipt=await response.json();
    if(!response.ok||!receipt.source_sha256)throw new Error('請求失敗');
    body.set('request_id',crypto.randomUUID());body.set('revision',receipt.revision);body.set('source_sha256',receipt.source_sha256);
    if(editing)body.set('video_revision',editReceipt.video_revision);
    return body;
  }
  var addModal = document.getElementById('addModal');
  var addForm  = document.getElementById('addForm');
  function openAddModal()  { addForm.reset(); addModal.classList.add('show'); }
  function closeAddModal() { addModal.classList.remove('show'); }
  addModal.onclick = e => { if (e.target === addModal) closeAddModal(); };

  addForm.addEventListener('submit', async function(e) {
    e.preventDefault();
    var btn = addForm.querySelector('[type=submit]');
    btn.disabled = true; btn.textContent = '新增中…';
    var xhr = new XMLHttpRequest();
    xhr.open('POST', addForm.action, true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onload = function() {
      btn.disabled = false; btn.textContent = '確定新增';
      if (xhr.status === 200) {
        var res = JSON.parse(xhr.responseText);
        if (res.status == 1) { alert(res.msg || '新增成功'); closeAddModal(); location.reload(); }
        else alert(res.msg || '新增失敗');
      } else alert('請求失敗');
    };
    try { xhr.send(await videoBody(addForm,false)); } catch(e){btn.disabled=false;btn.textContent='確定新增';alert(e.message);}
  });

  var editModal = document.getElementById('editModal');
  var editForm  = document.getElementById('editForm');
  function cleanValue(v) { return (!v || v === 'NULL' || v === 'null') ? '' : String(v).trim(); }

  function openEditModal(id) {
    var xhr = new XMLHttpRequest();
    xhr.open('GET', '{{ route('ppb.schedule.videos.get') }}?id=' + id, true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onload = function() {
      if (xhr.status === 200) {
        try {
          var res = JSON.parse(xhr.responseText);
          if (res.status == 1 && res.data) {
            var d = res.data; editReceipt=d;
            document.getElementById('editId').value      = d.id || '';
            document.getElementById('editDate').value    = (d.schedule_date || '').substring(0, 10);
            document.getElementById('editWeek').value    = cleanValue(d.schedule_week);
            document.getElementById('editMatchup').value = cleanValue(d.matchup);
            document.getElementById('editHost').value    = cleanValue(d.host_name);
            document.getElementById('editGuest1').value  = cleanValue(d.guest_1_name);
            document.getElementById('editGuest2').value  = cleanValue(d.guest_2_name);
            document.getElementById('editGuest3').value  = cleanValue(d.guest_3_name);
            document.getElementById('editEditor').value  = cleanValue(d.editor_name);
            editModal.classList.add('show');
          } else alert(res.msg || '取得資料失敗');
        } catch(e) { alert('資料解析錯誤'); }
      } else alert('請求失敗');
    };
    xhr.send();
  }

  function closeEditModal() { editModal.classList.remove('show'); }
  editModal.onclick = e => { if (e.target === editModal) closeEditModal(); };

  editForm.addEventListener('submit', async function(e) {
    e.preventDefault();
    var dateF = document.getElementById('editDate');
    var weekF = document.getElementById('editWeek');
    dateF.disabled = false; weekF.disabled = false;
    var btn = editForm.querySelector('[type=submit]');
    btn.disabled = true; btn.textContent = '修改中…';
    var xhr = new XMLHttpRequest();
    xhr.open('POST', editForm.action, true);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onload = function() {
      btn.disabled = false; btn.textContent = '確定修改';
      dateF.disabled = true; weekF.disabled = true;
      if (xhr.status === 200) {
        var res = JSON.parse(xhr.responseText);
        if (res.status == 1) { alert(res.msg || '修改成功'); closeEditModal(); location.reload(); }
        else alert(res.msg || '修改失敗');
      } else alert('請求失敗');
    };
    xhr.onerror = function() {
      btn.disabled = false; btn.textContent = '確定修改';
      dateF.disabled = true; weekF.disabled = true;
      alert('網路錯誤');
    };
    try { xhr.send(await videoBody(editForm,true)); } catch(e){btn.disabled=false;btn.textContent='確定修改';dateF.disabled=true;weekF.disabled=true;alert(e.message);}
  });

  function deleteSchedule(id) {
    if (!confirm('確定要刪除這筆班表嗎？')) return;
    var xhr = new XMLHttpRequest();
    xhr.open('POST', '{{ route('ppb.schedule.videos.delete') }}', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.onload = function() {
      if (xhr.status === 200) {
        var res = JSON.parse(xhr.responseText);
        if (res.status == 1) { alert(res.msg || '刪除成功'); location.reload(); }
        else alert(res.msg || '刪除失敗');
      }
    };
    xhr.setRequestHeader('X-CSRF-TOKEN',csrf);
    xhr.send(new URLSearchParams({id,request_id:crypto.randomUUID(),video_revision:revisions[id]}).toString());
  }
</script>
</body>
</html>
