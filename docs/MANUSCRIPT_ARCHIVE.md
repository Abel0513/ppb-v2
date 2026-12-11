# 稿件原稿與投稿入口

> 2026-12-11 更新：下方為歷史批次記錄；有衝突時以 [VERIFIED_LEGACY_PARITY.md](VERIFIED_LEGACY_PARITY.md) 的來源 v8、D8／D13／D15／D16 與本批 18 項對照為準。

本批次以 main 041aba5（含 #169）為基準。所有對外發布預設關閉，release.json 的 migrate=false 不變；000023 僅 create 四張 V2 新表，正式執行仍須既有部署閘門。未調整任何 GitHub variables（含 PPB_AUTO_DEPLOY）、既有 OA 綁定或舊站。

## 私有原稿與版本

`ppb_manuscript_versions` 是 append-only 版本表，assignment／standalone 各自編號。每次 LINE、LIFF 或管理後台保存／覆寫新增一版；補編號後重新發布另存 source=republish，複製上一版原稿與原檔資訊。request_id 重送不新增版本。原始文字在 Reader 正規化之前保存，保留 CRLF、單獨 CR、頭尾空行；Office／PDF 另以完整二進位原檔保留格式及粗體，raw_text 為擷取後文字。TXT 原檔與 raw_text 均保留原始文字位元組。

原檔只存 `Storage::disk('local')` 的 `storage/app/private/ppb/manuscripts/raw/{sha前2碼}/{sha}.{ext}`。路徑不使用原檔名，檔名經清理只作版本中顯示資訊。白名單 docx／odt／txt／pdf，上限 5 MiB。相同檔案雜湊共用私有檔，寫入後驗證雜湊；沒有公開下載路由，不寫 public disk。先存原檔才解析，交易內保存版本失敗即回 503 `LINE_ARCHIVE_UNAVAILABLE`，不接受無法保存的稿件。儲存後解析／交易失敗可能留下私有孤立檔，本批不自動刪除。

`raw_*`、作者、來源、版號建立後不可由服務覆寫；僅 adjusted_text（GPT 確有改動時）、render_html、published_html、published_wp_id、published_at 可以從 null 補值，同值重送安全，不同值拒絕。WordPress 讀回 raw 為空時保存 rendered。render_html 保存實際送出片段。版本及原檔全文不得進 log、audit、例外訊息。既有歷史稿件不回填、不偽造原稿。

原稿與版本至少保留到賽事日後 **24 個月**；獨立文章至少自投稿日起 24 個月。`archive_retention_months=24` 僅供文件及未來清理案使用，本批無排程、無自動刪除。原稿可能含個資與未公開言論，只限具 `schedules.manage` 的後台人員讀取；本批未新增原檔或版本瀏覽 API。任何清理另案、先匯出備份並記錄稽核。私有磁碟和版本表必須一併備份、驗證還原；正式上線前確認磁碟可寫與備份涵蓋範圍。

## 不綁賽事長文

`GET /liff/longtext?mode=standalone`／`POST /liff/longtext/standalone` 使用已驗證分析師 session，不需要 pick_id，也不建立賽事、指派或 ppb_submissions。分類 376 使用模板 27624，其他使用 20855；tags=145/151/119。獨立模式不產生賽事三行標頭，內文同樣走舊 longTextAnalysis（包含前五行過濾及 D16）；分類頁為空值、117、376 三個選項，後端仍接受既有正整數範圍。作者預設本人；有指定作者權限者才可指定其他 active 且 WP author_id>0 的分析師。

TODO(owner)，依本次規格明示假設，尚需確認：

- `PPB_LINE_STANDALONE_AUTHOR_PICKER_IDS` 預設 3,5,35,49 是舊 analyst ID，必須經 ppb_legacy_analyst_links 映射到 V2；找不到對應即無權限，不把舊 ID 直接當 V2 ID。
- 表單 author_analyst_id 是 V2 分析師 ID，WP 作者取該筆 ppb_analysts.author_id。
- 分類目前允許任意 1..9,999,999 正整數，未做分類白名單。

獨立文先保存後 durable claim，再 POST clone-from-template，更新帶 target_post_id；GET context=edit 驗證 ID／publish／作者與內容。processing／uncertain 不自動重送。只有 production、policy ready、WP 總開關開啟、固定 https://csdatw.com 與憑證齊備才對外。

## 短文與 BONUS Experts

`ppb_expert_publications` 專存 expert ID，一般 post ID 仍存既有 publications／line manuscript state 或 standalone post。WpId 型別及兩個 recorder 拒收交叉類型。Experts 與一般文章發布共用 wp_publish_enabled 總閘，另需 `PPB_LINE_WP_EXPERT_PUBLISH_ENABLED`（預設 false）及 `PPB_LINE_WP_EXPERT_REST_BASE`（預設空白）。test 模式禁止 WP／GPT。短文／BONUS 永不走 clone-from-template。

TODO(owner)：提供的舊 LIFF 控制器唯讀副本不含 publishExpert 實作，無法核實真實 endpoint 和 ACF schema。依本次明示假設集中在 ExpertPublisher::payload：REST `/wp-json/wp/v2/{rest_base}`，acf keys=game_number/recommend_pick/analysis_text/is_bonus；作者取 WP author_id。送出後 GET 驗證 id/status/author/type；已知 WordPress post_type=expert，REST base 可能是複數或自訂字串，不能將兩者硬視為相同。確認 REST base／欄位／編號語意前不可開啟。設定禁止指向 posts/pages 等內建 REST 集合，避免誤把短文發成一般文章。durable claim 避免盲目重送；結果不明鎖住賽事調整，成功發布維持 WP 鎖。

## 短文草稿

**D18 更新：** 目前工作台列表與 LIFF 上傳頁都使用正式稿預填，停 800ms 呼叫 `/liff/upload/autosave`，每個指派各自計時，直接寫正式稿，詳見 [OWNER_UPLOAD_DECISIONS.md](OWNER_UPLOAD_DECISIONS.md)。舊 `POST /liff/upload/draft` API 保留，每位分析師每分鐘 90 次，序號較舊或相同回 saved=false。不寫 submissions／line states／events，不呼叫效果層、GPT、WP，不改 revision token。重驗 session／場次可存取權／kind pick|bonus／開賽時間。草稿不同 revision 顯示「草稿來自舊版本」，正式 submit 同一交易刪草稿；失敗回滾仍保留草稿。管理端移除無歷史指派時一併刪除純草稿，避免新 FK 阻擋原有操作。

## 格式規則與測試來源

LongTextFormatter、LongPostBlocks、54 案的資料生成器（含一個實稿案例）及 LongPostRulesTest 按參考包原樣採用。唯一真實原稿 fixture 是業主提供的 zinaihua-335.txt；不是以官網成品重建原稿。54 案＋固定種子 335 的 3,000 次守恆性質測試，另驗證實稿四藍標／四灰段／一推薦與四個 filtered rules。新版不輸出 gap；錨定、連續前置區才刪 meta，正文中的關鍵字與破折號保留，名字整段粉紅。

既有測試調整：gap 期望改 0；舊「任意關鍵字／破折號即刪行、前五行任意位置」改為完整且連續的具名 metadata；推薦必須明確冒號，推薦區內小標不另插 hr；作者整段同色；顯示文字 trim 後比對但 DB 原稿照存；前兩行序言後的錨定標題改為可辨識；超長標題保護案例改用合法長度標題以持續驗證 60,000 字上限。這些是本次規格變更，不退回 #167 私訊文字或 #169 開賽防護。

Reader 走 run 節點保留 DOCX soft break/tab/hyphen、ODT line-break/tab/空白數，略過 field code／deleted text，保留 DOCTYPE/ENTITY 與展開大小防護。PDF 只在前一實體行接近全寬且非句末、後行非結構行時接回；Unicode 空白定義與格式化器一致。
