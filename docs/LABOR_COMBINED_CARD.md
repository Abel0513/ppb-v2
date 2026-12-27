# 報酬單與勞報三按鈕合併卡片

## 一則訊息、三個入口

報酬單單筆／批次發送與簽署紀錄原有發送按鈕，共用 `LaborCardDelivery`。一次操作只呼叫一次 `pushPrivateFlex`，messages 內只有一則 Flex，不再呼叫 `pushPrivateLink` 發舊純文字，也不在產生或查看時追加第二則訊息。卡片公告、評鑑分數、期限等正文與 altText 不變，只有 footer 依序為：

| 順序 | 按鈕 | 目標與授權 |
|---|---|---|
| 1 | 查看報酬單 | `/labor-salary#<salary-token>`，沿用既有 POST 交換及 PDF |
| 2 | 查看勞報單 | `/labor-report#<readonly-token>`，獨立唯讀 POST 交換，直接開受控 PDF |
| 3 | 簽名 | `/labor-sign#<sign-token>`，原簽名頁與 POST 交換 |

三個入口都把 token 放 fragment，先在瀏覽器移除，再帶 CSRF 用 POST 交換；不放 URL 路徑或 query。文件頁成功時不顯示中間預覽畫面，直接到授權 PDF，錯誤才顯示錯誤區。readonly 與 sign token 不可互換，唯讀交換不建立簽名 session、不修改簽署列，也不消耗簽名。

已產出的程式 JSON 範例見 [card.json](evidence/labor-combined-card/card.json)。名稱用元，其餘分數與 token 為合成範例；`example.invalid` 與 `SYNTHETIC_*` 不是正式連結，不可用於真實發送。

## 授權與失效

不需要 migration：報酬及勞報各沿用現有 token_hash／expires_at／sent_at／send_request_id／revision。唯讀 token 使用既有 Laravel Crypt，封裝固定 purpose、報酬單與勞報 id 及當次兩個授權雜湊；不含原始簽名 token。伺服器解開後仍核對兩列的當次雜湊、有效時間、發送已確認，以及 analyst_id／salary_month 一致，不只相信封裝內資訊。沿用既有 APP_KEY，不新增金鑰或環境設定。簽名完成不撤銷唯讀授權；重新產生待簽文件或重發卡片，對應雜湊變更，舊唯讀 token／session 都不可用。

新唯讀 session 為 ppb_labor_view_grant，和報酬單 session、簽名 session 分開。從未簽署、尚無已簽檔時顯示 blank_path；有保留的 signed_path 就顯示該已簽版本並核對 hash，包含重發成功、signed_at 已清空的等待重簽期間。重新簽完後顯示更新的 signed_path；檔案損壞時 fail closed，不退回未簽版本。所有新路由套用自有 HTTPS、私有 no-store、noindex、no-referrer，PDF 僅允許 same-origin frame，錯誤也保留私有標頭。私人檔案沒有移到公開目錄。

## 重發、已簽與缺文件

發送先依分析師→報酬單→勞報順序鎖定，檢查來源按鈕的 revision 與發送中狀態，兩列共用一個 claim 並增加 revision，先使舊授權失效；HTTP 在 DB transaction 外。回應確認後，另一個交易同時確認兩列 claim 仍屬本次，才發布兩個 token 的 hash／有效期。若失敗、逾時或 claim 被替換，不發布一半可用的授權，不自動重送，不記錄 token、收件者、本文或 HTTP header。

**依業主 2026-12-27 20:11 的審查修正，恢復 main 的重簽規則。** 只有 LINE 確認送出成功、且兩列 claim 都仍屬本次發送時，才在同一個確認交易發布新授權並清除 signed_at；發送失敗、逾時、開關關閉或任一 claim 被替換，signed_at 不變，也不留下半套可用授權。

重發成功後先保留原 signed_path／signature_path、hash 與私人檔案，查看入口及後台預覽／下載仍顯示上一份已簽文件；新簽名連結可以進入原簽名頁，從 blank_path 的乾淨底稿重新簽。再次提交成功後，同筆紀錄的簽名圖／PDF 路徑與 hash 改為新簽名的版本，signed_at 寫入本次簽署時間。所有查看、後台預覽、下載改指向新版；舊檔仍保留在私人儲存供安全核對，但不再是當前版本，不在本次新增清理。姓名、勞報資料、底稿、月份、金額等不修改。

原「LINE 發送簽名連結／重新發送簽名連結」按鈕保留，但其操作也是同一張三按鈕卡片，確認提示恢復「已簽文件會保留，並沿用本筆紀錄重新簽署」，成功訊息仍說明合併卡片。不會自動再發一則純文字。從同一份未重整頁面先按報酬單發送後，簽署列的舊 revision 再送會409，因此不追加發送；重整後刻意再按則是人工重發，三種舊連結一併失效。薪資區仍只允許上月發送；簽署列原有的歷史月份發送權限保留，嚴格取該列的同分析師同月份報酬單，不換到另一個月份。

發送報酬單時若缺同月勞報，在鎖內依該報酬單保存的 snapshot 總合計與現有勞報資料補產生，只補缺列，不重產已有勞報。缺個資仍可產生留白；金額、日期、扣繳與拆單服務沒有修改。只有舊簽署列、尚無唯一同月報酬單時，保留按鈕但回422提示先產生報酬單，不猜金額、不另發純文字。同月重複或檔案無法核對仍 fail closed，不清理正式資料。

## 驗證

記憶體 SQLite、fake 私人儲存、Http::fake，姓名用元／子乃花，其他資料合成。新測試驗證三按鈕／順序／URL、一次一則訊息、匿名唯讀不消耗簽名、唯讀不可簽、簽完查看已簽、已簽重發成功可重簽、等待重簽仍看舊已簽版、再次簽署後改指新版、失敗不清 signed_at、重發三連結與 session 失效、缺勞報補建、批次每人一則、兩列發送與 claim 失敗保護、HTTP 不在交易內、過期／篡改／跨分析師拒絕與權限。Node 實跑兩種文件入口的 fragment 清除、CSRF POST、直接 PDF 導航及失敗顯示。既有卡片正文與三工作日期限測試不變。

本輪重簽修正相關回歸實跑 138 tests / 4428 assertions 通過（39.00s）；恢復 main 的可重簽回歸，並補上不同簽名取代、個資／底稿不變、等待舊版查看，以及失敗／逾時／兩邊 claim 替換的 signed_at 保護斷言。`git diff --check` 通過。

沒有實發 LINE、操作正式資料、執行 migration、合併或部署；未更動日期版面／金額／扣繳／拆單／自動發布／nginx／網域允許清單。
