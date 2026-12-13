{{-- dashboard.tpl:908-1008: V2 session/CSRF upload wiring is in workbench-legacy.js. --}}
<div class="modal-mask" id="uploadModal">
    <div class="modal-box">
        <div class="modal-header">
            <div class="modal-header-top">
                <span class="modal-title">📄 上傳分析文</span>
                <button class="modal-close" onclick="closeUploadModal()">✕</button>
            </div>
            <div class="modal-matchup-bar">
                <span class="modal-matchup-text" id="modal-matchup">—</span>
            </div>
        </div>
        <div class="modal-body">
            <div class="tab-row">
                <button class="tab-btn active" id="tab-text" onclick="switchModalTab('text')">貼上文字</button>
                <button class="tab-btn" id="tab-file" onclick="switchModalTab('file')">上傳檔案</button>
            </div>
            <div id="panel-text">
                <label class="modal-label">分析文內容</label>
                <textarea class="modal-textarea" id="modal-long-text" placeholder="請貼上分析文內容..." oninput="document.getElementById('modal-char').textContent=this.value.length"></textarea>
                <div class="char-count"><span id="modal-char">0</span> 字</div>
            </div>
            <div id="panel-file" style="display:none;">
                <label class="modal-label">上傳檔案（docx / odt / txt / pdf）</label>
                <div class="file-area">
                    <label class="file-btn" for="modal-file-input">選擇檔案</label>
                    <input type="file" id="modal-file-input" accept=".docx,.odt,.txt,.pdf" style="display:none;" onchange="document.getElementById('modal-file-name').textContent=this.files[0]?this.files[0].name:'未選擇檔案'">
                    <span class="file-name" id="modal-file-name">未選擇檔案</span>
                </div>
            </div>
        </div>
        <p class="modal-notice">上傳後將由系統自動發佈，請確認內容無誤</p>
        <div class="modal-footer">
            <button class="modal-btn modal-btn-cancel" onclick="closeUploadModal()">取消</button>
            <button class="modal-btn modal-btn-submit" id="modal-submit-btn" onclick="submitUpload()">確認上傳</button>
        </div>
    </div>
</div>

<!-- ── 長文上傳 Modal（Sidebar 點擊）── -->
<div class="modal-mask" id="ltModal">
    <div class="lt-modal-box">
        <div class="lt-modal-header">
            <div class="lt-modal-header-info">
                <div class="lt-avatar">{{ mb_substr($label,0,1) }}</div>
                <div>
                    <div class="lt-analyst-name">{{ $label }}</div>
                    <div class="lt-analyst-sub">分析文上傳</div>
                </div>
            </div>
            <button class="modal-close" onclick="closeLongTextModal()">✕</button>
        </div>
        <div class="lt-modal-body">
            <label class="lt-field-label">文章分類</label>
            <select class="lt-select" id="lt-category">
                <option value="">— 請選擇分類 —</option>
                <option value="117">長文分析推薦</option>
                <option value="376">FWC世足專區</option>
            </select>
            @if($canChooseAuthor)
            <div id="lt-author-wrap" style="margin-top:14px;">
                <label class="lt-field-label">作者</label>
                <select class="lt-select" id="lt-author">
                    <option value="">— 請選擇作者 —</option>
                    @foreach($authors as $author)
                    <option value="{{ $author->id }}">{{ $author->display_name ?: $author->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="lt-sep"></div>
            <div class="lt-tab-row">
                <button class="lt-tab-btn active" id="lt-tab-text" onclick="switchLtTab('text')">貼上文字</button>
                <button class="lt-tab-btn" id="lt-tab-file" onclick="switchLtTab('file')">上傳檔案</button>
            </div>
            <div id="lt-panel-text">
                <label class="lt-field-label">分析文內容</label>
                <textarea class="lt-textarea" id="lt-long-text" placeholder="請貼上分析文內容..." oninput="document.getElementById('lt-char-num').textContent=this.value.length"></textarea>
                <div class="lt-char-count"><span id="lt-char-num">0</span> 字</div>
            </div>
            <div id="lt-panel-file" style="display:none;">
                <label class="lt-field-label">上傳檔案（docx / odt / txt / pdf）</label>
                <div class="lt-file-area">
                    <label class="lt-file-btn" for="lt-file-input">
                        <i class="fa fa-folder-open-o"></i> 選擇檔案
                    </label>
                    <input type="file" id="lt-file-input" accept=".docx,.odt,.txt,.pdf" style="display:none;" onchange="document.getElementById('lt-file-name').textContent=this.files[0]?this.files[0].name:'未選擇檔案'">
                    <span class="lt-file-name" id="lt-file-name">未選擇檔案</span>
                </div>
            </div>
        </div>
        <div class="lt-modal-footer">
            <button class="lt-btn lt-btn-cancel" onclick="closeLongTextModal()">取消</button>
            <button class="lt-btn lt-btn-submit" id="lt-submit-btn" onclick="submitLongText()">確認上傳</button>
            <span class="lt-notice">上傳後將由系統自動發佈，請確認內容無誤</span>
        </div>
    </div>
</div>

