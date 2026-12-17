# D18–D22、P9：業主確認的上傳／排班語意

本批從 main `d73ecee`（已含 #179）開新分支，持續於 **PR #180**。依本輪補充的唯讀舊碼證據取代先前未驗證項目。不操作舊站／正式 WP／LINE／資料庫／主機 Cron，不改 .env；release.json 原檔不變、migrate=false，所有既有外部旗標預設維持 false。

縮寫：TSK=`Application/Line/Controller/TaskController.class.php`；ULF=`Application/User/Controller/LiffController.class.php`；DSH=`Application/User/View/Liff/dashboard.tpl`；ADM=`Application/Admin/Controller/AdminScheduleController.class.php`。

| 決定 | 舊碼證據 | V2 實作 | 回歸測試 |
|---|---|---|---|
| D18 工作台列表 | ULF:198-423、204、209-211、257-264、291-311；DSH:807-890 | `/analyst` 與 `/liff/analyst` 共用 `AnalystWorkbench`／`line/home.blade.php`；所有目前分析師被指派的賽事，不看有無稿。首頁推薦時間 ≥ 台北今天 00:00，依時間、類型、舊 game_id（V2 game_number）升冪取 10；其餘頁從剩下的班降冪分頁，再各頁依時間升冪顯示。每張卡列一般 1–5、BONUS、長文與其他保留長文槽 | `AnalystWorkbenchTest`：今天邊界／排序／10 筆／第 2、3 頁／無稿／其他人槽／舊班 |
| D18 編輯與自動存 | DSH:807-875、1265-1303；ULF:716-753、739-741；長文 DSH:879-890、1189、1252 | 只有第 1 頁本人的一般／BONUS 為輸入框，每指派獨立 800ms。長文無自動存輸入框，開既有長文上傳視窗；其上傳規則不變。後端以 session 分析師 id 重驗本人及 V2 active 指派，只收 pick／bonus；不看頁數／發布／代班；D7 最新決定改為共用 GameStartTime 開賽後拒絕，不評分、不記缺勤、不發 Expert／GPT。兩欄 PHP trim 後直接覆寫正式稿，空字串也寫 | `WorkbenchAutosaveTest`；`AnalystWorkbenchTest`；兩支 Node 假時鐘腳本執行實際前端程式 |
| D18 顯示與舊草稿 | ULF:363-367；DSH:1265-1303 | 代班後綴 `( 代某某 )` 只顯示，不附加進 input 值；工作台與上傳頁用正式稿，不用舊 draft 預填。舊 draft API 保留；正式存檔刪本人的舊草稿，並回傳 revision；匯入稿保留來源身分證據；未掛指派時只沿用同場／種類／目前分析師唯一相符的舊稿，不重複新增，歧義拒絕；新正式稿進即時報表，archive 不改 | 原文預填／舊草稿不得蓋回／長文 POST 拒絕且零寫入／代班字尾不寫回／匯入身分與分數不變 |
| D19 後台整份表單 | `shift_edit_modal.tpl:8,539`；ADM:1521-1546、1366-1469、1373-1380、1377-1378、1391-1395、1422-1425、1462-1468、1482-1485 | `games-form` 帶回 `recommend_pick1..5/b`、`short_analysis1..5/b`，原文預填、HTML 轉義、後端保留原空白／換行，不 trim。換人保留稿與指派 id，寫回表單兩欄；不動代班標記／評分／出勤。一般／BONUS 清空刪稿與槽；長文清空先 best-effort 刪 WP，再刪本地，不受 WP 結果阻擋。既有 Expert 仍 PUT 同一 id＋ACF | `LegacyAdminUiTest` 原文預填；`OwnerScheduleRemovalTest` 換人／清空／raw text／marker／score／WP 失敗／FK 拒絕／同編號明確清空不可誤判無變更 |
| D20 刪賽事 | ADM:1722-1792、1754-1757；補位 :1771-1776 | 先核對仍受保護的 FK，交易外 best-effort 刪長文（不刪 Expert），再由 ScheduleManager 在 scope／版本鎖內刪稿、指派、本地依賴與賽事，寫 game.deleted，沿用同月同類型 compactAfter | `OwnerScheduleRemovalTest`：成功／ok=false／HTTP 500／連線例外／旗標關；Expert／出勤同交易刪除、稿件 FK／取消守門；同月同類型補位 |
| D21 Expert 時刻 | TSK:44-65、319-339；業主已確認 BT cron | [寶塔計劃任務](BT_CRON.md)每天 11:00／16:00 Asia/Taipei 執行 ppb:expert-window-publish，保留 ExpertPublisher::enabled() 全部安全檢查 | `BtCronTest`、`ExpertWindowPublishTest` 驗證無 Laravel 排程及原發布條件 |
| D22 遲到時刻與條件 | TSK:117-133、67-115、104-107、319-339；業主新增唯讀證據：BT id=7／11 啟用且當天 log 成功，45 天 14 筆遲到均為 11／16 點班，PHP PRC=UTC+8 | [寶塔計劃任務](BT_CRON.md)每天 11:15／16:15 Asia/Taipei 執行 ppb:record-late，不依賴 LINE 開關。指令只在這兩分鐘寫，±5400 秒含邊界、所有 active 種類，推薦與內容 trim 均空且沒有任何代班；既有出勤含 2 覆寫 1，但手動豁免列不覆蓋。不做另六次群組提醒 | `OwnerLateRecordTest`、`BtCronTest`；已取消仍記遲到／手動豁免維持不覆蓋 |
| 月評鑑即時讀取 | ADM:3059、3095-3121 | 不新增評鑑／平均／ratings 寫入。換人／清空／刪賽事後重新讀即時報表。保留的來源 archive 不能讓已刪稿復活：刪稿同交易寫 `manuscript.legacy_removed` 來源 ID 事件，報表讀時僅排除對應 legacy source；原 archive、評分殘列保留 | `OwnerEvaluationReadTest`：原生與匯入稿換人／清空／刪賽事、ratings 不變、無評鑑寫入、無 assignment 稿 FK、無效 JSON 與 native 同號不誤刪 |
| P9 作者連結 | ULF:219；業主唯讀確認 3／5／35 唯一同名 | 000025 insert-only，3→3、5→5、35→35，source=exact_name_20261211；已有連結不覆寫；不改分析師或正式 LINE 綁定 | `AuthorPickerLinksMigrationTest`：冪等／既有連結保留／down 範圍 |

## 前端可重跑驗證

- `node tests/Support/workbench-autosave-test.cjs`：實際上傳頁 JS，799/800ms、每指派獨立計時、兩欄同送、空值、儲存成功／失敗、正式稿與舊草稿衝突時只用正式稿。
- `node tests/Support/workbench-dashboard-test.cjs`：實際工作台 JS，多張表單獨立計時、800ms、兩欄正式稿與狀態。

全是假 DOM／時鐘／fetch，不連正式服務。長文使用現有上傳頁的 iframe 視窗，保留伺服器身分、開賽時間與檔案檢查；無新增舊站讀取或外部取稿。

## 最終決定與仍保留的邊界

- D20 業主已決定：只補同月同類型，跨月不動；沿用 compactAfter 與其安全條件。
- D20 最終業主決定：同一交易刪除該場 ppb_game_expert_publications 與全部 ppb_evaluation_attendance（含豁免列），再刪稿與賽事；WP Expert 文章不動、零 Expert 刪除呼叫。跨場豁免與其他評分 FK 仍拒絕，已取消賽事的刪除／取消守門維持原狀。
- D19 稿件被豁免／實際評分 FK 參照：仍拒絕刪除，不猜評分表名、不刪參照。
- D22 最終業主決定：不看賽事狀態，cancelled 也依原窗口及空稿條件記遲到；手動豁免（attendance_status=null 且 waived_submission_id 非空）保留原列，沿用 WAIVER_UNVERIFIED audit 代碼以保持相容。
- ppb_evaluation_ratings 殘列的其他影響未決，本批不改；只驗證被刪／改作者稿件不再被原作者報表選入。
- 不動 #106／#115、舊系統、舊 DB、正式 WP／LINE／LIFF、主機 Cron、IAM、workflow 或 GitHub variables。

## Migration、資料與回復

P9 是業主授權的 insert-only 資料 migration，走既有 gate；**migrate=false、未在正式執行**。不建表、不改表、不回填分析師或出勤。down 只刪來源及 legacy/native id 都相符的三筆，保留其他連結。

刪稿來源事件是讀取時辨識已刪 archive 的證據，應與原稿 archive 一起保留／備份；不存全文、姓名、憑證或 LINE ID。程式回復不能復原將來管理員實際刪除的資料；需依既有備份／稽核復原。本批只在隔離合成資料測試，未部署或執行正式指令；部署設定仍保留 .env，外部旗標預設不改。

## main 301c1018 後的五項最終決定

1. D22 取消賽事也記遲到，移除 CANCELLED_UNVERIFIED 略過行為（TSK:67-115）。
2. D22 手動豁免不覆蓋，回歸測試逐欄比對豁免列。
3. D20 刪本地場次 Expert 紀錄，不刪官網 Expert；既有長文刪除旗標與流程不變。
4. D20 補位仍限同月、同類型；跨月與其他類型不變。
5. D20 出勤紀錄隨賽事同交易刪除（業主決定，刻意不同於舊站留孤兒列）；真實 restrict FK 與失敗 rollback 測試確認原子性。

對應測試：OwnerLateRecordTest、OwnerScheduleRemovalTest、LongPostDeletionTest。沒有新增 migration，release.json、config、workflow、ops、.env 均不修改；未操作任何正式服務。

## D2／D7／#28 後續定案

- D2：存稿後自動查 JBOT 補空號、管理員手動填號保留，詳見 OFFICIAL_SCHEDULE_SYNC.md。查詢與 WP 換號均不在稿件 DB transaction 內，失敗不影響上傳回覆。
- D7：工作台自動存與其他上傳共用 GameStartTime::assertUploadOpen；包含實際時間優先、fixture 備援、now >= 開賽即拒絕，以及相同中文訊息。無開賽時間仍維持既有行為。
- #28：LineOperations::offer 不再以 WP 發布／鎖定、自己的稿件、單獨代班歷史或換人阻擋；只有已有代班上傳（代班紀錄對應已存稿人，或匯入完成代班標記 >1）阻擋。其餘 active／scheduled、權限、版本、重複切換守門不變；代班上傳仍改稿作者並記原負責人曠職。
- 本輪不改任何 migration、PPB_AUTO_DEPLOY 或外部旗標預設值。
