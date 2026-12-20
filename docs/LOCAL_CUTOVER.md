# V2 本地資料切換與驗收

完整回補沿用 `ppb:import-legacy-snapshot`，必須指定 `--full-history`。一般快照有日期範圍，不能用於關庫。正式資料量、來源欄位與權限須先在受控環境核實。本次 PR 未執行正式回補、發文或關庫。

## 1. 凍結與備份

先在隔離副本演練全量匯出、預覽、寫入、重跑與還原，確認 PHP 記憶體與磁碟容量。匯出器會載入整批資料，預覽使用記憶體 SQLite。正式驗收獲准後，暫停兩端寫入、排程、佇列和 WordPress 發佈，排空進行中作業。確認 V2 已完成至 000031，備份並驗證可還原的 V2 資料庫，保留先前版本與舊庫唯讀備份。保持維護模式直至對帳完成。

## 2. 唯讀來源端

用受保護環境提供 `PPB_LEGACY_EXPORT_DSN`（MySQL，dbname=pay）、`PPB_LEGACY_EXPORT_USER`、`PPB_LEGACY_EXPORT_PASSWORD`，限 SELECT。指定新的網站根目錄外路徑。快照含私人 LINE 資料與稿件，只透過受控加密管道交付。勿將內容寫入 Git、工單或共享日誌。

```sh
set -eu
umask 077
: "${SNAP:?請指定新快照目錄}"
php scripts/legacy/export-cutover-snapshot.php --full-history "$SNAP"
```

將來源各表 COUNT 與匯出筆數、manifest.json 的 rows 和 SHA-256 對帳。尤其確認 profiles、evaluations、monthly、attendance、games、picks、scores、videos 均涵蓋最早至最後月份。另記錄 pay_schedule 中 expert_id 大於零的賽事數與切換前後各 90 分鐘的賽事及文章 ID，供比對。

## 3. V2 主機

在已核准版本的專案目錄執行。此端無需舊庫權限。設定 SNAP 為收到的私有目錄，RECEIPT 為已驗證備份收據路徑，PPB_V2_RELEASE_COMMIT 為實際部署的 40 位小寫 SHA。備份與收據為同目錄 0600 一般檔案，禁止符號連結。收據欄位為 file（檔名）、database、sha256、commit、created_at（Unix 秒，一小時內）。逾時須重新取得有效備份與收據。

```sh
set -eu
umask 077
: "${SNAP:?}" "${RECEIPT:?}" "${PPB_V2_RELEASE_COMMIT:?}"
export PPB_V2_RELEASE_COMMIT
php artisan migrate:status
php artisan migrate --force --path=database/migrations/2026_12_17_000032_local_evaluation_history.php
php artisan ppb:import-legacy-snapshot "$SNAP" --full-history --import-attendance --import-expert-ids
```

人工核對預覽。九欄只補空值，保留 V2 有效值與 0。逐項比對 source_nonempty、preserved 和實際差異。遇到不明跳過、遺漏、身分歧義、重複出缺勤、文章衝突、刪除紀錄或既有資料差異，先停下查明。不可忽略錯誤繼續切換。確認後執行下列命令。

```sh
php artisan ppb:import-legacy-snapshot "$SNAP" --full-history --import-attendance --import-expert-ids \
  --apply --confirm-v2-backup --backup-receipt="$RECEIPT" --confirm-attendance --confirm-expert-ids
php artisan ppb:import-legacy-snapshot "$SNAP" --full-history --import-attendance --import-expert-ids
php artisan ppb:allocate-public-analyst-ids --confirm
php artisan ppb:allocate-public-analyst-ids --confirm
php artisan ppb:rating-export --months=2026-09,2026-10,2026-11
```

第二次預覽應無新增或變更，第二次配置應為 allocated=0。評級匯出的月份可改為實際驗收月份。月評級使用 monthly 類別，逐稿評分使用 legacy 類別，兩者分別核對。

## 4. 關庫前核對

以下為 V2 唯讀檢查。來源 ID 透過 links 對應，不能假定 V2 主鍵相同。

```sql
SELECT COUNT(*) profiles, COUNT(a.author_id) authors, COUNT(a.wp_photo) photos,
       COUNT(a.rating_level) ratings, COUNT(a.analyst_level) levels,
       COUNT(NULLIF(TRIM(a.background),'')) backgrounds, COUNT(NULLIF(TRIM(a.color),'')) colors,
       COUNT(a.sort_id) sorts, COUNT(NULLIF(TRIM(a.line_id),'')) line_ids,
       COUNT(NULLIF(TRIM(a.line_name),'')) line_names
FROM ppb_legacy_analyst_links l JOIN ppb_analysts a ON a.id=l.analyst_id;
SELECT l.legacy_analyst_id, a.wp_photo, LENGTH(TRIM(a.line_id))>0 has_line_id,
       LENGTH(TRIM(a.line_name))>0 has_line_name
FROM ppb_legacy_analyst_links l JOIN ppb_analysts a ON a.id=l.analyst_id
WHERE l.legacy_analyst_id IN (18,35,36);
SELECT month, COUNT(*) FROM ppb_evaluations WHERE legacy_evaluation_id IS NOT NULL GROUP BY month;
SELECT source_type, month, COUNT(*) FROM ppb_evaluation_ratings
WHERE source_type IN ('monthly','legacy') GROUP BY source_type, month;
SELECT COUNT(*) FROM ppb_evaluation_attendance WHERE legacy_record_id IS NOT NULL;
SELECT JSON_UNQUOTE(JSON_EXTRACT(g.notes,'$.legacy_source_schedule_id')) schedule_id,
       p.wp_expert_id, g.recommended_at, g.wp_locked_at
FROM ppb_game_expert_publications p JOIN ppb_games g ON g.id=p.game_id
WHERE p.wp_site='https://csdatw.com' AND p.wp_expert_id>0;
```

以凍結來源逐鍵比對九欄、各月評鑑及評級、稿件評分、出缺勤狀態、賽事與文章 ID。需求提供的基準是 39 人、24 個作者與 32 個照片，#35、#36 有 LINE 名稱。以當次來源及核准保留的 V2 值為準。已在 V2 刪除的出缺勤不得復活，逐筆核實刪除事件。任何未解釋的差異都阻擋關庫。

舊庫 #3 子乃花與 #18 潔西共用同一個 `line_id`。V2 的唯一索引保留既有持有者 #3 的綁定，#18 應為 `line_id=NULL`、`wp_photo=15950`，其餘欄位照常回補。預覽與套用均須核對 JSON 的 `tables.ppb_analysts`，本次預期 `duplicate_line_ids_skipped=1`，`duplicate_line_id_analysts` 僅列出 `legacy_analyst_id=18` 和對應的 V2 `analyst_id`。重跑仍會列出這筆略過紀錄，不含 LINE ID 明文。

同月同類型的歷史賽事可能同號，甚至同時開賽。請用 `legacy_source_schedule_id` 逐場核對稿件、出缺勤和 Expert ID。全量匯入保留原 `game_number`，已占號的後續場次設為 `active_number=NULL`。預覽與套用的 `tables.ppb_games.duplicate_slot_games_without_active_number` 依場次計數，包含重跑時已匯入的重號場次。例如三場 G40 共用一個現行編號時，此欄計入兩場。

## 5. 斷線演練及復原

隔離舊庫與 reader socket，重啟長駐程序。核對後台總表、評級薪資、分析師列表與明細、出缺勤、班表評分、影片回執、長文作者和專家照片。確認 /analysts/performance、/analysts/performance/months、/analysts/performance/data 與 /eveonline_AdminSchedule_analyststatsLiff.html?id=18 有正確資料。新增、存檔、刪除及重建請在隔離副本驗證。確認 ±90 分鐘內每筆已發賽事對應同一 wp_expert_id 且已鎖號。僅用 `php artisan ppb:expert-window-publish --dry-run` 試跑。停舊排程並核對後依[寶塔第 3 項](BT_CRON.md)設定 `PPB_EXPERT_WINDOW_PUBLISH_ENABLED=true` 並刷新設定快取。

全部核對通過並經驗收後才關閉舊庫、恢復 V2 流量與單一發佈排程。若尚未開放寫入即失敗，維持停寫，還原切換前 V2 備份及原版程式，核實後再恢復原服務。MySQL DDL 不能靠交易回滾。開放寫入後如有異常，先停寫並保存增量與外部發文紀錄，再對帳及制定復原步驟，避免覆蓋新資料。

## 6. 月評鑑與官網排行榜排程切換

本節的部署與預覽在第 5 節恢復排程前完成。兩項均由[寶塔](BT_CRON.md)執行，無新增 migration。舊機另站 csdatw.xyz 的 `csda_pdf_sync.php --daily` 依業主查證只從 Google Drive 下載 PDF，保持原狀。

1. 在寶塔建立第 6、7 項並保持停用，核實台北時區、帳號、PHP 版本和防重複執行。切換前保存舊任務設定和最後成功時間，驗證 V2 備份、WP 現有榜單備份及其還原方法，確認 WP 帳號有兩個 API 的權限。不要對正式刪除端點做連線測試。
2. 部署後依既有流程重建 config cache，核實正式站點與發布開關。於 V2 專案目錄用服務帳號執行下列唯讀預覽。選擇已核對的統計月份，比對舊站六個欄位、姓名、人數、跨月與未結算案例。首日驗收應確認評鑑取本月而榜單取上月。

```sh
php artisan ppb:sync-analyst-ranking --dry-run
php artisan ppb:sync-analyst-ranking --dry-run --month=2026-12
```

3. 凍結舊排程時停用 `createMonthlyEvaluations` 與 `updateAnalystRanking`，確認舊寫入已結束。完成最後歷史匯入及對帳後才補建當月缺列。以服務帳號執行下列指令兩次，第二次應顯示 created=0。核對 created + skipped 等於當前 user_type 0、1 名冊人數，抽驗既有人工分數與 revision 未改。若切換跨月，按漏跑的月份另加 `--month=YYYY-MM`。

```sh
php artisan ppb:create-monthly-evaluations
```

4. 第 5 節驗收通過後只啟用 V2 任務。若已錯過 02:00，確認舊站最後成功批次後再決定是否補跑。需補跑時，先用相同月份 dry-run 核對，再執行寶塔第 7 項正式指令。成功應為 delete OK、每人 add OK、failed=0，added 等於預覽人數。從 WP 前台或管理端核對姓名、月勝率、月勝敗、近十場勝率／勝敗及 BONUS 勝率。
5. 任一失敗應通知維運。月評鑑可在解決錯誤後重跑，不要刪除可能已編輯的評鑑。WP 刪除失敗時不新增，逾時則先確認是否已刪除。若部分成功，停用同步並排除權限、資料或連線問題，再依[排行榜快照與復原](BT_CRON.md#排行榜快照與復原)預覽並重送選定批次。無法立即修復時由 WP 維運依備份還原。回退程式前停用兩項，確保只有一個寫入來源，關庫後不得直接重啟依賴舊庫的任務。
