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

## #183 審查七項修正

D1 八項與 D4 七按鈕已驗收，本回合不修改其程式或測試。

1. 整點輪值時間改 `m/d(週)  H點`，原始 HTML 保留兩空格；第二輪已依舊頁移除 white-space:pre，瀏覽器折疊成一個空格。11點、16點以業主實際頁面為準。**非整點舊版樣板未提供，保留 V2 原有 H:i，不宣稱已與舊頁一致，待確認。**
2. 一般席標籤底色 `#6f4dbd`，不改未結算勝負藍色。
3. 玩法橫條底色 `#4f76ad`、白字、粗體；玩法文字組法不變。
4. 頁碼、首／前／後／末 `« ‹ › »` 與省略號；保留 r 與搜尋參數。第一輪曾採目前頁前後2頁加首末頁；第二輪已取得實際 Think\Page 公式並改為下節的十頁規則，不再保留此推定視窗。
5. 排行表頭「本月戰績」「本月勝敗」；移除可見 h1，分析師欄不可排序。勝率色標為 `#dcfce7/#166534`、`#fef3c7/#92400e`、`#fee2e2/#991b1b`。Banner 本機入口為 `public/Public/ui/images/analyst_performance.jpg`（URL `/Public/ui/images/analyst_performance.jpg`）。第二輪已由業主提供的 repo 素材分支取得原始檔，移除先前缺檔隱藏 guard，外層 div.banner／alt="Banner"；實圖來源與 hash 見下節，先前缺圖阻塞已解除。
6. 一般席固定按 slot_no 1–5 顯示，空缺維持其槽位，不按 assignment id 壓縮／重排。
7. 勝負查詢改經 AssignmentManuscripts::row，與文字來源使用同一個稿件解析規則；涵蓋 assignment_id=null 的 legacy_imported，舊勝負同時驗 game_id/kind。沒有把解除連結的稿件重新寫回。

測試涵蓋：11／16整點與現有非整點保留、紫標與玩法橫條、排序與缺槽、未連結匯入稿本文及結果色一致、分頁符號及參數、表頭與三色、banner 路徑與分析師不可排序；Node 實際執行表格排序程式，null 維持置底。以上資料範圍與唯讀來源的原限制不變。

## #183 第二次審查修正

- 本輪移除缺檔隱藏 guard 與測試假檔，必須交付原始圖片；排行 banner 的實際標記改為 `<div class="banner"><img ... alt="Banner"></div>`，其他已驗收表頭／淡色標籤／分析師不可排序不改。原圖必須原封不動存到 `public/Public/ui/images/analyst_performance.jpg`，SHA256 必須為 `a6e148455d408f79c29b594ffc9c8cbbee92f7b950f331f33db9f212418f685e`、JPEG 1700×307。新增獨立測試直接檢查 repo 的實際檔案，不能由測試假圖代替。
- 先前 403 已確認是 Cloud 出站白名單限制，授權確認未完成、設定未變更。業主後續將原圖放入同 repo 的 `asset/analyst-performance-banner`，commit `c19d24ec1df58dca78a4ee38e3937c8643f34748`；僅 checkout 指定 JPG，不合併素材分支。實測 SHA256 與業主提供值完全相同，201971 bytes、image/jpeg、1700×307；沒有重新編碼或使用替代圖。此來源已解除圖片存取阻塞，無須變更 Cloud 網域設定。
- 分頁不再猜視窗：已唯讀取得官方 ThinkPHP 3.2 `Think\Page::show`，固定 upstream commit `260256dd469e37b186b09d1ce3c7c698b9ac6790`。原檔放在測試 fixtures，SHA 與 Apache-2.0 來源／授權見該目錄 README；測試執行未修改的原類別作 oracle（只 stub URL/config），並依業主指定設 rollPage=10、五段 theme 及導航符號。V2 沒有安裝 ThinkPHP 或新增 production dependency。
- 每次最多十個頁碼：前段 1–10，中段按原式移動，尾段靠右；FIRST 只在總頁數>10 且 current−5>=1 顯示；END 只在總頁數>10 且 current+5<totalPages 顯示；前／後頁只在可用時顯示。無灰色佔位、無自行加上的首末數字／省略號。第1頁、共30頁時精確為 `1 2 3 4 5 6 7 8 9 10 › »`。
- 沒有讀取／修改舊主機的 Page.class.php，這是官方類別的原始規則對照，不宣稱已比對舊主機該檔的 byte hash。
- 移除時間專屬 white-space:pre，HTML 仍保留原本兩空格但由瀏覽器正常折疊成一個；時間 H點、非整點尚待原樣板確認的既有處理不改。
- D1、D4、玩法／席位標籤／slot_no／匯入稿勝負均維持第一次審查核對過的程式，只有本輪 banner／分頁／空白變更。
