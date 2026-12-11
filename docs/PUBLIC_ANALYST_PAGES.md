# D1／D4 與公開分析師頁

本批依業主已核對的 PipibaoController、AdminScheduleController、AnalystPerformanceController 規格，不臆造舊函式或 getMonthRanking 假資料。新分支起初從 main 666634f 開出；偵測 #182 已由 GitHub 合併後接到最新 main 8e885d4，保留 D2／D7／#28 及 8888 佔位修正。

## D1、D4

- D1 僅更改指定訊息、少於 18 字的檢查順序及非文字／非檔案回覆；保留身分、暫存名、時間窗、開賽、檔案安全、TTL、簽章與節流。原本 18／100／120／200 界線與範例全文不改。
- /help 送七按鈕 Flex，LIFF URL 僅來自既有 ppb_line.liff_ids；排行與輪值連往下列公開頁。沒有硬編舊 LIFF ID，沒有更改 config 或正式 LINE 設定。
- 移除「選單尚未設定。」文字。任一必要 LIFF ID 空值時不送不完整 Flex，也不新增替代訊息；此設定不足時的 UX 業主未指定，列為待確認。

## 免登入、唯讀路由

- `/analysts/performance?month=YYYY-MM`：分析師戰績表。資料月份從台北六個月前月初至本月底，僅有稿件的月份、新到舊最多六個；本月、BONUS 及不限月份的近十場皆以結果 1／2 計算，排除代班；未達十場不產生近十場數字。表頭按鈕只作本機排序，null 永遠置底，名字無連結。
- `/analysts/rotation?r=10&p=1&match_no=G31&match_date=YYYY-MM-DD`：第 1 頁為台北今天起全部賽事（搜尋時全部符合者）；其餘賽事先降冪分頁再升冪顯示。G/E 數字對應 V2 game_number（舊 schedule.game_id），不是 V2 stable id。每卡五一般、一 BONUS、有長文分析師才有長文列；沒有管理操作。
- 所有分析文字、名稱、對戰與 URL 均由 Blade 跳脫；顏色用既有 scheduleColors 驗證，文章連結只接受 http(s)。不輸出 LINE ID、內部備註、登入連結或編輯操作。
- 防止公開無界限分頁負載：r 限 1–100、p 限 1–1000000，預設 10／1；路由 60/min/IP。這是 V2 保護，並非宣稱舊站具有此限制。

## V2 資料對照

| 舊資料 | V2 來源 |
|---|---|
| schedule／recommended_time／game_id | ppb_games／recommended_at(UTC 轉台北)／game_number |
| analyst_pick | ppb_submissions + 同場同類型 ppb_assignments |
| 舊稿原文、勝負、is_substitute | 同 source_pick_id／game_id／kind 的 ppb_legacy_pick_contents（含 legacy_recommended_time 作為舊稿月份與近況排序）；只在仍為 legacy_imported 時使用 |
| 新稿結果 | ppb_evaluation_ratings 的 source_type=v2、source_id=submission.id、result_state |
| 新代班 | ppb_substitutions、open_substitute（單純後台換人不臆造代班）；不拿出勤 1 當出席證據 |
| 名稱、底色、字色 | PpbAnalyst、scheduleColors；後綴沿用既有 AssignmentManuscripts 的顯示規則，不寫回稿件 |
| 分析師 sort_id | ppb_analysts 沒有此欄；沿用既有 EvaluationSubjects::all 的唯讀 roster／sort（已映射者用 V2 名稱）。無新增欄位或同步寫入 |

## 仍待確認／資料限制

- 未映射舊分析師名稱、V2 新分析師 sort_id：沿用既有 EvaluationSubjects 的顯示與排序策略，未自創真名或順序；舊 sort_id 仍依現有受限唯讀 reader 取得，reader 不可用時回通用 503，不洩漏內部錯誤。不新增對舊站的 GET／POST 或任何舊庫寫入。
- 原生 V2 稿件沒有獨立 analyst_pick.recommended_time 欄，沿用目前賽事 recommended_at。已核對匯入程式 2026_11_26_000015_import_legacy_snapshot_20261126.php:303、:476：legacy_recommended_time 來源為匯入當時 game.recommended_time，保留台北時間，並非另存每筆 pick 的推薦時間。本頁匯入稿使用此保留欄位，缺值才以目前賽事時間備援；若舊 pick 時間與當時賽事不同，目前 V2 資料無法還原，須業主確認／補來源，不能宣稱逐筆時間已完全對帳。
- V2 沒有涵蓋的舊歷史稿件不會憑空補入；排行榜基於本地 V2 保留稿／匯入資料，這可能與舊站完整歷史不同。需對帳時應先確認既有匯入涵蓋範圍，不能捏造紀錄。
- 勝敗欄的排序細節（同勝數時敗數升降）原需求未定義；本頁以勝數排序，同勝數保持目前穩定順序，不推測額外勝敗差公式。
- CSS 與欄位依本輪提供的公開版規格實作；未提供額外舊 shift.tpl 原文，不聲稱與未提供的邊距／斷點像素逐字相等。

測試：PublicAnalystPagesTest、LineWebhookTest，以及既有完整回歸。沒有 migration、workflow／ops／config／.env／release.json 變更；migrate=false，不開旗標、不改 PPB_AUTO_DEPLOY、不合併或部署。
