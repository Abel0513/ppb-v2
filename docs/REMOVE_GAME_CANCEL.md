# 移除比賽取消入口

業主決定比賽照舊系統刪除，不再提供「取消賽事」。

- 移除 POST /admin/games/{game}/cancel、ppb.games.cancel、GameController::cancel 與 ScheduleManager::cancel。
- 移除排班列表的取消按鈕、對話框、相關送出 JavaScript，以及詳情頁的取消表單。管理選單關閉互動、刪除連結／表單保留；原引導「使用取消賽事」的文字改為核對刪除限制。
- 舊 PpbBatchVerify 移除取消路由要求與取消操作；本批沒有執行該資料建立驗證指令。
- ScheduleManager::create 拒絕 status=cancelled 的內部輸入，原更新已忽略外部 status。HTTP 新增／編輯即使夾帶取消狀態，也不能取消比賽。
- 可重跑 SnapshotImporter 的**新建**場次只會 scheduled/completed，不採用來源取消旗標。匯出 cancelled=false 的規格與 JSON 欄位保留；歷史 migration 000015～000018 不動。已存在的 cancelled 場次不改寫狀態／原因／時間。

盤點 app/、routes/、後台模板：LINE 私訊／LIFF／正式排程本來沒有寫入比賽 cancelled 的入口，沒有移除「取消上傳」、指派取消或影音的 cancelled 功能；這些不是取消比賽。

不做 migration，不刪 status/cancelled_at/cancel_reason 等欄位，不清理既有資料。讀到歷史 cancelled 的篩選、唯讀顯示、編號保留、編輯／刪除守門及遲到讀取規則維持相容。刪除 route/controller/service、WP 長文刪除流程、Expert／長文發布、旗標、Cron與部署流程均不改。

測試：有管理權限的列表與詳情不再有取消表單／按鈕；取消 URL 404 且資料／事件零變動；HTTP status 注入無法取消、服務 create 拒絕取消；新匯入不會取消、舊歷史仍保留；runtime app source 不含直接取消狀態寫入／cancel 方法呼叫。舊取消專屬的測試改為歷史資料 fixture 相容測試；編號補位與稽核失敗回滾改測原有刪除流程，保留 MySQL 雙 session／交易驗證。

本批未操作正式 DB、WP、LINE或舊站，未執行 migration／部署。上述 fixture 只在既有記憶體／獲准 tmpfs 隔離環境。

## 審查修正：刪除入口與 D20 後端一致

ADM:1722-1792 不因投稿或發布而阻止刪除。列表與詳情均使用 ScheduleManager::deletionBlockReason 的唯讀投影，共用原本 assertGameRemoval（跨場豁免／評分 FK）與歷史 cancelled 守門；GET 不建 scope、不取寫鎖、不呼叫 WP。真正 DELETE 原本的交易、重驗、D20 同月同類型補位與 Expert 文章不刪均不改。

確認文字明示一併刪稿、不可復原及補位。畫面有投稿／已發布時可刪，歷史 cancelled 不顯示；新增畫面＋HTTP DELETE 成功與跨場豁免拒絕的回歸。
