# 長文只換編號（預設關閉）

`PPB_LONG_NUMBER_SWAP_ENABLED` 預設 false。關閉時保留既有補填後完整 render／
clone-from-template 流程；本批沒有開啟任何旗標、修改環境、migration 或正式 WP。
開啟後仍須 LINE enabled、production、policy ready、wp_publish_enabled 全部成立。
測試模式不得使用此機制對 WP 寫入，也不會呼叫 GPT。

## 範圍與既有鎖

只處理 ScheduleManager 已允許的「缺號、以 8888 佔位的已驗證長文」，
不開放改寫已有實際編號。唯一額外例外是**由本機制填入且有可信基線**的編號可清空，
回復為 8888；仍由同一個 ScheduleManager 在原 month/type mutex、game/assignment/state
鎖及 revision_token 下檢查。其他 WP 鎖定欄位與 G/E 編號限制不變。
重送相同編號不發 WP、不建立備份；獨立的玩法更新仍依既有管理流程處理。
新編號採數字 1–255 位，拒絕空白、HTML、包含 8888。

## 可信基線（舊文章不自動採用）

只有本旗標開啟後，由原 LineManuscriptEffects 成功發布並驗證的文章，才會擷取基線。
擷取時需證明 WP title 與剛送出的 title 相同、目標 widget 與送出內容相同、其他結構
等於模板，且 session 分析師／文章對應維持既有驗證。
基線存於 `storage/app/private/long-number-baselines/{post_id}.json`（0600、HMAC），
包含上次確認的 title、原始 Elementor JSON、rendered、日期、身份與模板結構。
沒有舊文章的原始結構雜湊時，**禁止以目前 WP 內容反推「從未人工修改」**：
缺少基線就封鎖。不得為解鎖補號而自動整篇重發舊文章。
APP_KEY 變動、基線遺失／損壞、不同節點未共享私有儲存均會封鎖，須人工處理。

## WP 合約（依業主唯讀確認的端點）

`LongNumberWp` 為可注入介面；正式實作 `HttpLongNumberWp` 只使用：

- GET `/wp-json/wp/v2/posts/{id}?context=edit`，讀原始 meta、title、status、author、slug/link、date/date_gmt。
- GET `/wp-json/wp/v2/elementor_library/20855?context=edit`，檢查模板結構與內容佔位。
- POST `/wp-json/yl/v1/clone-from-template`，帶 template_id=20855、post_type=post、
  原 post_status／post_author／slug、target_post_id 及乾淨 `replacements['{{content}}']`。
- POST `/wp-json/wp/v2/posts/{id}`，僅在日期變動時回復 `{date,date_gmt}`，再 GET 驗證。

僅更換 `_elementor_data[1].elements[1]`、id=`2fbce247`、text-editor 的
`settings.editor` 標頭 `運彩編號8888｜`，以及 title 開頭相同標頭。
不含這個標頭的既有標題保留原樣。對原始 JSON 字串定位替換數字，避免重新序列化，
其他 JSON／HTML 位元組不變。送入 clone 的內容從**原始 editor** 剝離模板固定前後綴，
不使用 rendered 回灌，不重新格式化、不 strip_tags、不讀 GPT。
沒有全域 Elementor 清快取端點；clone 後 GET 對比刷新後的 rendered。

## 封鎖條件與結果

任何條件不符即封鎖；audit 只存固定代碼，不存 WP 回應、稿件、身份或密鑰：

- 舊號／V2／可信基線不一致，或不是 8888 佔位且非本機制可清空的編號。
- content.raw 非空、meta 未暴露為原始 JSON 字串、widget 路徑／id／類型／數量不符。
- rendered 未包含且僅包含完整原始 editor 一次（保守逐位元組檢查，不猜測 HTML 等價）。
- 文章與上次基線的非日期雜湊不同，或模板／其他 widget 結構改變。
- editor 中舊號不是剛好一次、標頭不符、title 有不明編號標頭、數字編碼不能安全定位。
- LongTextFormatter 發現重複／CSS 污染，或 editor 可見文字出現 style／裸 CSS，或有 style/script 元素。
- 自訂 page settings、processing／uncertain、其他未解決發布紀錄、非 active／非允許分析師。
- ID／作者／狀態／slug／URL 不符，備份失敗、revision 過期或 claim 已更換。

真正可用於補號的既有文章還需符合上述基線；本文不是已連線驗證正式 WP 的聲明。
Elementor 若會自行正規化 JSON 或渲染 HTML，逐位元組檢查會保守阻擋，須先用測試文章驗證。

## 備份、日期與失敗復原

寫入前先將原始 Elementor、title、date/date_gmt 與基線存入
`storage/app/private/long-number-backups/`，0600、校驗寫回、最多最新 30 份，
不進 git 或日誌。使用既有私有 local disk；部署須提供持久／共享私有儲存。
保留原 publication，另外使用既有 line-UUID uploading claim，成功經 VerifiedWpRecorder
核對後標 published、解除佔位。外部讀寫全部在 DB transaction 外，無自動重試。

推送後讀回完整比較；date/date_gmt 若變動，僅回復日期並再讀回。
寫入／驗證失敗時，最多一次以備份 editor/title 補償回寫，再讀回比對；不盲目循環重送。
復原確定成功才回復本地編號與 published；不明、ID mismatch、日期還原失敗均標 uncertain，
保留未解決 publication 阻止後續自動寫入。日期還原失敗不再重試日期。
claim 已失去時不寫 WP、不覆蓋後來工作者的狀態，由既有人工核對流程處理。

## 與舊站差異與驗證

不使用舊 LIFF 的 strip_tags(content.rendered)，也不清 Elementor 全域快取。
全部測試使用記憶體 SQLite、可注入假介面或 Http::fake，禁止實際 WP／GPT 連線。
既有 LongPostFormatTest 鎖住旗標關閉時的整篇重發行為；LongNumberSwapTest
覆蓋新路徑位元組、身份／日期、每個封鎖條件、冪等、清空、備份、補償與 HTTP 合約。
無新增 migration，release.json migrate=false 不變。回復本功能可關閉新旗標；
uncertain 不得藉關旗標直接重送，須先依既有核對流程人工處理。
