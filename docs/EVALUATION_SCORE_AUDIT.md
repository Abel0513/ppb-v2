# 短文與 BONUS 評分核對

## 證據與限制

- 舊站模板副本 `tests/Fixtures/evaluation/analyststats.tpl` 905–945、1504–1514、1547–1559、1710–1716 以及 `tests/Fixtures/liff/analyststats_liff.tpl` 583–589 可直接核對類型、預設值、保留零分及顯示時除以三。舊站後端依據是 `docs/LEGACY_EVALUATION_MAP.md` 的唯讀摘錄和 `docs/VERIFIED_LEGACY_PARITY.md` 第 6 項。未取得完整舊站控制器與正式資料庫，彈窗預設值能解釋截圖，但不能單獨證明舊站自動建稿時的欄位值。
- 舊稿從 `scripts/legacy/export-cutover-snapshot.php` 62 行匯出九欄，`SnapshotHistory` 以 legacy + 舊 pick id 存入 `ppb_evaluation_ratings`。新稿未人工評分時，`LocalEvaluationData` 從內容相符的 `ppb_line_manuscript_states` 只取得錯字及用字兩項。舊版把其餘欄當成 0，故 20、10 兩項合計 30，頁面顯示 10。交稿分為 0 也使 `LegacyMonthSelector` 不納入月評。無法僅從頁面數字判定個別稿件來源。
- 採舊模板預設，交稿 60、字數和格式平均 60、專業為錯字＋語意 20＋引用 20＋邏輯 20＋用字＋加分 0。兩項為 20/10、10/10、10/5、0/0 時分別顯示 70、67、65、60。未完成自動評分不補分。人工評鑑仍以 `EvaluationWriter` 的九欄為準，`EvaluationRatingLookup` 和 `EvaluationService` 的覆蓋次序不變。
- 請先核對正式站欄位與樣本再決定是否上線。以下只需識別碼、時間、分數，不需匯出稿件、個資或密鑰。舊站 analyststats 入口可能寫入，請勿以開啟舊頁代替唯讀查詢。

## 正式站提供的分布與修復邊界

|錯字／用字|短文|BONUS|賽事成績原分 → 修復後|
|---|---:|---:|---|
|20/10|110|20|10 → 70|
|10/10|16|2|7 → 67|
|NULL/NULL|15|6|單列缺值，不寫入|

上述 169 筆是審查者提供的已交稿分布，當時沒有 V2 人工評鑑。148 筆有分數，其中 18 筆先前被固定值條件排除。實際筆數還需逐筆核對時間、事件、作者、稿件雜湊與人工覆蓋。預覽的缺值清單包含單欄或雙欄缺值，在事件核對前列出，不算入可修復筆數。

舊站 ADM 2173 將全零視為未評，2682–2774 的月紀錄只顯示正總分。LLF 964–1009 的 20/10 是自動評分回應缺鍵的處理，不能外推到從未評分的稿件。彈窗載入或重設的值也無法證實建稿時即已寫分。因此雙 NULL 不當成 0/0 或 20/10，須再核對下方舊表預設及未經評分的建稿樣本。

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
WHERE g.month_key='2026-12' AND g.game_type=1 AND g.game_number IN (20,36,42,45,60,62,73,83)
ORDER BY g.id, s.id;
```

## 預覽與修復

```sh
php artisan ppb:repair-evaluation-scores
php artisan ppb:repair-evaluation-scores --dry-run --since="YYYY-MM-DD HH:MM:SS"
php artisan ppb:repair-evaluation-scores --apply --since="YYYY-MM-DD HH:MM:SS"
```

- 無參數只預覽所有符合條件的 V2 稿件。時間參數必須換成核實的台北切換時刻，含該秒。交稿與 line.gpt_score 事件均須達到門檻。輸出逐筆 ID、UTC 交稿時間、舊分、新分及筆數、時間範圍。資料以稿件計，尚未判勝負的稿件也可有評分，筆數不等於已結算頁面列數。
- 先在唯讀副本比對各月結果。套用前需 migration 000046。只補有同席同內容 line.gpt_score 事件（ai 或 fallback）、錯字與用字兩欄皆非 NULL 且未標記的 V2 短文或 BONUS。跳過長文、舊匯入稿、手動 V2 評鑑及疑似改過的關聯舊評鑑。舊站匯入後被 V2 重新上傳的席位，保留原始 legacy 評分。若資料庫被直接手改且沒有留下紀錄，無法辨別。
- 寫入時逐筆鎖定重查，只把當前稿件雜湊存入 score_defaults_sha256。讀取時必須與稿件、評分內容一致才套用。重跑略過已標記紀錄。不更新已存月評快取、歷史級別、薪資快照或已簽單據。即時計算頁面會重算；若已做月結，需另審核差額及是否重算級別。
- 回滾先還原程式，確認不再有讀寫新版欄位後才回滾 migration。回滾欄位會失去套用標記，兩項自動原分和人工評鑑不受影響。
