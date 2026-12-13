# 分析師 LINE 管理（D1–D5）

本頁為業主指定的 V2 管理功能，不是聲稱舊系統已有的後台介面。
`line-binding-spec.final.txt` 最上方 D1–D5 優先：解除／換綁要做；永不提供完整 ID；本 PR 不匯入舊綁定；主檔手貼仍保留但不可繞過相同閘門。

## 入口與操作

- 「系統設定」→「分析師 LINE 管理」，`GET /admin/line-analysts`；沿用後台版型、表格與手機水平捲動。
- 每個動作首先檢查登入帳號啟用且有 owner 角色。`PpbSecuritySeeder.php:44–45` 證明 owner 同步所有權限，但本頁採明確 owner 檢查，不另疊一般帳號管理權限。
- 總覽包含停用者，依姓名搜尋、綁定狀態篩選、每頁20筆。測試與正式綁定分開計算，另顯示正式欄位「有／無」。
- 私訊／follow 的既有流程僅建立加密待綁定紀錄；從目前 realm 的待綁定清單選既有啟用、allowlist 允許且未綁定的分析師。暫用名稱要填正式姓名，絕不因此建立分析師。
- `POST contacts/{contact}/bind`、`POST {analyst}/unbind`、`POST {analyst}/swap`：CSRF、20/min、版本 token、交易鎖、固定衝突代碼。解除與換綁須確認；換綁來源只能是待綁定列，前端不能自報 LINE ID／hash／provider／channel。
- 舊 `/admin/analysts` 待綁定 UI 與路由移除，避免雙入口。沒有 reveal 或刪除綁定路由。

## 隱私與資料保存

所有列表、選項、表單、錯誤與分頁只輸出遮罩：前4＋`…`＋後4；不足12字元為 `••••`。不提供完整顯示。顯示名稱若含格式正確的 ID 也遮罩；分頁只攜帶已驗證且已遮罩的篩選條件。GET 回應 `no-store, private`。

正式解除將 `ppb_analysts.line_id` 設 NULL，原 LINE 在目前 realm 的待綁定列重新成為 pending。測試解除不刪原列：將 `revocation_key` 設為該列自己的 id，並記 `revoked_at`；原 user_hash／analyst_id 不變。有效列為 revocation_key=0，仍具 provider/channel/user 與 provider/channel/analyst 唯一性。lookup、session 重驗與待綁定排除均只採有效列。

每次綁定、解除、換綁及主檔手貼均在同一交易寫入 `ppb_line_binding_history` 與 `ppb_auth_audits`。歷史只有 analyst_id、actor_id、action、mode、realm_hash、old/new_user_hash、created_at；不存姓名、明文 ID、token、secret、IP或 user-agent。稽核失敗整筆回滾，SQL 例外不向外串接含參數的原始訊息。

部分早期測試綁定只存 HMAC、沒有加密原始 ID，無法憑空還原。解除仍保留原綁定列與歷史，但不新增空身分待綁定列；flash 提示重新私訊，新 webhook 收到合法身分後才建立可還原的加密待綁定資料。沒有猜 ID，也沒有以 hash 當成可綁定身分。

## 正式寫入閘門

`PPB_LINE_ADMIN_PRODUCTION_BIND_ENABLED` 預設 false；不改任何其他旗標預設值。

正式 bind／swap／手貼需要：production、LinePolicy ready、目前 provider/channel 與正式 pin 相符、Messaging channel／destination 正確、allowlist、啟用分析師、歷史 schema 就緒、`ppb_analysts_line_id_uq` 已存在。只接受 `^U[0-9a-f]{32}$`。身分來源是解密後再驗 HMAC 的待綁定列（手貼欄位則由 owner 明確輸入）。以 BINARY 比對確認全表不重複，資料庫唯一鍵防併發；衝突回 `LINE_PENDING_BIND_CONFLICT`。

正式解除也要旗標、realm 與歷史就緒，但不要求唯一索引：只移除指定列的值，不會新增重複，可供後續處理既有異常。正式旗標關閉時列表可讀、所有正式寫入拒絕 `LINE_PROD_BIND_DISABLED`。索引缺少的新增／換綁拒絕 `LINE_UNIQUE_INDEX_REQUIRED`。

正式唯一寫入方法 `LineBindings::bindProduction()` 用 `DB::table` 寫 line_id；自動填 line_name 只在目前為 NULL／空字串時做。lookup 本身仍唯讀；test 不寫正式欄位，production 不新增測試綁定。

主檔手貼 line_id 欄位保留但不預填明文；旁邊顯示遮罩。空白代表保留現況，解除走專用確認動作。非空手貼必須是 owner 且走相同正式旗標、唯一性、allowlist、歷史與稽核交易；測試模式不允許用這個欄位寫正式綁定。原 line_name 元資料編輯權限不擴大。非 owner 不輸出可送出的 line_id input，只顯示遮罩與「僅 owner 可修改」；owner 在模式／旗標／schema 閘門未就緒時 input disabled 並顯示中文原因。

R1 手貼送出前先唯讀檢查 owner、模式、旗標、索引、歷史 schema、格式、名單、啟用狀態與重複；失敗以302回原表單及 errors.line_id 固定中文訊息，其他本次修改不儲存，但保留使用者輸入。line_id／line_name 不回填到 old input、session 或 log。交易內仍重驗，競態造成的固定拒絕同樣回表單並完整回滾，不用預檢取代鎖或唯一鍵。新增分析師尚無 ID 的 allowlist 檢查仍在交易中取得 ID 後重驗，失敗不留下新分析師。

## Candidate migrations／回復

`release.json` migrate 維持 false；合併、部署後不會執行這兩份 gated migration，本 PR 不執行正式 migration。未來 migrate 改為 true 時，000029 與000030 會一起成為待執行項；執行前必須先確認正式 ppb_analysts.line_id 無空字串、無重複值。

| 檔案 | 內容與閘門 |
|---|---|
| 000029 | 先 SELECT 檢查空字串與非 NULL 重複，發現就丟 `ANALYST_LINE_ID_DUPLICATES_PRESENT`，不清理資料；乾淨才建立正式 line_id unique。 |
| 000030 | 新增歷史表；為測試綁定新增 revocation_key／revoked_at，將原兩個唯一索引改成含 revocation_key 的有效綁定唯一索引。沒有資料 UPDATE／DELETE／匯入／回填。 |

000030 的既有表 schema/index 變更是 D2「可重新綁定且不可刪歷史」所需：原永久唯一鍵會讓已解除的 LINE 無法重新綁定。bindTest 保持 insert-only；只有明確解除動作退役舊列。舊 schema 尚未套用時登入 lookup 仍可讀；本頁綁定、解除、換綁（含測試模式）全部停用，顯示「綁定歷史與軟解除 migration 尚未就緒」。

R2 `ppb:line-bind-test`：000030 歷史表存在時，同一交易新增 test binding、history（action=cli_bind、actor_id=0 表示 CLI、mode=test、realm_hash、new_user_hash）及 audit（event=line-admin:cli_bind#分析師ID；account_id=NULL，避免指向不存在的後台帳號外鍵）。沒有明文 ID，稽核失敗連綁定與歷史回滾。000030 不存在時保留既有 CLI 行為，僅新增獨立測試綁定；不假設歷史表已可用。

兩份 down() 均拒絕自動回復（`ANALYST_LINE_ID_UNIQUE_ROLLBACK_REQUIRES_REVIEW`／`LINE_BINDING_LIFECYCLE_ROLLBACK_REQUIRES_REVIEW`）。閘門需備份與人工審查；MySQL DDL 不是整體交易，若中途失敗須審核 schema 後恢復，不能盲目 down 或重跑。程式回退亦須考量已軟解除資料，不得直接讓舊版忽略 revocation_key。

## 舊證據與刻意差異

來源為業主提供 `line-binding-old-findings.md`（F），原始查證包不提交。

| 規格／來源 | V2 實作 |
|---|---|
| F §1.1，PIP:418–420：舊 pay_analyst_profiles.line_id，無 unique | 正式 ppb_analysts.line_id；lookup 唯讀、管理寫入唯一索引閘門。 |
| F §1.2／§3，PIP:425–430：舊自動建立暫存分析師 | D1 刻意不同：沿用加密 pending，不新增分析師。 |
| F §1.3／§6，PIP:266–268：暫用名阻擋 | 保留 webhook 訊息；管理綁定時要求正式姓名。 |
| F §1.4：舊 saveLine 不寫 DB | 本頁不仿造未證實的 LIFF 自助綁定。 |
| F §2／§4／§5.1：證據範圍沒有管理／解除／換綁／啟用介面 | 總覽、owner、遮罩、旗標、歷史為業主指定新功能，無證據處不捏造舊 UI。 |
| F §1.5／§4，PIP:427、analystlist.tpl:255：列表只有 line_name | D3 永不顯示完整 ID；僅空白時自動填 line_name。 |

舊實際綁定筆數、Provider 是否與 V2 相同、未提供檔案中的其他管理方法均未核對；本 PR 不探測、不匯入，cutover 另案。沒有新增 LINE API、舊 DB、WP 或 OA 設定動作。

## 可重跑驗證

- `LinePendingContactsTest` 原案例移至新 owner 路由：realm、版本、HMAC、暫用名、無效身分、稽核失敗回滾、CSRF、不洩漏。
- `LineAdminReviewFixTest`：R1 九種預檢失敗逐項驗302／errors.line_id／原表單內容／DB不變／response-session-log無ID，另驗新增表單、交易內競態回滾、非owner無input及owner disabled；R2 CLI歷史／稽核、失敗回滾與舊schema相容；S1 hash-only解除不新增空待綁定。
- `LineAnalystAdminTest`：總覽／遮罩／角色／停用／正式旗標與索引／allowlist／模式隔離／綁定解除換綁歷史／session 撤銷／主檔手貼／節流。
- `LineBindingsMysql57Test` 保留原正式唯讀與測試 realm 唯一性案例；`LineBindingAdminMysql57Test` 新增真實 MySQL5.7 utf8mb4 varchar255 unique、多 NULL、preflight、軟解除、兩個 session 唯一鍵等待與 1062 衝突。
- `AnalystMasterMysql57Test` 保留既有主檔、薪資、權限、SQL／稽核失敗案例，改用 synthetic canonical ID 並經新 owner 閘門；`SidebarNavigationTest` 鎖住 owner 專用入口與 active。

SQLite 僅記憶體；MySQL 使用既有 DisposableMysql57 的 network=none／tmpfs／socket 隔離容器、既有 mysql schema，測後 guardian 銷毀。不建立新 DATABASE、不存持久測試表、不連正式端點。
