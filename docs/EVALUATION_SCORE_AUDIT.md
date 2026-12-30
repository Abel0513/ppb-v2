# 評分、評級、薪資與單據總計核對

基準為合併 #347 的 `97bc1b9867`。**發現一處評級起算差異**。薪資月沒有級別、個人主檔也無級別時，舊站用 C，V2 原本用 A，且唯讀匯出可能顯示 NULL。本次統一由 `EvaluationService::loadLocal` 產生 `current.rating_base`，供評級、更新當月評級與匯出使用。短文計費仍以缺月級別時的 A 費率計算。不重寫既有月結、薪資、簽名或單據。

維運確認 #346 已補 148 筆，#347 已補 31 筆（長文 11、短文 14、BONUS 6），各自重跑 0 筆。這是單稿數，不代表 179 人次月評或薪資有差異。

## 核對依據與範圍

- ADM、ARC 分別指舊站 AdminScheduleController、AnalystRatingController。行號依 [舊站唯讀查核紀錄](LEGACY_EVALUATION_MAP.md#real-record-parity-and-newly-verified-manual-workflow) 第 116–178、205–231、253–285 行，另讀 [單人頁](EVALUATION_LEGACY_SINGLE_PAGE.md)、[排行](RANKING_PAGE_PARITY.md)、[薪資](RATING_PAGE_PARITY.md)、[報酬單](LABOR_REWARD_PDF.md) 與下列模板。完整舊 PHP 控制器未收錄，舊公式交叉驗證採用 `tests/Support/verify_legacy_month_parity.py::oracle` 和業主提供的 `scripts/legacy/verify_rating_update.py`。
- 「一致」指可核對的公式或取樣條件。末欄列明實際驗證範圍。**沒有正式站 DB 連線或 11、12 月完整逐筆匯出，正式全站差異筆數均待查**。樣本 0 筆不外推；也未把舊站 4、5 月驗收結果當作 11、12 月的數字。
- 台北推薦月為 M。N 為納入的已判短稿數加評鑑曠職筆數。所有百分比門檻用未四捨五入的比例，月評各分項及總分按原規則四捨五入。

## 逐項對照

|評分項目|舊系統規則與位置|V2 實際行為|是否一致|不一致影響筆數|
|---|---|---|---|---|
|單筆短文、BONUS、分析文|ADM 2682–2774、analyststats.tpl 894–957。交稿＋字數與格式平均＋六項專業分，正總分除三取整。一般短文類型為「-」，分析文無勝敗|LocalEvaluationData、LegacyEvaluationPage、LIFF 共用。人工九欄優先，#346、#347 依同版稿件補缺項。一般列表 legacyListTotal 直接加總九欄，與單人頁分開|顯示公式一致；建稿預設的落庫時點未證實|前兩次修復數見上，未發現新增公式差異|
|評鑑表與人工改分|ADM 2173、2226、3008–3128。全零未評；儲存後取本人交稿分正數的全部稿更新三項平均|EvaluationWriter、EvaluationRatingLookup 依來源及主體套用人工欄，cache_update 不限已判短稿，無列保留三項。PickResults 的勝負更正優先；核稿狀態沒有另加分|已知條件一致，未找到獨立核稿分的依據|待查|
|每月取樣|ADM 2446–2565。本人交稿分正數、勝負已判、非代班、非長文，含 BONUS|LegacyMonthSelector.rated 依台北推薦月選取，與上列快取分開。勝負影響入選與勝率，不決定單稿評分|一致|回放 0|
|交稿與遲交|交稿平均為 (交稿分總和＋20×曠職數) ÷ N；零曠職另加 10 再取整。考勤遲到無另一筆固定評鑑扣分|LegacyScheduleCalculator::monthly 讀交稿欄；考勤 status 1 的 -50 在薪資。若人工調低交稿分，該分進入平均|一致|回放 0|
|規範與專業|字數、格式分別加每次曠職 40 後除以 N，各自滿 60 的筆數占 N 達 95% 各加 5，兩項平均取整；專業六欄總和除以 N 取整|monthly 分開判兩個 95%，曠職只增加專業分母|一致|回放 0|
|互動、積極、加減分|ADM 2927–2963、模板 809–840。五週排除空值、保留 0，平均後加整數回饋，留一位小數|LegacyInteractionCalculator、EvaluationWriter。無週分為 NULL；未建立月評的預設互動為 40。積極、額外調整各加一次|一致|待查|
|代班與曠職|原負責人由 is_substitute > 1 指向且非 BONUS 才算評鑑曠職。代班稿不算代班者的受評短稿，個人頁一般勝率加分分母含代班，評級排除|LocalEvaluationData 與 NativeAttribution 還原原負責人，豁免先移除。LegacyMonthSelector 分開 absences、settled_view、settled_rating。考勤扣款由 EvaluationInputs 按人與場次套更正，不直接拿評鑑缺席列扣薪|舊取樣一致，V2 豁免另有明確規則|回放 0，正式豁免待查|
|勝率加分|已判一般短文至少 12 筆才有加分。勝場 ÷ (該口徑已判數＋曠職數)，達 71、70、65、60% 依序加 4、3、2、1|winrateBonus，BONUS 不進勝率加分，個人頁和評級可能不同|一致|回放 0|
|月評總分|ADM 2446–2565。交稿×30%＋規範×20%＋專業×30%＋互動取整×10%＋積極＋勝率加分＋額外調整，最後取整；缺必要項為 60|EvaluationReport 分別算 view、rating。LegacyEvaluationPage 取 view；評鑑列表 AnalystListScore 有月評列才取 rating，無列顯示 60。無月評列不等於無投稿|依頁面口徑一致|回放 0，正式列表待查|
|評鑑排行榜|AnalystPerformanceController 49–149、ranking/legacy-performance.html 434–438。一般當月、全域近十、BONUS 分開顯示。另有 mockData 排行不能當正式來源|EvaluationPerformance、RankingJson 取非代班已判勝敗，百分比取整，近十不足十筆顯示空，連勝敗最多看二十筆。預設按月勝率降序，非月評總分|已核對口徑一致|下列樣本勝敗 0，正式完整名次待查|
|分析師評級、薪資評級異動|rating/index.tpl 950–1070、rating/rating.tpl 497–534。M、M−1、M−2 整數分，月級別與下月級別分開|LegacyAdminController::reportSummary、RatingPagePresenter 讀 history.rating.total_score 倒序。已存次月級別優先，無則依月級別試算。CurrentRating 另取今天已生效的最近級別|一致|待查|
|更新當月評級起點|verify_rating_update.py::run 第 40–53 行。M 月級別優先，再用主檔，兩者都缺用 0（C）|原計算和重算回報用 2，匯出可為 NULL。現共用 rating_base；明確的 0 不被覆蓋|**已修正**|回歸重現 1 例，P5 的 33 人兩月無雙缺；正式待查|
|升降級|ARC 1032–1145、1224–1311。M+1 更新 M。1–39 降一級並標示解約，40–49 降一級。前後基級有變就重置連月條件；否則兩月皆 ≥68 升一級，皆 1–59 降一級；0 視為缺分|MonthlyRatingRebuild、LegacyRatingCalculator、EvaluationWriter 存 M 的 next_rating_level，限制 C 至 S。12 月評分在次年 1 月更新|除起點外一致|540 組邊界 0|
|薪資與 total|ARC 1167–1439、rating/salary.tpl 603–708。已判非代班短稿依級別取基本費＋勝場費，BONUS 只有勝場費；長文、來賓影音每筆 400，同班重複來賓一次|LegacyRatingCalculator、EvaluationReport。二路 C/B/A/S 為 20+15、25+25、50+50、60+60；三路為 25+10、30+20、70+30、70+50。月級別缺仍按 A 計費。加遲到、曠職負數得 salary.total。快照另存 rating_score，非金額|一致|回放 0|
|考勤扣款|依時間，遲到每次 −50，其他狀態首筆 −100、再犯每筆 −200，遲到不推進曠職次數|EvaluationInputs 以實際考勤更正優先，撤銷排除；attendanceDeductions 分開加總。單有考勤曠職不等於有評鑑代班稿|計價一致|回放 0|
|報酬單、通知|LaborRewardPdfController 324–440、530–715、931–1427。長文含已排但未交的席位，四節合計；通知另讀評分和升降|SalaryRewardData 補尚未計入的有效長文席。通知用 rating.total_score、已存次月級別。SalaryRewardTemplate.grandTotal 含所有其他費用，與沒有補空長文席的薪資頁可能不同|長文及費率一致，其他費用依業主後續決定|下列三筆金額加總 0，實際文件待查|
|勞報單|舊 PDF 完整歷史快照未取得；見 SALARY_OTHER_FEES.md 及 #335、#336 後續決定|laborTotal 扣除未勾選計入勞報的其他費用，與評鑑分無直接相加。PayrollMonths 自 2026-12 累計，未滿 500 結轉，達標按累計額出單。既有已簽快照不重算|業主指定差異，未回退|不作錯誤計數|

## 2026 年 11、12 月並排驗證

### 同一份輸入，比對舊公式和 V2

11 月使用 `database/data/legacy-import-20261126` 的 games、picks，以 game_id 關聯、推薦時間分月，共 87 場、562 席，最後一個排程時間為 11/29 16:00。此為 11/26 匯出，含當時尚未結算的未來賽事。12 月使用維運提供的 #347 前正式站羅蘋哥截圖可見列。對照欄位順序為「一般勝–敗／BONUS 勝–敗／長文筆數」。採舊站 ID，避免公開額外人事資料。

|舊 ID|11 月舊公式|11 月 V2|12 月舊公式|12 月 V2|舊 P5 月級別 11 → 12|
|---|---|---|---|---|---|
|5|6–7／3–8／10|6–7／3–8／10|5–5／7–3／9|5–5／7–3／9|A → A|
|2|9–15／1–1／0|9–15／1–1／0|缺逐席資料|待查|A → A|
|3|10–13／10–3／5|10–13／10–3／5|缺逐席資料|待查|A → A|
|17|1–0／0–0／0|1–0／0–0／0|缺逐席資料|待查|C → C|
|26|5–1／1–0／1|5–1／1–0／1|缺逐席資料|待查|B → B|

- 舊公式欄來自 `verify_legacy_month_parity.py::oracle`，V2 欄為同一輸入跑 PHP 的 LegacyMonthSelector 和 EvaluationReport。11 月原始 is_substitute = 0 且 is_win = 1 或 2 的短稿分別計一般和 BONUS，長文計已關聯的本人長文。ID 2、26 的評鑑曠職列分別為 1、2，兩邊相同。12 月可見的一般席為 G1、6、19、22、40、47、61、65、81、82。僅核對畫面可見列，不當作月結。
- P5 是 `tests/Fixtures/rating-update/r19p-p5.tsv` 已存等級，不能用來反推月評分數。11 月快照沒有九項分數，79 場缺市場類別。12 月截圖未提供每筆原分項與所有人的互動、調整、考勤。不能拿單筆顯示 70 回填每個分項來宣稱整月一致。

### 正式站薪資畫面可核對的部分

將維運提供的 11 月薪資表可見金額依舊 salary.tpl 603–708 加總，另以 V2 SalaryRewardTemplate 的 grandTotal、laborTotal 回放相同金額。三列其他費用皆為 0。下表只驗證合計運算，未讀取實際已簽 PDF，沒有從 11/26 快照推估月底稿費。

|舊 ID|短文＋遲到＋曠職＋長文＋影音|舊公式|V2 報酬／勞報加總|正式站薪資表|
|---|---|---:|---:|---:|
|5|1510 − 50 ＋ 0 ＋ 4400 ＋ 800|6660|6660／6660|6660|
|2|2380 ＋ 0 − 100 ＋ 0 ＋ 400|2680|2680／2680|2680|
|3|2170 ＋ 0 ＋ 0 ＋ 2000 ＋ 400|4570|4570／4570|4570|

### 公式壓測與正式驗收缺口

- 使用 P5 的 33 人等級搭配**合成**的兩月分項，執行 `verify_legacy_month_parity.py::analyze_snapshot`，共 33 × 81 = 2,673 個比較值一致。兩月一般已判各 11、12 場（勝 8），另含 BONUS 勝敗各 1、長文 1、代班 1，第二月另有被代班 1。涵蓋 0 分、兩路／三路、互動 44.5、遲到 1 次及曠職 2 次。這驗證公式，不代表正式會員的月評。
- 新增 `LegacyAdminUiTest::test_no_month_or_profile_level_starts_rebuild_at_c_but_pay_still_uses_a`。上月 A、當月與主檔均缺、兩月達升級門檻時，原先從 A 升到 S；修正後從 C 起算，與上月不同故重置，維持 C。另驗證主檔 B 優先、重算與匯出一致、二路一勝一負及 BONUS 一勝的短稿費仍為 200。相關 PHPUnit 410 項、9,337 斷言通過。
- 正式驗收需同一時間點的唯讀副本。現有指令只輸出已映射的舊 ID，不包含 V2 專有人員。以下僅匯出評級欄，不會更新評級。輸出留在受控目錄，不貼完整財務資料。

```sh
php artisan ppb:rating-export --months=2026-11,2026-12 > v2-ratings.json
python3 scripts/legacy/verify_rating_update.py tests/Fixtures/rating-update/r19p-p5.tsv v2-ratings.json
```

A 核對相同月分的升降公式，C 核對起算級別。B 比對已存次月級別，P5 缺 2027-01，故不能把 12 月的 B_ok_or_no_stored 當成通過。舊 P5 與新快照若不同期，須先核對歷史修訂。檢查雙缺值需依 subject_type、subject_id、月份查前月 ppb_evaluations.next_rating_level、當月 ppb_evaluation_ratings（monthly）及映射後 ppb_analysts.rating_level 三者皆 NULL 的人月，再比較修前修後級別，不可只查主檔。

完整月評比對另需同批去識別資料：按月、作者、勝敗、BONUS、長文、代班、賽程關聯、市場、九項分數分組的筆數，人工評分優先，另附月互動、積極、調整、考勤、豁免、影音、其他費用及勞報勾選、月級別和前月級別。用上述 oracle 對同月 V2 的 view、rating、cached、salary 分別比對，以人月計差異；歷史已簽版本須同時核對產生時快照。**本次未取得上述完整正式站資料，無法填列 11、12 月逐人實際月分與全站受影響人月數。**

## 前次短文與 BONUS 評分核對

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
