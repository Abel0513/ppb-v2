# 官方賽程直連與 JBOT 建議編號

本批只修改 V2，舊 GS／ThinkPHP 接收入口、舊庫、WP、OA／LIFF、主機 Cron 均未變動。基準 main 6da5554。新功能預設全部關閉；JBOT 憑證預設空字串。沒有新增依賴、沒有設定或使用實際金鑰，沒有在正式環境執行指令／migration。

## 上線順序與 migration

新增 `2026_12_12_000024_create_ppb_schedule_sync_tables.php`，只 create `ppb_schedule_sync_states` 與 `ppb_schedule_sync_runs`，各表／欄位有註解；down() 拋 `PPB_SCHEDULE_SYNC_REQUIRES_REVIEWED_RECOVERY`，不 drop／alter／回填舊表。本 PR 按本次明示要求把 release.json 的 migrate 設 true，待合併驗收後才由既有受控流程執行；本輪沒有部署或合併。

建議順序：部署（既有 migration 閘門）→ 啟用 PPB_OFFICIAL_SCHEDULE_SYNC_ENABLED、mode=preview 觀察 → 核對私有 review JSON → 管理員以 --approve 核准第一次 → 再將 mode 改為 apply。部署後 migrate 還原 false 由業主另案處理。旗標關閉即可停止後續同步／建議；已接受的 verified 狀態仍是下拉的安全來源，不會因關旗標退回未驗證資料。已套用資料不自動逆向還原；需另行審核私有備份，不能直接 rollback migration。

`routes/console.php` 只註冊 Laravel 每十分鐘排程；沒有安裝或更動主機 Cron。排程與服務各有 overlap／atomic lock，服務鎖 300 秒。需既有 Laravel scheduler 與支援 atomic lock 的 cache 才能實際定時執行。

## 設定名稱

- PPB_OFFICIAL_SCHEDULE_SYNC_ENABLED（false）
- PPB_OFFICIAL_SCHEDULE_SYNC_MODE（preview；只有 apply 會自動套用）
- PPB_JBOT_SUGGEST_ENABLED（false）
- PPB_JBOT_TOKEN（空；僅伺服器 header，不放 URL、前端或日誌）
- PPB_JBOT_CACHE_SECONDS（最少 600）
- PPB_JBOT_MIN_INTERVAL_SECONDS（最少 5）
- PPB_JBOT_MATCH_WINDOW_MINUTES（預設 15）

URL 固定且請求端再次比對官方 host/path，不接受任意 URL、不轉址、不重試。球種及別名表位於 config/ppb_schedule.php；TODO(owner)：league 優先、sport 後備的 JBOT 球種表是本次規格提供的暫定值，待擁有者確認。未對照不猜測。

## 官方同步與人工核准

`php artisan ppb:sync-official-schedule` 在總閘關閉時 disabled、零 HTTP。mode preview 只產生計畫；首次、官方數量低於前次 50%、previous_removed 超過 max(5,前次數量25%) 均需 review。`--approve=<digest>` 需總閘已開啟，不受 mode 限制；必須與當下重新讀取的快照／既有資料／受保護關聯／計畫完全相同，不同即拒絕。

規格有兩種 preview 描述：§3.4 允許待審核時存 review 狀態，但測試明確要求 `--preview` 不寫狀態。因此明確 `--preview` 採較嚴格的 **不寫 fixtures／state／私有檔，只寫一筆數字執行摘要**；設定為 preview 的例行執行，遇審核條件才存私有 review 計畫與 review 欄位。`--preview` 可手動唯讀查詢，即使總閘尚未開啟；與 --approve 同用會拒絕。預覽與審核共用同一個 digest 演算法。

udt 是真正毫秒 epoch；kdt 則是台北牆上時間被編成 UTC 毫秒，必須先 gmdate，再以 Asia/Taipei 解讀後轉 UTC。全部快照先驗證才計畫；不可接受部分正確列。去重後只保留今天至未來31天；沒有未來列、欄位非法或快照過舊／過新均拒絕。

planner 是純函式：依 id 排序、exact 優先、首次唯一5／6／8小時位移候選才更新；曾驗證但不再列出的未開賽列可刪、已開賽列保留；無法對應的列保留。任何 ppb_games.fixture_id 引用（含取消賽事）都使該 fixture 永不改／刪。受保護的非 exact 列原樣保留，另 insert 官方列；多個受保護 exact 列例外保留。

套用鎖定 state→fixtures→引用關聯，在同一交易重算、核准、寫入、驗證、更新狀態。新增／更換 fixture 的表單在交易內鎖定該 fixture，重驗 verified 與 stamp 後才寫賽事。沿用原綁定不受 verified 排除影響；原本去重、已選優先、300筆上限與已選補回保留。

審核檔：`storage/app/private/schedule-sync/review/{digest}.json`，含既有資料、具體計畫與摘要。套用前備份：`schedule-sync/backups/{UTC時間}-{udt}.json`，含套用前所有原始 fixture 欄位，private/0600，保留最新30份；備份失敗不套用。備份清理若在已確認 commit 後失敗，摘要另記 backup_cleanup_failed，不把已知成功的 commit 誤報為未知。驗證失敗 rollback；真正交易／commit 不明回 uncertain_commit，無自動重試。下一輪以資料及已提交狀態重新核對。

執行摘要只含 udt、digest、代碼與數字，歷史最多200筆；不含隊名、快照、token、SQL／上游錯誤本文。後台 `/admin/schedule-sync` 限 schedules.manage，唯讀顯示最近結果與核准指令；不提供下載私有檔或自動套用入口。

## JBOT 與表單

每個 (sport,date) 個別 cache，成功至少600秒、空60秒、錯誤30秒；429啟動全域300秒退避。每個 key 有鎖，全域原子 quota 確保至少5秒；不 sleep。已有舊資料可於鎖競爭／間隔內使用，否則 busy。

早上06:00前若本日無相符資料，才試前一日；兩次呼叫仍受全域5秒限制，因此首次可能回「請稍後再試」，再次查詢會使用本日快取並查前日。id 不跨日快取／配對，主客不可對調，NFKC＋標點空白正規化後精確比隊名，可設定別名；可解析時間需在15分鐘內。未提供／不可解析時間依規格只比隊名。只有唯一符合才給建議，8888與非數字不採用。

`GET /admin/games/jbot-suggestion` 限 schedules.manage、30/min、private no-store，只讀。新增與編輯表單都有建議按鈕（僅功能及憑證具備、fixture 模式且編號可編輯時可用），結果用 textContent 顯示；必須按「套用」才填欄位，不自動提交；已有不同值必須 confirm。切換日期／fixture 清除建議，忽略過期非同步回應。既有 WP 編號唯讀與8888一次性補填的 ScheduleManager 驗證完全不動。

現況差異：原本新增表單未呈現 lottery_no，只有編輯表單有；本次依「新增／編輯均可帶建議」要求在新增表單也呈現此既有欄位，後端仍使用既有 notes.lottery_no 儲存流程。既有 MatchFixtureParityTest 只補上新協定要求的 server stamp，不刪測試或放寬斷言。
