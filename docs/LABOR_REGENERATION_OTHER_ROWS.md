# 未簽文件重新產生與其他費用同列操作

基準 main `9126cb8`（PR #317 合併後），獨立分支 `codex/v2-labor-regenerate-and-other-rows`。未修改簽名IP／裝置的獨立PR #318。

## 明確重新產生

管理員在勞報管理按單筆「產生上月勞務報酬單」或「全部產生上月報酬單」，controller呼叫 `SalaryDocuments::generate(..., refreshUnsigned:true)`。

- **signed_at為空**：從SalaryRewardData重新取得最新同月薪資／其他費用，重建同筆報酬單snapshot與PDF，再用同份快照的laborTotal更新同筆待簽勞報。報酬單曾經sent不再阻止明確重新產生。ID與建立時間保留、revision增加，不新增第二筆。
- **signed_at有值**：已有的報酬單與已簽勞報整組保留，先判斷而不重算／render薪資，不覆寫已簽檔或簽名圖。送出仍用既有提示說明沒有更新。
- 重新產生會重設報酬單成not_sent，清除舊token／sent_at／expires_at；原未簽勞報產生邏輯也撤銷簽名憑證。既有報酬單、勞報查看、簽名連結及已交換的舊grant不能繼續讀新檔。沒有自動發LINE；簽名連結若失效，仍用原提示請管理員手動重發。
- 發送中claim不覆寫，回409。render前檢查，交易內依既有analyst→salary→report鎖順序再查；若render期間發生發送／版本變更，回409，不蓋掉另一個操作。若期間已簽，保留該已簽對應文件。
- `create()`／非明確操作的generate維持原先的自動補缺件保護，不把重發或批次發送改成自動重新計算。缺勞報時發送流程原有補件改用laborTotal，避免把不記勞報金額算進去。

先前簽過、重新發送後signed_at已清空的列屬未簽，可以更新待簽底稿；前次已簽PDF／PNG與雜湊仍保留。後續業主已改為依signed_at查看：目前未簽時，一般預覽／下載與LINE查看都顯示新待簽底稿，不再因保有舊signed_path而開前次已簽檔。舊kind參數不覆蓋這項選擇；先前已簽檔仍完整保留。

## 金額

原薪資仍全數計入。報酬單grandTotal包含所有其他細項；「五、總合計」中未勾選者名稱加 `（不記勞報）`。laborTotal只納入勾選細項；拆頁、扣繳、日期、簽名規則不改。

重現業主提供資料的本機案例：元、2026-11、原薪資0，先保存已發送但沒有other_fees的舊快照；之後新增TSAN 5,000（不計入）、1234 3,333（計入）。明確重新產生後報酬單為8,333，勞報支領為3,333，且PDF文字逐字驗證數字及 `TSAN（不記勞報）`。

## 其他費用視窗

表頭「項目名稱／金額／計入勞報／操作」只顯示一次。已存列及最下方新增列，都使用相同grid：名稱、金額、checkbox、儲存修改／刪除或新增項目在同一行。桌機保留12px欄間距與8px按鈕間距；窄螢幕在視窗內容區內捲動，標題／關閉與合計不動，不讓整頁水平溢出。

輸入透過aria-label保留無障礙欄名，不重複畫可見label。POST新增成功後明細仍在、清空新增名稱與金額、checkbox恢復預設勾選，啟用欄位後把焦點放回新增名稱；關閉視窗後不強制搶回焦點。修改／刪除／權限／資料表內容與是否計入勞報的規則未改。JS資產版本更新為v2。

## 驗證

- 薪資、勞報、報酬單、卡片、簽署、日期／拆頁與呈現回歸：**121 tests / 4,413 assertions 全過（45.44s）**。
- 覆蓋單筆／批次重建sent+unsigned舊快照、8,333／3,333實際PDF、同筆與建立時間保留、舊token／grant撤銷、已簽完整保留、待重簽保留前次檔案、發送中不變與render期間版本重查、缺勞報自動補件排除不記勞報。
- Chromium1440×1000／1280×900／390×844實跑：單一表頭、桌機每列五個控制項同線且完整可見、連續新增兩筆後的清空／預設勾選與游標、保留明細、修改／刪除、列／頁尾合計、背景summary不重複加總。HTTP全部本機攔截，不連正式服務。
- 畫面使用現有隔離測試方式的元／子乃花真實顯示名稱及業主提供的兩筆金額，沒有讀改正式資料；不是正式薪資或私人身分資料。LINE僅Http::fake，無真實發送。

![同列操作](evidence/labor-regenerate-other-rows/other-dialog-1440.png)
![報酬單8333](evidence/labor-regenerate-other-rows/salary-summary.png)
![勞報3333](evidence/labor-regenerate-other-rows/labor-3333.png)

重跑：設定SALARY_OTHER_EVIDENCE_DIR為可寫目錄後跑SalaryOtherFeesTest，產出實際Blade、費用JSON及合成PDF；執行 `python3 tests/Support/salary-other-fees-browser.py regenerated-salary.html screenshot-dir regeneration-fees.json`。

無新migration，release.json migrate=false與現有migration均不改。未改自動發布、workflow、nginx、正式資料或LINE設定。只開PR，不合併、不部署。
