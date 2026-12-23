# 後台賽事編號與已發布長文同步

## 長文賽事時間

首次發布和既有文章改號都使用 GameStartTime::articleTime。依序採用賽事時間、綁定賽程時間、推薦後同客主隊的賽程時間（完整對戰名稱優先，同順位取最近）。三者皆無才顯示推薦時間。顯示採台北時區，與 WordPress 文章發布日期分開。

LongNumberSync 與 LongNumberSwap 只更新編號及緊鄰的標準「賽事時間」標頭數字，保留原 JSON 編碼、正文及其他欄位的既有處理。沒有此標頭的舊版文章不插入新段落。經 republishAfterNumberChange 重發時也會重新組合標頭。部署本身不改寫既有文章，已填好編號的文章不會觸發補號。

## 啟用範圍

業主 2026-12-14 決定採規格 §1-5(2)：後台修改已發布長文的賽事編號，固定走 `LongNumberSync`，不依賴 LINE 登入、長文上傳、`long_number_swap_enabled` 或 `LinePolicy`。仍須 `mode=production`、`wp_site=https://csdatw.com` 與既有 WP 帳號／應用程式密碼；測試只用 fake，禁止未攔截的請求。沒有修改任何環境設定或旗標預設值。

部署此程式後，後台改號會同步官網；不是僅排入待發布，也不整篇重發。上傳與自動 JBOT 路徑維持原有旗標／閘門。

## 同步與拒絕

| 行為 | 舊碼依據 | V2 |
| --- | --- | --- |
| 改號且有已發布長文才同步；換作者／對戰須分開 | ADM:1446–1452 | `GameController::update`、共用 `submittedMatchupText` |
| 原生長文用已保存文章 ID／稿件網址；匯入長文用唯一網址 slug 查唯一文章，逐字核對去尾斜線後的 link | WPF:825–831；規格 §1-4B | `LongNumberSync::source`、`HttpLongNumberWp::publishedBySlug` |
| 舊作者經既有對應表映射；多個網址、作者或無唯一映射拒絕 | 規格 §1-4B/D，不猜原則 | `LongNumberSync`；只顯示固定錯誤原因，不輸出名稱 |
| 不要求 V2 基準檔；以目前文章與模板檢查身份、Elementor、空 raw、版面、標頭、污染 | WPF:828–833、LNR:12–48 | `LongNumberPublisher::prepareCurrent`、`LongNumberDocument` |
| 空／0 → 8888；其餘 1–10 位數字；唯一標頭數字、前 500 bytes、舊號或新號 | LNR:5–9、16–24、32–33、46–48 | 共用 `number`、`replace`；只在此路徑傳入 `preserveTitle=true` |
| 不改標題、slug、URL、作者、狀態、分類、標籤及日期 | LNR:53–60 | 快照比對完整 metadata；分類／標籤沿用 `LineManuscriptEffects::payload` 既有 `categories`／`tags` 合約；clone 用原標題；日期改動只用日期端點還原再讀回 |
| 寫入前私有備份、重讀文章與模板，發現並行修改就停 | WPF:835–844 | 既有 `LongNumberPublisher`；備份 `storage/app/private/long-number-backups/`，私人權限，最新 30 份；相同時間戳也保留當次備份 |
| WP 成功核對後才存本次賽事欄位；失敗本次欄位全部不存 | ADM:1490–1492 | scope→game 鎖、revision／claim／作者重驗；外部 HTTP 全在交易外 |
| 可能遠端已寫時加警告與備份檔名；最多補償一次，再讀回 | WPF:858–859；規格 §1-4E | 失敗只記固定代碼；不能確認就禁止重送，不存回應本文 |
| 成功維持 published；已有 Expert 仍重發 | ADM:1482–1488 | `numberSynchronized` 內部參數避免 pending 與整篇重發；完成本地交易後 `republishExisting` |

匯入文章查出的 WP ID 不回填到資料庫。原生未知結果保留 `wp_status=uncertain` 與 request ID，供既有人工核對；無原生指派的舊文則將既有 publication receipt 標成 `uncertain` 阻止再次寫入（既有字串欄位，不改 schema），須人工核對。只有補償讀回可確認恢復的情況才釋放 claim；不會自動重試。

## 取消長文交稿義務並保留歷史

取消「本場有長文」後，系統依 `has_long_article=false` 停止該長文席位的待辦、缺稿提醒、後續考勤與 LINE／LIFF／工作台上傳資格。原生 published／pending 與匯入資料均保留指派、稿件、狀態、草稿、舊內容、作者與連結，不呼叫刪文。重新勾選用同一批資料；同時改號仍執行上述同步。後台輪值表、賽事指派顯示與公開輪值表依此旗標隱藏長文。

可操作的勾選框附 `has_long_article_present`，用來區分「取消勾選」與 disabled 控制項未送出；兩者都未送時保留現值。WP 待查的表單不送 marker，保存仍受原有待查守門。

刻意不照舊 ADM:1460–1469 的取消勾選刪文行為。**仍有勾選、但明確清空長文分析師**維持原有移除流程；刪除整場賽事的行為不改。

## 舊旗標使用點逐一處理

| 使用點 | 本批處理 |
| --- | --- |
| `config/ppb_line.php` | 預設 false 原封不動 |
| `GameController::update` | 兩個既有分支之前處理手動同步；移除被新路徑涵蓋的舊 changed-number 分支。保留旗標下「編號及資料未變不重發」優化，但顯示狀態有變必須保存 |
| `games-form.blade.php` | 已發布長文可改號不依賴旗標；WP unresolved 仍鎖定；其他舊可補號／owned-clear 判斷保留 |
| `ScheduleManager::update` | 已經成功同步才由服務內部傳 `numberSynchronized`，不讀 request；其餘舊 owned-clear／補號閘門不改 |
| `LongNumberSwap::ready/remember/canClear/change` | 保留給上傳 JBOT／隔離草稿測試的可選基準檔路徑，不作後台手動同步的前置條件 |
| `LineManuscriptEffects` | 成功發布後可選記錄基準檔不改；未改上傳／發布條件 |
| `LineOperations::canFillLotteryNumber/republishAfterNumberChange` | 舊判斷不改；手動同步成功直接返回，不會走完整 republish |
| `Schedule/UploadLotteryNumber` | 自動 JBOT 選擇舊 swap／republish 的規則不改 |
| `PpbLongNumberLiveDraftTest` | 指令內暫時設定與還原旗標不改，本批不執行任何 live 指令 |

## 測試對照

`LongNumberSyncLegacyParityTest` 以 Http::fake 測 T1–T17，並補並行編輯／作者改動、claim 轉移、日期還原成功與不明結果、作者／網址歧義、非 production 拒絕、兩種旗標值下取消勾選。輸入皆合成，不使用真實場次或名稱。

既有 `LongNumberSwapTest` 的後台缺基準檔預期改為成功，阻擋 Expert 的案例改用 raw/layout 不符（缺基準檔不再是本路徑的拒絕條件）；編號格式錯誤加同步前綴、標題期待改為保持原值。直接呼叫舊可選 swap 的基準檔與上傳測試保留。

`LongPostFormatTest` 的 WP fake 補齊文章／模板 metadata。後台不再要求 placeholder audit，也不會因上傳發布旗標關閉留 pending；目前文章號碼不符、uncertain 與 cancelled 仍拒絕。後續刻意測整篇重發時建立新的 archive version，避免覆寫既有不可變版本；沒有修改實際格式化、GPT、上傳或 archive 程式。`LineOperationsTest` 的兩個合成 fixture 補上實際的 `has_long_article=true` 欄位；關閉空槽移除測試仍驗證「有勾選但清空指派」會移除，與隱藏測試分開。

本文件不宣稱正式 WP 驗收；所有外部測試均為 fake，未連正式站。
