# 分析師 LINE Login／LIFF（PR #163，預設關閉）

## 正式綁定與測試隔離

正式來源欄位為 V2 `ppb_analysts.line_id`（000012）。`line_name` 是名稱，`account_id`
是選填後台關聯，`ppb_csda_users.line_id` 不是分析師認證。舊系統欄位為
`pay_analyst_profiles.line_id`；本功能不連舊庫，不讀取舊憑證，不修改以上既有綁定。
正式登入只有在 active Provider／Login channel 精確符合 pinned production realm 時，
才唯讀使用原 V2 line_id；缺少、重複、停用一律拒絕，不依姓名補綁。
正式欄位若實際只存在舊庫而未在 V2，須另走核准來源／匯入，不自行繞過邊界。

測試使用獨立 `ppb_line_bindings`，以 Provider／channel／userId HMAC 唯一對應；
同 realm 的 analyst 也唯一。可信操作員先確認帳號歸屬，通過遷移閘門後才能互動執行
`php artisan ppb:line-bind-test <V2分析師ID>`，userId 隱藏輸入，不放 shell 參數。
指令只 insert 測試表；衝突不更新、不刪除；必須是 allowlisted active 分析師。
`APP_KEY` 輪替會影響測試 HMAC，須另審重建流程，正式 line_id 不受其寫入。

production 可選第二道名單 `PPB_LINE_PRODUCTION_ANALYST_IDS`：空值沿用原行為；
非空時只允許列出的 V2 ID。非空但全為無效項目時拒絕所有人，不退回全開。
名單與 realm／五個 LIFF ID 都納入 session context；切設定會使原 session 失效。
每次進頁／讀內容／送稿都重新檢查綁定、active 與名單，不使用前端 analyst_id 或 line_id。

## 安全登入與 LINE Developers

測試 Messaging API 與 LINE Login channel 置於同一個新 Provider，LIFF 建於 Login channel。
本批不改任何既有 OA／LIFF；沿用使用者核對的 Full、profile-only（stats 加好友 On）現況。
Callback：`https://v2.csdatw.xyz/auth/line/callback`。
測試 V2 host 若不同，以設定的 APP_URL 自有 HTTPS 網域替代；不接受任意返回網址。

| LIFF Endpoint | 個別 LIFF ID 環境變數 | V2 功能 |
| --- | --- | --- |
| `/liff/analyst` | `PPB_LINE_LIFF_ANALYST_ID` | 登入後本地功能入口，不冒稱未知的舊 dashboard／廣播 |
| `/liff/schedule` | `PPB_LINE_LIFF_SCHEDULE_ID` | 本人月班表、已上傳徽章、推薦／短文／長文、已對應本人的影音週卡 |
| `/liff/upload` | `PPB_LINE_LIFF_UPLOAD_ID` | 短文／推薦、BONUS／代班、同場序號、推薦玩法；只可選可編輯的本人指派 |
| `/liff/longtext` | `PPB_LINE_LIFF_LONGTEXT_ID` | 本地文字預填、文字／docx／odt／txt／pdf 上傳 |
| `/liff/stats` | `PPB_LINE_LIFF_STATS_ID` | 本人 V2 原生／已匯入月勝敗、BONUS、近十場、連續結果 |

scope 預設只有 **profile**。OAuth 使用一次消耗 state、PKCE S256；交換後無需 ID token。
LIFF 取 getAccessToken()，伺服器先 GET LINE `/oauth2/v2.1/verify` 核對 client_id、
正整數 expires_in、profile scope，再以 Bearer GET `/v2/profile` 取 userId。
可選 ID token 另驗簽及 issuer／audience／exp／iat／nonce（OAuth），並與 profile 同人。
缺 openid 或 SDK 不提供 ID token 不阻擋 profile-only 驗證。LIFF POST 保留框架 CSRF
及一次消耗 challenge，不信任前端 getProfile／decoded claims。

登入不建立 ppb/web 後台 guard；session 只存 realm-bound HMAC、分析師 ID、一小時期限。
拒絕回應使用固定 reason code（X-Ppb-Line-Reason），未知 HTTP／SQL 例外不當認證拒絕原因，
也不 report 其 token／原始內容。LINE access verify 規格為 GET query；代理／APM 需停用
敏感 query/body/header 日誌，不得記錄 callback code、token、secret 或完整外部 HTTP。

## 來源證據與前端契約

來源是使用者提供的 `liff-capture.zip`／README（CSD-17，2026-12-06 08:42 台北），
五頁各 GET 200，未登入／POST／執行頁內腳本。邏輯全部 inline，只有外部官方 SDK。
本批只讀本地擷取，不呼叫舊站 API。附件是來源證據，不把其中提醒當成額外操作授權。

| 擷取檔案 | SHA-256 |
| --- | --- |
| `liff_login.html` | `a6cf8e54959e04efc213d7262b5e2d161484fdbc4af61c7e7bd842050df89c33` |
| `liff_longtext.html` | `876606af9b667ed2236c827d8f9623f675d28e68d42026fad8d97186f03835e9` |
| `liff_schedule.html` | `70a9377c4626beaea2ca40634bd2ab9abf34f3f3434a0bda581587368d9bb797` |
| `liff_stats.html` | `313cc4e839fe2f9ee9eedf2896b5a1f688264aaed2077c8a7d4302afaa8f7a9f` |
| `liff_upload.html` | `711a957a6d04c72db55ef5d5c14df0e3ce3c277206aa62d83ebe773a5db1542e` |

頁面 CSS／欄位次序／標籤／徽章參照此擷取，V2 以 Blade escape、Js::from 及 textContent
呈現。原站任意 innerHTML、前端 line_id、任意 url 代抓均未移植；不將正式 LIFF ID 寫入程式。
沒有舊頭像來源／二進位資產，改用擷取中已有的姓名縮寫 fallback，不組舊站姓名圖片 URL。

| 舊前端接口 | V2 對應／差異 |
| --- | --- |
| User_Liff_linelogin | LINE verify/profile + server session；只轉本地入口，不採後端未知 redirect |
| getVideoSchedule／getScheduleList | 讀 V2 games/assignments/submissions、evaluation_videos；本人 guest key／已核對映射，主持／剪輯僅唯一精確姓名可對應 |
| getAnalystData／uploadPick | pick_id 在 V2 指 ppb_assignments.id；推薦與短文非空、原有 3000／60000 字上限，POST `/liff/upload` |
| getLongTextSchedule／getLongTextContent | 只讀本人 long 指派及本地 analysis_text；GET `/liff/longtext/content/{assignment}`，拒絕 url，不做 HTTP |
| uploadLongText | POST `/liff/longtext`，text/file 二擇一，伺服器抽取純文字 |
| getAnalystStats／analyststatsLiff | 不以網址 id 選人；既有 EvaluationPerformance 核心，僅 V2 本人、已結算且非代班的短文／BONUS，近十場不足十場為空值 |

## 資料、送稿與保守預設

資料只讀寫 V2；不查舊 MySQL／Socket／ThinkPHP／WP。班表預設台北當月，可切月份，
最多 200 指派、50 影音週卡；超限明確停止，不靜默截斷。統計最多 2000 筆，僅標示為
V2 已有資料，不能宣稱覆蓋缺少的舊歷史。影音無唯一身分對應時不猜配、不暴露他人專屬班表。

未知截止／重送規則的暫定保守行為：本人有效指派、scheduled 場次、推薦時間之前，
只能新增或修改 draft／changes_requested；已 submitted／approved、歷史匯入、WP 鎖定／
待查及取消場次不能覆寫。重送需先被管理員退回。缺稿／重複稿或作者／分類／賽事不一致拒絕。
這些是 V2 預設，**不是聲稱從前端證明舊後端規則**。

game→assignment→submission current lock、版本雜湊與 UUID 收據防止過期頁與重複提交。
UUID 收據按 game 範圍序列化、綁 actor／assignment／內容雜湊；同請求同內容重播不再寫。
稿件與 ppb_schedule_events 同交易；稽核失敗全部回滾。只寫既有 submissions 和 events，
actor_id／last_edited_by_account_id 不放分析師 ID，稽核 JSON 記 line_analyst 邊界與分析師 ID，
不複製正文／推薦到事件。正式綁定與排班指派不被送稿修改。
上傳結果是 **V2 submitted 送審，不自動 WP／LINE 發佈**；不能沿用舊頁「系統自動發佈」的提示。

檔案限制暫定：5 MiB、60,000 字；只收 docx／odt／UTF-8 txt／可取文字的 pdf。
副檔名、finfo MIME、檔案結構與文字都檢查；原檔不留存、無公開下載路徑。
DOCX／ODT 只取固定 XML，不解壓到目錄；最多 200 entries、總展開 10 MiB、單檔 XML 2 MiB，
拒絕 DTD／ENTITY／巨量展開／二進位巨集。XML NONET，無 XInclude 或外部解析。
PDF 使用可信絕對路徑 pdftotext，由 prlimit 限記憶體 256 MiB／CPU 8 秒，程序逾時 10 秒，
stdout 240 KiB／stderr 64 KiB；不接受 URL、不經 shell。無文字、加密／解析錯誤拒絕。
部署環境須有 PHP zip／dom／mbstring、pdftotext、prlimit；未具備時明確拒絕，不繞過隔離安裝。
僅保存純文字，不保留圖片／富格式；掃描 PDF 不做 OCR。

## 環境變數名稱（不列實際值）

- `APP_URL`
- `APP_KEY`
- `PPB_LINE_LOGIN_ENABLED`
- `PPB_LINE_MODE`
- `PPB_LINE_PROVIDER_ID`
- `PPB_LINE_CHANNEL_ID`
- `PPB_LINE_CHANNEL_SECRET`
- `PPB_LINE_LIFF_ANALYST_ID`
- `PPB_LINE_LIFF_SCHEDULE_ID`
- `PPB_LINE_LIFF_UPLOAD_ID`
- `PPB_LINE_LIFF_LONGTEXT_ID`
- `PPB_LINE_LIFF_STATS_ID`
- `PPB_LINE_REQUEST_OPENID`
- `PPB_LINE_LIFF_ID`（僅舊 analyst 設定相容 fallback）
- `PPB_LINE_MESSAGING_CHANNEL_ID`
- `PPB_LINE_MESSAGING_API_TOKEN`（預留，不呼叫訊息 API）
- `PPB_LINE_PRODUCTION_PROVIDER_ID`
- `PPB_LINE_PRODUCTION_CHANNEL_ID`
- `PPB_LINE_TEST_ANALYST_IDS`
- `PPB_LINE_PRODUCTION_ANALYST_IDS`
- `PPB_LINE_PDFTOTEXT_BINARY`
- `PPB_LINE_PRLIMIT_BINARY`

## 待確認清單

1. 舊後端實際長文大小／字數／MIME 限制；先採上列 5 MiB／60000 字及純文字抽取。
2. 截止應以推薦時間、開賽時間或其他規則？已送審可否自行補傳？先採推薦時間前、退回後才重送。
3. 舊 linelogin 實際 redirect／dashboard 權限及廣播／世足操作未取得；先使用 V2 本地功能入口，無自動外連。
4. 舊 stats 最終後台頁未擷取；完整評鑑明細與其版面未知，先提供既有 V2 核心的個人結果摘要，無財務／其他分析師資料。
5. docx／odt 圖片、段落格式、PDF OCR／加密檔是否需要？先不保留或明確拒絕。
6. 舊影音班表可見範圍與未對應名稱處理未知；先限本人 verified guest／唯一精確姓名。
7. 班表月份窗口、統計歷史覆蓋與自動發佈政策需業主確認；本批不發布 WP／LINE，不啟動 Cron。

## 驗證、遷移與回復

負向認證測試改為每案例獨立 data provider／新 Http Factory，直接斷言固定拒絕原因與
實際 HTTP 次數，未攔截 HTTP 例外不能冒充預期失敗。包含 scope／expires／aud／nonce、
state／challenge、失敗時一次消耗、session 每次重驗／context 與 home 逾時。
關鍵檢查另以逐項刪除的 mutation run 驗證必須變紅（結果與 CI 見 PR）。
業務測試以真實隔離 MySQL5.7.44 與 session TEMPORARY tables 驗證 HTTP、本人範圍、
CSRF、版本、重播、取消／歷史／WP 禁制、送審後不可覆寫、稽核回滾與正式綁定不變。
文件測試包含實際 DOCX／ODT／TXT／PDF、XXE／zip 展開／大小／類型拒絕。

feature flag 預設關，release.json 維持 migrate=false，000020 仍須原備份／metadata／ledger／
核准閘門，本批沒有正式 DDL、資料寫入、部署、OA／LIFF／舊程式／舊庫／WP／Cron 操作。
正式切換只改設定與既有 config cache 流程，直接沿用 V2 line_id。回復先關旗標，
保留新綁定表與既有稿件／收據，不自動 drop／down。保持 Draft。
