# JBOT 勝負盲判操作

在獨立的 V2 CLI 工作目錄執行 PR #231 的版本，保留同一個 shell。使用非 root 的作業系統帳號、現有 PHP 8.4、pdo_mysql、mbstring 和該版 vendor。不要切換正式站分支、共用正式站的 storage 或 bootstrap/cache、清除正式快取、跑 migration 或啟動 worker。兩支指令只用固定 SELECT 讀資料，使用 MySQL root 時另設定該連線的唯讀模式，沒有寫回、發布或排程功能。

## 執行條件

- Laravel 的 `ppb_schedule.jbot_token` 從現有的 `PPB_JBOT_TOKEN` 取得。確認 CLI 工作目錄也可讀到設定。不要把憑證放在指令、終端輸出或報表。
- 沿用 `scripts/legacy/export-cutover-snapshot.php` 的連線設定。由伺服器在 PHP 程序環境提供 `PPB_LEGACY_EXPORT_DSN`、`PPB_LEGACY_EXPORT_USER`、`PPB_LEGACY_EXPORT_PASSWORD`。DSN 使用 mysql、dbname=pay、charset=utf8mb4。這三項用 getenv 讀取，僅放 Laravel dotenv 不保證生效。程式不自動讀取舊站 db.php，也不修改 .env、資料庫權限或全域設定。
- 第一階段需讀 pay_schedule 的 id、expert_id、lottery_no、fixture_snapshot、play_type、play_value，以及 pay_analyst_pick 的 id、gid、is_long、is_bonus、recommend_pick、short_analysis。第二階段只需要 pay_analyst_pick 的 id、gid、is_long、is_win。本次確認 ppb_legacy_ro 缺少部分必要欄位的權限。
- 僅限本次盲測，以下兩支 CLI 指令可分別加上 `--allow-legacy-admin-readonly` 使用已授權的舊系統 MySQL root。旗標預設關閉，第一階段另須 `--dry-run`。使用一般唯讀帳號時省略新旗標。
- 每次 root 連線先執行 `SET SESSION TRANSACTION READ ONLY`，再查 `SELECT @@session.transaction_read_only`。只有 MySQL 錯誤 1193 才改查 `SELECT @@session.tx_read_only`。設定失敗、查詢失敗或值不等於 1 就中止，連資料庫名稱都不會先查。唯讀設定僅影響該次非持久連線，不會撤銷帳號本身的權限。
- 失敗時查看 stderr 的階段、例外類別和遮蔽後訊息。不要開啟 shell trace 或列印環境變數。若唯讀驗證失敗，請停止執行，不要跳過驗證或修改權限。
- JBOT 方案上限每日 300 次，與正式站共用。先確認剩餘額度。每批預設最多 30 次請求，同 sport 和台北日期共用查詢結果，429 重試也占用請求次數，至少間隔 5 秒。本地額度及鎖只寫入此工作目錄的 storage/framework/jbot-dry-run，無法同步其他主機的即時用量。若 API 回傳 user.day_used 會向上修正。傳輸、授權、配額或格式錯誤會停止，請勿連續重試。

## 查分失敗、額度與重試

- `JBOT_HTTP_429` 表示 JBOT 回傳 HTTP 429，單憑此碼無法判斷每日配額是否用完。stderr 每次列出 sport、date、全批請求序號 request、同一查詢的嘗試序號 attempt、Retry-After 及遮蔽後的回應預覽（最多 300 字）。請保留 stderr 以利診斷，避免公開原始紀錄。
- 工具依 Retry-After 的秒數或 HTTP 日期等待，缺少或無法解析時等 60 秒，同時遵守原本的最短呼叫間隔。等待時釋放額度鎖，其他使用同一暫存目錄的盲測程序也遵守冷卻時間。同一 sport/date 最多再試兩次，第三次仍是 429 就停止。若尚未完成批次，不產生核對檔。
- `JBOT_LOCAL_CAP` 表示本機當日計數 used 已達 cap。此時 request 是準備發出的序號，sent=no，沒有 HTTP 回應，Retry-After 和 body 顯示 N/A。每日計數按台北日期區分，包含所有已送出的重試及依上游回報向上修正的用量。
- `JBOT_RUN_BUDGET` 表示本批已達 `--max-calls`，包含 429。兩種上限都會在下一次送出前停止，優先於重試。只有本批預算用完會保存部分結果，詳見下方。30 次請求不保證能取得 30 場。請依當日可用額度選擇預算，不要刪除暫存繞過額度。
- 未對照聯賽、無相符賽事、空清單、HTTP 204／404／410、明確指出球種／聯賽／日期無資料或不支援的 200／400／422、無有效完賽比分，都列為 excluded 並往前找。同一 sport/date 查無資料也會在本批記住。認證失敗、傳輸失敗、伺服器錯誤及無法辨識的回應仍會中止。

## 第一階段：只推算

```bash
umask 077
run_dir=$(mktemp -d /tmp/ppb-jbot.XXXXXXXX)
PPB_JBOT_MIN_INTERVAL_SECONDS=8 php artisan ppb:jbot-judge --dry-run --allow-legacy-admin-readonly \
  --before=751 --n=10 --max-calls=150 --max-gpt-calls=20 \
  --output="$run_dir/predictions.json"
```

若工作目錄有 Laravel 的設定快取，請確認 CLI 已載入 8 秒間隔，命令列環境變數未必能覆蓋快取值。請勿清除正式站快取。

### 場次識別

1. 從 `pay_schedule.id < 751` 依 id 遞減，取有非空短文或 BONUS 的場次。以該列的 `lottery_no` 為準，保留前導零，缺號、格式錯誤或保留值 8888 就排除。
2. 只讀同列的 `fixture_snapshot`。單一物件由該列關聯，若物件也帶有 `lottery_no` 必須一致。多筆陣列只接受一筆編號完全吻合的物件，也支援以編號為鍵的物件。缺少快照、編號衝突、無法唯一選取或缺少聯賽、客隊、主隊、開賽時間時，列為 excluded，不查 JBOT。不讀 `recommended_time` 或 `matchup` 補值。
3. 取快照的 `game_time` 或 `start` 作為官方開賽時間。無時區的日期時間以台北解讀，有 Z 或時區偏移則轉為 Asia/Taipei，取 YYYY-MM-DD。球種使用既有聯賽對照（含韓國職籃 BSK、英超 FTB）或快照 sport 的既有球種對照。
4. 用 sport 與上述日期查 `/v2/scores`，依快照的 league、away、home 精確匹配。若回應提供 `lottery_no`，編號也必須一致。不假定 `id` 等同運彩編號。只接受唯一的 Final。每場排除時 stderr 只印一行 gid 及原因，不列候選，不另查相鄰日期。
5. `tests/Fixtures/legacy/jbot-20261217.json` 有 10 場的台北開賽時間、隊伍、比分及 60 筆推薦，但沒有原始舊庫快照或真實運彩編號。測試以合成編號與快照包裝驗證流程。實際快照時間鍵名與 JBOT 回應的編號欄位仍待伺服器驗證。

### WP Expert 推薦來源

- 只對 JBOT 已唯一對應到 Final 的場次讀取 WP。由 `pay_analyst_pick.gid = pay_schedule.id` 取得該列的 `expert_id`。GET 官網 `https://csdatw.com/wp-json/wp/v2/expert/{expert_id}`，只要求 id、type、status、acf。限同 ID 且為 publish 的 expert，不跟隨轉址。若回應未內嵌推薦欄位，另 GET 同站 `/wp-json/acf/v3/expert/{expert_id}`，接受 acf 或 fields，兩者都有時必須一致。若有賽事編號也需與舊庫相同。
- 既有 `PPB_LINE_WP_USER` 與 `PPB_LINE_WP_APP_PASSWORD` 都有設定時，僅在該固定站點使用 Basic Auth。否則嘗試公開 GET。無須開啟 WP 發布功能。讀取文章不會呼叫發布程式或其他 WP 動作。WP 的 GET 不占 JBOT 額度。它讀到的是當下版本，文章經編輯或舊站覆寫 ID 時無法還原首發版本。
- 主推會依推薦方向重新排序，不能直接按 pick_id 配第 1 到 5 格。將同場短文的 `short_analysis` 與 `分析師N推薦短文` 去除 HTML、解碼實體、忽略空白後計算 SHA256。只有非空且兩側均唯一吻合時，才把同格 `分析師N推薦投注` 配給該 pick_id。這是依發文欄位建立的反向推定，WP 沒有直接提供 pick_id。合盤推薦不參與。
- BONUS 單獨讀 `Bonus推薦投注`。同場只有一筆有效 BONUS，且兩邊都有短文時內容須吻合。V2 直接發出 BONUS 的原推薦，無法保證它已經過格式統一。
- 預測檔逐筆保存 `text_source=wp` 或 `text_source=raw`。文章不存在、無法存取、配對不唯一、欄位空白或只有「特殊玩法」占位時，該筆回退到舊庫 recommend_pick。選好文字來源後不再切換。短文、指紋與 WP 本文都不輸出。
- 找不到不讓分押隊遇和局的舊站或官方結算依據，繼續 abstain。舊提示詞只定義「和局」推薦文字，無法判斷押隊平手應算敗或退回。

### 足球全場與比例盤（第 7 輪）

- 依業主本輪明示規則，足球（FTB）「兩隊是否都進球」只用 JBOT Final 的全場主客比分。雙方各至少進一球時「是」勝、「否」敗；只要一方零球（含 0–0）就反過來。1–1 也算「是」。不使用半場比分或讓分後比分。缺少有效比分、非足球或非全場均棄判。
- 可直接辨識「推 兩隊是否都進球：是」、「推 兩隊是否都進球，否」及半形冒號、逗號。其他明確措辭可由 GPT 解讀，僅接受全場、是／否、side 和 line 均為 null。PHP 負責結算。
- **比例讓分 X:Y 沒有可引用的結算依據，本版不實作。** 遇到「推 讓分 皇家馬德里1：0」、「推 讓分0:1，漢堡0:1」等比分格式會標為「比分格式」並棄判，不交給 GPT 轉成有號盤口。若只有場次基準是比例，仍可判定獨立的兩隊進球推薦。
- 已查證的舊資料僅能證明格式。見 `tests/Fixtures/legacy/expert-recommend-prompt.php:35–42`，舊提示詞明示保留 1:0，不可改寫為 -1。另見 `database/data/legacy-import-20261126/games.json:356,1742` 和同目錄 `picks.json:1474,1486,1498,1510,1522`，可見比例盤及「和局」選項。`docs/LEGACY_SNAPSHOT_CUTOVER.md:62` 僅說明兩路與三路盤代碼。這些資料無法證明 X/Y 分別對應哪方、誰讓幾球、調整後平手算和局或退回，以及有沒有半球或四分之一球或如何結算。
- 本環境對台灣運彩官網（https://www.sportslottery.com.tw/ 及 https://sportslottery.com.tw/）的查詢均被代理以 HTTP 403 拒絕，未取得官方條款。既有有號讓分的判定不作為比例盤依據。

### GPT 只解讀「其他」

- 上例沿用上一輪的 10 場及 150 次 JBOT 預算。GPT 使用 V2 ExpertPublisher 同一設定 `ppb_line.gpt_api_key`（`PPB_LINE_GPT_API_KEY`），透過 OpenAI Chat Completions 直接呼叫 `gpt-5.4`，會產生 API 費用。不要在命令列輸入金鑰。確認 CLI 可讀到設定，無須啟用發布。
- `--max-gpt-calls` 預設 20，接受 0 至 300，0 停用。跨場共用，每筆最多嘗試一次，送出前計數，超時或失敗也計入，不重試。不占用 JBOT 次數。達到上限只停止 GPT，後續推薦照常由 PHP 處理。預測檔的 `gpt_calls` 為本批嘗試次數。
- 只有既有 parser 回傳錯誤且未辨識玩法時，才送該筆已選的推薦文字和 league、away、home、play_type、play_value。不送其他稿件、分析、識別碼、比分、分節資料或人工判定。請求設定 store=false，沒有工具或對話歷史。角球、比分格式、走盤、已識別但缺少比分、押隊遇和局都不觸發二次解讀。
- 嚴格 JSON Schema 限定 ambiguous、period、market、side、choice、line。PHP 檢查欄位與組合，只接受全場、第一節、上半場的讓分、不讓分、大小或單隊總分，以及足球全場兩隊是否都進球。盤口須能對到文字中的數字或同玩法全場基準。不接受模型回傳勝負。驗證成功才交回原 PHP 判定，押隊遇和局仍棄判。
- `source=gpt` 表示採用通過檢查的結構化推薦，`text_source` 保留 wp/raw。未採用時 source 保留 wp/raw。逐筆 `gpt_status` 為 not_needed、interpreted、ambiguous、invalid、failed、http_狀態碼、disabled、no_key 或 cap。未辨識且無法取得有效結果時維持棄判。工具不印出模型回應、憑證或 OpenAI 標頭。

### 結果與部分批次

`JBOT_RUN_BUDGET` 會停止取得新資料，輸出已判好的預測檔、SHA256、已排除的 gid 清單以及實際場數，結束碼為 1。JSON 中 `stopped` 記錄預算中止位置，`skipped` 記錄已排除的場次和原因。未送出的下一場不列為已排除。若已判定至少一場，可用原 SHA256 執行第二階段，只核對該批現有預測。若預算中止時 finished=0，仍保存空 rows 和排除清單供查閱，不能用於核對。若 shell 有 set -e，請注意非零結束碼。其他例外仍停止且不產生核對檔。

每筆列出 gid、lottery_no、pick_id、source、text_source、gpt_status、短文或 BONUS、解析玩法、主客方向、盤口、全場客主比分及 auto（1 勝、2 敗、abstain 無法判定）。第一階段不讀人工答案，不能保證所有場次皆已由人工判完。結尾記下 SHA256，保留原輸出。檔案只建立一次，權限 0400。摘要可確認兩次使用相同檔案，無法證明產生者身分。

## 第二階段：獨立核對

同一個 shell 執行，貼上第一階段印出的 64 位 SHA256。不要重算摘要取代原紀錄。

```bash
read -r -p 'SHA256: ' digest
php artisan ppb:jbot-report --allow-legacy-admin-readonly \
  --input="$run_dir/predictions.json" --sha256="$digest"
```

報表驗證檔案後才連線，以 gid 與 pick_id 比對人工狀態，不呼叫 JBOT、WP 或 GPT，不重跑解析。報表的 text source (wp/raw) 欄依序列出兩種來源的總筆數，包含棄判或人工未判，並按來源各列一致率。明細逐筆標記來源。舊版無 source 的檔案視為 raw。呈現整體、實際玩法、short、bonus 的一致率及所有 MISMATCH、ABSTAIN、UNJUDGED。分母只計雙方皆有勝負的推薦。人工缺漏及自動棄判分列，另列整場人工判完數，僅涵蓋本批非空短文和 BONUS。人工未判不換場，不因結果調整 parser。兩次 SELECT 之間若有人更改人工結果，報表以第二階段讀到的值為準。


`source gpt` 單列 GPT 解讀通過驗證的推薦，包含 PHP 最後無法結算的棄判。`GPT attempts` 含所有已送出的嘗試，包括無效、歧義及請求失敗。這兩列與整體統計重疊，不相加。每列顯示符合數／可比較數、一致率、棄判數、人工未判或缺漏數及原文來源分布。人工未判者不重複算入棄判。這裡的一致率衡量 PHP 判定和人工結果的吻合程度，不能直接證明 GPT 理解的每個欄位都正確。
