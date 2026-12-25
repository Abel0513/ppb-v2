# 上月勞務報酬單與受控 LINE 卡片

本輪接續 PR #298。空白「勞務酬報單」簽名表與本頁的「勞務報酬單」是兩種文件；簽名功能保留，沒有把空白表當作報酬單。

## 舊碼依據與 V2 對應

依業主提供的 1923 行 `LaborRewardPdfController.class.php`，不呼叫舊系統的產製或發送網址，也不提交完整舊 controller、舊 LINE ID 或原始財務 PDF。

| 舊檔行號 | 已核對行為 | V2 實作 |
| --- | --- | --- |
| 730–826 | 單人／批次固定前一月份，批次 user_type 0/1、sort_id/id ASC；產生不發送 | SalaryRewardData::previousMonth、SalaryDocumentController::create/createAll |
| 828–928 | mPDF、A4、依最大欄數橫向、邊界10/10/10/12、title/author/fullwidth、檔名 | SalaryRewardPdf、SalaryDocuments::create |
| 931–1070、1429–1903 | 五節資料、HTML/CSS、表頭、空列、小計與總合計、金額格式、跳脫 | SalaryRewardTemplate |
| 1074–1230 | 已結算、非長文、非代班；薪資月份評級（缺少用 A）；兩路／三路費率，BONUS 無基本費 | 現有 LegacyMonthSelector、LegacyRatingCalculator、RatingPayDetails；新 PDF 沿用，不修改薪資頁 |
| 1236–1285 | 月內每筆長文400，不檢查內容／是否已上傳 | SalaryRewardData：既有長文列＋尚無列的 active 本人長文指派；只作用於新 PDF |
| 1292–1352 | 月內來賓影音每班400，重複來賓同班只計一次 | 現有 EvaluationService 的本機影音輸入與 RatingPayDetails |
| 1357–1427 | 依時間/id排序，遲到-50，首次曠職-100、後續-200；出勤場次用純數字 | 現有 RatingPayDetails 與 LegacyRatingCalculator::attendanceDeductions |
| 36–131、133–322 | 產生與發送分開；僅發送上月；批次發送可先補產生文件；Flex 卡片、文件按鈕 | SalaryDocumentController::send/sendAll、SalaryRewardCard、LineMessaging::pushPrivateFlex |
| 324–440、476–715 | 分數、月評級、升降文字、月份／14日期限、通知正文（發送時重算） | 沿用 EvaluationService 本機評分／月評級來源；SalaryRewardCard 複製卡片與通知文字；提出期限後依業主決定改為發送後三個工作日 |

費率維持：C兩路20/15、三路25/10；B兩路25/25、三路30/20；A兩路50/50、三路70/30；S兩路60/60、三路70/50。BONUS 只給勝場加給。全部欄位與小計由該月份 V2 本機資料產生；不以附件總數填入正式資料，也不為湊金額灌資料。

原舊碼 `strtotime('-1 month')` 在31日可能落回同月；本輪依「固定上個月」需求先取台北月初再減一月，測試涵蓋跨年與3月31日。時間一律 Asia/Taipei。

## 頁面與權限

- `/admin/labor-reports` 仍只由 LaborAccess 的 active owner 判斷；側欄在薪資評級最後。沒有 evaluations.view 的 owner 只看到勞報連結，其他薪資項目不放寬。
- 單人產生依舊碼931–960只要求既有分析師；批次名單才套用 user_type 0/1。使用已驗證 legacy/native 對應，不拿兩邊主鍵互相推測。
- 原表單的主按鈕改為「產生上月勞務報酬單」，使用新的 salary POST；另保留「產生簽名用空白勞報」按鈕，走原 create 路由。原空白、簽名、下載、LINE 簽名連結沒有拆除。
- 報酬單與簽名紀錄分開列出；單人／批次產生與單人／批次發送是分開的 POST，批次與發送有確認提示，仍有 CSRF／throttle／revision／短期發送 claim。批次各筆獨立處理，不因一筆失敗中止其他分析師；沒有新增排程。
- 後台的新 PDF 與既有空白／已簽 PDF 都有同頁 dialog 預覽，連結縮為「預覽／下載」（同列兩種文件時加「空白／簽名」）。原下載仍可用。成功且已授權的 PDF（含200／206分段載入）可被同站 iframe 載入；其他勞報回應維持禁止嵌入。沒有把任何 PDF 放進 public。
- 新表尚未經既有 migration gate 建立時，新產製按鈕停用並提示資料表未就緒；既有簽名仍能使用。

## 私人資料與卡片連結

- `ppb_salary_documents` 保存薪資月份、分析師關聯、私人路徑/hash、資料快照、檔名、發送狀態與revision。同分析師同月份只保留一列：未發送可更新同列 PDF／snapshot；已發送或發送狀態未確認的保留原列、PDF 及連結。既有私人舊檔不自動清除。
- 文件在 `labor_private` disk 的 `salary/<uuid>.pdf`；沒有分析師名稱的公開路徑，檔案 private。mPDF 字型暫存目錄也位於 private、父目錄0700。
- 卡片樣式、altText「薪資明細通知」、標題、公告與按鈕「開啟文件」照舊。PDF 按鈕改為自有 HTTPS 網域 `/labor-salary#<64 hex token>`，不把檔案路徑或姓名放進 URL。
- 資料表只存 token SHA-256，七天有效；fragment 不會傳給 HTTP access log。前端立即移除 fragment，再以有 CSRF 保護的 POST 換取文件專用 session。每次取 PDF 都驗證 hash、發送確認及期限；換發令舊 token／舊 session 失效。這是唯讀文件授權，不授予後台或簽名權限。
- 握有有效連結即可讀取該份文件；轉傳等同轉交該唯讀權限，未新增 LINE 身分登入綁定。連結可在期限內重複預覽，和簽名表的一次性送簽不同。
- no-store/noindex/no-referrer/nosniff；只有成功PDF允許 SAMEORIGIN/frame-ancestors self，其餘為 DENY/frame-ancestors none。document_token 不 flash。沒有印出回應本文、收件人、PDF資料或 token。
- LINE 繼續使用現有 enabled、webhook_enabled、messaging_send_enabled、policy ready、test/production channel pin，預設值未改。test 模式只讀測試綁定，production 只讀當前正式綁定；不改綁定。發送的外部請求不在 DB transaction 內；不明結果標未確認、無有效連結、不自動重送。

## 依賴、migration 與回復

- 新增 mPDF 8.3.2（PHP8.4相容），保留其他既有套件版本。Sun-ExtA 由 mPDF 套件提供，與附件嵌入字型相同；不使用外部字型／網址。
- mPDF 需要 PHP mbstring、GD；本機以隔離 PHP8.4+GD 驗證。未部署，未宣稱已核對正式站 PHP GD 是否存在；後續部署前須核對 Composer platform requirements，不能靠忽略平台需求部署。
- create-only migration `2026_12_25_000034_create_ppb_salary_documents.php` 只新增 V2 表，不改舊表／既有資料，不回填；不借用 `ppb_labor_reports` 的簽名欄位保存另一類文件。`release.json` 仍 migrate=false，沒有執行正式 migration。
- down() 只允許空表，有紀錄就拒絕，要求先保存私人文件／資料備份。回復程式可 revert 本次 commit；保留已有報酬單／簽名資料，沒有自動刪檔／清理排程。
- `.github`、自動發布、nginx、`.env`、正式 LINE／舊系統均未改動。

## 已執行的核對與限制

- 以兩份附件的真實原稿資料重建（不是使用名為「測試」的假分析師當版面驗收）。較多樣本36筆短文、5筆長文、1筆影音、0筆出勤；小計2190/2000/400/0、總計4590；較少樣本四節皆空、總計0。
- 兩份原 PDF／V2 重建 PDF：4頁／2頁、A4橫向；`pdftotext -layout` 輸出完全相同；6頁全部在1400px光柵化後逐像素相同。mPDF版本與產生時間等metadata不同，不宣稱 PDF 原始位元組相同。
- 可用 `tests/Support/labor-reward-pdf-compare.py original.pdf generated.pdf` 重跑文字與全部頁面光柵比對。原始財務附件、其列資料及重建PDF只在工作區，不放git。
- PHPUnit 使用合成資料驗證程式／權限／公式來源及 Http::fake 的卡片發送；另以真實附件做上述版面驗收。Chromium 390px/1280px 預覽與間距測試攔截所有請求，沒有真實 LINE 發送。
- 本輪未讀正式 V2 資料庫，故不宣稱已核對目前正式站每一筆薪資。正式產製使用 V2 本機匯入／原生資料；切換前歷史資料缺漏會使數字與舊站不同。缺少 legacy_pick_game_code 時沿用已核准 V2 明細的目前顯示碼，不推造舊儲存值；這種資料限制不等於已核對舊編號。人工豁免及V2歸屬規則仍沿用現有薪資資料流程。
- 未使用實體手機或正式 LINE 發送驗收；未呼叫舊產製／發送網址，未寫入正式／舊資料庫。


## LINE 卡片單次點擊直接開啟 PDF

業主提供的舊 controller:187 直接組出 `Public/uploads/salary_pdf/<filename>` 靜態 URL，footer 的 URI 按鈕直接指向該 PDF（:276–280），不是檔案附件；程式內沒有看到此靜態 URL 的 token 或額外驗證。V2 不將私人文件改成公開網址。

既有 `/labor-salary#token` 連結保持相容：入口程式立即移除 fragment、自動以 CSRF POST 換受控 session，驗證成功即 `location.replace('/labor-salary/document')`。因此只有點 LINE 卡片一次，無需再點預覽；瀏覽器直接接收 protected inline PDF。入口不再有預覽按鈕或 dialog，錯誤／過期連結停在錯誤訊息，不會導向文件。後台預覽視窗不變。

新的前端版本參數為 v=3。只有授權流程自動化，token 雜湊、七天期限、換發撤銷舊 grant、私人儲存及 PDF hash 驗證都沒有放寬。沒有修改 route、LINE 設定、migration gate、nginx 或 workflow。


## 隱藏授權過程與提出期限（業主追加）

有效卡片連結背景完成既有授權交換，入口不再顯示標題或「正在確認文件連結…」畫面；只有失敗時才顯示錯誤區。無效／過期／網路失敗可見錯誤，未啟用 JS 也顯示說明；仍使用私人檔案與受控 session，不改成公開 PDF。

卡片「（含當日）前提出」日期以每次發送當下 Asia/Taipei 日期為準，隔日起數三個工作日，只排除週六、週日。未加入國定假日／補班資料。例如週五12/25發送，期限12/30；12/28重發則12/31。與報酬單月份無關，其他正文逐字保留；PDF內容及連結七天有效期不受影響。這是業主指定、刻意不同於舊 controller 的下月14日。


## 同月份單筆與月份列表（main 6959170 後續）

- 單人／批次產生都走 SalaryDocuments::create：依 analyst_id + salary_month 查既有列，已發送／processing／unconfirmed 或仍有連結／claim 的不替換、不改revision/token/expiry。確認尚未發送時只更新同id的PDF/snapshot/filename/revision，保留created_at及建立者。
- build與render在交易外。寫入時先鎖既有分析師列（即使文件尚不存在也有穩定鎖點），再鎖同月份文件並重查狀態；另一請求剛建立的列會被沿用，剛開始／完成發送的列會被保留。全部新增路徑共用此服務，未新增migration或改既有表。
- 已發送文件的原連結及已換取session不因按產生而失效；只有明確發送／重發動作仍按原規則輪換token。渲染失敗不破壞既有文件；無法確認提交時保留私人檔案。未發送更新以新私有路徑寫入並更新同列，先前私人檔案不清除。
- 若發現歷史已有同分析師同月多列，產生會409要求核對，不新增、挑選或刪除任何一列。本次未執行正式資料清理，也不再處理業主已刪除的正式id3。
- 列表GET參數salary_month（YYYY-MM），預設與產生按鈕相同的台北上月。月份選項由既有文件月份＋預設/選取月份組成。報酬單query只選該月份，保留每頁20筆；舊月份仍可預覽/下載、既有禁止發送舊月規則不變。
- 月份切換只改報酬單；簽署紀錄後續新增獨立signature_month，不使用薪資月份篩選。切換保留另一區月份與頁碼、重置自己頁碼，兩個pager各保留另一區的狀態。產生仍固定上月，不會跟著列表選到的舊月份產製。
- 批次發送維持已有文件直接用既有列、缺件才create；沒有改卡片內容、三個工作日期限、提示dialog、按鈕樣式、簽名入口或共用CSS。

驗收圖片及筆數證據在docs/screenshots/salary-month-*。以業主提供11月PDF的真實分析師名稱/月份/內容在隔離SQLite記憶體資料庫測試，id為隔離範例id，不是正式資料id；發送狀態為隔離情境，未送LINE。重複產生三次仍同id、每人同月1列，11月只見11月，選10月無文件時不混入11月，簽署列維持不變。未改正式資料。
