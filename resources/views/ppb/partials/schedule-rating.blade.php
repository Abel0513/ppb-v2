<!-- ===== 分析師評鑑 Modal ===== -->
<div class="modal-mask" id="ratingMask">
    <div class="modal-box" style="max-width: 600px;">
        <div class="modal-header">
            <span class="modal-title">📋 分析師評鑑</span>
            <button type="button" class="modal-close" onclick="closeRating()">×</button>
        </div>
        <form id="ratingForm">
            <input type="hidden" name="pick_id" id="ratingPickId">
            @csrf
            <div class="modal-body">
                <!-- 場次 + 分析師資訊 -->
                <div style="background:#f9fafb; border-radius:10px; padding:14px; margin-bottom:16px; border:1px solid #e5e7eb;">
                    <div style="display:flex; align-items:center; gap:10px; margin-bottom:12px; padding-bottom:12px; border-bottom:1px dashed #e5e7eb;">
                        <span id="ratingGameBadge" style="padding:6px 14px; border-radius:999px; background:linear-gradient(135deg,#3b82f6,#1d4ed8); color:#fff; font-size:14px; font-weight:800;">G21</span>
                        <div>
                            <div id="ratingMatchup" style="font-weight:700; color:#111; font-size:14px;">湖人 vs 勇士</div>
                            <div id="ratingGameInfo" style="font-size:12px; color:#6b7280;">2026/02/05 16:00 ｜ 讓分 -5.5</div>
                        </div>
                    </div>
                    <div style="display:flex; align-items:center; gap:12px;">
                        <div id="ratingAvatar" style="width:44px; height:44px; border-radius:50%; background:linear-gradient(135deg,#6366f1,#8b5cf6); display:flex; align-items:center; justify-content:center; color:#fff; font-size:1.1rem; font-weight:700;">鬍</div>
                        <div style="flex:1;">
                            <div id="ratingAnalystName" style="font-size:15px; font-weight:800; color:#111;">鬍子哥</div>
                            <div id="ratingAnalystMeta" style="font-size:12px; color:#6b7280;">推薦：主勝 <span class="tag tag-short" style="font-size:10px; padding:1px 6px; margin-left:4px;">短文</span></div>
                        </div>
                        <div style="text-align:center; padding:8px 14px; background:#fff; border-radius:8px; border:1px solid #e5e7eb;">
                            <div style="font-size:10px; color:#6b7280;">平均分</div>
                            <div id="ratingTotal" style="font-size:22px; font-weight:900; color:#3b82f6;">0</div>
                        </div>
                    </div>
                </div>

                <!-- (1) 交稿時間 -->
                <div class="rating-section">
                    <div class="rating-section-title">
                        <span style="width:26px; height:26px; border-radius:6px; background:#dbeafe; display:inline-flex; align-items:center; justify-content:center; margin-right:8px;">⏰</span>
                        (1) 交稿時間
                        <span class="rating-section-score" id="section1-score">60</span>
                    </div>
                </div>

                <!-- (2) 規範遵照程度 -->
                <div class="rating-section">
                    <div class="rating-section-title">
                        <span style="width:26px; height:26px; border-radius:6px; background:#fce7f3; display:inline-flex; align-items:center; justify-content:center; margin-right:8px;">📏</span>
                        (2) 規範遵照程度
                        <span class="rating-section-score" id="section2-score">120</span>
                    </div>
                    <div class="rating-item-row">
                        <span>是否符合文章字數規定</span>
                        <div class="rating-toggle">
                            <button type="button" class="toggle-btn active" data-key="wordCount" data-value="60" onclick="setToggle(this)">是 60</button>
                            <button type="button" class="toggle-btn" data-key="wordCount" data-value="40" onclick="setToggle(this)">否 40</button>
                        </div>
                    </div>
                    <div class="rating-item-row">
                        <span>是否符合文章格式規定</span>
                        <div class="rating-toggle">
                            <button type="button" class="toggle-btn active" data-key="formatRule" data-value="60" onclick="setToggle(this)">是 60</button>
                            <button type="button" class="toggle-btn" data-key="formatRule" data-value="40" onclick="setToggle(this)">否 40</button>
                        </div>
                    </div>
                </div>

                <!-- (3) 分析師專業 -->
                <div class="rating-section">
                    <div class="rating-section-title">
                        <span style="width:26px; height:26px; border-radius:6px; background:#dcfce7; display:inline-flex; align-items:center; justify-content:center; margin-right:8px;">🎯</span>
                        (3) 分析師專業
                        <span class="rating-section-score" id="section3-score">100</span>
                    </div>
                    <div class="rating-item-row">
                        <span>是否有錯別字</span>
                        <div class="rating-toggle triple">
                            <button type="button" class="toggle-btn active" data-key="typo" data-value="20" onclick="setToggle(this)">無 20</button>
                            <button type="button" class="toggle-btn" data-key="typo" data-value="10" onclick="setToggle(this)">少 10</button>
                            <button type="button" class="toggle-btn" data-key="typo" data-value="0" onclick="setToggle(this)">多 0</button>
                        </div>
                    </div>
                    <div class="rating-item-row">
                        <span>語意是否表達不清</span>
                        <div class="rating-toggle triple">
                            <button type="button" class="toggle-btn active" data-key="clarity" data-value="20" onclick="setToggle(this)">清楚 20</button>
                            <button type="button" class="toggle-btn" data-key="clarity" data-value="10" onclick="setToggle(this)">尚可 10</button>
                            <button type="button" class="toggle-btn" data-key="clarity" data-value="0" onclick="setToggle(this)">不清 0</button>
                        </div>
                    </div>
                    <div class="rating-item-row">
                        <span>引用資料是否有誤</span>
                        <div class="rating-toggle triple">
                            <button type="button" class="toggle-btn active" data-key="reference" data-value="20" onclick="setToggle(this)">正確 20</button>
                            <button type="button" class="toggle-btn" data-key="reference" data-value="10" onclick="setToggle(this)">小誤 10</button>
                            <button type="button" class="toggle-btn" data-key="reference" data-value="0" onclick="setToggle(this)">有誤 0</button>
                        </div>
                    </div>
                    <div class="rating-item-row">
                        <span>邏輯是否互相牴觸</span>
                        <div class="rating-toggle triple">
                            <button type="button" class="toggle-btn active" data-key="logic" data-value="20" onclick="setToggle(this)">無 20</button>
                            <button type="button" class="toggle-btn" data-key="logic" data-value="10" onclick="setToggle(this)">輕微 10</button>
                            <button type="button" class="toggle-btn" data-key="logic" data-value="0" onclick="setToggle(this)">有 0</button>
                        </div>
                    </div>
                    <div class="rating-item-row">
                        <span>用字是否過於激進、偏激或語帶髒字</span>
                        <div class="rating-toggle triple">
                            <button type="button" class="toggle-btn active" data-key="wording" data-value="10" onclick="setToggle(this)">無 10</button>
                            <button type="button" class="toggle-btn" data-key="wording" data-value="5" onclick="setToggle(this)">輕微 5</button>
                            <button type="button" class="toggle-btn" data-key="wording" data-value="0" onclick="setToggle(this)">有 0</button>
                        </div>
                    </div>
                    <div class="rating-item-row" style="background:#fffbeb; border-color:#fef3c7;">
                        <span>⭐ 額外加分項目（最高 +10 分）</span>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <button type="button" class="btn-score-mini btn-minus" onclick="adjustBonus(-1)">−</button>
                            <span id="rating-bonus" class="score-display" style="min-width:40px;">0</span>
                            <button type="button" class="btn-score-mini btn-plus" onclick="adjustBonus(1)">+</button>
                        </div>
                    </div>
                </div>

            </div>
            <div class="modal-footer">
                <button type="button" class="modal-btn confirm" onclick="saveRating()">💾 儲存評鑑</button>
                <button type="button" class="modal-btn cancel" onclick="closeRating()">取消</button>
            </div>
        </form>
    </div>
</div>


<script src="{{ asset('assets/ppb/ppb-schedule-dialogs.js') }}?v=batch3b" defer></script>
