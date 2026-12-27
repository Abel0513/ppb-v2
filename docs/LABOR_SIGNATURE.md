> 最新業主第一版規則見 [LABOR_MONTHLY_FIRST_EDITION.md](LABOR_MONTHLY_FIRST_EDITION.md)：勞報與報酬單一起產生、每人每報酬月一筆、多頁簽一次。以下較早版本之空白日期／金額、終身一筆、單頁限制不再適用。

# 勞報手機簽名：第一階段

## 範圍與權限

- 從 main dba06ef 開發；獨立新頁 `/admin/labor-reports`，側欄「薪資評級 → 勞報管理」。沒有修改 `/admin/rating/salary` 或薪資頁版面。
- 新功能的權限集中於 `LaborAccess::allowed()`：啟用中的帳號、實際具 `owner` 角色。導航及所有後台操作共用該判斷，沒有用管理權限代替 owner。
- 選擇分析師只用來關聯簽名紀錄及查詢目前 LINE 綁定，不填進 PDF。同一分析師只保留一筆簽署紀錄；已簽名後再次產生也沿用同筆，保留簽名、PDF／PNG、建立時間及token狀態。
- 簽名子功能包含空白範本、LINE 簽名連結、手寫簽名、狀態及私人下載。後續新增的勞務報酬單另見 [LABOR_REWARD_PDF.md](LABOR_REWARD_PDF.md)；沒有身分證影本、簽名表其他欄位填寫、排程、WP 或 GPT。

## 範本與 PDF

- 原始附件原封不動放在非公開 `resources/ppb/private/labor-reward-template.pdf`。
- SHA-256：`ebdf2c96ca18a0b8e2a343ede8fb3f8f4a5854a10db63cb1d0d7e188e908a7bd`。
- 此附件原本就含 2025 年、金額 0、部分預印勾選；本輪不填也不擦除它們。「空白勞報」是附件逐位元組複本。
- 新依賴 FPDI 2.6.12、FPDF 1.8.2；沒有更新其他鎖定套件版本。PHP 8.4 CLI 已實測，可用 PHP/zlib 產生透明 PNG，不需要 GD、中文字型安裝或外部 PDF 執行器。
- 直接匯入原 PDF 頁面及字型，不重新排版。只在第 1 頁左上原點 `(132mm,181mm)`、寬 `42mm`、高 `14mm` 疊圖，位於「所得人：」與「（親簽）」之間。`LaborPdf` 集中保存位置常數。
- PHPUnit 用 pdftotext 比對全部文字完全相同；以 1200px raster 比對，簽名矩形外每個像素相同、簽名區有新增筆跡。Poppler 只用於開發／測試，正式產生 PDF 不依賴它；isolation CI 增加安裝 poppler-utils 的測試依賴步驟，不跳過 PDF 比對。

## 私人儲存、token 與手機頁

- 專用 `labor_private` local disk：`storage/app/private/labor`，private visibility，`serve=false`。範本、透明簽名 PNG、已簽 PDF 都在這裡；沒有 public URL／public storage symlink。
- token 為 random_bytes(32) 的 64 位 hex，資料表只存 SHA-256。LINE 發送文字不存進資料表。
- 實際連結為自有 HTTPS 網域 `/labor-sign#<token>`。選用 fragment 而非 URL path，讓 HTTP request/access log/Referer 不帶 token。前端立即移除 fragment，再用有 CSRF 保護的 POST `/labor-sign/open` 換取 session 內的 report ID／token hash；不需要後台登入。
- 有效期 7 天。每次開啟、讀範本、送簽都核對資料表的 hash、發送確認、有效期、尚未簽名。開啟時輪換 session ID，勞報回應使用 Secure session cookie 設定。
- 簽名頁不顯示分析師姓名或其他填寫欄位。握有連結的人可以簽名；本輪沒有額外 LINE 登入或身分證驗證，轉傳連結仍代表轉交這項權限。
- POST `/labor-sign/submit` 只收限量、限座標的筆跡；不接受任意圖片或檔案。伺服器產生固定 900×300 透明 PNG，疊圖並保存 SHA-256。
- transaction + row lock 保護一次性提交；簽完不提供修改路由，原 token 與其他 session 的舊 grant 都不能再簽。失敗時不標成已簽名；可確認未提交的暫存檔會清掉。若 commit 結果不明，保留私有檔案供核對，避免誤刪已完成 PDF。
- 無快取、noindex/nofollow/noarchive、no-referrer、nosniff；新 token／筆跡不 flash。只有 owner 的下載路由能取得已簽名 PDF；分析師 session 僅能在未簽前讀空白範本。

## LINE 與狀態

- 沿用 `LineMessaging` 的 enabled、webhook_enabled、messaging_send_enabled、policy ready、test／production channel pin；未改既有開關預設或正式設定。
- 新 `pushPrivateLink` 走同一發送閘門，發送錯誤只記 action/status，不記可能回顯連結的 response body。
- test 模式只使用該 realm 的獨立測試綁定＋可還原的加密 contact；再次以 LineBindings.resolve 核對。取不到時拒絕，不回退至正式 analyst.line_id。
- production 模式只讀現有正式綁定，不修改綁定。
- 狀態：未發送 → 已發送未簽 → 已簽名。發送失敗維持未發送，不保留有效 token。發送期間用短期 claim 防重；未確認的 claim 兩分鐘後可人工重試，沒有自動重送。
- owner 重新發送只更新被點擊的同一筆 id，不 insert，也不查找／改動另一筆同分析師申請。輪換 token、有確認提示，舊連結／舊 session 失效；同 revision 重複按發送、進行中的 claim 仍拒絕。確認發送成功後將 signed_at 清為 NULL，狀態回到「已發送未簽」；已簽 PDF／PNG 的 path/hash/檔案保留，後台依 signed_path 顯示原已簽文件預覽及下載。發送失敗或開關關閉不開放重簽，保留原 signed_at。再次簽名更新同一列至新 PDF，舊私人檔案不刪除。

## Schema 與回復

- 新 create-only migration `2026_12_25_000033_create_ppb_labor_reports.php`，只新增 V2 的 `ppb_labor_reports`，不改／回填既有表或舊資料。
- `resources/ppb/release.json` 維持 migrate=false；沒有執行正式 migration。部署前需要另外走既有 migration 閘門，未建立表時 owner 頁顯示尚未就緒。
- down() 僅允許空表；有紀錄會拒絕。回復程式可 revert PR；已有簽名／私人檔案時應保留並先備份，不自動刪除。
- 簽名及 PDF 沒有自動清除工作；本輪沒有新增 cron 或調整備份／部署設定。

## 已執行的驗證

- `LaborSignatureTest`：owner、非 owner／停用／未登入、原檔 hash、產生空白、test LINE 綁定與各發送閘門、資料表僅 hash、偽造／過期／未授權 token、CSRF、空白／超量筆跡、匿名簽名、同連結與舊 session 重送、已簽下載、失敗清理、token 輪換、claim 重試、空表 rollback／非空拒絕及 PDF 像素／文字比對。
- `tests/Support/labor-sign-ui-test.cjs`：實際 JS 在 Node 執行，測觸控座標、清除、空白阻擋、送出、重複提交、無效 token 與失敗可重試；由 PHPUnit 呼叫。
- `tests/Support/labor-sign-mobile.py`：實際 Chromium，390×844 及 1280×900，真實 touch events、清除、空白阻擋、送出、成功後停用、無橫向溢出、fragment 移除。使用實際 Blade HTML／JS，所有瀏覽器請求均在測試內攔截，沒有連正式系統。可用既有 Playwright/Chromium，傳入渲染 HTML 路徑重跑。
- 相關 LINE／owner/sidebar suites 一起回歸；全套最終結果及 CI 連結記在 PR。
- 沒有發給任何正式分析師；沒有實際測試 OA 憑證，因此 LINE API 為 Http::fake。也沒有宣稱已在實體手機或正式環境完成驗收。


## 2026-12-25 後續調整與待核對項目

- 側欄「勞報簽名」移到「薪資評級」最後；麵包屑同分組。LaborAccess 仍是唯一 owner 判斷。owner 沒有 evaluations.view 時只顯示勞報連結，其他薪資連結仍受原權限控制。
- 移除 owner 頁上方「第一階段只測試簽名…」整段，不替換其他測試說明。表單用既有後台 toolbar 的 15px 間距；操作列用 12px 間距且可換行。
- 空白／已簽勞報可在 dialog 內預覽；下載動作不變。新增 owner-only preview 路由，與下載共用 hash 核對及私有檔案來源。簽名頁沿用原 session 授權讀取文件，也改用同一預覽視窗。
- PDF 預覽回應僅允許 SAMEORIGIN／frame-ancestors self；其他勞報回應保持 DENY／frame-ancestors none。no-store、noindex、no-referrer 等標頭保留。
- 上月「勞務報酬單」產製與受控 LINE 卡片已依後續提供的 controller／兩份 PDF 在同一 PR 加入，與簽名表分開；完整依據、migration、資料限制與6頁影像核對記在 [LABOR_REWARD_PDF.md](LABOR_REWARD_PDF.md)。沒有對正式分析師發送。

## 勞報管理頁調整（main 600db772 後續）

後台與側欄名稱改為「勞報管理」，簽署區塊為「勞報簽署紀錄」；路由與 LaborAccess 權限不變。控制項直接共用帳號列表的 `.admin-user-edit-button`（34px、12px 字、0/13px padding），沒有新增配色或重設其他頁樣式；原15px／12px間距保留。單一文件使用「預覽／下載」，同列有空白及已簽文件則使用「預覽空白／下載空白／預覽簽名／下載簽名」。

已簽列的 LINE 按鈕會提示保留已簽文件並沿用本筆紀錄重新簽署，不另建列。未發送、已發送未簽、已簽都能發送；仍受既有發送閘門與收件人核對，沒有增加公開檔案或實際測試發送。


## 重發沿用同筆紀錄（main 8bffa80 後續）

重發不再建立新輪次資料列；既有正式站重複列不合併、不刪除、不回填，本 PR 不含資料清理。若日後要整理既有重複列，需另外核對檔案／簽名與連結歸屬並取得業主決定。手動「產生簽名用空白勞報」後續改為任何既有狀態皆沿用同一列，見下節。

勞報管理的所有按鈕改回既有 action 藍底白字，只在本頁覆寫為34px高、12px字及13px左右 padding，分析師下拉維持 admin-user-edit-button，原間距不變。


## 單一簽署紀錄與台北建立月份（main 320e6da 後續）

- LaborReports::create 沿用分析師父列鎖，查該分析師全部狀態；已有已簽署列就回傳原id，不修改；尚未簽署列再次產生時依最新勞報資料更新同筆 PDF 並加版本、作廢舊連結，詳見 LABOR_SIGNATURE_DEFAULT_IMPORT.md。已簽結果與保留的PDF／簽名圖不覆蓋。跨月再產生也不移動原列的建立月份。既有範本核對、active分析師限制及同筆重發規則不變。
- 若真的遇到歷史多列，409要求核對，不挑一列覆寫、不合併或刪除。本次未清理正式資料，業主已刪除的元id2不再操作。沒有新增migration。
- 簽署月份GET參數signature_month（YYYY-MM），created_at以UTC儲存、轉Asia/Taipei計算月份。查詢使用台北月初轉UTC的含起點／不含下月起點範圍，不以UTC月份直接切分。
- 預設選目前台北月份；本月沒有紀錄則選最近有紀錄月份（按建立日期，不按id），完全無紀錄則仍選本月。明確選取的空月份維持空白，不偷偷改成其他月份。月份選項包含有資料月份、本月及明確選取月份。
- 報酬單salary_month仍獨立預設上月，簽署不再沿用薪資月份。兩個表格pager保留另一區月份與頁碼；各自月份表單切換只重置自己頁碼。按鈕與status dialog不改。
- tests/Feature/LaborSignatureMonthTest.php涵蓋本月、回退、空表、UTC→台北月底／跨年邊界及分頁狀態；LaborSignatureTest實際簽名後再產生，驗證整列、PDF及PNG逐位元組相同。
- docs/screenshots/signature-month-*為隔離驗收：真實分析師名稱使用業主提供資料，但筆跡是合成的功能測試筆跡、不是本人親簽。隔離SQLite與私人檔案不屬於正式資料；JSON不含token或LINE ID。沒有實際發送LINE，沒有刪正式紀錄。
