# 短文與 BONUS 評分核對

## 證據與限制

- 舊站模板副本 `tests/Fixtures/evaluation/analyststats.tpl` 905–945、1504–1514、1547–1559、1710–1716 以及 `tests/Fixtures/liff/analyststats_liff.tpl` 583–589 可直接核對類型、預設值、保留零分及顯示時除以三。舊站後端依據是 `docs/LEGACY_EVALUATION_MAP.md` 的唯讀摘錄和 `docs/VERIFIED_LEGACY_PARITY.md` 第 6 項。未取得完整舊站控制器與正式資料庫，彈窗預設值能解釋截圖，但不能單獨證明舊站自動建稿時的欄位值。
- 舊稿從 `scripts/legacy/export-cutover-snapshot.php` 62 行匯出九欄，`SnapshotHistory` 以 legacy + 舊 pick id 存入 `ppb_evaluation_ratings`。新稿未人工評分時，`LocalEvaluationData` 從內容相符的 `ppb_line_manuscript_states` 只取得錯字及用字兩項。舊版把其餘欄當成 0，故 20、10 兩項合計 30，頁面顯示 10。交稿分為 0 也使 `LegacyMonthSelector` 不納入月評。無法僅從頁面數字判定個別稿件來源。
- 採舊模板預設，交稿 60、字數和格式平均 60、專業為錯字＋語意 20＋引用 20＋邏輯 20＋用字＋加分 0。兩項為 20/10、10/10、10/5、0/0 時分別顯示 70、67、65、60。未完成自動評分的完整稿件改採下列九項預設。人工評鑑仍以 `EvaluationWriter` 的九欄為準，`EvaluationRatingLookup` 和 `EvaluationService` 的覆蓋次序不變。
- 請先核對正式站欄位與樣本再決定是否上線。以下只需識別碼、時間、分數，不需匯出稿件、個資或密鑰。舊站 analyststats 入口可能寫入，請勿以開啟舊頁代替唯讀查詢。

## #346 回補後的缺分及證據範圍

|錯字／用字|短文|BONUS|賽事成績原分 → 修復後|
|---|---:|---:|---|
|20/10|110|20|10 → 70|
|10/10|16|2|7 → 67|
|NULL/NULL|15|6|符合條件時由 - → 70|

維運已確認 #346 回補 148 筆，重跑 0 筆。雙 NULL 共 21 筆（含 game 805、assignment 8264、submission 8188），不代表全部都能安全回補。羅蘋哥截圖中 G65 三列、G81 和 G82 各一列長文共五列缺分；舊 G2、G18、G19、G40、G47、G61 長文均顯示 70。這些是頁面樣本，不能與資料表的 21 筆相加。

舊站 ADM 2173 將全零視為未評，2682–2774 的月紀錄只顯示正總分。舊站 analyststats.tpl 1504–1514 與 1547–1559 明列九項預設 60、60、60、20、20、20、20、10、0，三組加總 210，顯示 70。依該模板和舊稿畫面還原缺項，並未取得舊站建稿 INSERT 與 DDL 證明落庫時機。LLF 964–1009 的 20/10 是自動評分回應缺鍵的處理，因此不把模板預設冒充 GPT 回覆。

- 長文在 LineManuscriptEffects::run 走發布，沒有短稿的 score 呼叫。新稿 syncState 及排班修改 FormManuscripts 依新正文保存版本標記。讀取時雙 NULL 且正文完整（短文及 BONUS 另須推薦）才套用九項。錯字與用字原始欄保持 NULL，後續評分仍可執行。長文結果欄的「-」與普通短文類型的「-」維持舊模板。
- 短稿改正文時會清空兩項自動分，工作台延後評分且只在非空正文有變時觸發，後台改稿也可能沒有相符評分事件。無事件無法判定當時是設定、工作中斷或哪種上傳方式。預覽分開列出相符事件存在及不存在的雙 NULL 稿。
- 缺稿件狀態、內容雜湊不符、舊來源不符、評分標記屬其他版本、部分分數、人工覆蓋、缺稿等僅列出原因。匯入後重傳必須核對原 pick ID，只標記新版本，不更動舊稿。每列列出 game、assignment、submission、來源及修正前後分數或略過原因。不輸出全文。
- 評鑑紀錄以推薦時間分月，指令則依交稿時間篩選。新擴充的雙 NULL 回補最早從台北 2026-12-22 00:00:00 起，即使未指定時間也不會套用到更早的雙 NULL。#346 的自動評分路徑仍使用指定的切換時間。

歷史交叉驗證見 `docs/LEGACY_EVALUATION_MAP.md` 205–228、254–284、343–352。舊站 10 筆紀錄兩種算法共 20 項吻合，分析師 2 在 2026 年 4、5 月共 81 項吻合，34 人兩月樣本共 2,754 項吻合。這些是既有驗證紀錄，無法證明 12 月新稿已正確帶入這些公式。

## 唯讀核對

舊資料庫核實建稿預設值及各月實際分布，另向舊站核對建立、遲交、代班時是否自行寫分。分布無法獨自區分人工評分。

```sql
SELECT COLUMN_NAME, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pay_analyst_pick'
  AND COLUMN_NAME LIKE 'score%';

SELECT DATE_FORMAT(recommended_time,'%Y-%m') AS ym, analyst_name AS analyst_id,
       is_bonus, is_long, score_delivery_time, score_word_count, score_format,
       score_typos, score_semantic_clarity, score_reference_accuracy,
       score_logic_consistency, score_language_appropriateness, score_professional_bonus,
       COUNT(*) AS n
FROM pay_analyst_pick
WHERE recommended_time >= '2026-10-01' AND recommended_time < '2027-01-01'
GROUP BY 1,2,3,4,5,6,7,8,9,10,11,12,13
ORDER BY ym, analyst_id, n DESC;
```

V2 核對同一月份同一場各席，人工覆蓋要分開看。舊 ID 和 V2 ID 透過 `EvaluationSubjects` 的映射核對，不能直接當作同一人。以下是逐席檢查，並非可回補筆數。

```sql
SELECT g.id, g.game_number, s.id AS submission_id, s.assignment_id, s.kind,
       s.submitted_analyst_id, s.status, s.submitted_at, s.legacy_source_pick_id,
       m.score_typos, m.score_tone, m.content_sha256=SHA2(s.analysis_text,256) AS hash_ok,
       r.source_type, r.actor_id, r.revision, r.score_delivery_time, r.score_word_count,
       r.score_format, r.score_typos, r.score_semantic_clarity, r.score_reference_accuracy,
       r.score_logic_consistency, r.score_language_appropriateness, r.score_professional_bonus
FROM ppb_games g JOIN ppb_submissions s ON s.game_id=g.id
LEFT JOIN ppb_line_manuscript_states m ON m.assignment_id=s.assignment_id
LEFT JOIN ppb_evaluation_ratings r ON
 (r.source_type='v2' AND r.source_id=s.id) OR
 (r.source_type='legacy' AND r.source_id=s.legacy_source_pick_id)
WHERE g.month_key='2026-12' AND g.game_type=1 AND g.game_number IN (65,67,71,72,75,76,79,81,82,85,86)
ORDER BY g.id, s.id;
```

## 預覽與修復

```sh
php artisan ppb:repair-evaluation-scores
php artisan ppb:repair-evaluation-scores --dry-run --since="2026-12-22 00:00:00"
php artisan ppb:repair-evaluation-scores --apply --since="2026-12-22 00:00:00"
```

- 無參數只預覽所有符合條件的 V2 稿件。時間參數必須換成核實的台北切換時刻，含該秒。已有兩項自動分數時，交稿與 line.gpt_score 事件均須達到門檻。輸出逐筆 ID、UTC 交稿時間、舊分、新分及筆數、時間範圍。資料以稿件計，尚未判勝負的稿件也可有評分，筆數不等於已結算頁面列數。
- 先在唯讀副本比對各月結果。套用前需 migration 000046。本次無新增 migration。除上述雙 NULL 之外，沿用 #346 補有同席同內容 line.gpt_score 事件（ai 或 fallback）、錯字與用字兩欄皆非 NULL 且未標記的 V2 短文或 BONUS。跳過舊匯入稿、手動 V2 評鑑及疑似改過的關聯舊評鑑。舊站匯入後被 V2 重新上傳的席位，保留原始 legacy 評分。若資料庫被直接手改且沒有留下紀錄，無法辨別。
- 寫入時逐筆鎖定重查，只把當前稿件雜湊存入 score_defaults_sha256。讀取時必須與稿件、評分內容一致才套用。重跑略過已標記紀錄。不更新已存月評快取、歷史級別、薪資快照或已簽單據。即時計算頁面會重算；若已做月結，需另審核差額及是否重算級別。
- 若僅回退此版，保留 #346 的 migration 和已回補標記。#346 讀取雙 NULL 時不套用預設，已取得的自動評分及人工評鑑不受影響。
