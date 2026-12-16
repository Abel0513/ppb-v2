

/* ================= 分析師評鑑 Modal ================= */
var ratingMask = document.getElementById('ratingMask');
var currentPickId = null;
var ratingReceipt = null, ratingRequest = null, ratingGeneration = 0, ratingTrigger = null;

// 評分資料
var ratingData = {
    // (1) 交稿時間
    submitTime: 60,
    // (2) 規範遵照程度
    wordCount: 60,
    formatRule: 60,
    // (3) 分析師專業
    typo: 20,
    clarity: 20,
    reference: 20,
    logic: 20,
    wording: 10,
    bonus: 0
};

function openRating(el) {
    var pickId = el.getAttribute('data-pick-id');
    if (!pickId || pickId == '0') {
        alert('此分析師尚未指派');
        return;
    }

    currentPickId = pickId;ratingTrigger=el;ratingReceipt=null;ratingRequest=null;

    // 設定顯示資料
    document.getElementById('ratingPickId').value = pickId;
    document.getElementById('ratingGameBadge').textContent = el.getAttribute('data-game-id') || 'G--';
    document.getElementById('ratingMatchup').textContent = el.getAttribute('data-matchup') || '';
    document.getElementById('ratingGameInfo').textContent = el.getAttribute('data-game-info') || '';

    var analystName = el.getAttribute('data-analyst-name') || '';
    document.getElementById('ratingAnalystName').textContent = analystName;
    document.getElementById('ratingAvatar').textContent = analystName.charAt(0) || '?';

    var recommend = el.getAttribute('data-recommend') || '尚未推薦';
    var type = el.getAttribute('data-type') || 'short';
    var typeTag = type === 'bonus' ? '<span class="tag tag-bonus" style="font-size:10px;padding:1px 6px;margin-left:4px;">BONUS</span>' : '<span class="tag tag-short" style="font-size:10px;padding:1px 6px;margin-left:4px;">短文</span>';
    document.getElementById('ratingAnalystMeta').textContent = '推薦：' + recommend + ' ';
    document.getElementById('ratingAnalystMeta').insertAdjacentHTML('beforeend',typeTag);

    // 從後端讀取評鑑資料
    loadRatingData(pickId);

    ratingMask.classList.add('show');
}

function closeRating() {
    ratingMask.classList.remove('show');ratingGeneration++;ratingReceipt=null;
}

ratingMask.onclick = function(e) {
    if (e.target === ratingMask) {
        closeRating();
    }
};

// 從後端載入評鑑資料
function loadRatingData(pickId) {
    var generation=++ratingGeneration;resetRating();
    var xhr = new XMLHttpRequest();
    xhr.open('GET', ratingTrigger.getAttribute('data-rating-url'), true);
    xhr.setRequestHeader('Accept','application/json');
    xhr.onload = function() {
        if(generation!==ratingGeneration)return;
        var result=JSON.parse(xhr.responseText);ratingReceipt=result;
        // 舊 getRating：pick 不存在或所有分數皆為 0 時回「尚無評鑑資料」，Modal 改用預設值（resetRating）。
        // 伺服器以 sections=null 表示同一條件（pick 為 null 或 hasLegacyRating 為 false）。
        var res={code:(result.pick && result.sections!=null)?1:0,data:result.pick};
        if (res.code == 1 && res.data) {
            // 有已存的評鑑資料
            var d = res.data;
            ratingData = {
                submitTime: pickScore(d.score_delivery_time, 60),
                wordCount: pickScore(d.score_word_count, 60),
                formatRule: pickScore(d.score_format, 60),
                typo: pickScore(d.score_typos, 20),
                clarity: pickScore(d.score_semantic_clarity, 20),
                reference: pickScore(d.score_reference_accuracy, 20),
                logic: pickScore(d.score_logic_consistency, 20),
                wording: pickScore(d.score_language_appropriateness, 10),
                bonus: pickScore(d.score_professional_bonus, 0)
            };

            // 更新按鈕狀態
            updateButtonStates();

            // 更新額外加分顯示
            var bonusEl = document.getElementById('rating-bonus');
            bonusEl.textContent = ratingData.bonus > 0 ? '+' + ratingData.bonus : ratingData.bonus;
            bonusEl.classList.remove('positive', 'negative');
            if (ratingData.bonus > 0) bonusEl.classList.add('positive');
            else if (ratingData.bonus < 0) bonusEl.classList.add('negative');

            // 更新所有分數
            updateAllScores();
        } else {
            // 沒有評鑑資料，使用預設值
            resetRating();
        }
    };
    xhr.onerror = function() {
        console.error('載入評鑑資料失敗');
        resetRating();
    };
    xhr.send();
}

// 更新按鈕狀態
function updateButtonStates() {
    document.querySelectorAll('.toggle-btn').forEach(function(btn) {
        var key = btn.getAttribute('data-key');
        var value = parseInt(btn.getAttribute('data-value'));
        btn.classList.remove('active');
        if (ratingData[key] === value) {
            btn.classList.add('active');
        }
    });
}

function resetRating() {
    ratingData = {
        submitTime: 60,
        wordCount: 60,
        formatRule: 60,
        typo: 20,
        clarity: 20,
        reference: 20,
        logic: 20,
        wording: 10,
        bonus: 0
    };

    // 重置所有按鈕狀態
    updateButtonStates();

    // 重置額外加分
    document.getElementById('rating-bonus').textContent = '0';
    document.getElementById('rating-bonus').classList.remove('positive', 'negative');

    updateAllScores();
}

function setToggle(btn) {
    var key = btn.getAttribute('data-key');
    var value = parseInt(btn.getAttribute('data-value'));

    // 移除同組的 active
    btn.parentElement.querySelectorAll('.toggle-btn').forEach(function(b) {
        b.classList.remove('active');
    });
    btn.classList.add('active');

    // 更新資料
    ratingData[key] = value;
    updateAllScores();
}

function adjustBonus(delta) {
    var newVal = ratingData.bonus + delta;
    // 限制範圍 -10 ~ +10
    if (newVal < -10) newVal = -10;
    if (newVal > 10) newVal = 10;

    ratingData.bonus = newVal;

    var el = document.getElementById('rating-bonus');
    el.textContent = newVal > 0 ? '+' + newVal : newVal;
    el.classList.remove('positive', 'negative');
    if (newVal > 0) el.classList.add('positive');
    else if (newVal < 0) el.classList.add('negative');

    updateAllScores();
}

function updateAllScores() {
    // (1) 交稿時間
    var section1 = ratingData.submitTime;
    document.getElementById('section1-score').textContent = section1;

    // (2) 規範遵照程度
    var section2 = ( ratingData.wordCount + ratingData.formatRule )/2;
    document.getElementById('section2-score').textContent = section2;

    // (3) 分析師專業
    var section3 = ratingData.typo + ratingData.clarity + ratingData.reference + ratingData.logic + ratingData.wording + ratingData.bonus;
    document.getElementById('section3-score').textContent = section3;

    // 平均分
    var total = Math.round((section1 + section2 + section3) / 3);
    var totalEl = document.getElementById('ratingTotal');
    totalEl.textContent = total;

    // 顏色（280 為滿分基準）
    if (total >= 80) {
        totalEl.style.color = '#16a34a'; // 綠色
    } else if (total >= 60) {
        totalEl.style.color = '#3b82f6'; // 藍色
    } else {
        totalEl.style.color = '#dc2626'; // 紅色
    }
}

function saveRating() {
    if (!currentPickId) {
        alert('缺少 pick_id');
        return;
    }

    if(!ratingReceipt || !ratingReceipt.save_url){alert('儲存失敗：此場次與分析師目前沒有可評鑑的稿件。');return;}
    // 準備要送到後端的資料
    var postData = {
        pick_id: currentPickId,
        score_delivery_time: ratingData.submitTime,
        score_word_count: ratingData.wordCount,
        score_format: ratingData.formatRule,
        score_typos: ratingData.typo,
        score_semantic_clarity: ratingData.clarity,
        score_reference_accuracy: ratingData.reference,
        score_logic_consistency: ratingData.logic,
        score_language_appropriateness: ratingData.wording,
        score_professional_bonus: ratingData.bonus
    };

    var xhr = new XMLHttpRequest();
    xhr.open('POST', ratingReceipt.save_url, true);
    xhr.setRequestHeader('Accept','application/json');
    xhr.setRequestHeader('X-CSRF-TOKEN',document.querySelector('#ratingForm [name=_token]').value);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.onload = function() {
        var result = JSON.parse(xhr.responseText);
        var res={code:xhr.status===200?1:0,msg:result.message||Object.values(result.errors||{}).flat()[0]};
        if (res.code == 1) {
            alert('評鑑已儲存！\n平均分：' + document.getElementById('ratingTotal').textContent);
            closeRating();
            // 可以選擇重新載入頁面或更新列表
            // location.reload();
        } else {
            alert('儲存失敗：' + (res.msg || '未知錯誤'));
        }
    };
    xhr.onerror = function() {
        alert('儲存失敗，請稍後再試');
    };

    postData=Object.assign(postData,{request_id:ratingRequest||(ratingRequest=crypto.randomUUID()),revision:ratingReceipt.revision,source_sha256:ratingReceipt.source_sha256,operation:'rate',schedule_scope:'rating',month:ratingReceipt.month,source_type:ratingReceipt.pick._source_type,source_id:ratingReceipt.pick._source_id});
    // 將 JSON 轉為 form data
    var formData = [];
    for (var key in postData) {
        formData.push(encodeURIComponent(key) + '=' + encodeURIComponent(postData[key]));
    }
    xhr.send(formData.join('&'));
}
// 只有在值真的不存在（null/undefined/空字串）時才用預設值，0 是合法值要保留
function pickScore(val, defaultVal) {
    if (val === null || val === undefined || val === '') {
        return defaultVal;
    }
    var n = parseInt(val);
    return isNaN(n) ? defaultVal : n;
}
