# 勞報管理單一清單與 LINE 卡片間距

## 清單配對

`LaborDocumentList` 唯讀取兩邊 `(analyst_id, salary_month)` 的聯集；先按該組合聚合，再連回文件，避免只以其中一邊為主而漏掉缺件列。每位分析師每個報酬月一列，保留兩份文件各自建立時間、發送狀態與簽名狀態。發送狀態先看任一邊是否處理中（報酬單processing／勞報send_started_at），再看報酬單sent或勞報sent_at任一成立即為「已發送」；兩種單邊文件也用相同規則。只調整顯示，不回寫狀態。缺少某份文件時，該文件的建立時間與操作區顯示「尚未產生」。

清單一套月份下拉與20筆分頁，預設上月不變，選單月份來自兩邊文件的聯集。新參數只用 month/page；舊salary_month／signature_month書籤仍相容，優先序為month→salary_month→signature_month→上月，但一律只顯示一個月，後續分頁只帶month/page。不再保留salary_page或另一套篩選。

所有查詢為SELECT與DB端join／分頁，沒有逐列取文件的N+1查詢，不改紀錄、時間、月份、簽名或檔案。舊資料若同人同月已有重複文件，顯示一列「資料重複，請核對」，不任意選一份、不提供該重複文件的操作或發送，不刪除或清理資料。報酬資料表未就緒時仍保留勞報資訊，但停用產生／發送並顯示既有閘門提示。

## 列內操作

- 報酬單：預覽／下載。
- 勞報：只顯示「預覽／下載」；有signed_path時直接指定kind=signed，否則kind=blank讀目前已載入資料的待簽檔。不另顯示簽名操作組、不刪任何檔案。等待重簽時仍依保留的signed_path開啟上一份已簽文件。
- 每列最多一顆發送，文字固定「LINE 發送報酬單卡片」，不因已發送而變更：有勞報就沿用原勞報發送入口及revision，保留該入口歷史月份權限；只有報酬單時，沿用原報酬發送入口，仍僅上月可送，後端照既有規則補缺勞報。只有勞報而缺同月報酬單時，原入口仍提示先產生報酬單，不猜金額。
- 有已簽檔的確認文字保留「已簽文件會保留，並沿用本筆紀錄重新簽署」。LINE確認成功才開放重簽、等待重簽顯示舊版、重簽後改指新版本，完全沿用PR #315，不改發送服務。

上方產生、全部產生、LINE批次發送按鈕保留，列內操作繼續使用link樣式與清楚間隔。只新增本頁範圍內的分組與姓名／月份不換行樣式，未改共用CSS。預覽dialog、下載與status dialog保留。

## 卡片

`SalaryRewardCard` footer新增 spacing=md；三顆按鈕皆沒有height設定，沿用LINE預設md高度。第三顆標籤改「勞報簽名」，第一／二顆仍「查看報酬單」「查看勞報單」。順序、URI、正文、期限、顏色及發送流程不改。[程式產生JSON](evidence/labor-combined-card/card.json) 已同步更新，使用明確不可用的合成token與example.invalid，沒有正式token。

## 畫面與測試

![1280桌機](evidence/labor-unified-list/page-1280.png)

[1440桌機](evidence/labor-unified-list/page-1440.png) · [手機清單](evidence/labor-unified-list/page-390.png) · [手機操作區](evidence/labor-unified-list/page-390-actions.png)

使用既有測試資料方式的元／子乃花／七七真實顯示名稱，文件時間、狀態為合成測試資料，沒有讀取正式個資或連正式DB。實際Blade＋現有CSS／JS在Chromium 1440×1000、1280×900、390×844驗證：一表、一篩選、一列最多一發送、缺件不漏、預覽dialog可用、整頁無水平溢出。手機維持原table-scroll可水平查看操作欄，沒有擠壓或截斷文件操作。所有瀏覽器請求均攔截、本機回應，禁止POST，沒有發送LINE。

可重跑：在隔離測試環境將LABOR_LIST_EVIDENCE_DIR設為可寫目錄，執行 `php artisan test --filter=LaborUnifiedListTest::test_union_pairs_exact_analyst_and_month_in_one_row_and_keeps_both_orphans` 產生page.html，再執行 `python3 tests/Support/labor-unified-list-browser.py page.html screenshot-directory`（沿用既有Playwright／Chromium，不新增正式相依套件）。PHP測試另覆蓋跨月不誤配、缺單、23人配對後一套分頁、三顆主要按鈕與來源revision、重複資料守門、權限、舊參數、卡片spacing與無height；既有重簽、PDF日期／扣繳／拆頁與私有連結回歸不變。

初版相關回歸：144 tests / 4526 assertions 通過（43.36s）。21:09／21:11 審查修正後，勞報相關回歸103 tests / 4111 assertions 通過（41.66s），包含12種發送狀態組合、單邊文件、固定發送按鈕文字，以及從實際頁面連結取得已簽／待簽檔位元組和保留原檔的斷言，`git diff --check` 通過。

無migration；不改PDF、有效期、發送服務、nginx、自動發布或正式資料。不實發LINE、不合併、不部署。
