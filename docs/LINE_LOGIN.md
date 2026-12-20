# 分析師 LINE Login／LIFF（PR #163，預設關閉）

> 2026-12-11：舊站唯讀稽核 v8 與業主 D8／D13／D15／D16 已取代下方歷史交接中矛盾的規則。完整來源、18 項對照、Expert 新表與回復方式見 [VERIFIED_LEGACY_PARITY.md](VERIFIED_LEGACY_PARITY.md)。000024 僅 create-only、不回填，release migrate 仍為 false。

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
| `/liff/analyst` | `PPB_LINE_LIFF_ANALYST_ID` | 登入後 V2 工作台入口（佔位），完整工作台／廣播另批 |
| `/liff/schedule` | `PPB_LINE_LIFF_SCHEDULE_ID` | 本人近期／未來班表、已上傳徽章、推薦／短文／長文、已對應本人的影音週卡 |
| `/liff/upload` | `PPB_LINE_LIFF_UPLOAD_ID` | 短文／推薦、BONUS／代班、同場序號、推薦玩法；本人非長文及他人開放的短文／BONUS 指派 |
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
| User_Liff_linelogin | LINE verify/profile + server session；舊 redirect 已確認 /User_Liff_dashboard.html；V2 固定 /analyst 工作台佔位入口 |
| getVideoSchedule／getScheduleList | 讀 V2 games/assignments/submissions、evaluation_videos；只按本人 guest key／已核對映射；自台北今天零時起算 31 天，主持／剪輯身分不擴張可見範圍 |
| getAnalystData／uploadPick | pick_id 在 V2 指 ppb_assignments.id；推薦與短文非空、原有 3000／60000 字上限，POST `/liff/upload` |
| getLongTextSchedule／getLongTextContent | 只讀本人 long 指派及本地 analysis_text；GET `/liff/longtext/content/{assignment}`，拒絕 url，不做 HTTP |
| uploadLongText | POST `/liff/longtext`，text/file 二擇一，伺服器抽取純文字 |
| getAnalystStats／analyststatsLiff | 舊績效明細及月份入口須有有效 LINE 工作階段且公開 ID 屬於本人，或以具 evaluations.view 的後台帳號登入。未授權回 403 |

## 舊規則對照表（後端副本優先，取代先前保守預設）

2026-12-06 使用者另提供 `old-liff-source-redacted.zip`，只讀本地兩支副本；
不將副本或塗銷憑證提交 repo，不連舊主機／舊庫／WP，不恢復 [REDACTED]。

| 後端副本 | SHA-256 |
| --- | --- |
| Line_LiffController.php | `7b82f26c00a999c737f3319b79df92f75088de6dd86e9bebf262e4688ac02b54` |
| User_LiffController.php | `87c72f7b30f6335af7937c7c54f570461cf75770cd7522339d927f6ab3b93bc4` |

| 原碼方法／規則 | V2 實作 |
| --- | --- |
| getAnalystData | LLF:173–179：本人 pick/bonus、is_substitute=0、推薦時間 ≥ server now−1h，沒有 24h 上限；開放及已完成代班均不列入 LIFF 短文清單。短文端點只接 pick/bonus；開賽後仍禁止。 |
| uploadPick | 在上列時間窗內可覆寫 submitted／approved／退回稿；POST 在 game→assignment 鎖內重新驗時間／身分／版本。WP 的編號鎖不再充當禁止改稿的條件，原編號鎖不解除。 |
| 開放代班／recordAbsence | 開放只看 open_substitute 或 legacy_is_substitute=1，不查出勤。私訊短文可列入本人已開放場次；LIFF 短文不列代班。代班投稿後改歸投稿人，短文／BONUS 由他人接手時才將原負責人的出勤改為 2，本人補交保留既有紀錄；同交易保留事件與原始版本。 |
| getScheduleList | 本人、非開放，推薦時間 ≥ now−1h，未來無月份／24h 上限；已接的代班場次保留在代班者班表並標【代班】，修正舊站消失 BUG。 |
| getVideoSchedule | **原碼實際是今天至本月底、只比對 guest1/2/3**；切換前第 2 批調整為台北今天起 31 天，跨月仍可查看本人來賓班表，不顯示本月已過日期或只任主持／剪輯的場次。 |
| getLongTextSchedule／uploadLongText | 本人 long、推薦時間 ≥ now−1h，無未來上限、不列別人開放的 long；只接 long，送出重驗下限與開賽時間，更新同一已驗證的 WP post ID。 |
| checkShortTextWithGPT | 五項原 prompt；只存 typo／tone，任一欄不合規則整組改用 20／10，低分不擋稿。LIFF gpt-4o、私訊 gpt-5.4，timeout20；以正文 SHA 防止分數寫入較新的稿件。旗標預設關。 |
| publishPost | 獨立預設關閉的 WP flag；沿原 clone-from-template 契約（20855、category117、tags145/151/119），伺服器作者欄位，原段落／標題／推薦樣式經轉義。只在 production realm 運行；首次建 V2 文章，重送帶同一已驗證的 target_post_id。 |
| getAnalystStats | 這支方法**只回 analyst_id/name**，計算仍在未提供的 AdminSchedule::analyststatsLiff；V2 續用既有 EvaluationPerformance 本人摘要，不冒稱已完整還原另一支頁面。 |
| User::linelogin | 原成功導向 /User_Liff_dashboard.html；V2 導 /analyst，顯示「分析師工作台」佔位與四個入口，無廣播／世足寫入。 |

### 保存、外部功能與安全差異

新增 create-only migration **000021** 建 `ppb_line_manuscript_states`，只保存 V2 開放代班、
來源對應、正文 SHA、GPT typo/tone、WP 處理狀態與 V2 發布 ID；不改既有表結構、不回填舊庫。
管理端賽事詳情新增「開放代班／取消開放」：schedules.manage＋既有登入／啟用／HTTPS／CSRF＋版本鎖。已有投稿或已被接者不可切；每次轉換寫 schedule_events，不接受前端改作者。
舊已匯入 sentinel1 僅在推薦時間 ≥ now−1h、來源作者不是歧義 id1，且 V2 出勤對 legacy1（含映射後 v2 主體）有一致的出席正證據時才辨識為開放；缺資料、缺席或豁免等不確定情況皆非開放。可信管理端的明確 metadata 不受舊哨兵猜測影響；領取後關閉，不改 archive。
V2 匯入稿可被覆寫，但保留來源連結與原作者對應證據，local evaluation 只計新版、不重複計舊快照。
正式 LINE 綁定不變，account FK 一律 NULL，不把分析師 ID 當成後台帳號。

UUID 收據按 game 序列化，綁 actor／assignment／內容／版本；同內容重播不重寫。
一般覆寫仍需最新版本，防止兩個頁面互相蓋稿；取消／停用／歸屬衝突／重複稿件仍拒絕。
稿件、代班、缺勤、metadata 與 schedule_events 同交易；稽核失敗全部回滾。
不把正文／推薦或任何 token 放入事件／日誌；前端 line_id／analyst_id／author_id 禁止寫入。
getLongTextContent 只讀本人本地純文字，不取前端 URL。Blade／Js::from／textContent 轉義保留。

GPT／WP flag 關閉時只存 V2，畫面與 JSON 明示 **待發布**。test realm 即使誤開兩旗標、
誤放正式設定也**不讀取外部服務憑證、不發 HTTP**；test OA 階段只驗 V2 保存，無正式金鑰／WP 呼叫。
production 也必須符合 pinned LINE realm、active／allowlist；兩外部開關各自獨立，缺設定則維持待發布。
本輪全部外部測試使用 Http fake／synthetic 設定，沒有實際 GPT／WP／LINE 發送。

WordPress adapter 只接受固定正式 HTTPS host，禁止 redirect，TLS 驗證不關閉；
不採舊碼的關閉 TLS、任意 author_id 或任意 URL。**不採用舊 WP post ID／候選／文章 URL**，
只重用本 adapter 已驗證的 ID。長文建文前在同一交易的 `line.publish_started` 事件保存指派 ID、`wp_request_id` 和實際 slug（如 `1231_L01`）。
首次 publish 的 author 使用 ppb_analysts.author_id；回應後驗證 posts/{id} 的 publish／author／ID，
再走既有 VerifiedWpRecorder 保留不可逆編號鎖。處理中建立 uploading 收據阻擋改號；
逾時／回應不符停在 uncertain（畫面「發布待核對」），不自動再建文章。
`ppb:line-expire-processing` 將指派稿件 updated_at 超過 15 分鐘的 processing 改 uncertain、寫事件。Expert 與獨立長文依遠端 ID 分流處理，
由[寶塔計劃任務](BT_CRON.md)每 5 分鐘執行。逾時檢查不依賴 LINE 功能開關，不呼叫外部服務。
管理端「核對並重設」只讀取 WP。已有文章 ID 時按 ID 查詢。未知 ID 時依賽事、指派與請求 ID 取回原 slug，
以 `status=any`、`context=edit` 查詢 posts，不重算日期或流水號。只有未保存 slug 的舊請求才查 `v2-line-{assignment}`。
必須找到唯一且 ID、作者、發布狀態與查詢條件相符的文章，才採用 ID、鎖號、標記 published 並結清占位列。
空結果、遠端錯誤、草稿、作者不符或多筆候選均無法證明發布結果。保留待對帳請求，請人工核對，勿重複建文。
核對前後驗版本，提交順序 scope→game→assignment→state。
uncertain 重送稿會回 pending，但未結清的請求仍阻擋再次發布與整場刪除。對帳未確認時回到 uncertain。
Expert 處於 processing 或 uncertain 時不可編輯賽事、改稿或換人。
晚到的舊 worker 不得覆蓋逾時／已核對的新狀態；不把外部 HTTP 放進可重試 DB transaction。

原碼 `gptAdjustment` 的長文校正／標題／連續英文後附翻譯／末尾推薦格式也已接成第三個
獨立開關 `PPB_LINE_GPT_ADJUSTMENT_ENABLED`（預設關）；只在 production 且 policy ready 時依路徑啟用；私訊收稿與發布各一次、LIFF 一次，V2 原稿不被改寫。使用獨立 model 設定、預設 gpt-5.4，timeout120；非200／缺content回原文，不做0.6–1.6或10%行數防護，仍保留文字上限與轉義；WP 標題以移除標籤／合併換行的純文字傳送，保留 A&B，不做第二次 HTML 跳脫。
此旗標和短文評分互不代替；test 模式這三個效果旗標全開仍不呼叫 WP／GPT；LINE 傳訊另受第5步的獨立閘門控制。

覆寫已核准稿維持既有合法 `submitted` 待核稿流程，保留 reviewed_at／reviewed_by／原意見；
管理端狀態顯示「需重新核准」，另寫 line.reapproval_required 事件，不新增不被現有核稿器接受的狀態碼。
效果層收到伺服器的送出類型，並再次檢查 submission.kind 與 assignment.kind 都為 long 才能發 WP。
已存稿後的效果層例外只寫固定脫敏事件，回200＋publication_status，不將原始 exception／請求內容放入 log。

ScheduleManager 的 assignmentHistory／attachedHistory 現在認得 open 或 wp_status≠pending 的 LINE 狀態，
友善拒絕刪除；取消開放後完全空白的 pending metadata 可在同交易清除後才刪指派，避免 FK 500。
NativeAttribution 共用作者／原指派映射及 game＋原主體＋submission 精確豁免判定，
供 EvaluationService::nativeRows／nativeRecent 與 AnalystPortal::stats 使用。只有第9項要求的
V2 豁免一致性修正；勝敗公式、戰績版面與舊歷史不改，不宣稱已完成舊站數字對帳。

統計最多 2000 筆、影音最多50筆，超限明確拒絕而非截斷；班表與長文清單無未來時間上限。
統計僅 V2 已有資料；不因本次原碼取得而冒稱舊歷史覆蓋已完整。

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
- `PPB_LINE_GPT_SCORING_ENABLED`
- `PPB_LINE_GPT_API_KEY`
- `PPB_LINE_GPT_MODEL`（舊設定保留；本輪評分改以下兩個分流設定）
- `PPB_LINE_GPT_SCORING_LIFF_MODEL`
- `PPB_LINE_GPT_SCORING_MESSAGE_MODEL`
- `PPB_LINE_WP_DELETE_ENABLED`
- `PPB_LINE_GPT_ADJUSTMENT_ENABLED`
- `PPB_LINE_GPT_ADJUSTMENT_MODEL`
- `PPB_LINE_WP_PUBLISH_ENABLED`
- `PPB_LINE_WP_SITE`
- `PPB_LINE_WP_USER`
- `PPB_LINE_WP_APP_PASSWORD`

## 剩餘未知／未取得現場證據

1. 副本沒有應用層大小／字數上限；舊 PHP／Nginx 的生效上限仍未知。V2 保留安全限額 5 MiB／60000 字、純文字、不保留圖片／富格式、無 OCR；不得把此限額說成舊碼規則。
2. AdminSchedule::analyststatsLiff 的完整 controller/view 未提供，完整個人戰績明細與版面仍未知；本批是 V2 摘要。
3. WP clone-from-template 接收器／模板與正式整合權限、實際 API 回應（post_id 型別等）尚未驗收；目前只有來源契約與 fake 測試。正式舊文章沿用須另有受控來源與權限，不從 legacy URL 自動採用。
4. V2 FPM 生效 upload_max_filesize／post_max_size 與 PDF 工具沙盒能力仍缺現場收據（見下節）。

已確認的時間窗／截止／重送、代班缺勤、影音日期與角色、登入 redirect 已從未知清單刪除。
完整工作台與即時廣播依本輪指示留到下一輪，不列為未知。

## 驗證、遷移與回復

負向認證測試改為每案例獨立 data provider／新 Http Factory，直接斷言固定拒絕原因與
實際 HTTP 次數，未攔截 HTTP 例外不能冒充預期失敗。包含 scope／expires／aud／nonce、
state／challenge、失敗時一次消耗、session 每次重驗／context 與 home 逾時。
關鍵檢查另以逐項刪除的 mutation run 驗證必須變紅（結果與 CI 見 PR）。
業務測試以真實隔離 MySQL5.7.44 與 session TEMPORARY tables 驗證 HTTP、本人範圍、
CSRF、版本、重播、時間窗邊界、期限內覆寫、代班缺勤、V2 archive 不變／不重複計入、WP 同 ID 更新／不確定結果停送、稽核回滾與正式綁定不變。
文件測試包含實際 DOCX／ODT／TXT／PDF、XXE／zip 展開／大小／類型拒絕。

feature flag 預設關，release.json 維持 migrate=false，000020／000021 都須原備份／metadata／ledger／
核准閘門，本批沒有正式 DDL、資料寫入、部署、OA／LIFF／舊程式／舊庫／WP／Cron 操作。
正式切換只改設定與既有 config cache 流程，直接沿用 V2 line_id。回復先關旗標，
保留新綁定表與既有稿件／收據，不自動 drop／down。保持 Draft。

## 開旗標前追加審查（本 PR 不開旗標）

### Session 拒絕與獨立節流

`LinePortalSessionTest` 使用 **SQLite :memory:**、真實 LineBindings／LineSession，不需 MySQL。
三個業務端點逐一驗證：無 session、逾時、錯 user_hash、錯 context、篡改為其他 analyst_id、
測試綁定已刪、分析師已停用。每案例要求 403、精確 reason、兩張業務表快照完全不變，
且沒有任何針對 submissions/events 的 INSERT/UPDATE/DELETE（包括後來 rollback 的 SQL）。
帶 analyst_id／line_id 的有效 session POST 也會被明確拒絕，不能改變寫入對象。
實際移除 PpbLineAnalyst 驗證的 mutation 結果與 CI 連結列於 PR。

節流分為兩個獨立 named limiter，不會互相耗用額度：

| 範圍 | 配額／鍵 |
| --- | --- |
| `/auth/line*`（含 LIFF 驗證 POST／登出） | 共用 20 次／分鐘／IP |
| `/liff/*` 的頁面、上傳、內容及 `/analyst` | 已驗證綁定的 analyst_id：共用 120 次／分鐘；無有效身分：60 次／分鐘／IP |

Portal limiter 只用 LineSession 驗證後的 ID 作鍵，不信任 session 中裸 ID／前端 ID，
也不授予 controller 權限；業務路由仍須 PpbLineAnalyst，內容與上傳仍不允許匿名。
旗標關閉時 limiter 不查綁定。測試包含五頁＋上傳正常通過、120／20／60 邊界、
同分析師換 IP 不能繞過、同 IP 的另一分析師獨立配額、認證與 portal 互不耗用。

### Office XML 與 TEXT 稽核相容

`DOMDocument::loadXML` 成功後仍檢查 `$doc->doctype !== null` 並拒絕；byte regex 只是前置檢查，
不當作完整防線。同一個含 DOCTYPE／ENTITY 的 document.xml 以 UTF-8、UTF-16LE、UTF-16BE，
每種各有／無 BOM 都須拒絕；即使未引用 ENTITY、內容本身是可用文字也不能通過。

MySQL fixtures 的 ppb_schedule_events.detail_json 已與正式 migration 對齊為 **TEXT**。
收據查詢使用 JSON_VALID + CASE：無效 JSON 改以空 JSON 物件參與 JSON_EXTRACT，
不依賴 WHERE 條件的求值順序。包含同 game、同事件名稱但非 JSON 舊內容的回歸，
舊文字保持原樣，不轉欄、不修舊事件、不修改 migration。

### 部署前必要檢查：目前正式 FPM 值未確認，不能視為 PASS

本輪沒有正式伺服器存取／修改。repo 的 `ops/deploy/isolation/units/php-fpm.conf` 是
受雜湊保護的固定 bootstrap 樣板，沒有 upload_max_filesize／post_max_size 設定；
也沒有可證明現場 php.ini／pool override／.user.ini 最終值的收據。
本 PR 不修改已釘選特權樣板／SSM 或現場 FPM，避免破壞既有 R2／policy 雜湊。
因此 **實際上傳限制未確認，是開旗標前阻擋項**，不是已完成現場驗證。
如需調整，須由管理者按既有固定工具／特權變更審查對齊 V2 專屬設定，不改舊 pool。

核准部署前，管理者須以既有受控、owner-only 診斷通路，在**實際 V2 PHP-FPM pool、
同一請求目錄／.user.ini／沙盒限制生效的環境**執行下列有界檢查。不得新增公開 phpinfo
或未授權診斷頁；單獨 `php -i`／CLI 的值不能當 FPM 證據。檢查只回傳白名單能力值，
不可輸出 .env、完整 ini／環境、secret、token、session 或任意伺服器檔案。

```php
$upload = ini_parse_quantity((string) ini_get('upload_max_filesize'));
$post = ini_parse_quantity((string) ini_get('post_max_size'));
$pdf = (string) config('ppb_line.pdftotext_binary');
$prlimit = (string) config('ppb_line.prlimit_binary');
$checks = [
    'same_fpm' => PHP_SAPI === 'fpm-fcgi',
    'file_uploads' => filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOLEAN),
    'upload_bytes' => $upload,
    'post_bytes' => $post,
    'upload_at_least_5_mib' => $upload >= 5 * 1024 * 1024,
    // Exact 5 MiB files also need multipart/form fields/CSRF overhead.
    'post_with_multipart_headroom' => $post === 0 || $post >= 6 * 1024 * 1024,
    'zip' => extension_loaded('zip'),
    'dom' => extension_loaded('dom'),
    'mbstring' => extension_loaded('mbstring'),
    'fileinfo' => extension_loaded('fileinfo'),
    'proc_open' => function_exists('proc_open'),
    'pdftotext_executable' => str_starts_with($pdf, '/') && is_executable($pdf),
    'prlimit_executable' => str_starts_with($prlimit, '/') && is_executable($prlimit),
];
$required = ['same_fpm','file_uploads','upload_at_least_5_mib','post_with_multipart_headroom',
    'zip','dom','mbstring','fileinfo','proc_open','pdftotext_executable','prlimit_executable'];
$checks['result'] = count(array_filter(array_intersect_key($checks, array_flip($required)))) === count($required)
    ? 'CAPABILITIES_PASS_VERIFY_FIXTURE_NEXT' : 'BLOCKED';
echo json_encode($checks, JSON_THROW_ON_ERROR);
```

建議 V2 有效限制為 upload_max_filesize 至少 **5M**、post_max_size **8M** 或更高，
至少須保留 multipart overhead；post_max_size=0 是 PHP 的不設上限，須另核對外層 body limit。
另核對 V2 Nginx／代理 request body 限制；本輪不修改它們。
必要擴充：zip、dom、mbstring（另依賴 fileinfo）；工具：pdftotext、prlimit，並允許有界 proc_open。
FPM 樣板現有 open_basedir 不含 /usr/bin；不能假設 CLI 可用就代表 FPM 可用，
也不可為工具任意放寬整個 /usr 或移除限制。工具位置／精確權限如需調整另走審查。

能力檢查通過後，還須在同 V2 身分與沙盒用核准的非業務 fixture 驗證：5 MiB 上傳能通過
傳輸／PHP 邊界、稍超過上限被拒、TXT／DOCX／ODT／文字 PDF 實際解析、受限程序與
逾時／記憶體／輸出上限有效。原檔不公開留存，不做正式業務寫入，不呼叫舊站。
這些現場收據未取得前，不開旗標；本 PR 的 CLI／CI 測試不能代替上述 FPM 驗證。

本輪 1–9、a–e 與回歸測試對照見 [LINE_PARITY_FIXES.md](LINE_PARITY_FIXES.md)。

### 2026-12-09：接上 main 與發布前修正

以 merge commit 將 main f943499 接入既有 codex/v2-line-login，不重寫既有分支歷史。
main 的 #164 GameController、games-form、MatchFixtureParityTest 與對照文件，以及
ops/legacy-readonly/request.json 與 main 完全一致；沒有重新執行任何唯讀查詢要求。

* 發布標題只移除完整 HTML 標籤，保留純文字比較符號 `<`、`>` 與 `&`，不再用
  strip_tags 截斷未閉合的 `<` 尾段；本文原有轉義不變。
* 「核對並重設」已有 wp_post_id 時改按該 ID 唯讀核對，允許已改 slug 的同作者文章；
  404、空回應、不同 ID／作者／狀態均拒絕，既有編號與占位列保持不變。
  僅沒有編號時才按固定 slug 搜尋；HTTP 前後仍驗 revision，避免併發變更被覆蓋。
* 更正上一輪誤修：LIFF AnalystPortal::stats 完整恢復 9891de7 的查詢與近十場／連續
  結果計算，不加三個月日期限制；畫面不再標示該限制。原本的 2000 筆保護仍保留，
  本輪沒有藉由截斷歷史去迴避它。LineStatsHistoryTest 證明 2020 年紀錄仍計入近十場
  與最多二十場的連續結果，而所選月統計保持原規則。
* 真正修正評鑑 EvaluationService::nativeRecent：保留原本身分、結算、稿件、作者與
  豁免條件，以及 recommended_at DESC／submission id DESC 排序。改以同一排序的
  雙欄游標每批讀 500 筆，每批作相同代班／豁免判定，累積 20 筆合格近況即停，
  不足則讀到資料結束。不加日期下限，不再因候選資料超過 2000 筆而拋
  V2_RECENT_COVERAGE_LIMIT，不改 nativeRows 的月評鑑範圍或其他上限。
  SQLite 與 MySQL 回歸涵蓋 2002 筆被排除的代班候選、較早有效紀錄、同時間跨批、
  未滿二十筆及全部不合格的終止；SQLite 另驗豁免保留，MySQL 驗查詢零寫入。
* 推薦時間後管理員切換代班：本輪不新增未經確認的截止規則。已提供的舊原始碼僅為
  LIFF 與登入控制器，沒有管理端開放／取消代班實作，因此不能證明舊管理端禁止此操作。
  舊短文上傳窗口明確包含推薦後一小時；現在開放只改可接單狀態並留事件，不改指派、
  出勤或代班紀錄，實際接單仍在交易內重驗窗口，已有投稿或接單不得切換。
  此操作會影響可接單人選，並非「沒有業務影響」；精確截止政策仍須舊管理端證據或業主
  決議後才能宣稱對齊。回歸測推薦後 30 分鐘只改開放狀態，投稿後不能取消。

開測前限制維持：旗標均預設關、release migrate=false，000020／000021 未執行；
須通過原閘門、部署與環境設定／allowlist／獨立測試綁定，以及上述實際 FPM 能力檢查。
本輪不做上述現場操作。test 模式禁止正式 WordPress／GPT 效果，測試 OA 也不能驗證
正式發布。管理端代班截止與舊戰績數字對帳仍待證據；私訊上傳及待綁定清單不在本輪。

### 第 3 步：官方帳號一對一私訊 webhook（Draft，預設關閉）

入口：`POST /api/line/webhook`，獨立 stateless API 路由，不開放其他頁面的 CSRF 例外。
以 **Messaging API 頻道自己的 Secret** 對原始 body 做 HMAC-SHA256/base64 及恆定時間比對，
再核對 destination／目前與正式 Messaging channel 的隔離。不是 LINE Login Secret。
錯誤簽章 403，完全不寫入；非 user source（group／room）與不支援事件忽略。
簽章正確的每位使用者每分鐘 120 事件；只有設定的測試 Provider、獨立綁定與 allowlist 可投稿。
請求最多 1 MiB／50 events；不信任訊息中的 analyst_id、line_id、author_id、任意 URL。

新增 create-only migration **000022**：`ppb_line_pending_contacts` 與 `ppb_line_webhook_receipts`。
只交付 migration；須走原閘門，本輪不執行。沒有這兩表時有效請求回 503；旗標關閉回 404。
待綁定保留 realm_hash／user_hash、狀態／時間，另以 Laravel Crypt 加密保存 LINE userId 與
LINE 顯示名稱（line_user_id_encrypted／line_display_name_encrypted）。名稱從固定 LINE profile
API 取得且須核對回應 userId；失敗仍保存加密 ID，名稱留空並可於下次重試。不記 token，
不建立分析師、不寫正式 line_id。follow 可先留紀錄；目前綁定有效且名稱正常時，舊 pending
自動標 resolved，不再阻擋上傳。第3步未含清單 UI；第4步實作見下節。
realm 依 mode／Provider／Login channel／Messaging channel／destination 隔離，改 allowlist 不會
逃過 pending；稿件快取另綁目前 policy context，設定變動會使舊選單失效。
事件收據以 realm＋事件 HMAC 唯一，不存原始事件、reply token、userId 或訊息內容。
已完成的 webhookEventId 重送時略過。處理例外會釋放該次收據並回 503，處理中斷滿 15 分鐘後可由下一次重送接手。須在 LINE Developers 啟用 Webhook 重送，沒有定時主動重播。回覆失敗會記錄狀態與遮罩後的回應，避免因單純通知失敗重做已提交的業務操作。

五個 LIFF 入口的驗證碼依 challenge 個別消耗，每個工作階段最多保留 10 筆、有效 10 分鐘。若 /help 缺必要 LIFF ID，會提示使用者聯繫管理員並記錄缺少的設定鍵。

| 已知規則 | V2 私訊實作 |
|---|---|
| 暫用／待綁定 | 以目前綁定與目前名稱判定，不以舊 pending 阻擋正常綁定。真正未綁定才留待綁定；停用／名單限制／異常綁定回 DENIED，不建立待綁定。 |
| 指令順序 | 首次未綁定只留紀錄／回覆。已綁定者先判三個舊管理指令，再 /help，再暫用名稱「暫存」阻擋，最後「查詢班表」。管理員 user_type=1；「更新官網」、「更新長文」、「代班」提示尚未開放，請改由後台操作。 |
| 字元門檻 | mb_strlen UTF-8：<18 停；<100 且首個非空白行後無分析停；<120 短文；120–199 停；≥200 長文。短文首個非空白行為推薦，其餘為分析，保留原文。 |
| 檔案 | 一律長文；固定 LINE content API、無重新導向／任意網址；串流下載限制 5 MiB，私有暫存隨即清除；docx／odt／txt／文字 PDF 走既有安全解析與 60,000 字上限。 |
| 短文場次 | 私訊本人 pick/bonus：recommended_at > now−1h 且 ≤ now+24h；開放 pick/bonus：只驗嚴格下限，無上限，不排除自己。長文不混入。 |
| 長文場次 | 只含本人未開放的 long，recommended_at **> now−1h**，無上限；不列他人的開放長文。保留已審過的禁止自己接自己開放場次規則。 |
| 選單／稿件 | 加密快取 600 秒，綁定本人／realm／policy，最多每頁 10 場及前後頁，不截掉其餘場次；分頁不延長原期限。選項是不透明隨機碼，不帶分析師／指派 ID。 |
| 選單送出 | 重驗身分、版本、時間窗與開賽；選單600秒。同選項10秒去重；同場長文處理鎖120秒，成功或失敗即解除。 |
| 寫稿／代班 | 沿用 V2 game→assignment→submission 鎖定、版本及事件流程；他人接手才改作者並記原人缺席，本人補交不改出勤；更新已核准稿仍標需重審。LIFF 的既有查詢／時間窗與戰績範圍不改。 |
| 發布／通知 | 保留 PR #167 原文：長文先回「⏳ 分析文上傳中，請稍候...」，完成另推成功文字；只有 WP 回傳的安全網址才附加。test 模式不呼叫 WP／GPT。 |
| test 模式 | 即使誤開效果 flags，仍不呼叫 WP／GPT。第5步允許三個傳訊旗標與 policy ready 皆成立時，只向與正式不同的數字測試 Messaging channel reply／push。檔案只從簽章所屬測試 OA 的固定 LINE content API 讀取；CI 全用 fake。 |

只列新增環境變數名稱，不列值：
`PPB_LINE_WEBHOOK_ENABLED`、`PPB_LINE_MESSAGING_SEND_ENABLED`（均預設 false）、
`PPB_LINE_MESSAGING_CHANNEL_SECRET`、`PPB_LINE_PRODUCTION_MESSAGING_CHANNEL_ID`、
`PPB_LINE_WEBHOOK_DESTINATION`、`PPB_LINE_WEBHOOK_SCHEDULE_KEYWORD`、
`PPB_LINE_WEBHOOK_MENU_KEYWORD`、`PPB_LINE_TEMPORARY_NAMES`（精確名稱以 `|` 分隔）。
沿用 `PPB_LINE_MESSAGING_CHANNEL_ID`、`PPB_LINE_MESSAGING_API_TOKEN` 與既有 Provider／Login
realm、allowlist、GPT／WP 設定。所有金鑰只走環境設定，不能貼到 PR、輸出或日誌。

開測前另需共享且支援原子 add／lock 的快取（不可使用每請求遺失的 array／null store），
HTTPS 指定 host、000022 閘門，以及既有 FPM 上傳／工具能力。新的 API 路由如納入
Laravel route cache，須在核准部署程序重建；本輪不部署、不改 LINE Developers／OA。

**被遮住或未提供，未自行補字／猜規則：** 工作區沒有 PipibaoController::webhood 原文；
2026-12-11 已由舊碼確認 /help、查詢班表與暫存，內建預設已更新；三個管理指令依 PIP 空殼實作回覆，不執行對外更新。舊 Flex 連結仍不在本批。
舊長文整理 helper 的細節未提供，採現有本地安全文字正規化與已審過的發布 formatter，
不呼叫 GPT 猜補。此節的時間窗／字數等規則以本輪使用者明列規則為依據。


#### 第 3 步審查修正：綁定、權限與紀錄分離

LineBindings::lookup 只辨識綁定存在性（unbound／bound／ambiguous／unavailable）；resolve
仍保留原本 active＋allowlist 的登入／LIFF 驗證，不放寬權限。已存在卻失去分析師的懸空
綁定也視為異常綁定，拒絕而不建立新待綁定。已存在且名稱正常的綁定即使暫時停用／不在名單，也會將舊 pending 標 resolved；
投稿資格仍另外拒絕。取消停用／恢復名單後即可重新投稿。
只修改尚未執行的 create-only 000022，沒有新增 ALTER migration 或執行 migration。
LINE ID 與顯示名稱只能在後續授權管理流程解密使用；第3步沒有清單；第4步僅在權限頁解密顯示，回應、
事件收據與日誌均不輸出其明文。加密 ID 已供第4步辨識並測試綁定既有分析師，不能寫正式綁定。
Profile GET 只用簽章驗證過的來源 ID 與環境 token，無任意網址、無 redirect；限時／限大小，
不接受來源自報的 displayName。test 模式仍禁止 WP／GPT；reply／push 依第5步測試頻道與三旗標閘門。CI 的 profile GET
與所有傳訊均 fake，沒有現場 LINE 查詢或發送。

修正回歸包含：綁定後下一則即可選場並存稿；目前仍為暫用名稱時阻擋、改正常名稱即恢復；
停用／名單排除不產生 pending 且恢復資格即可存稿；首次選單關鍵字不得回選單、第二次
已有紀錄才可回；暫用／待綁定不得查班表；加密值可還原且庫內非明文、profile 身分不符／
失敗不採用名稱並可重試；MySQL TEMPORARY fixtures 與更新後 000022 欄位一致。

### 第 4 步（D1–D5 更新）：owner 專用 LINE 分析師管理

待綁定清單已移至 `/admin/line-analysts`，位於系統設定。原 `/admin/analysts` 不再輸出清單，舊 bind 路由移除。每個新 action 都驗證 active owner，不能以 accounts.manage 代替；既有 owner seeder 授予全部權限。

所有 LINE ID 永遠只顯示前4／後4字元，中間「…」；短於12字顯示「••••」。不提供 reveal 路由、按鈕或完整 ID。LINE 顯示名稱 Blade 跳脫，訊息／稽核不含 LINE 身分或姓名；頁面 private/no-store。表單只傳數字 contact／analyst ID、版本 token、必要正式姓名，不接收前端 LINE／realm 欄位。

測試模式寫目前 provider/channel 的 ppb_line_bindings，正式 line_id 不動。新 000030 migration 用 revocation_key=0 表示有效，解除時改為該列自己的 ID 並寫 revoked_at，原 hash／分析師保留；有效唯一鍵仍擋同 LINE 或同分析師重複綁定。沒有 migration 的舊表 lookup 繼續可讀，但新管理寫入會拒絕，不能繞過歷史紀錄。所有 bind/unbind/swap 與主檔手貼寫入皆在交易內記 ppb_line_binding_history，只有雜湊／數字／模式／動作／時間；無明文 ID。

production 清單可讀，但僅在 PPB_LINE_ADMIN_PRODUCTION_BIND_ENABLED=true、policy/realm 就緒、000030 歷史就緒時允許 owner 操作；bind/swap 另需 ppb_analysts_line_id_uq 唯一索引（000029 gated migration）。解除只移除現有值，不需唯一索引；仍要求旗標與稽核。旗標預設 false，不開啟 LINE、LIFF、webhook 或發送旗標。正式綁定由唯一寫入方法 bindProduction，以 DB::table 更新 line_id，line_name 只有原為空才自動補入。lookup 與登入仍只讀。

解除把原 LINE 返回目前 realm 的 pending；換綁先軟解除原列、再綁另一筆待綁定。若歷史測試列只有不可逆 hash、沒有本 realm 的可還原 contact，不新增空待綁定列；flash 提示重新私訊，綁定歷史仍保留；下一次既有 webhook 私訊流程才建立加密資料，不捏造身分。原 LINE 的下一則私訊／session 不可沿用被解除綁定。

主檔手貼欄位保留但不預填完整值，空白表示保留現況，解除走專用動作。非空寫入與本頁同樣要求 owner、production 旗標、policy/allowlist、唯一索引、重複檢查與歷史；既有 line_name 元資料編輯權限不擴大，手貼不新增分析師。非 owner 無可送出的 LINE ID input；owner 閘門未就緒時 disabled。手貼失敗先唯讀預檢、302 回表單及中文欄位錯誤，其他輸入保留但不儲存，ID 不回填；交易內仍重驗並回滾競態衝突。CSRF／20/min 節流／版本／鎖／固定衝突代碼保留；稽核或任何步驟失敗全部回滾。舊綁定匯入本 PR 不做，cutover 另案核對 Provider。

新 migration 只提交候選檔，release.json migrate=false，部署仍須原備份／migration gate，不自動執行。未更動舊系統、正式 OA 設定、LINE API、Cron、PPB_AUTO_DEPLOY 或任何正式資料。詳見 docs/LINE_ANALYST_ADMIN.md。

### 第 5 步準備：測試官方帳號傳訊閘門

只調整 LineMessaging::maySend，不更動私訊解析／選場／保存、待綁定管理、LIFF、
WordPress／GPT adapter、設定檔預設值或 migration。

reply 與 push 均必須同時有 PPB_LINE_LOGIN_ENABLED、PPB_LINE_WEBHOOK_ENABLED、
PPB_LINE_MESSAGING_SEND_ENABLED，且既有 LinePolicy::ready 成立；目前預設仍全部關閉。
mode=test 時，目前與正式 Messaging channel 都必須有數字 pin，且數值不同；以去除前導零
的字串比較，不能用前導零或不同 PHP 型別冒充另一個頻道。相同正式 channel、未填或非數字
pin 一律不送。mode=production 則維持既有的 channel 與正式 pin 嚴格相等條件，其他模式不送。

傳訊沿用既有固定 LINE reply／push API 與目前環境的 PPB_LINE_MESSAGING_API_TOKEN；
測試設定需使用該測試 OA 的 token。沒有新增金鑰、變數或把值寫入程式／日誌。
測試模式仍不能呼叫 WordPress 或 GPT，即使那些效果旗標被誤開也一樣；只有被允許的 LINE
回覆／推播可送，長文保存後仍標待發布／核對，不宣稱真的發布到 WP。

本輪只準備程式與 fake 回歸，沒有設定或啟用任何真實 OA／LIFF／webhook，沒有真實傳訊，
沒有部署、migration、Cron 或 IAM／GitHub variables 操作。正式實測仍待原本審查與閘門。
回歸含：測試頻道 reply／push 與當前 token、正式 pin／前導零／空值／非法值阻擋、三個旗標
各自關閉與 policy 未就緒皆阻擋、正式模式原行為與嚴格比較保留，以及私訊實際保存後只發
LINE 回覆／推播而不碰 WP／GPT。每案使用新 Http fake，避免吞 stray exception 的空轉。

### LINE 私訊回覆原文對齊（2026-12-10）

依使用者提供的 PipibaoController.class.php 唯讀原文與舊行號調整；沒有存取或修改舊站。
精確文字以 LineLegacyWordingTest 的完整字串斷言為驗收依據。

- 真正未綁定的使用者每則新事件都回「歡迎加入CSDA運彩協會，請通知管理者綁定分析師編號。」
  並停止；不再讓已有 pending 但仍未綁定者以選單字繞過這句。綁定後仍按目前名稱判斷：
  暫存名回「未綁定!!請通知管理者綁定分析師編號。」。既有事件去重與 rate limit 保留。
- 已綁定且具使用資格的 follow 回「歡迎回到CSDA運彩協會。」；未綁定 follow 同樣留紀錄並回歡迎綁定文字。
- <18 字、<100 且未分行、120–199 字提示逐字依本輪原文，字數門檻與解析規則不改。
- 選場文字為「請選擇要上傳的場次：」，每頁最後固定「取消上傳」／postback cancel_upload。
  每頁仍 10 場，含前後頁與取消最多 13 個 quick replies。取消只清除該發送者的目前稿件／
  選單快取，不清 10 秒／120 秒防重限制；舊場次選項因此失效。
- 無可上傳場次與空班表均回「目前沒有安排您的班次，請聯繫排班人員確認。」。
- 推薦／BONUS 保存成功回 n/j(週) 類型、換行【對戰】、換行「上傳成功。✅」。日期以推薦
  時間的台北日期計算；類型為 BONUS／分析文／推薦+短文。成功通知的對戰按指定 @ 首尾
  與 preg_replace('/.*\s/','',...) 規則整理，空 matchup 為「未知賽事」。
- 長文先 reply「⏳ 分析文上傳中，請稍候...」，存稿／效果處理後另 push 同格式成功通知。
  120 秒重送也回相同「上傳中」文字。已消耗進度 reply token 的長文若因版本／權限競爭
  存稿失敗，改 push 原 V2 錯誤文字，不重用 token，不送成功通知。
- 長文只附這次 WP 實際回傳的 link／view：既有作者、文章編號、狀態及目前 request 核對
  與交易成功後才回傳可用的同站 HTTPS URL，不捏造 ?p=ID，也不新增 WP 查詢／設定／欄位。
  WP 關閉或 test 模式不附連結。「上傳成功」在 WP 關閉時代表 V2 存稿成功，DB 待發布
  狀態仍保留，不宣稱已在 WordPress 發布。
- 班表每筆 n/j(週) 類型、換行【原 matchup】，尚無已提交／已核准／待修正稿或既有匯入稿
  時另加「🆘未上傳!」，多筆空一行；保留原有 4900 字回覆上限。不改排班查詢時間窗或作者判定。
- 檔案格式／解析、停用或不在名單、選單失效、場次／權限競爭等 V2 專屬錯誤文字不變。

未做：舊系統管理員指令（更新官網／代班／更新長文）與圖文選單 flex，留待後續原文對齊。
本輪不更動 .env、正式 OA 綁定、旗標預設、release manifest、migration、部署或主機設定。

### 長文格式與補號重發布（本批未部署）

- 長文來源將 CRLF／單獨 CR 正規化為 LF，只移除頭尾空白行；非空行本身的前後空白、中間空白行與 HTML 樣式文字皆保存在 `analysis_text`。LIFF 長文及管理端長文保存不套全域 trim，短文規則維持原樣。
- Formatter 恢復舊版過濾規則、移除原文 strong 標籤、標題／推薦分隔與 inline style 數值；保留 ppb-long-* class，中間空白行為 `ppb-long-gap`＋br。使用者文字均跳脫，禁止 style／script 區塊；不更動 WP template。推薦無論位於第幾行皆加分隔與紅色 25px，依本輪審查要求，不沿用舊版 i>5 條件（有早期推薦回歸測試）。
- 同 assignment／來源 SHA-256 的校稿輸入以加密快照保存在既有 `ppb_schedule_events`，不是限時快取。密文分段適配既有 event VARCHAR(40)／detail_json TEXT，不新增表或欄位、不將原稿或校稿明文寫入事件。來源不同會建立新的快照；密文損壞會停止發布而非改用不一致的文字。APP_KEY 必須依既有方式保存；更換金鑰前須另行評估快照可讀性。
- GPT 仍為獨立旗標且預設關閉；維持 0.6–1.6 字數比例限制，另要求行數差異不超過原文的 10%，否則採原稿。
- POST 一律傳完整 replacement；已驗證 ID 透過 target_post_id 更新，不讀 WP 既有內容來組稿。GET context=edit 同時檢查可用的 raw／rendered（raw 空時可使用 rendered）；兩者都沒有標記屬無法檢查，不當成失敗。只有標記或 yl-post-card 重複、或 style 標籤外出現裸 `yl-post-card {`，才判 uncertain＋`line.publish_content_mismatch`，不會自動再 POST。
- 補號僅限沒有實際台彩編號、全部有效 WP 紀錄均可對回 V2 已驗證 long 的賽事；每篇都需有 `line.publish_verified` 證據。新紀錄另標明當時使用佔位編號；舊版無此欄位的原生發布紀錄，因舊版 payload 缺號必為 8888 且發布後禁止改號，允許以原始 assignment／post ID 對照確認。其他來源、無證據、uncertain 或已有真編號皆拒絕。未更動對戰、日期、G/E 編號及既有名額的鎖。
- 補號與已發布 long 的 pending 狀態在同一交易保存，保留 WP ID；交易提交後才呼叫效果層。實際重發只在 production＋LINE enabled＋WP publish enabled＋policy ready 時進行。旗標關閉時僅留 pending，後續需在已授權流程觸發；不新增 Cron 或自動重送 uncertain。
- 仍須在獲准開測後確認實際 clone-from-template 接收端採整篇取代、template 20855 的排版，以及 WP context=edit 的 raw／rendered 表示形式。本批僅使用 Http::fake，不曾連線寫入 WP／LINE／GPT；保留 PR #167 的所有回覆文字與取消流程。

### 開賽後禁止分析師上傳（LINE／LIFF）

- `GameStartTime` 從原發布流程抽出既有 PR163／164 的解析：賽事 `starts_at` 優先，再讀同一 `fixture_id` 綁定賽程的 `starts_at`；資料庫時間沿用 UTC 解析，轉 Asia/Taipei 與伺服器現在時間比較。恰好開賽（now >= start）就停止上傳。沒有兩項時間時不新增截止，沿用現行推薦時間窗，絕不依隊名／相近時間猜其他賽程。
- LINE 私訊／LIFF 短文、長文與可接代班的列表均排除已開賽場次。LINE 的舊選單翻頁只重畫仍可用的原選項，不延長 600 秒期限、不新增選項或更新原 revision；舊選項直接點選仍經伺服器判定並明確回覆。
- 送出時先驗證本人／代班權限，再檢查開賽；交易內取得目前賽事與指派鎖後再檢查，綁定賽程採 locking read，首次稿件／指派／缺勤寫入前重驗。拒絕文字為「此場比賽已開賽，無法上傳。」；LIFF JSON 422／HTML 表單錯誤，LINE 回文字；若長文進度回覆已送出而交易內才跨過開賽，另推播同一拒絕文字。
- 開賽拒絕不進入效果層，不寫稿件、指派、缺勤、發布狀態或 WP；保留原有 webhook 收件／防重回條。推薦時間窗的現有上下界、10 分鐘選單、10 秒選項去重與長文 120 秒防重不變。已開賽時先回明確拒絕，避免被既有長文冷卻訊息掩蓋。
- 班表歷史仍可查閱。沒有改 LINE 正式設定、旗標預設、migration gate、workflow、.env／IAM；沒有實際 LINE／WP 發送或部署。

### 投稿入口補齊（000023，尚未部署）

新增不綁賽事長文 `/liff/longtext?mode=standalone`、短文草稿與私有原稿版本；詳見 [MANUSCRIPT_ARCHIVE.md](MANUSCRIPT_ARCHIVE.md)。新設定名稱：`PPB_LINE_STANDALONE_AUTHOR_PICKER_IDS`、`PPB_LINE_WP_EXPERT_REST_BASE`。Expert REST base 預設空白。LINE 路徑仍受原有開關控制，另見[寶塔指令例外](BT_CRON.md)。新 migration 只 create，維持 migrate=false，不曾在正式執行。

## 短文與 BONUS 補評

依指派編號執行 `php artisan ppb:retry-manuscript-score 123`，123 請換成實際的 ppb_assignments.id。此指令只要求 GPT 評分，不會發送 LINE 或發布 WordPress。沿用正式環境、LINE 身分與 GPT 評分開關。請勿用正式金鑰測試。

- 僅接受整數 typo（0、10、20）及 tone（0、5、10）。逾時、HTTP 錯誤或格式不符都使用整組預設值，並在 ppb_schedule_events 的 line.gpt_score 事件中標明 source 為 fallback，正常取得的分數標為 ai。
- 限目前稿件內容符合且尚未評分或上次為 fallback。失敗重評沿用原模型入口，未評分稿依最新版本的投稿來源選擇模型，無來源時採 LIFF 模型。成功回傳 0，略過或失敗回傳非零。
- 上線前已存且無來源標記的完整分數無法區分 AI 滿分與預設分數，為避免誤覆寫，補評不會變更這些紀錄。
