# D18–D22 與 P9：業主確認的上傳／排班語意

本批從 main `d73ecee`（已含 #179）開新分支。只採業主本輪列出的舊碼行號；不額外探測舊站。不部署、不操作正式 WP／LINE／資料庫／主機 Cron，不改 .env。`release.json` 保持原檔、migrate=false，既有外部旗標預設維持 false。

| 決定 | 舊碼依據 | V2 實作 | 測試 |
|---|---|---|---|
| D18 正式稿自動存檔 | `Application/User/View/Liff/dashboard.tpl:1265-1303`；`Application/User/Controller/LiffController.class.php:716-753` | 既有 LIFF 上傳頁的每指派 800ms 計時；新 `/liff/upload/autosave` 與 `WorkbenchAutosave`，只用伺服器目前分析師身分，兩欄 PHP trim 後直接覆寫正式 submission，空白也寫；不經開賽／窗口／GPT／評分／缺勤／Expert 流程 | `WorkbenchAutosaveTest`；可重跑 `node tests/Support/workbench-autosave-test.cjs`，直接執行 Blade 中的實際 JS，以假時鐘測 799/800ms、換指派互不取消、兩欄一起送、空字串與成功／錯誤狀態 |
| D19 換人保留稿、清空刪稿 | `Application/Admin/Controller/AdminScheduleController.class.php:1366-1469`，特別 :1391-1395、:1422-1425、:1462-1468；Expert :1482-1485 | `ScheduleManager` 保留指派／稿件 id 及文字，只換分析師；清空時刪其稿與指派；`GameController` 先驗證後在交易外 best-effort 刪 WP 長文。原有 Expert 重發入口保留；不改出勤 | `OwnerScheduleRemovalTest`、`LongPostDeletionTest`、既有 `ExpertPublishTest` |
| D20 刪賽事與補位 | ADM:1722-1792，WP :1754-1757；舊補位 :1771-1776 | `GameController::destroy` 先檢查未決 FK，best-effort 刪長文（不刪 Expert），再 `ScheduleManager::delete` 清理稿／指派／本地依賴、寫 game.deleted，沿用 scope 鎖／版本檢查／同月同類型 compactAfter | `OwnerScheduleRemovalTest`：ok=false、HTTP 500、連線例外、旗標關閉；Expert／出勤／稿件 FK／已取消拒絕；同月同類型補位 |
| D21 Expert 發布時刻 | `Application/Line/Controller/TaskController.class.php:44-65,319-339`；業主核對 BT cron 11:00、16:00 | `routes/console.php` 各註冊一次 ppb:expert-window-publish，Asia/Taipei、withoutOverlapping；指令本身與 enabled() 不變 | `ExpertWindowPublishTest::test_d21_expert_schedule_has_exact_two_taipei_times_with_overlap_lock_and_late_is_unscheduled` |
| D22 遲到指令，不註冊排程 | TSK:117-133、:67-115、:104-107、:319-339 | `ppb:record-late` 只在台北 11:15／16:15 分鐘內寫入；推薦時間 ±5400 秒含邊界；所有 active 種類，推薦及內容均 trim 空白且 is_substitute=0；現有出勤覆寫為 1，含 2→1。使用 V2 現有 EvaluationSubjects 對應目前分析師 | `OwnerLateRecordTest`：時刻、邊界、null／空白／0／非空欄位、BONUS／長文、代班排除、2→1、取消／豁免略過及 audit |
| P9 作者身分連結 | ULF:219；業主已唯讀確認 3/5/35 同名唯一對應 | `2026_12_13_000025_link_standalone_author_picker_analysts.php` 只 insert 3→3、5→5、35→35，source=exact_name_20261211，既有連結不覆寫；不改分析師、舊資料或正式 LINE 綁定 | `AuthorPickerLinksMigrationTest`：兩次 up、既有異向連結保留、無分析師資料變更、down 只刪本 source 的三個確切配對 |

## 未驗證與本輪不做

- 工作台版面、DSH:811-815 的可編輯／唯讀條件：沒有重建工作台或猜測顯示條件；只接現有 LIFF 頁自動存檔。原 DM／LIFF「送出」的開賽、時間窗及身分檢查保留；舊草稿 API 保留，前端自動儲存已改走正式稿 API。覆寫匯入稿時沿用原上傳的來源身分證據保存方式，不改 archive／評分，避免既有評鑑身分映射消失。
- 舊彈窗送出的其他稿件欄位：換人只保留 V2 現有稿件文字，不補猜測欄位。
- 稿件被評鑑豁免或實際 FK（例如評分）參照：拒絕，說明規則未確認。以實際 schema FK metadata 查核，不猜評分表名稱，不刪其參照。
- 賽事有 `ppb_game_expert_publications` 或 `ppb_evaluation_attendance`：暫時拒絕刪除，先於 WP 呼叫；不刪 Expert 或出勤資料。
- 已取消賽事的刪除守門與取消本身的 WP／補號行為不變；D22 遇已取消只寫 `CANCELLED_UNVERIFIED` audit。
- D22 的 V2 豁免（status=null、waived_submission_id 非空）只寫 `WAIVER_UNVERIFIED` audit，不覆寫。
- 舊 PHP 時區與舊站是否實際記到遲到尚未確認，因此 **不註冊遲到排程**；不做另外六次 LINE 群組提醒。Expert 只新增 Laravel 排程宣告，沒有安裝／更動主機 Cron。
- 刪後補位維持 V2 同月同類型及既有鎖／歷史保護；不照搬舊跨月補位。
- 不動 #106／#115；不更改任何外部旗標預設值、正式服務設定或憑證。

## Migration 閘門與回復

P9 是業主明確授權的 insert-only 資料 migration，須走既有人工閘門，migrate=false，不由本批或部署自動執行。沒有建表／改表／回填分析師或出勤。up 只對缺少的指定配對 insert；down 只刪 source 與 legacy/native id 都相符的三筆，不刪其他歷史連結。程式回復與 migration down 可分開審查；所有本地刪稿／刪場次操作應遵循既有備份與稽核流程，本 PR 不在正式執行。
