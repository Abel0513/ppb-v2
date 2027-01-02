# 協會每日賽事報介接

先套用可回滾的 2027_01_02_000048_create_ppb_fixture_results。新增 ppb_fixture_results（逐版賽果）、ppb_fixture_decisions（推薦前後狀態與來源）、ppb_fixture_events（刊期鍵與待確認原因）、ppb_fixture_aliases（限定球種及聯盟）。回滾會刪除這四表，不會回復已判勝負，回滾前請保存稽核紀錄。

## 讀取

GET /api/csda/fixtures 只讀 V2。請在同機使用 Authorization: Bearer <PPB_CSDA_API_TOKEN>，空值拒絕。僅接受 REMOTE_ADDR 為 127.0.0.1、::1 或 PPB_CSDA_API_IPS 逗號分隔的本機 IP。不要信任轉送標頭，反向代理必須保留實際用戶端 IP。請勿把 token 放在網址。

至少指定一種查詢條件，複數條件取交集。

- date=2027-01-02 按目前開賽時間的台北曆日查詢。
- fixture_ids=f:123,g:45 可用逗號或陣列。請視為不透明字串。f 代表既有賽程，g 代表未綁賽程的手動賽事，x 是獨立賽程。event_keys 可含多個刊期鍵。
- updated_since=2027-01-02T01:00:00Z 嚴格晚於指定時間。省略 date 即跨日，包括舊賽果更正。保留微秒並重疊少許時間，以 fixture_id、updated_at 去重。用 result_version 判斷賽果變更，其他欄位更新也要看 updated_at。

score 對應 regulation_score。final_score 為來源終場分，period_scores 依序排列，overtime 是能拆分時的額外得分。缺資料回 null。status 表示賽事狀態，不能用來推定台彩結算。目前沒有官方玩法結算來源，settlement_status 固定回 null。

## 資料來源和處理

正式站同機設定（token 請使用協會提供的上游 Bearer token，與 V2 API token 分開）：

    PPB_CSDA_REPORT_URL=https://csdatw.xyz/index.php/Internal/Csda/report-fixtures
    PPB_CSDA_REPORT_RESOLVE=127.0.0.1
    PPB_CSDA_REPORT_TOKEN=<協會端提供的 token>

網址或 token 未設定時停用。RESOLVE 只接受 127.0.0.1 或 ::1，需 PHP cURL，保留 URL 的 Host、SNI 和憑證驗證，略過環境代理。留空沿用正常解析。網址需使用 HTTPS，只有本機網址可使用 HTTP。

寶塔每小時執行一次 `php artisan ppb:csda-fixtures`（建議每小時第 17 分），拉台北前兩天至明天。可指定日期與增量時間：

    php artisan ppb:csda-fixtures --date=2027-01-02 --updated-since=2027-01-01T00:00:00Z

每頁 100 筆，以 next_cursor 接續，整天抓齊才匯入。游標重複、超過 100 頁或抓取失敗時，該日不匯入。支援 items、fixtures、data 和直接回傳陣列。

指令會寫 V2。即使增量回應為空，仍檢查已綁定該日的協會場次，包含沒有分析師排班的獨立賽程。開賽滿四小時且缺結果、未取消或中斷延期的場次，優先讀既有 JBOT 日快取。缺快取才向 JBOT 查詢，與一次性補寫共用日鎖及快取，按台北執行日、球種與賽事日期去重。已發出請求後，當天不因短快取過期而反覆補查，隔天仍缺結果可再查。每日官方更正複查獨立執行。

### 協會補號

沿用寶塔 `10,40 * * * *`（台北時間每小時第 10、40 分）執行 `php artisan ppb:backfill-lottery-numbers`。需啟用 PPB_JBOT_SUGGEST_ENABLED 並設定 PPB_JBOT_TOKEN。這支指令也會處理原有 V2 排班，請勿當作唯讀測試。

協會場次即使沒有排班，也會在開賽前 48 小時至開賽後 72 小時內補查。空白、8888、尚未開盤視為缺號。按台北開賽日期與球種分組，沿用 JBOT /v2/odds 的 mode=close 和日快取。協會補查在同一台北執行日內，對每組至多主動查一次，仍可使用一般排班補號取得的新快取。快取清空會清掉去重標記。既有 V2 排班的查詢頻率不變。

已開賽或完賽時，只有賠率回應仍包含可唯一核對的 id 才補號。未確認 JBOT 在開賽後保留賠率多久。缺號、查無資料或比對不唯一時保留 null 並記錄 ppb.csda.lottery_missing，絕不使用比分端點的 id。補號只更新賽程結果的 lottery_no 與觀察時間，不重判。協會應依 updated_since 拉取變更，不能只看 result_version。

### 一次性補寫

`php artisan ppb:csda-fixtures-backfill --days=3` 補最近三個台北日期（含今天）。優先讀自動判定與代班歷史日快取。兩者皆無且有已開賽滿四小時、未取消、缺比分的已知場次時才向 JBOT 查詢。加 `--cache-only` 禁止對外查詢，仍會寫入結果表。不要設為定時任務。

自動判定也會掃最近三日快取，即使沒有待判席位。快取補寫不取代已有終場比分，首次補入不重判舊推薦。補查取得與既存 JBOT 終場比分不同的新比分才走更正與稽核。補寫、每日複查及協會拉取分別用指令鎖防止同一指令重疊，手動執行也適用。請讓寶塔與手動指令使用同一快取。

### JBOT 賽果複查

寶塔在台北時間每日 06:37（`37 6 * * *`）執行 `php artisan ppb:jbot-recheck-finals`。PPB_JBOT_RECHECK_DAYS 預設 3，從昨天起往前算完整台北曆日，設為 0 可關閉。每個有完賽或既有判定的 JBOT 球種與日期共用一次請求，跳過 30 天快取。當日去重標記存在共用快取，清空快取後手動重跑可能再次查詢。沿用每日 300 次、8–9 秒間隔和 429 退避，不加單次上限。失敗或空回應不覆寫原日快取。此指令會消耗額度並更新賽果與判定，不能用來做唯讀測試。

首次收到賽果或更正時，對部署前沒有稽核列的自動勝負，以現存正式推薦重建玩法。舊自動判定只新增 revision 1，故須同時符合 actor_id 為空、revision 1、已有勝負且無人工切換或評分視窗寫入紀錄。管理員帳號刪除後外鍵可能清空，仍以 pick.result_toggled 和 pick.result_rated 保護。比對不唯一、玩法無法確定或所需分節資料缺漏時不猜測，無法重建的玩法記錄 ppb.fixture.recheck_unresolved。成功重算寫入逐席前後狀態，往後核對投稿指紋及版本，人工改判／重設不覆蓋。

賽事排班的「隊名別名」限 schedules.manage。新增別名前先確認球種和聯盟，將同隊異名指向同一標準名。新綁定要求同球種、聯盟、客主方向、開賽差距至多 15 分鐘及唯一候選。歧義要人工核對。未綁定的賽事報場次不建立分析師排班。

籃球、棒球、美式足球全場預設含延長。足球和冰球採正規比分，單節、半場、單局依分段。無可信區段、補賽時間或必要的比賽所在地時區就待判。一般補賽期限 48 小時，棒球看當地當日，NFL 看當週（週一至週日）。取消、未成立或確認逾期記 void，走水不計勝負。個別推薦的判定紀錄與聯盟狀態分開。

以下只回放已有編號及完賽資料的日快取，預設找近 45 天，也可加 --date。沒有完整快取會明示未驗證。

    php artisan ppb:csda-fixture-replay BSK 澳洲職籃 '推 大160.5'
    php artisan ppb:csda-fixture-replay ICE NHL '推 大5.5'
