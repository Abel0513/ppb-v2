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

PPB_CSDA_REPORT_URL 填含 /internal/csda/report-fixtures 的完整 HTTPS 網址（同機 loopback 也可用 HTTP）。PPB_CSDA_REPORT_TOKEN 是獨立的上游 Bearer token。任一未設定即停用拉取。Laravel 排程每小時第 17 分拉台北前兩天至明天，須有 schedule:run。可指定日期重跑。

    php artisan ppb:csda-fixtures --date=2027-01-02 --updated-since=2027-01-01T00:00:00Z

此指令會寫 V2。僅讀既有 JBOT 日快取和協會端點。既有補號及比分請求也會保存當日資料。無該日來源就沒有編號或比分，不會為此消耗額度。新回應出現時才會知道官方更正。沒有歷史稽核鏈的舊判定、人工改判／重設、已換稿的席位不自動覆蓋。

賽事排班的「隊名別名」限 schedules.manage。新增別名前先確認球種和聯盟，將同隊異名指向同一標準名。新綁定要求同球種、聯盟、客主方向、開賽差距至多 15 分鐘及唯一候選。歧義要人工核對。未綁定的賽事報場次不建立分析師排班。

籃球、棒球、美式足球全場預設含延長。足球和冰球採正規比分，單節、半場、單局依分段。無可信區段、補賽時間或必要的比賽所在地時區就待判。一般補賽期限 48 小時，棒球看當地當日，NFL 看當週（週一至週日）。取消、未成立或確認逾期記 void，走水不計勝負。個別推薦的判定紀錄與聯盟狀態分開。

以下只回放已有編號及完賽資料的日快取，預設找近 45 天，也可加 --date。沒有完整快取會明示未驗證。

    php artisan ppb:csda-fixture-replay BSK 澳洲職籃 '推 大160.5'
    php artisan ppb:csda-fixture-replay ICE NHL '推 大5.5'
