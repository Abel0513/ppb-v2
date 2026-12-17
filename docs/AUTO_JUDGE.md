# V2 自動判勝負

Laravel 每小時整點在背景執行 `php artisan ppb:auto-judge`，以排程互斥鎖避免重疊。預設 `PPB_AUTO_JUDGE_ENABLED=false`，排程略過，直接執行也不查詢、不寫入。切換日才啟用。關閉旗標並套用新設定可停止後續執行，已啟動的程序仍使用啟動時設定。已判定結果由管理員在原畫面更正。

## 賽事和額度

- 只看 V2 場次關聯的 `ppb_sport_fixtures.starts_at`（UTC），在開賽後 4 至 24 小時內含端點執行，寫入前再檢查。每小時重查尚未結算的有效短文與 BONUS。超時留待人工。推薦時間和手填場次時間均不參與。
- 由 `PpbGame::lotteryNumber()` 讀取 notes 的運彩編號，保留前導零並排除 8888。用 fixture 的球種及台北日期查 JBOT `/v2/scores`。只接受唯一編號和開賽時間相符、聯賽及客主隊完全一致且 status 為 Final 的場次。
- **切換前需確認回應欄位。** 測試以模擬回應驗證。要求明示 `lottery_no` 及 `time`（日期時間或當日 HH:mm，可含秒，無時區按台北解讀）。尚未確認正式 scores 是否固定回傳這兩欄。缺欄時不把 id 當成運彩編號，也不改用隊名猜測，該場全部留給人工。
- 沿用 `PPB_JBOT_TOKEN`。每輪每球種與日期只呼叫一次，失敗也快取至該輪結束。與查盤共用 Laravel 快取鎖、台北日計數、最後呼叫時間和 429 暫停標記。查分間隔至少 8 秒或較長的 `PPB_JBOT_MIN_INTERVAL_SECONDS`，每日最多 `PPB_JBOT_DAILY_CALL_CAP`（上限 300）。不重試同輪失敗的請求。

## 判定與人工優先

- 使用 V2 本機推薦文字，沿用 baff40d 的四個判定元件。只在解析不出玩法或隊伍時才將推薦與賽事背景送 GPT，沿用現有 OpenAI 設定。每輪 `PPB_AUTO_JUDGE_MAX_GPT_CALLS` 預設 20，設 0 可停用。比分及既有判定不送 GPT。勝負由 PHP 計算。比分格式讓分、角球、不讓分押隊遇和局、走盤或不明確的推薦均留白。
- 使用 `SchedulePickDisplay` 同一組結果鍵與既有判定。網路請求完成才鎖場次並重讀，確認推薦和場次未變。只新增 V2 `ppb_pick_results.result_state`（1 勝、2 敗，actor_id 留空）。已有紀錄包含人工歸零都保留。legacy 鍵只表示 V2 本地匯入資料的識別，不連舊庫或 bridge。
- Laravel log 的 `ppb.auto_judge` 含 gid、source_type、pick_id、result 和 reason。無 WP、LINE 或發布動作，無 schema 變更。
