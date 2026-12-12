# 戰績表共用舊頁（2026-12-12）

來源是業主提供、CRLF→LF 後603行的公開 `eveonline_AdminSchedule_analystperformance.html`。業主約15:20台北重新GET確認；本環境先前GET403，未登入或讀舊DB。本PR只用附件來源，不再探測舊站。無token／LINE ID；附錄真實名單不納入repo，測試只用合成資料。原603行存 tests/Fixtures/ranking/legacy-performance.html。

## 頁面

公開 `/analysts/performance` 仍為無側欄的 `ppb.public.ranking`。依業主後續查證 Admin/View/Index/index.tpl:965,979，登入＋schedules.view 的 `/admin/performance` 改用原後台外框保留側欄，內容 iframe 指向此同一公開頁，等同舊 ManagesContentIfram 內容頁。CSS逐字相同，banner在container外、alt=Banner、原圖仍為 #183 已核實檔案；表頭、膠囊月份、三色、勝敗上色、字型／手機CSS全部照原文。保留 #191 favicon partial。JS移到唯一 public/assets/ppb/analyst-performance.js。

只有必要整合差異：兩個XHR網址透過body data屬性指向V2 GET JSON，script改共用外部檔；分析師名稱額外以textContent跳脫，維持純文字與V2既有安全性，不恢復舊碼直接拼接名稱的HTML注入。原未使用的 analystStatsUrl 變數保留來源文字但沒有連結或請求。沒有新增姓名連結。

保留舊JS的預設month_rate desc／▼、同欄切換、別欄desc開始、換月後套用目前排序、null永遠最後及同分穩定。**刻意保留舊怪點**：L434-438 的 `(win || -1)`，近10場與BONUS之0勝被當缺值置底；只影響勝敗欄排序，不改數字。月份空資料與載入失敗字串，以及錯誤列的既有colspan=6均保留，不自行修舊頁細節。

## JSON與數字來源

| 端點 | 來源 |
|---|---|
| GET /analysts/performance/months | 現有 AnalystResults 的近6個月有稿月份，新到舊最多6；標籤YYYY/M月（附錄A），兩頁共用此可用月份 |
| GET /analysts/performance/data?month=YYYY-MM | 原 AnalystResults::page，數字／篩選／近10不限月份不變；JSON回復名單順序，前端再排序 |
| GET /admin/performance/data?month=YYYY-MM | 逐筆呼叫原 LegacyAdminController::summary（kind=schedule），同快取／LegacyReader／loadLocal／EvaluationPerformance，僅取performance轉JSON，不重算 |
| GET /admin/performance/summary/{type}/{id} | 完全保留，分析師列表等仍引用，未刪除或改公式 |

RankingJson只映射 month/recent10/bonus 的 rate/wins/losses 至要求的11欄（含字串id與name），保留0與null，不把未滿10場改成0，不新增計算。公開資料沒有月份／稿件數補灌；切換前數字和舊站差異不在本批修正。

依業主補充：沿用 EvaluationSubjects::all 的舊sort_id、同sort再id；V2獨有的user_type 0/1保留、沿用100000+id放最後。public page原本為SSR預先依勝率排好的view資料保持相容，**JSON**依上述名單順序回傳（不是預先勝率排序）。後台直接用既有all()順序。沒有新sort_id欄位或新排序值。姓名維持既有label，不猜舊登入後姓名連結。

## 驗證與未做

- 原CSS位元組、603行來源、JS移植允許差異、標題／表頭／banner／共用頁與favicon。
- Node實跑實際共用JS：XHR／月份active／換月重排、44/45/54/55邊界、紅綠勝敗、null字串、六欄升降冪、null置底、0勝怪點、同分順序、純文字名稱、安全跳脫及空／錯誤狀態。
- HTTP公開免登入與JSON null／id／順序／唯讀；後台未登入轉登入、無原權限403；既有summary數字和新JSON一致，其他報表仍有原回歸。
- 沒有舊碼證據而未改：舊系統新增分析師sort_id預設值、登入後姓名連結及目標頁、其他報表、資料月份補齊、舊排序怪點、舊錯誤列colspan。favicon只保留已上線partial，不重做。

不改migration／release.json（migrate=false）、config/.env/IAM/workflow/ops、WP、LINE／LIFF、Cron或舊站。測試合成資料及既有記憶體／tmpfs隔離環境。保留Draft，不自行合併或部署。

## 側欄後續修正

業主確認 index.tpl:965,979 的兩個入口 target=ManagesContentIfram，非整站離開後台。本批只改後台外框與導覽接線：作業管理／報表兩個入口均 `/admin/performance`、active；不是_blank。wrapper使用既有legacy-admin.layout，iframe src僅公開 `/analysts/performance`，不複製表格、CSS或JS。公開頁與/help連結均不動。

因此兩個可見表格是同一份公開頁與同一GET JSON，不可能走不同計算。原 `/admin/performance/data` 及 `/admin/performance/summary/{type}/{id}` 的EvaluationPerformance數字來源保留不改；前者不再作為wrapper內表格的資料端點。沒有修改AnalystResults、EvaluationSubjects、RankingJson、任一排序或計算公式；0勝怪點亦原封保留。

測試鎖定後台有側欄、兩入口同窗active、iframe精確src、訪客不能進後台／無權限403；登入iframe與免登入公開頁HTML逐位元組相同、JSON逐欄相同，公開無側欄。既有Node排序與summary回歸均保留。此修正不重新讀取舊站、不部署。

## 單一內容捲動修正

依業主提供Index/index.tpl的main-content／iframe-shell CSS：外層不捲、只有iframe捲動，內容區無額外標題。本次只在performance view加入頁面限定style，移除h1及140px／600px手算高度。V2頂欄基礎76px／手機68px，但最終compact覆寫 ppb-admin-csda-source.css:1104-1110 將桌面、手機與flow spacer均改為54px；主區採100dvh/flex/min-height:0，沿用實際頂欄與spacer佔位，不再另寫一組頂欄高度。側欄寬／收合／手機行為沿用共享CSS，不修改側欄。

內容padding16px（業主來源值），shell沿用原已移植admin-card的白底／圓角／邊框／陰影，overflow:hidden；iframe width/height100%、border0、display:block。公開頁、排序／表格／數字、路由與權限均不變。

驗證：內容區 `//main//h1` 為0；共享topbar自己的既有h1保持不變。另提供 `node tests/Support/ranking-frame-viewport-test.cjs`（需Playwright與Chromium，可用PPB_TEST_CHROMIUM指定本機執行檔），以真實共享CSS與本view的shell/style、合成3000px長內容測量，不連網站或DB且攔截所有網路請求。已在1440×900、1280×720收合、900×700、768×600、390×540、390×320六種模式通過：root scrollHeight/Width不超過clientHeight/Width，shell top=實際topbar bottom+16，bottom=viewport-16，僅child內容可捲；白底／圓角／邊框／陰影存在。此瀏覽器檢查獨立於一般PHPUnit，無新增套件或workflow變更。
