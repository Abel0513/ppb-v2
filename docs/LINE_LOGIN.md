# 分析師 LINE Login／LIFF：預設關閉的測試接入

## 既有正式綁定（只讀）

V2 為 `ppb_analysts.line_id`，由 migration 000012 加入；`line_name` 是名稱，
`account_id` 是選填後台關聯，兩者都不是 LINE 登入憑證。舊系統來源為
`pay_analyst_profiles.line_id`，本功能不連舊庫。`ppb_csda_users.line_id` 是
CSDA 用戶資料，也不能拿來當分析師綁定。此批未查正式庫、未輸出任何綁定值。

正式模式只在目前 Provider／LINE Login Channel 精確符合設定的正式 realm 時，
唯讀查詢 V2 原有 line_id；零筆、重複或非 active 都拒絕。不補欄、不搬移、不覆寫，
也不依姓名猜配。切換前須以受控方式確認既有正式綁定確實存在於 V2 欄位；
若僅存在舊庫而未在 V2，本批不繞過 reader 或自行匯入。

## LINE Developers 設定

測試 OA 的 Messaging API channel 與新的 LINE Login channel 必須放在**同一個新 Provider**。
LIFF app 建在該 LINE Login channel 下；不同 Provider 的 userId 不可互用。
LINE Login channel 的 linked OA 選新的測試 OA，測試者加入 channel 的測試角色。
本批不登入 LINE Developers 修改任何既有 OA／LIFF，也不發訊息。

以目前 APP_URL 為根（須自有 HTTPS 網域）：

| 項目 | 路徑／設定 |
| --- | --- |
| Callback URL | `https://v2.csdatw.xyz/auth/line/callback` |
| LIFF Endpoint URL | 五個獨立設定，見下表 |
| LINE Login 入口 | `https://v2.csdatw.xyz/auth/line` |
| 登入驗證頁 | `https://v2.csdatw.xyz/analyst` |
| scope | `profile`；`openid` 僅可選加強，不要求 email、chat_message.write 或推播權限 |

若於其他測試 V2 網域驗收，先把 APP_URL 設為該 HTTPS 網域，以上兩個 Developers
URL 使用同一根網域；不接受前端 redirect_uri／任意返回網址。
LINE Login channel ID 不等於 Messaging API channel ID。

## 環境變數名稱（不存放實際值）

- `APP_URL`
- `APP_KEY`（既有；測試綁定 HMAC 使用此金鑰，輪替需另審測試綁定重建）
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
- `PPB_LINE_LIFF_ID`（舊版分析師入口設定的相容 fallback，新設定使用專用名稱）
- `PPB_LINE_MESSAGING_CHANNEL_ID`
- `PPB_LINE_MESSAGING_API_TOKEN`（預留，不被登入流程讀取或呼叫發送）
- `PPB_LINE_PRODUCTION_PROVIDER_ID`
- `PPB_LINE_PRODUCTION_CHANNEL_ID`
- `PPB_LINE_TEST_ANALYST_IDS`（逗號分隔的 V2 analyst ID；空名單拒絕所有測試登入）

feature flag 預設關閉；mode 預設 test。先配置測試 realm、正式 realm 的固定識別及
allowlist，再開旗標。設定值只在環境／秘密管理介面輸入，不貼到 PR、日誌或聊天。
Channel Secret 只供伺服器 token exchange；瀏覽器只取得必需的 LIFF ID，無任何 secret。
不要在代理／APM／debug 工具記錄 OAuth callback query、token POST body、Authorization
或外部 HTTP 內容；程式不記錄它們，例外回覆固定訊息且不 report 原例外。

## 測試綁定與正式切換

1. 經原 migration 閘門、備份／回復與正式核准後才建立 000020 的 V2 表。
   本 PR 的 release.json 保持 migrate=false，未執行正式 DDL。
2. 管理者獨立核實測試 LINE 帳號與 allowlisted V2 分析師的歸屬，不以登入者送來的
   analyst_id、自報姓名、後台 account_id 或正式 Provider userId 自動綁定。
3. 使用已核准的 V2 管理執行環境，互動執行 `php artisan ppb:line-bind-test <V2分析師ID>`。
   userId 以隱藏提示輸入，不放命令參數／shell history。指令只支援 test mode，預設確認為否，
   未在 allowlist 或停用者拒絕。它不是新增特權執行器或一般 Web 可呼叫端點。
4. 只 insert `ppb_line_bindings`，存 Provider／Channel、userId 的 HMAC、分析師 ID 與時間。
   同 realm 的 userId／analyst 各自唯一；重跑／重綁直接拒絕，無自動 update/delete。
5. 驗收 LINE Login、LIFF、無綁定拒絕、allowlist 撤銷、停用帳號、登出及後台不可達。
   本批只交付登入驗證頁，尚未把現有管理投稿／評鑑權限接給分析師。
6. 切正式時，將 mode、active Provider／channel、secret、LIFF／Messaging 設定改為正式配置；
   pinned production realm 保持正確。設定按既有流程更新並重建設定快取後生效，無需改程式或重綁。
   原測試綁定保留獨立命名空間；所有舊 session 因設定 context 改變而失效。

LINE Login 驗證 state（10 分鐘、一次消耗）、PKCE S256。預設只要求 profile，
code exchange 取得 access token；LIFF 使用 getAccessToken()。伺服器先 GET LINE
`/oauth2/v2.1/verify`，精確檢查 client_id 等於目前 LINE Login channel、expires_in 為
正整數、scope 含 profile，通過後才以 Bearer token GET `/v2/profile` 取得 userId。
前端傳來的 userId、analyst_id、decoded claims 一律不作身分依據。
無 ID token 完全支援；若帶 ID token，額外 POST verify 驗簽及 issuer／audience／exp／iat，
並核對 subject 必須與已驗證 profile 相同。OAuth 另核對原 nonce。
`PPB_LINE_REQUEST_OPENID` 預設關閉；既有 profile-only LIFF 不需修改 scope。
LIFF SDK 沒有本系統可指定的 nonce，改以框架 CSRF 加一次性 session challenge 保護 POST。session 只存分析師 ID、realm-bound HMAC 與一小時期限，
不保存 LINE token，不建立 ppb/web 後台登入；每次重新檢查綁定、active 與 allowlist。

## 發布與回復邊界

維持 Draft；無合併、部署、正式遷移／資料寫入、OA 設定或 LINE 發送。
新表僅 FK 到確認為 V2 的 ppb_analysts，沒有舊 schema FK。MySQL DDL 自動提交，
部分失敗須依既有 ledger／備份回復流程，不自動 down/drop 或盲目重跑。
應用回復先關 feature flag／重建設定快取；獨立表及正式 line_id 都保留。
首次真實 OA 驗收仍需設定、migration 核准與受控測試綁定，此批未冒稱已驗收。


## 2026-12-06：profile-only 相容與四項業務功能的來源阻擋

使用者以唯讀方式核對：正式五個 LIFF 都為 Full、只有 profile，個人戰績入口加好友 On。
本批不登入 Developers，不修改上述現況；新的測試 LIFF 也以相同 profile scope 驗收。
每個 Endpoint 使用各自的環境變數，不把正式 ID 寫進程式：

| Endpoint（APP_URL 為根） | LIFF ID 環境變數 | 本次狀態 |
| --- | --- | --- |
| `/liff/analyst` | `PPB_LINE_LIFF_ANALYST_ID` | profile-only 登入驗證入口；尚非完整工作台 |
| `/liff/schedule` | `PPB_LINE_LIFF_SCHEDULE_ID` | 獨立 LIFF 驗證入口已配置；班表功能待來源 |
| `/liff/upload` | `PPB_LINE_LIFF_UPLOAD_ID` | 獨立 LIFF 驗證入口已配置；短文／推薦寫入待來源 |
| `/liff/longtext` | `PPB_LINE_LIFF_LONGTEXT_ID` | 獨立 LIFF 驗證入口已配置；長文／檔案解析待來源 |
| `/liff/stats` | `PPB_LINE_LIFF_STATS_ID` | 獨立 LIFF 驗證入口已配置；個人戰績待來源 |

這五條路徑目前完成各自 LIFF SDK 初始化與共同登入驗證，成功後均到登入驗證頁。
**不可把四條新增路由當作四項業務已完成，沒有新稿件／排班寫入或檔案接收端點。**
缺少某入口的 LIFF ID 時回 503，不拿另一個 app ID 假裝該入口已設定。
所有五個 app ID 都參與 session context，切換設定會使舊登入／challenge 失效。

使用者核准只 GET `https://ppbaos.com/liff_*.html` 與引用 JS，不登入、不執行腳本、
不向舊接口 POST。本環境實際嘗試 GET liff_login.html 得到 Cloud proxy CONNECT 403，
HTTP code 000，尚未取得 HTML。既有受控 ui_source catalog 明確排除 LIFF，不擴權或改 IAM。
待使用者提供唯讀 HTML／JS 擷取後，再對照以下已提供的接口名稱；目前沒有臆測回傳欄位：

| 舊頁／接口線索（來自使用者，尚未讀到 JS） | 待推導／確認 |
| --- | --- |
| liff_login.html → User_Liff_linelogin | 工作台跳轉契約、成功／未綁定／失敗行為；只讀前端，不送舊 POST |
| liff_schedule.html → getVideoSchedule、getScheduleList | 查詢條件、日期／時區／排序、當班與代班可見範圍、影音班表欄位 |
| liff_upload.html → getAnalystData、uploadPick | 指派／稿件鍵、短文與推薦必填項、修改期限、可否重送、成功／錯誤 payload |
| liff_longtext.html → getLongTextSchedule、getLongTextContent、uploadLongText | 長文來源／歸屬鍵、版本／修改流程、docx／odt／pdf 格式、大小、文字／圖片保留及解析失敗契約 |
| liff_stats.html → getAnalystStats → analyststatsLiff | 月份／勝率／BONUS／歷史等欄位與口徑、導覽及是否含私有其他分析師資料 |

後續業務必須使用驗證後的分析師 session，所有權、active 指派、版本、匯入歷史、
WP 已發布／待查鎖及稽核交易仍要保留。不可呼叫管理員 Controller 偽造後台帳號、
不可將分析師 ID 填入 account FK，也不可直接照抄舊 SQL。文件格式支援須另做有界解析
與內容驗證；目前沒有藉讀取 zip/pdf 或上傳原檔執行任意程式。
