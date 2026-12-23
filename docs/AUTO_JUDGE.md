# V2 自動判勝負

由[寶塔計劃任務](BT_CRON.md)每小時整點執行 `php artisan ppb:auto-judge`。切換前停用寶塔任務，正式切換才啟用。手動執行會直接判定並寫入，停用寶塔不會中止已開始的程序。已判定結果由管理員在原畫面更正。

## 賽事和額度

- 以 V2 賽事 `ppb_games.starts_at` 為準，未指定才使用所綁定的 `ppb_sport_fixtures.starts_at`（UTC），在開賽後 4 小時至 14 天（含兩端）執行，寫入前再檢查。每小時重查尚未結算的有效短文與 BONUS。超時留待人工。推薦時間只用於比對賽程，不當作開賽時間。
- 未綁定且 matchup_mode 為 manual 時，使用 FixtureLookup 唯讀查詢推薦後的同客主隊賽程，完整對戰名稱優先，同順位取最早。最佳候選有多個 ID、找不到賽程、聯賽或明確開賽時間衝突時留待人工。寫入前依序鎖定候選賽程和賽事，重驗原綁定、查到的賽程身分、時間及席位快照。只寫入符合條件的勝負結果，不回填 fixture_id 或 starts_at。
- 由 `PpbGame::lotteryNumber()` 讀取 notes 的運彩編號，保留前導零並排除 8888。用 fixture 的球種及實際開賽時間的台北日期查 JBOT `/v2/scores`。沿用 baff40d 的比對方式，聯賽、客隊、主隊必須完全一致。同日同聯賽同主客隊有多場時，必須能用 `lottery_no` 唯一比對，否則留待人工。單場可省略編號，若有提供則必須與 V2 編號一致。不以 `id` 代替編號，不使用回應的 `time`。
- 篩選後必須只有一場，且 status 為 Final、`result.home.score` 和 `result.away.score` 均為非負整數。多場符合時即使只有一場 Final 也不判定。
- 沿用 `PPB_JBOT_TOKEN`。每輪每球種與日期只呼叫一次，失敗也快取至該輪結束。與查盤共用 Laravel 快取鎖、台北日計數、最後呼叫時間和 429 暫停標記。查分間隔依 `PPB_JBOT_MIN_INTERVAL_SECONDS` 限制在 8 至 9 秒，每日最多 300 次。不重試同輪失敗的請求。

## 判定與人工優先

- 使用 V2 本機推薦文字，沿用 baff40d 的四個判定元件。只在解析不出玩法或隊伍時才將推薦與賽事背景送 GPT，沿用現有 OpenAI 設定。每輪 `PPB_AUTO_JUDGE_MAX_GPT_CALLS` 預設 20，設 0 可停用。比分及既有判定不送 GPT。勝負由 PHP 計算。比分格式讓分、角球、不讓分押隊遇和局、走盤或不明確的推薦均留白。
- 使用 `SchedulePickDisplay` 同一組結果鍵與既有判定。網路請求完成才鎖場次並重讀，確認推薦和場次未變。只新增 V2 `ppb_pick_results.result_state`（1 勝、2 敗，actor_id 留空）。已有紀錄包含人工歸零都保留。legacy 鍵只表示 V2 本地匯入資料的識別，不連舊庫或 bridge。
- Laravel log 的 `ppb.auto_judge` 含 gid、source_type、pick_id、result 和 reason。無 WP、LINE 或發布動作，無 schema 變更。
