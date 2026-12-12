# 批次 3a＋J（業主 2026-12-12 23:54 L1 補充）

基準 main 4934f6f。Draft；不部署、不執行正式 migration、release.json migrate=false。

| 項目 | 舊碼依據 | V2 實作／驗證 |
|---|---|---|
| 公開行動個人戰績 | ADM:3467–3612；analyststats_liff.tpl:1–708 | PublicAnalystStatsController、stats-legacy.blade.php；LegacyAdminUiTest::test_batch3a_public_legacy_mobile_document_months_and_get_never_write |
| 月份 | ADM:2847–2887 | 共用 EvaluationLegacyController::months、LegacyReader::availableMonths；無 GET 預設列寫入 |
| LIFF 入口 | 舊 liff_stats.html → LLF:getAnalystStats | LINE 伺服器驗證保留；驗過轉址公開頁，不採前端自報 userId、不做 800ms 歡迎中繼畫面 |
| 出缺勤呈現 | ADM:464–602；attendanceRecord.tpl:1–358 | attendance 外殼及 /page（排行也有相同權限的 /admin/performance/page）；當月優先、gid/subject_id 排序、==1 遲到、其餘曠職、ThinkPageWindow rollPage=10 |
| 刪除 | ADM:604–643、621–636；業主 D2 | 實體刪 V2 出勤列；曠職只取消一筆稿件的推算缺勤；收據冪等及既有寫入鎖；不動既有 NULL 免除與 tombstone |
| 排行登入分支 | analystperformance.tpl:442–447（607 行伺服器原檔） | 伺服器 stats_url 帶主體 type/id；前端 textContent；未登入 JSON 不新增欄位 |
| 更新當月評級 | AnalystRatingController:1032–1145、1167–1328、1347–1411 | MonthlyRatingRebuild → 現有 EvaluationWriter rebuild；每人獨立收據、失敗繼續；不覆寫任何 profile |
| 評級驗證 | 業主 r19p P5、verify_rating_update.py | 33 位數字 ID fixture、全部分數／reset／C/S 邊界；ppb:rating-export 只 SELECT |

## 統一公開編號（L1 最新決定）

`?id=` 是唯一公開命名空間。所有舊 profiles id（包括非評鑑 roster）保留；原生分析師配號從來源最大 id+1 起，絕不使用 V2 主鍵猜舊 ID。新建分析師 POST 在 migration 已就緒時同交易配號；來源 profile 讀取在交易前。既有未對應原生分析師由明確指令配號，不在 GET 或 migration 回填。

- `ppb:allocate-public-analyst-ids` 預設 dry-run；`--confirm` 才配發。
- 切換前以既有 LegacyReader::profiles 的完整來源 id 決定上限。
- 切換時 `--snapshot-dir=DIR --confirm` 驗證 `analyst_public_ids.json` 的 manifest sha256/筆數；匯出只 SELECT 舊 profiles.id，不帶任何 LINE 資料。
- `000028` 僅 CREATE `ppb_public_analyst_ids`（公開 id、subject type/id 唯一）與 `ppb_public_analyst_id_scopes`（原子配號鎖／下一號）。不改現有主鍵。down 只 DROP 這兩張新表；需先備份公開編號，避免外部分享連結失效。
- 既有受影響人員查詢：`SELECT a.id FROM ppb_analysts a LEFT JOIN ppb_legacy_analyst_links l ON l.analyst_id=a.id WHERE a.user_type IN (0,1) AND l.analyst_id IS NULL` 是候選；以 EvaluationSubjects::mappings() 再排除稿件證據對應，最後檢查公開 id 表。不要把名單或個資寫入 PR。
- 尚未執行配發的新表／舊環境：不拿原生主鍵冒充公開 ID；LIFF 入口暫時 404，需先過 migration gate 並配發，才可驗收原生分析師；部署前操作不是此 PR 自動執行的動作。
- 身分衝突 fail closed，純文字找不到＋僅記固定代碼 PUBLIC_ANALYST_ID_CONFLICT。排行連結仍由伺服器產生 typed admin URL，不以 JSON id 猜 type。

## D2 migration 與切換匯入

`000027` 只 CREATE `ppb_attendance_waivers`，submission_id 唯一且 restrict FK；game FK restrict、actor nullOnDelete、request UUID 唯一。up 不回填、不刪任何現有列。down 僅 DROP 新表（先備份；移除表會使已免除的推算缺勤恢復）。既有 waived_submission_id 語意不變；新舊免除集合合併。登記遲到及稿件刪除 FK 防護同時查新表。

匯出 `attendance.json`：id←pay_attendance_record.id，gid←gid，uid←uid，attendance_status←attendance_status；跟隨 2026-07-01 起已匯出賽事，只有 SELECT。匯入：`--import-attendance` 預覽；`--apply --import-attendance --confirm-attendance` 還需要原本備份回條閘門。同一 subject/game 多筆整批拒絕、輸出數字統計，不自動合併。對不上 game 計數略過、已刪 tombstone 略過、現有 V2 列不覆蓋。game 使用本次來源 schedule→V2 game 對應；subject 保留 legacy uid，與稿件來源身分相同，不因 V2 PK 不同而改成 v2。

本 PR **不切換目前即時讀取舊出勤的策略**；cutover 完成後停用舊來源由業主另行確認，避免重算兩次。切換前 legacy 即時列按刪除固定回 `{status:0,msg:'舊資料轉入後才能刪除'}`，完全不寫 tombstone、稽核或舊庫。

## J 目前評級與正式驗證

CurrentRating：取 V2 最新有效 (month+1) 與舊唯讀完整月評級 history 比日期，≤台北當月、同月 V2 優先；兩者皆無才用 profile。不以所選歷史月份截斷「目前評級」。舊 history 只用既有已允許欄位 SELECT，線上 snapshot、catalog、白名單與 DB 權限皆未變。薪資月評級仍維持 level(月)，不改成目前評級。

`php artisan ppb:rating-export --months=2026-09,2026-10,2026-11 > v2.json`，再由業主部署後執行：

`python3 scripts/legacy/verify_rating_update.py probe-r19p-output.txt v2.json`

真實資料 A/B/C 結果本機不宣稱已驗；B 不同由業主判斷歷史分數異動，不能改公式湊數。S 等級用合成邊界測試。評級按鈕僅 POST＋CSRF、eval view/manage；原 GET 寫入不照搬。

## 已確認偏離／限制

- 公開頁 private,no-store／noindex、CSRF、HTML 跳脫與 V2 權限保留。
- 排行只在已登入且 evaluations.view 時給 stats_url（D4 暫定）；guest 仍純文字。
- 切換前對不到匯入 game 的 legacy 列無 matchup 讀權限，顯示 '-'；來源失敗按舊空列文字顯示，不新增 notice。
- 顏色逐人一致性由業主部署後唯讀核對；缺色補舊 #e8f1ff/#1e4fa3。
- #196 儲存賽事編號規則及其切換前 fallback 提示共用，未重做。薪資 attendance 純數字不改。
- portal->stats 保留僅供既有計算回歸測試呼叫；HTTP 已不使用。其他 LINE/LIFF 上傳、排班邏輯不改。
