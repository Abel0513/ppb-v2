# 勞報簽名 IP／裝置紀錄

基準：main `3267443`。獨立分支 `codex/v2-labor-signature-events`；沒有包含或修改 PR #317 的薪資「其他」功能，migration 不使用其 `000038` 編號。

## 記錄來源

`LaborSignController::submit` 只以本次請求的 `$request->ip()` 與 `$request->userAgent()` 傳給 `LaborReports::sign`。沒有從表單的 ip／user_agent 欄位讀值，也不自行讀取 X-Forwarded-For、Forwarded、X-Real-IP。

程式核對：`bootstrap/app.php` 未呼叫 trustProxies；app／config 沒有自行設定的 TrustProxies 或 trustedproxy 設定。Laravel 既有 TrustProxies middleware 在沒有可信代理時，Request::ip() 使用 REMOTE_ADDR；不擴大可信代理。以直接對外 nginx 為正式站架構是業主提供的事實，本次沒有登入或修改正式 nginx。測試同時傳入偽造的轉發標頭及表單 IP，仍保存伺服器 REMOTE_ADDR。

User-Agent 原樣保存瀏覽器／作業系統描述，不推測裝置型號、不記手機序號。IP 必須是有效 IPv4／IPv6，缺少或無效時存 NULL；未提供 User-Agent 時存 NULL，不猜值。這些資料用於核對請求，不是手機硬體識別。

## 儲存、原子性與重簽

新表 **ppb_labor_signature_events**：

- `labor_report_id`：原勞報簽署列，FK restrict 保留關聯。
- `report_revision`：該次簽完的版本；同勞報＋版本唯一。
- `signed_at`：與該次簽署列更新使用同一個時間值（UTC保存）。
- `ip_address`、`user_agent`：該次請求資料，不放進公開 PDF。
- `signature_path`／`signature_sha256`：當次私人 PNG 及雜湊。
- `signed_path`／`signed_sha256`：當次私人已簽 PDF 及雜湊。
- `template_sha256`：當次所簽待簽文件的雜湊。

事件 insert 與原 `ppb_labor_reports` 更新，位於同一個原有交易和 report row lock 內。只有成功簽名才寫事件；驗證失敗、重播已使用連結或寫入失敗不增加事件。事件寫入若失敗，一併回復簽名列，未記錄的輸出清掉，原連結可重試；不回報沒有事件的簽名成功。

重發仍走原發送確認與重簽規則；不更新／刪除任何舊事件。重簽新增一筆事件，原勞報列仍改指新簽名，新舊事件各自保有當時檔案路徑與雜湊。原私人檔案仍保留。清理不確定寫入結果時，同時檢查 report 與事件表的檔案參照，不刪已被歷史事件記錄的檔案。沒有新增事件修改／刪除入口。

## 後台查看與舊資料

勞報管理原本「簽名狀態」格下方新增 **簽名紀錄**，不增加表格欄位，不改原預覽／下載／發送按鈕文字或流程。已簽或保有先前已簽檔（等待重簽）的列可以開啟。視窗列出最新到最舊的成功簽名時間（台北）、IP、完整 User-Agent；可展開版本及 PNG／PDF SHA-256，10筆一頁。

讀取路由：`GET /admin/labor-reports/{report}/signatures`，沿用 **LaborAccess owner** middleware。非 owner、停用帳號與未登入均不能讀。回應只給顯示必要資料與雜湊，不給私人檔案路徑、token或簽名圖。既有 PpbLaborPrivate 套用 private/no-store、noindex、no-referrer 等標頭。User-Agent 以 DOM textContent 顯示，不能執行 HTML。

Migration **不回填**。舊已簽資料沒有事件時，顯示「沒有簽名事件紀錄；既有簽名當時的 IP 與裝置未記錄，未補造。」若原資料仍有 signed_at，另顯示該已保存的簽名時間，清楚標為「來自原簽署紀錄」；不由檔案時間猜測其他資訊。舊紀錄日後重簽時，僅新增那次新的真實請求事件。

## Migration 與上線相依

新 migration：**2026_12_27_000039_create_ppb_labor_signature_events.php**，create-only，無舊列回填、不用000038。

**程式上線前須依既有備份／migration閘門先套用000039**。尚未建表時，簽名送出回503說明，保持未簽狀態、不消耗連結；不能為了維持可用而靜默省略稽核。後台仍可查看既有清單，紀錄視窗提示「資料表尚未建立，請依 migration 閘門處理」。本次未執行正式 migration；release.json migrate=false、workflow、自動發布與 nginx 均未改。

`down()` 在表內有事件時拒絕直接刪除，要求保留私人備份並審查回復方式，避免無聲刪掉歷史；空表才 drop。沒有清理／刪除正式簽署資料或檔案。

## 驗證

- 新增5項事件測試：成功／IP與UA來源、防偽造轉發標頭／表單、IPv4／IPv6、檔案雜湊對應、一次性連結重播、真實發送程式的 Http::fake 重發與重簽保存歷史、事件寫入失敗回復並可重試、缺migration不假成功、舊資料不回填、owner／停用／未登入權限、分頁與資料隔離、私有回應標頭、不輸出路徑或token。
- 勞報、報酬單、合併卡片、簽署／重簽、日期與既有畫面回歸：**108 tests / 4,259 assertions 通過（62.03s）**。
- 最後補上舊簽名的既有時間顯示後，事件測試再跑 **5 tests / 100 assertions 通過**（前述測試的子集）。
- Chromium **1440×1000、1280×900、390×844**：查看本次與先前紀錄、hash展開、分頁、關閉、舊資料無事件、未建表／錯誤提示、惡意 User-Agent 安全顯示、整頁不溢出與視窗底部可關閉。所有HTTP本機攔截，只有GET，沒有真實LINE或正式請求。

畫面採隔離測試資料方式的真實分析師顯示名稱「元」（另一位「子乃花」用於資料隔離測試），不是正式簽名或真實連線紀錄。IP使用文件保留網段198.51.100.0/24、2001:db8::/32，User-Agent是合成瀏覽器描述；沒有取得正式IP或私人簽名資料。

![表格入口](evidence/labor-signature-events/page-1280.png)
![桌機紀錄](evidence/labor-signature-events/history-1440.png)
![手機紀錄](evidence/labor-signature-events/history-390.png)

可重跑：測試環境設定 LABOR_SIGNATURE_EVIDENCE_DIR 指向可寫目錄，執行 `LaborSignatureEventsTest` 產出實際Blade及已去掉私人路徑的測試JSON，再執行 `python3 tests/Support/labor-signature-events-browser.py page.html history.json screenshot-dir`。

不合併、不部署；不改簽名PNG／PDF產生方式、重簽／有效期、預覽／下載、LINE發送內容或正式設定；不動PR #317。
