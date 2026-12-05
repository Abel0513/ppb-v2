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
| LIFF Endpoint URL | `https://v2.csdatw.xyz/liff/analyst` |
| LINE Login 入口 | `https://v2.csdatw.xyz/auth/line` |
| 登入驗證頁 | `https://v2.csdatw.xyz/analyst` |
| scope | `openid profile`；不要求 email、chat_message.write 或好友／推播權限 |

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
- `PPB_LINE_LIFF_ID`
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

LINE Login 驗證 state（10 分鐘、一次消耗）、nonce、PKCE S256；所有 ID token 都由
LINE verify endpoint 驗簽，再檢查 issuer／audience／exp／iat／subject。
LIFF SDK 沒有本系統可指定的 nonce，改以框架 CSRF 加一次性 session challenge 保護 POST，
不信任 decodeIDToken／前端 userId。session 只存分析師 ID、realm-bound HMAC 與一小時期限，
不保存 LINE token，不建立 ppb/web 後台登入；每次重新檢查綁定、active 與 allowlist。

## 發布與回復邊界

維持 Draft；無合併、部署、正式遷移／資料寫入、OA 設定或 LINE 發送。
新表僅 FK 到確認為 V2 的 ppb_analysts，沒有舊 schema FK。MySQL DDL 自動提交，
部分失敗須依既有 ledger／備份回復流程，不自動 down/drop 或盲目重跑。
應用回復先關 feature flag／重建設定快取；獨立表及正式 line_id 都保留。
首次真實 OA 驗收仍需設定、migration 核准與受控測試綁定，此批未冒稱已驗收。
