# 長文只換編號（預設關閉）

> 後台手動改號已由 [LONG_NUMBER_SYNC.md](LONG_NUMBER_SYNC.md) 的固定同步路徑取代：支援無基準檔的原生與舊匯入文章。本文件的可選旗標／基準檔限制仍適用上傳 JBOT 與隔離草稿測試，不再限制後台手動改號。

`PPB_LONG_NUMBER_SWAP_ENABLED` 預設 false。關閉時保留既有補填後完整 render／
clone-from-template 流程；本批沒有開啟任何旗標、修改環境、migration 或正式 WP。
開啟後仍須 LINE enabled、production、policy ready、wp_publish_enabled 全部成立。
一般業務入口在測試模式不得對 WP 寫入，也不會呼叫 GPT。
下文獨立 `--confirm` 草稿指令依業主明示例外不限制 mode，但只能操作本次自建草稿。

## 範圍與既有鎖

只處理 ScheduleManager 已允許的「缺號、以 8888 佔位的已驗證長文」，
不開放改寫非本機制填入的實際編號。**由本機制填入且有可信基線**的編號可改為另一合法號碼，或清空，
回復為 8888；仍由同一個 ScheduleManager 在原 month/type mutex、game/assignment/state
鎖及 revision_token 下檢查。其他 WP 鎖定欄位與 G/E 編號限制不變。
重送相同編號不發 WP、不建立備份；獨立的玩法更新仍依既有管理流程處理。
編號格式僅在已發布長文同步時檢查，依舊碼 `Application/Common/Library/LongNumberRepair.php:5-9`：
舊號與新號皆須為字串／數值，先 trim；空字串與 `0` 視為清空、正規化為 `8888`；
其餘完全符合 `/^[0-9]{1,10}$/D`，保留前導零。允許直接填 `8888`（等同清空），
也允許 `188889`。錯誤訊息：「編號格式錯誤：只能填 1–10 位數字，留空或填 0 代表清空（8888）」。
一般未發布長文的賽事儲存維持 main 的 string／max:255，沒有新增數字格式限制（舊碼 AdminScheduleController.class.php:1310）。

## 可信基線（舊文章不自動採用）

只有本旗標開啟後，由原 LineManuscriptEffects 成功發布並驗證的文章，才會擷取基線。
擷取時需證明 WP title 與剛送出的 title 相同、目標 widget 與送出內容相同、其他結構
等於模板，且 session 分析師／文章對應維持既有驗證。
基線存於 `storage/app/private/long-number-baselines/{post_id}.json`（0600、HMAC），
包含上次確認的 title、原始 Elementor JSON、rendered、日期、身份與模板結構。
沒有舊文章的原始結構雜湊時，**禁止以目前 WP 內容反推「從未人工修改」**：
缺少基線回 `SWAP_BASELINE_MISSING`，後台顯示「此文章為舊版發布，不支援自動補號」。
不建立 lazy baseline，不回退完整重發；不得為解鎖補號而自動整篇重發舊文章。
`remember()` 在 game／assignment／state 鎖下讀取編號並比對標頭，避免使用傳入舊 model 的編號。
APP_KEY 變動、基線遺失／損壞、不同節點未共享私有儲存均會封鎖，須人工處理。

## WP 合約（依業主唯讀確認的端點）

`LongNumberWp` 為可注入介面；正式實作 `HttpLongNumberWp` 只使用：

- GET `/wp-json/wp/v2/posts/{id}?context=edit`，讀原始 meta、title、status、author、slug/link、date/date_gmt。
- GET `/wp-json/wp/v2/elementor_library/20855?context=edit`，檢查模板結構與內容佔位。
- POST `/wp-json/yl/v1/clone-from-template`，帶 template_id=20855、post_type=post、
  原 post_status／post_author／slug、target_post_id 及乾淨 `replacements['{{content}}']`。
- POST `/wp-json/wp/v2/posts/{id}`，若原有 content.raw 非空且 clone 後仍是原值，先核對其他內容，再單獨送出 `{content}` 並讀回。日期變動時另行回復 `{date,date_gmt}`，再 GET 驗證。

僅更換 `_elementor_data[1].elements[1]`、id=`2fbce247`、text-editor 的
`settings.editor` 中以 `/(運彩編號\s*)([0-9]+)(?=\s*[｜|])/u` 找到的唯一標頭，
以及 title 的對應標頭。依 LongNumberRepair.php:24、27、32–48：舊號、新號都先正規化；
現有號只能等於舊號或新號，已為新號時不寫 WP。數字位置不得超過正文前 500 bytes。
只替換該段數字，不以搜尋 `8888` 子字串定位；正文及其他 JSON 欄位的相同數字完整保留。
發布後 rendered 亦須恰好一個標頭且為新號（:60）。
不含這個標頭的既有標題保留原樣。對原始 JSON 字串定位替換數字，避免重新序列化，
其他 JSON／HTML 位元組不變。送入 clone 的內容從**原始 editor** 剝離模板固定前後綴，
不使用 rendered 回灌，不重新格式化、不讀 GPT。

非空 `content.raw` 以自己的唯一標頭位置替換數字，保留原始時間、標籤、附加區塊與 style。
原始 HTML 與 editor 或模板正文對齊編號後若仍不同，只在比對副本去除標籤、解碼 HTML 實體及忽略空白。
只允許對戰標頭緊接的賽事時間不同。正文必須完整一致，末尾只接受 Facebook、LINE 討論群、CSDA 證照班招生這組標示及其樣式。以完整可見尾文核對已知短版與文章 31018 的完整招生文案，不依賴卡片 class 或最後三個連結。若招生文案變更或出現其他文字，須人工核對。
沒有全域 Elementor 清快取端點；clone 後 GET 對比刷新後的 rendered。

## 封鎖條件與結果

任何條件不符即封鎖；audit 只存固定代碼，不存 WP 回應、稿件、身份或密鑰：

- 舊號／V2／可信基線不一致，或不是 8888 佔位且非本機制可清空的編號。
- 非空 content.raw 無唯一編號標頭、正文文字不符或有無法辨識的尾段時，停止並提示人工核對。
- meta 未暴露為原始 JSON 字串、widget 路徑／id／類型／數量不符。
- rendered 未包含且僅包含完整原始 editor 一次（保守逐位元組檢查，不猜測 HTML 等價）。
- 文章與上次基線的非日期雜湊不同，或模板／其他 widget 結構改變。
- editor 編號標頭不是恰一次、現有號不等於新舊號、位置超過 500 bytes、title 有不明編號標頭、數字編碼不能安全定位。
- LongTextFormatter 發現重複／CSS 污染，或 editor 可見文字出現 style／裸 CSS，或有 style/script 元素。
- 自訂 page settings、processing／uncertain、其他未解決發布紀錄、非 active／非允許分析師。
- ID／作者／狀態／slug／URL 不符，備份失敗、revision 過期或 claim 已更換。

真正可用於補號的既有文章還需符合上述基線；本文不是已連線驗證正式 WP 的聲明。
Elementor 若會自行正規化 JSON 或渲染 HTML，逐位元組檢查會保守阻擋，須先用測試文章驗證。

## 備份、日期與失敗復原

寫入前先將原始 Elementor、content.raw、title、date/date_gmt 與基線存入
`storage/app/private/long-number-backups/`，0600、校驗寫回、最多最新 30 份，
不進 git 或日誌。使用既有私有 local disk；部署須提供持久／共享私有儲存。
保留原 publication，另外使用既有 line-UUID uploading claim，成功經 VerifiedWpRecorder
核對後標 published、解除佔位。外部讀寫全部在 DB transaction 外，無自動重試。

推送後讀回完整比較；date/date_gmt 若變動，僅回復日期並再讀回。
寫入／驗證失敗時，最多一次以備份 editor/title 與原始 HTML 補償回寫，再讀回比對；不盲目循環重送。
復原確定成功才回復本地編號與 published；不明、ID mismatch、日期還原失敗均標 uncertain，
該次 line-UUID receipt 標 failed，避免 uploading 佔位永久阻塞；manuscript state 的 uncertain 仍阻止自動重送。
必須先人工核對採用成功，才可再次送出。日期還原失敗不再重試日期。
claim 已失去時不寫 WP、不覆蓋後來工作者的狀態，由既有人工核對流程處理。

## 與舊站差異與驗證

不使用舊 LIFF 的 strip_tags(content.rendered)，也不清 Elementor 全域快取。
全部測試使用記憶體 SQLite、可注入假介面或 Http::fake，禁止實際 WP／GPT 連線。
既有 LongPostFormatTest 鎖住旗標關閉時的整篇重發行為；LongNumberSwapTest
覆蓋新路徑位元組、身份／日期、每個封鎖條件、冪等、清空、備份、補償與 HTTP 合約。
無新增 migration，release.json migrate=false 不變。回復本功能可關閉新旗標；
uncertain 不得藉關旗標直接重送，須先依既有核對流程人工處理。


## 可重跑測試與手動草稿驗收

S01–S15、L01–L22 完整對照見 [LEGACY_PARITY_TEST_MATRIX.md](LEGACY_PARITY_TEST_MATRIX.md)。
正式補號與草稿指令共用 `LongNumberPublisher`，同一個 prepare／備份／push／讀回／還原日期／補償實作；
草稿只使用記憶體 baseline，不寫真實 V2 賽事或資料庫。

合併、部署後，**僅由管理員同意後在伺服器手動執行**：

```sh
php artisan ppb:long-number-live-draft-test
# 上行只說明計畫，零 HTTP；取得管理員同意後才執行下行。
php artisan ppb:long-number-live-draft-test --confirm
```

前置條件只讀既有 PPB_LINE_WP_SITE／PPB_LINE_WP_USER／PPB_LINE_WP_APP_PASSWORD，
site 必須是 https://csdatw.com，mode 不限。指令只在自己程序中暫時啟用新旗標，finally 還原 config；
不修改 .env、不排程、不接受任意 post id。建立唯一 `ppb-v2-longnumber-test-{uuid}` 草稿，
逐步 8888→335→335（零寫入）→336→清空；每步驗證 id／slug／link、Elementor、rendered。
三次真正更新有三份私有備份。日期自然漂移時回復並驗證恰一次還原；
若沒有自然漂移，只將本次草稿日期改為前一天，再更新一次（額外一份備份），
確認控制漂移與日期還原路徑；若依然無法觸發日期漂移則明確 FAIL。

finally 再讀 status、id、author、標題／slug 前綴，全部確認屬於本次自建草稿才 DELETE force=true。
若已非草稿或身份不符，**不更新、不刪除**並 FAIL。這是唯一額外允許的 DELETE，絕不清 Elementor 全域快取。
只印 PASS／FAIL、id、編號、SHA256、計數；不印帳密、token、Authorization、文章全文或完整 query。
成功末行 `RESULT: LIVE_DRAFT_DATE_RESTORE_EXERCISED_PASS`，失敗 exit 非零。
本輪僅以 Http::fake 驗證指令，沒有連真站建立／刪除任何草稿。


## 同步時禁止合併變更

依 `AdminScheduleController.class.php:1446-1452`，編號改變且長文已有 WP 文章 ID 時，
若同時要求改長文分析師或對戰組合，整筆拒絕：「長文已發布：請分開處理賽事／作者變更與編號同步」。
這個檢查不擴張到一般賽事編號格式驗證；既有其他 WP 鎖保持。
WP 已為目標號時不建立備份、不寫遠端，只在原 ScheduleManager 閘門內同步本地編號與基線。
