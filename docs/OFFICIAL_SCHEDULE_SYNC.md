# 官方賽程直連與 JBOT 建議編號

官方同步初版（#173，基準 main 6da5554）只修改 V2，舊 GS／ThinkPHP 接收入口、舊庫、WP、OA／LIFF、主機 Cron 均未變動。新功能預設全部關閉；JBOT 憑證預設空字串。沒有新增依賴、沒有設定或使用實際金鑰，沒有在正式環境執行指令／migration。

## 上線順序與 migration

新增 `2026_12_12_000024_create_ppb_schedule_sync_tables.php`，只 create `ppb_schedule_sync_states` 與 `ppb_schedule_sync_runs`，各表／欄位有註解；down() 拋 `PPB_SCHEDULE_SYNC_REQUIRES_REVIEWED_RECOVERY`，不 drop／alter／回填舊表。初版 #173 依當時授權將 release.json migrate 設 true，#174 已還原 false；本次 JBOT 對照／額度修正維持 false，沒有新增 migration，也不部署或合併。

切換前停用[寶塔任務](BT_CRON.md)。正式啟用後先使用 preview 模式核對私有 review JSON，管理員以 --approve 核准第一次，再將模式改為 apply。停用寶塔任務可停止後續定時同步，手動執行仍會取資料。JBOT 建議功能另有獨立設定。已接受的 verified 狀態仍是下拉的安全來源，已套用資料不自動逆向還原。

由寶塔每十分鐘直接執行指令。保留服務的 300 秒原子鎖，需支援 atomic lock 的 cache。

## 設定名稱

- PPB_OFFICIAL_SCHEDULE_SYNC_MODE（preview；只有 apply 會自動套用）
- PPB_JBOT_SUGGEST_ENABLED（false）
- PPB_JBOT_TOKEN（空；僅伺服器 header，不放 URL、前端或日誌）
- PPB_JBOT_CACHE_SECONDS（最少 600）
- PPB_JBOT_MIN_INTERVAL_SECONDS（預設 8 秒，查盤與查分統一限制在 8 至 9 秒）
- PPB_JBOT_MATCH_WINDOW_MINUTES（預設 15）

URL 固定且請求端再次比對官方 host/path，不接受任意 URL、不轉址、不重試。球種及別名表位於 config/ppb_schedule.php；依 https://sportsbot.tech/api/sportslottery/ 官方文件，完全比對 league 優先、sport 後備。美國職棒／美國大聯盟均對應 MLB；電競只依英雄聯盟／絕對武力 league 對應 LOL／CST，沒有泛用電競代碼。BSK／BSE 是其他籃球／其他棒球；綜合格鬥、美式足球無官方代碼，不對照、不呼叫。

## 官方同步與人工核准

`php artisan ppb:sync-official-schedule` 直接抓取並驗證官方資料。mode preview 只產生計畫；首次、官方數量低於前次 50%、previous_removed 超過 max(5,前次數量25%) 均需 review。`--approve=<digest>` 不受 mode 限制；必須與當下重新讀取的快照／既有資料／受保護關聯／計畫完全相同，不同即拒絕。

規格有兩種 preview 描述：§3.4 允許待審核時存 review 狀態，但測試明確要求 `--preview` 不寫狀態。因此明確 `--preview` 採較嚴格的 **不寫 fixtures／state／私有檔，只寫一筆數字執行摘要**；設定為 preview 的例行執行，遇審核條件才存私有 review 計畫與 review 欄位。`--preview` 可手動預覽；與 --approve 同用會拒絕。預覽與審核共用同一個 digest 演算法。

udt 是真正毫秒 epoch；kdt 則是台北牆上時間被編成 UTC 毫秒，必須先 gmdate，再以 Asia/Taipei 解讀後轉 UTC。全部快照先驗證才計畫；不可接受部分正確列。去重後只保留今天至未來31天；沒有未來列、欄位非法或快照過舊／過新均拒絕。

planner 是純函式：依 id 排序、exact 優先、首次唯一5／6／8小時位移候選才更新；曾驗證但不再列出的未開賽列可刪、已開賽列保留；無法對應的列保留。任何 ppb_games.fixture_id 引用（含取消賽事）都使該 fixture 永不改／刪。受保護的非 exact 列原樣保留，另 insert 官方列；多個受保護 exact 列例外保留。

套用鎖定 state→fixtures→引用關聯，在同一交易重算、核准、寫入、驗證、更新狀態。新增／更換 fixture 的表單在交易內鎖定該 fixture，重驗 verified 與 stamp 後才寫賽事。沿用原綁定不受 verified 排除影響；原本去重、已選優先、300筆上限與已選補回保留。

審核檔：`storage/app/private/schedule-sync/review/{digest}.json`，含既有資料、具體計畫與摘要。套用前備份：`schedule-sync/backups/{UTC時間}-{udt}.json`，含套用前所有原始 fixture 欄位，private/0600，保留最新30份；備份失敗不套用。備份清理若在已確認 commit 後失敗，摘要另記 backup_cleanup_failed，不把已知成功的 commit 誤報為未知。驗證失敗 rollback；真正交易／commit 不明回 uncertain_commit，無自動重試。下一輪以資料及已提交狀態重新核對。

執行摘要只含 udt、digest、代碼與數字，歷史最多200筆；不含隊名、快照、token、SQL／上游錯誤本文。後台 `/admin/schedule-sync` 限 schedules.manage，唯讀顯示最近結果與核准指令；不提供下載私有檔或自動套用入口。

## JBOT 與表單

每個 (sport,date) 個別 cache，成功至少600秒、空60秒、錯誤30秒；429啟動全域300秒退避。每個 key 有鎖，全域原子 quota 確保8 至 9 秒；不 sleep。已有舊資料可於鎖競爭／間隔內使用，否則 busy。

早上06:00前若本日無相符資料，才試前一日；兩次呼叫仍受全域間隔限制（預設 8 秒），因此首次可能回「請稍後再試」，再次查詢會使用本日快取並查前日。id 不跨日快取／配對，主客不可對調，NFKC＋標點空白正規化後精確比隊名，可設定別名；可解析時間需在15分鐘內。未提供／不可解析時間依規格只比隊名。只有唯一符合才給建議，8888與非數字不採用。

D2 業主定案：新增／編輯表單不再顯示 JBOT 按鈕，也沒有套用建議的前端程式；手動 lottery_no 欄位保留。原唯讀建議 API 保留其既有權限與節流，表單不再呼叫。

LINE 私訊、LIFF 短文／長文、工作台自動存檔成功後，交易外經 UploadLotteryNumber 查詢。上傳與排程只處理空白或 8888，沿用球種與日期快取、間隔、每日上限與 PPB_JBOT_SUGGEST_ENABLED（預設 false）。僅採用唯一符合的有效編號。查無資料或多筆相符時保留原值，記錄 line.jbot_fill_skipped。

- 綁定賽程沿用 fixture 的聯盟、球種和主客隊。手動對戰未綁定時改用 GameMatchup::resolve 與賽事球種。兩者有實際開賽時間時都要求 JBOT 時間可解析且在設定容差內，最多 ±15 分鐘。已綁定但沒有實際開賽時間仍不填。
- 開賽時間依序取賽事 starts_at、綁定賽程 starts_at、同客主隊在推薦時間之後的賽程。參照業主提供的 LegacyScheduleRepair::lookup，完整對戰名稱相符者優先，同順位取最早，不要求同日。匯入新資料時，同順位同時刻有多個 ID 不任選綁定。既有手動資料只讀取時間，不改綁定。
- 查到開賽時間時，使用開賽的台北日期查盤。例如 12/23 16:00 推薦、12/24 09:00 開賽，查 12/24。沒有本機賽程或開賽時間時，手動對戰沿用推薦日期查詢，回傳中只接受含日期且晚於推薦時間的唯一相符場次，包含跨日回應。沒有舊碼依據推定另查幾天，不主動擴大查盤日期。JBOT 的查詢日期涵蓋範圍及歷史盤口尚待正式資料核實。

寫入前重新讀取與核對版本，ScheduleManager 在 scope／game／assignment 鎖內只補空白編號，不同步槽位或稿件；管理員查詢期間已手動填號就保留。已發布長文仍須 canFillLotteryNumber 證明 8888 佔位，開啟安全換號旗標時經 LongNumberSwap（沒有 baseline 仍拒絕，不作 lazy baseline），否則沿用既有補號／重發路徑。任何 JBOT／補號例外均不回退已成功存稿或改成上傳失敗，不記例外內文／憑證／隊名。

## JBOT 每日額度修正（main b98190c 之後）

本批沒有 migration，release.json migrate 維持 false，JBOT 預設關，不使用實際金鑰。官方文件頁面在此執行環境回傳403；此對照依擁有者本輪提供的官方原文及明示表格實作，保留來源 https://sportsbot.tech/api/sportslottery/ 、https://sportsbot.tech/api/matchup/scores/ 、https://sportsbot.tech/api/matchup/records/ 。15個 CODES 白名單不變；完全比對，不用模糊／包含規則。

付費方案每日300次，V2 已移除 PPB_JBOT_DAILY_CALL_CAP 自訂門檻，不再預留舊站用量。使用現有預設 Cache（正式 CACHE_STORE=database）與全域原子 quota lock；key 是 ppb:jbot:daily:{Asia/Taipei 當日日期}，TTL兩天。只有準備發出 HTTP 才預扣一次，包含 HTTP 錯誤／逾時等已嘗試的請求；cache／busy／backoff／unmapped／disabled 都不增加。到達上限回 daily_limit「今日 JBOT 查詢次數已達上限」，有同一 sport/date 的 stale 可改用舊資料。清空資料 cache 不會清除每日 key，除非操作者清空整個共用 Cache；勿任意 flush 全部 Cache。

原子 quota lock 覆蓋預扣、最長8秒HTTP及回應用量更新（鎖15秒），不等待／sleep。這可使慢請求期間回 busy，仍維持既有8 至 9 秒條件。若回應 user.day_used 與 user.day_limit 都是有限、非負數字，將 day_used 向上取整後與本地計數取較大值，永不降低；day_limit 僅作有效性確認，不放寬本地 cap。缺漏／非法值忽略，不影響賽事比對。跨午夜完成的回應仍歸入該次 HTTP 預扣時的日期 key，避免把前一天用量寫進新一天。

這是 V2 與上游回應用量的合併觀測；業主決定不再預留舊站額度，V2 完成後將停用舊站（本 PR 不執行停用）。過渡期其他用戶端的用量仍以下次 user.day_used 校正，取較大值的邏輯不變。每日計數只存數字，不新增金鑰、回應本文或隊名日誌；既有建議回應仍保留隊名供管理員核對。


## 舊站 12/8 回歸對照

完整 S01–S15 見 [LEGACY_PARITY_TEST_MATRIX.md](LEGACY_PARITY_TEST_MATRIX.md)。
`LegacyScheduleParityTest` 以假官方 feed、記憶體 SQLite 驗證三批 +5/+6/+8 小時錯誤列
405→135 且保留原 ID、三連跑 unchanged、舊快照拒絕後可恢復、HTTP／DB 錯誤不誤吞、
跨日跨月台北時間、鎖釋放與未驗證場次拒絕。既有 planner／feed／核准閘測試保持原樣。

update／insert／delete callback 內失敗時，交易回滾後需再確認 fixtures 與 state
逐值符合交易前快照，才刪除該失敗嘗試的備份；commit 結果不明則保留恢復材料，不盲目清除或重試。
執行摘要僅記固定代碼／數字，不記原始 feed、隊名或例外內文。

離線驗證：`php artisan test`。長文真站草稿指令只在管理員同意後手動執行，
流程與安全限制見 [LONG_NUMBER_SWAP.md](LONG_NUMBER_SWAP.md)；本批未實際執行。
