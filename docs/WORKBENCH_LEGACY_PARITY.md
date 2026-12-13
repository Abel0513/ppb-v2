# 分析師工作台：第一階段

基準 main dd57425；參考業主提供 old-dashboard.tpl、old-LiffController.class.php.txt，原始檔不放入 repo。

## 範圍與來源

| 功能 | 舊來源 | V2 |
| --- | --- | --- |
| 固定導覽列、字型、配色、表格、手機 data-label、對話框 | dashboard.tpl:1–718、723–770、908–1008 | workbench-legacy.css、line/home.blade.php、line/workbench-modals.blade.php |
| 日期 | tpl:781–787；業主更正以 tpl 為準 | m/d(週) H點；11 時 time-11，其餘 time-16 |
| 僅本人槽位 | tpl:807–898；業主更正以 tpl 為準 | 一般槽 1–5、BONUS、長文，只按 session 分析師 ID 顯示；不按名稱授權，不新增分析師／審核者色塊或勝負 UI（本份 tpl 沒有） |
| 分頁 | ULF dashboard:204、257–311 | 第一頁推薦時間 ≥ 台北今天零時，10 筆、時間／類型／場次編號升冪；其餘 DESC 取 10 筆後頁內 ASC；virtualTotal 原式；共用已驗證 ThinkPageWindow rollPage=10；?p=N，兼容既有 page 參數 |
| 代班後綴 | ULF:363–367、381–385 | 一般 `( 代某某 )`、BONUS `(某某代)`；後綴僅顯示，不混入自動存稿欄位值 |
| 自動存檔 | tpl:1265–1303／ULF savePick:716–753 | 第 1 頁本人 pick/bonus 兩欄 800ms；舊狀態樣式／文字；仍使用 WorkbenchAutosave，保留 PR #182 開賽阻擋、session、CSRF、長文禁止自動存等既有檢查 |
| 長文場次對話框 | tpl:879–890、908–950、1140–1199 | 本人長文第 1 頁開啟，貼文／檔案兩種模式；既有 V2 longtext 端點、revision_token、UUID、檔案限制與旗標，不送 line_id |
| 獨立長文對話框 | tpl:953–1008、1201–1263 | 分類 117/376；使用既有 StandalonePosts 及作者限制；作者下拉僅舊 ID 3/5/35/49（經既有明確 mapping），保留 V2 active／author_id>0／user_type 0,1 安全限制，id 升冪 |
| 獨立長文側欄入口 | ULF:10、213，tpl:750–762 | 舊 multiPageAnalystIds 只有 3/49/5，與四 ID 作者清單不同；35 依原碼無此側欄入口，未自行擴大 |

世足、即時廣播入口、功能、假按鈕均未加入。未改 LINE、LIFF、WP 設定、.env、旗標預設、migration 或 release.json。登出維持 V2 POST＋CSRF，位置／樣式照舊。

## 驗證

AnalystWorkbenchTest：第一／二／三頁排序與筆數、同時刻類型與編號排序、部分第一頁 virtualTotal、本人／同名他人隔離、一般／BONUS 代班後綴、四個作者身分與名單排序、模態視窗 request contract。

Node 執行正式 JS：各指派獨立 800ms 計時、兩欄一起存、狀態；文字／檔案上傳、revision／UUID／CSRF、分類與作者驗證、不帶前端身分。舊 WorkbenchAutosave 負向／開賽測試保留。

Chromium 1366×900／390×844，本機合成資料、攔截所有外部請求：本人列、真實 form 關聯的兩欄自動存稿、兩種對話框、手機 data-label／無橫向溢出通過。以下是內容區截圖（非正式資料）：

![桌機內容區](screenshots/workbench-desktop.png)

![手機內容區](screenshots/workbench-mobile.png)

頂欄圖片 `public/Public/ui/images/LOGO3.png`（123048 bytes、512×512）與 `user.png`（1440 bytes、30×30）為舊站原始檔位元組，原樣放入（未重編碼、未生成）；sha256 由 tests/Feature/WorkbenchLegacyImagesAssetTest.php 固定。
