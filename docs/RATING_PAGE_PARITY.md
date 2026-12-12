# 薪資與評級三頁：舊版呈現與 V2 唯讀接線

> 2026-12-12 後續：SSR 載入狀態、內頁移除 favicon、批次賽程查詢、原始 pick 編號／出缺勤純數字，以及單人頁目標已由 [EVALUATION_LEGACY_SINGLE_PAGE.md](EVALUATION_LEGACY_SINGLE_PAGE.md) 的業主決策更新；下文保留 #195 的歷史說明。

## 頁面與權限

`/admin/rating/index`、`salary`、`change` 保留原側欄與 `evaluations.view`，內容嵌入同路徑 `/page`。內頁同樣需登入與原權限，並非公開頁。外框沿用 #194：不加內容標題、外層不捲動，iframe 填滿頂欄以下剩餘高度。

來源為業主提供的 `Application/Admin/View/AnalystRating/index.tpl`（1626 行）、`salary.tpl`（1024 行）、`rating.tpl`（671 行）；測試夾具只保留這三份呈現模板，未納入舊 controller 第 7、8 份。原始 CRLF SHA256 與 CSS 原文由 `RatingPagePresentationTest` 鎖定，合成資料渲染後比較 body 元素路徑及未修改的搜尋／重置／明細 render 函式。CSS 未重寫。

必要接線差異：PHP 顯示改為 Blade；月份與值由原 `LegacyAdminController::report` 取得；URL 改 V2 route；onclick 主體使用 `legacy:id` / `v2:id` 並安全編碼；新增原快取 summary 的逐列補載（最多四列並行）；補載中「載入中...」、失敗「讀取失敗」；加入現有 favicon partial。更新評級按鈕保留舊樣式但 disabled，函式不執行任何請求，未實作舊 GET 重算。

## 呈現規則與原計算的界線

- 預設上月；當月起往前共八個候選月，額外所選月置首；模板略過真實當月，最多五顆，整頁換月。
- 空金額／分數僅呈現為 `0`，不改原資料的 null；空評級／「無資料」呈現 `-`。D 可顯示但不在異動比較序列，異動只比 S>A>B>C。
- 分數 >0 且 <60 標示低分；負金額標示負數。總計涵蓋全部列，不隨搜尋過濾；index 後六欄為 `-`，rating 無總計。
- 原 report/summary、快取與薪酬公式保留。`EvaluationService` 只新增選用的 `_pay_details` 原始列資訊；未要求此參數的評鑑結果與 source hash 完全不變，測試比對完整結果。

## 四個明細

`GET /admin/rating/details/{short|long|video|absence}?analyst_id=v2:7&month=2026-11`：需原登入／`evaluations.view`、30 次／分鐘節流、`private, no-store`。只載入此主體月份，沿用原 summary/cache 與 service->load/loadLocal，不觸發全名單重算，不寫業務資料（原有 summary 快取機制仍保留）。明細使用相同 selected rows、月評級、薪酬計算器及出缺勤排序；每次驗證明細合計等於同格 summary，資料版本不一致時回「讀取失敗」，不捏造差額。

| 明細 | 規則來源 | V2 |
|---|---|---|
| 短文 | 舊 Controller 466–1006 明細節錄 | 原 salary_short；`shortPickPay`；BONUS 無底薪、勝才加給、編號後加 BONUS；缺月評級按原計算器 A |
| 長文 | 同上 | 原 salary_long；每篇 400 |
| 遲到／曠職 | 同上 | 原 attendance 時序；`attendanceDeductions`；遲到 -50、首曠職 -100、後續 -200 |
| 影音 | 同上 | 原 videoPay 計數；同一排程多個來賓槽同人仍一次；取消不計；week_no 1–5 對第一周至第五周 |

## 待核與未補造的欄位

1. 分析師連結暫依業主指定連到 `ppb.evaluations.show?month=`、`target=_top`；集中在 `RatingPagePresenter::analystUrl`，最終目標待業主確認。
2. 舊稿 game_id 的 G/E 前綴未核，暫用 V2 `_game_code`，集中 `RatingPayDetails::gameNo`。
3. 舊 bridge 只有影音計數、沒有日期／週次時，保留相同筆數與薪資，日期／週次為「—」。若混合快照排除後無法確定哪些原生影音列已計入，同樣不猜列身分，改以未知欄位列表示該計數。原生可確定列仍顯示真實日期；原生未填週次為空字串。
4. legacy 出勤缺 gid、無唯一 V2 匯入對應、或 V2 無 matchup／客主隊時，對戰及無法取得的編號顯示「—」。絕不把 legacy 數字 id 直接視為 V2 id。可取時對戰採 `ppb_games.matchup_text`，否則 away@home。
5. 批次 3a＋J 已依業主核定啟用更新當月評級，使用 POST＋CSRF 與既有 EvaluationWriter；目前評級解析與驗證方式見 docs/BATCH3A_LEGACY_PAGES.md。

## 驗證

`php artisan test`；`RatingPagePresentationTest` 可透過 `PPB_TEST_RATING_HTML_DIR` 輸出合成 HTML，再以 `node tests/Support/rating-pages-browser-test.cjs <dir>` 實跑搜尋、全列總計、modal GET、disabled 按鈕、冷載入與失敗。`node tests/Support/ranking-frame-viewport-test.cjs resources/views/ppb/rating/frame.blade.php` 驗證六種桌機／手機尺寸。

回復只需 revert 本 PR；無 migration、無設定或正式資料異動。
