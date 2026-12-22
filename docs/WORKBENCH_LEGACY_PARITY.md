# 分析師工作台：第一階段

基準 main dd57425；參考業主提供 old-dashboard.tpl、old-LiffController.class.php.txt，原始檔不放入 repo。

## 範圍與來源

| 功能 | 舊來源 | V2 |
| --- | --- | --- |
| 固定導覽列、字型、配色、表格、手機 data-label、對話框 | dashboard.tpl:1–718、723–770、908–1008 | workbench-legacy.css、line/home.blade.php、line/workbench-modals.blade.php |
| 日期 | tpl:781–787；業主更正以 tpl 為準 | m/d(週) H點；11 時 time-11，其餘 time-16 |
| 僅本人槽位 | tpl:807–898；業主更正以 tpl 為準 | 一般槽 1–5、BONUS、長文，只按 session 分析師 ID 顯示；不按名稱授權，不新增分析師／審核者色塊或勝負 UI（本份 tpl 沒有） |
| 分頁 | ULF dashboard:204、257–311 | 只計本人有效指派，不依場次狀態篩選。首頁優先列台北今天起最近 10 場，不足時以最近歷史場次補齊；其餘降冪取 10 筆後頁內升冪。頁碼限制在實際頁數內。共用已驗證 ThinkPageWindow rollPage=10；?p=N，兼容既有 page 參數 |
| 代班後綴 | ULF:363–367、381–385 | 一般 `( 代某某 )`、BONUS `(某某代)`；後綴僅顯示，不混入自動存稿欄位值 |
| 自動存檔 | tpl:1265–1303／ULF savePick:716–753 | 第 1 頁台北今天起的本人 pick/bonus 兩欄 800ms，使用 /analyst/autosave；保留 session、CSRF、長文禁止自動存等檢查 |
| 長文場次對話框 | tpl:879–890、908–950、1140–1199 | 第 1 頁台北今天起的本人長文，貼文／檔案兩種模式；使用 /analyst/longtext、revision_token、UUID、檔案限制與旗標，不送 line_id |
| 獨立長文對話框 | tpl:953–1008、1201–1263 | 分類 117/376；使用既有 StandalonePosts 及作者限制；作者下拉僅舊 ID 3/5/35/49（經既有明確 mapping），保留 V2 active／author_id>0／user_type 0,1 安全限制，id 升冪 |
| 獨立長文側欄入口 | ULF:10、213，tpl:750–762 | 舊 multiPageAnalystIds 只有 3/49/5，與四 ID 作者清單不同；35 依原碼無此側欄入口，未自行擴大 |

世足、即時廣播入口、功能、假按鈕均未加入。未改 LINE、LIFF、WP 設定、.env、旗標預設、migration 或 release.json。登出維持 V2 POST＋CSRF，位置／樣式照舊。

## 工作臺與 LIFF 的時間判斷

工作臺畫面與儲存都依台北今天 00:00 起、依既有排序取前 10 場的名單判斷。首頁補位的歷史場次和後續各頁唯讀。儲存時重新查詢名單，不採用瀏覽器傳來的頁碼。已開賽、未填開賽時間、距推薦超過 24 小時或今天已過推薦時間，均不單獨阻擋工作臺。已判定勝負或場次狀態變更也可編輯。仍須為本人有效指派，並通過寫稿權限、曠職、發布狀態及版本檢查。

工作臺依伺服器路由名稱區分儲存來源。LIFF 的 /liff/upload、/liff/upload/autosave、/liff/longtext 仍檢查推薦時間，不再檢查開賽時間。獨立長文不變。

以下為隔離環境的操作畫面。使用匯入名單的分析師名稱和模擬登入，場次及稿件用於驗證，並非本人實際投稿。台北時間固定 12/22 15:00。G64 已開賽、G65 未填開賽時間、G66 在 25 小時後推薦。G63 為前一天的歷史補位。

![三場短文儲存成功和歷史唯讀](screenshots/workbench-first-page.png)

![G65 長文上傳視窗](screenshots/workbench-g65-article.png)

## 驗證

AnalystWorkbenchTest：第一／二／三頁排序與筆數、同時刻類型與編號排序、歷史場次補齊首頁與頁碼邊界、本人／同名他人隔離、一般／BONUS 代班後綴、四個作者身分與名單排序、模態視窗 request contract。

Node 執行正式 JS：各指派獨立 800ms 計時、兩欄一起存、狀態；文字／檔案上傳、revision／UUID／CSRF、分類與作者驗證、不帶前端身分。舊 WorkbenchAutosave 負向／開賽測試保留。

Chromium 1366×900／390×844，本機合成資料、攔截所有外部請求：本人列、真實 form 關聯的兩欄自動存稿、兩種對話框、手機 data-label／無橫向溢出通過。以下是內容區截圖（非正式資料）：

![桌機內容區](screenshots/workbench-desktop.png)

![手機內容區](screenshots/workbench-mobile.png)

頂欄圖片 `public/Public/ui/images/LOGO3.png`（123048 bytes、512×512）與 `user.png`（1440 bytes、30×30）為舊站原始檔位元組，原樣放入（未重編碼、未生成）；sha256 由 tests/Feature/WorkbenchLegacyImagesAssetTest.php 固定。
