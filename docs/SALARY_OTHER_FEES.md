# 分析師薪資「其他」費用

基準：main `3267443`（PR #316 合併後）。只在 `/admin/rating/salary` 的內容頁新增功能，不改其他評級頁或既有明細算法。

## 保存與權限

新表 `ppb_salary_other_fees` 逐筆保存：`analyst_id`（V2 分析師主鍵）、`salary_month`、`title`、整元 `amount`、`include_in_labor`（預設 true）、`revision`、建立／最後修改管理員與時間。一位分析師每月可有多筆；未填任何項目時合計為 0。傳入 legacy 身分時沿用 EvaluationSubjects 的既有對應取得 native_id，絕不把兩種主鍵視為相同。

薪資頁原有 `evaluations.view` 可讀；新增、修改、刪除另要求既有 `evaluations.manage`。每次寫入依分析師＋月份＋項目 ID 限縮；修改／刪除檢查 revision，避免覆蓋別人的修改。名稱必填、最多150字，金額以整元保存（單筆介面範圍 −999,999,999～999,999,999，不做四捨五入）；不接受小數。支出扣款若使勞報合計為負，仍由原本勞報產生規則拒絕，沒有另改扣繳或拆單。

點薪資表「其他」開啟同月、同位分析師的視窗，可逐筆新增、修改、刪除及切換是否計入勞報。新項目預設勾選。唯讀權限僅查看，伺服器也拒絕所有寫入。視窗中間捲動，標題與關閉／合計維持可見；不改共用 CSS。後續22:32補充改為上方單一表頭，每筆名稱／金額／勾選／操作同列；新增後清空並回到新增名稱欄。

## 金額流向

- 薪資頁每列合計＝原薪資合計＋所有其他費用，頁尾也加總全部項目（包含未勾選項目）。原本五種明細與共享 summary API 不改；前端異步載入原薪資後，再加目前其他費用一次，避免少算或重複加總。
- `SalaryRewardData::build` 將其他細項及是否計入勞報一起寫入文件快照。`SalaryRewardTemplate::render` 在「五、總合計」原四種區塊小計之後、總合計之前，逐筆加上明細。
- 未勾選者標題精確加上 `（不記勞報）`，金額仍算進 `grandTotal` 與報酬單總合計。
- 新增 `SalaryRewardTemplate::laborTotal`：原各區塊總額＋勾選的其他項目；`SalaryDocuments` 以此金額同步產生勞報。原短文、遲到／曠職扣款、長文與影音費一律保留在勞報金額內。
- 舊快照沒有 `other_fees` 時，報酬與勞報總額都與原本相同，不從最新費用表補寫已發出的快照。

## 文件生命週期

儲存／刪除其他費用，只動費用表；不呼叫 PDF 產生、簽名、發送或 LINE。介面明確提示文件不自動更新，須按既有產生操作。

業主2026-12-27 22:32補充已取代PR #317初版的已發送文件保留規則：管理員明確單筆／批次產生時，`signed_at`為空就重新讀取最新薪資及其他費用，更新同筆報酬單與待簽勞報，即使報酬單以前已發送也一樣。已簽對應文件保留；發送中／版本已變更仍擋住避免競爭。更新時使舊的讀取／簽名連結失效，不自動發LINE。非明確操作的自動缺件處理仍保留原保護規則；詳見 [重新產生與同列操作](LABOR_REGENERATION_OTHER_ROWS.md)。拆頁、扣繳、日期與簽名位置未改。

## Migration 與回復

需要新 migration：`2026_12_27_000038_create_ppb_salary_other_fees.php`，只建立 V2 費用表及索引，無舊資料回填。需由業主審查後，依既有備份與 migration 閘門套用；本 PR 沒有跑正式資料庫 migration，`resources/ppb/release.json` 的 `migrate=false` 保持不變，也沒有改 workflow／自動發布／nginx。

未套用前，既有薪資／產生流程仍可讀原金額，其他顯示 0；其他費用接口回 503 說明待建表，不能寫入。`down()` 只刪這張新表，會刪除新增費用資料；回復前須先保留私人備份，已產生文件快照不會被修改。

## 驗證與畫面

畫面使用現有隔離測試資料方式的「元」「子乃花」真實顯示名稱，金額用業主例示數值；沒有連線正式資料庫或取得正式薪資／私人資料。不是宣稱正式站該兩位的實際薪資。

例：元的既有影音費400＋TSNA 5,800（計入）＋行政費30,000（不計入）＝報酬單／薪資合計36,200；勞報金額6,200。把TSNA改成20,000後，勞報20,400沿用原拆單規則變成19,999＋401。

- `SalaryOtherFeesTest`：CRUD、預設計入、月份／主鍵隔離、權限、版本衝突、驗證、每列與頁尾合計、實際報酬單PDF文字、勞報金額與拆頁、修改費用不動文件、未發送重產／非明確操作保留已發送快照／已簽保留（明確重產的新規則見後續文件）、舊快照／未建表相容。
- 薪資／勞報／卡片／簽署相關回歸：117 tests / 4,351 assertions 全過。
- 原後台整合 `LegacyAdminUiTest`：106 tests / 1,802 assertions 全過。初次執行缺少Node掛載的一項環境失敗，補上測試映像的既有Node掛載後全過，未修改產品程式以迴避。
- Chromium 1440×1000、1280×900、390×844：驗證原薪資異步讀取仍加上其他費用，視窗新增／修改／刪除後列合計及頁尾即時更新，預設勾選、未勾選保存、標題對應元，關閉可用，整頁無水平溢出。所有請求本機攔截，沒有真實 HTTP／LINE。

![薪資頁](evidence/salary-other-fees/salary-1440.png)
![其他費用視窗](evidence/salary-other-fees/other-dialog-1440.png)
![手機視窗](evidence/salary-other-fees/other-dialog-390.png)
![報酬單總合計](evidence/salary-other-fees/reward-summary.png)

可重跑：以 `SALARY_OTHER_EVIDENCE_DIR` 指定本機可寫目錄，跑 `SalaryOtherFeesTest` 產生實際Blade與合成報酬單；`python3 tests/Support/salary-other-fees-browser.py salary.html screenshot-dir` 驗證畫面及JS。測試僅在記憶體資料庫與 fake 私人儲存內執行，不產生正式費用、不發送LINE。
