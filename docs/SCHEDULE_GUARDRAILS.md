# 排班編號與儲存衝突盤點

基準為 main 7559dac（PR #351）。先查 app、routes、resources、database、ops、tests 的 game_number / active_number 寫入、revision_token、ScheduleVersion、updated_at、hash_equals、409 與各路由呼叫端。

## 編號

舊問題由整月依推薦時間重排引起。既有逆序會拉進本來不需移動的歷史場，使投稿或 WP 鎖擋住無關操作。在此基準未找到仍執行整月重排的路徑。

- ScheduleManager 的 create / resolveNumber / openNumber / nextNumber、插入順延只在同月同類型配置空號或移動連續佔用段。update / reorderForTime 只走改期方向上需要讓位的鄰居，遇原有逆序即停。delete / compactAfter 只補連續空位，遇缺號或歷史鎖即停。scope 的月份鎖是並行保護，沒有把整月重新排序。既有賽事不能跨月或跨 G/E。
- GameController 的插入預覽只讀。LegacySnapshot/SnapshotImporter 匯入來源編號，重號保留歷史並不強派現行號。VerifiedWpRecorder 保護發布編號。PpbBatchVerify 是驗證入口。未找到另一個批次重編器。

## 版本

整筆雜湊把背景接觸時間、稿件、代班、台彩號碼綁在一起，任何一個值變動都足以讓無關儲存回 409。以下為修改前位置與範圍。

- ScheduleVersion::game / assignment 被 GameController、GameEditRevision、ScheduleManager、AssignmentController 使用。正常修改表單已逐欄合併，刪場與新增指派仍看整場，席位狀態及換人還看更新時間。刪場是永久刪除並包含該場稿件，沒有可保留在已刪場次上的欄位。必須區分無關時間戳和真正要刪除的資料。
- Schedule/UploadLotteryNumber 的 JBOT 和備援、ScheduleManager::fillUnpublishedLotteryNumber、Line/LongNumberSwap、Line/LongNumberSync 使用整場版本，換號等待遠端時再次讀到短文也可能放棄。LongPostDeletion::remove 也有整場比較，現行整場刪除走 attemptPosts。WP 的文章識別、請求所有權、模板、正文、發布狀態和補償檢查仍是寫入必要條件。
- ManuscriptController::save / review 以同一整筆投稿與指派版本把改稿、核稿綁在一起。原單場核稿頁已移除，POST 端點仍存在。Line/AnalystPortal::submit、WorkbenchAutosave::save 也讀整筆稿件；補號已排除，但稿件兩欄仍互擋。代班接手、長文整篇上傳與 RecoverSubstitute 不能拼接不同作者或不同版本的正文。
- Line/LineOperations::offer 與 reconcile 共用含完整稿件狀態的版本，ShiftOffers 與 games-show 產生操作憑證。開關代班只需核對席位身分、指派和開關，WP 對帳仍要檢查文章、內容與請求。
- 另查 AdminRevision（帳號、角色）、LineBindingAdmin、LinePendingContacts（含 StaffCardDelivery）。帳號權限與綁定身分是授權邊界，須保留驗證。EvaluationWriter 的評鑑流水修訂、判賽來源核對、勞報簽名文件指紋、快照來源校驗及 webhook 逾時回收都有各自的業務語意，不是排班表單的背景更新時間。

## 目前的比對範圍與 CI

既有 `.github/workflows/ppb-v2-isolation-tests.yml` 直接執行 PHPUnit。下列測試在 `tests/Feature`，由同一個工作流程收錄。

| 操作 | 保留的檢查與更新方式 | 測試 |
| --- | --- | --- |
| 改期、追加、插入、刪除 | 十二月錯位且有歷史鎖的 G1、G2 保持原樣，另檢查 E 編號、受影響區間與不可搬動的鄰居 | ScheduleTimeOrderTest |
| 刪場、指派 | 刪場確認綁賽事設定及名單，排除補號、稿件和更新時間。**確認永久刪除仍包含該場全部稿件，包括確認期間存入的稿件**。刪除失敗回滾。換人、狀態依席位與負責人核對。AssignmentController::store 無現行新增路由 | OwnerScheduleRemovalTest、ScheduleTimeOrderTest、ScheduleConsistencyTest |
| 後台稿件 | 分別核對推薦、短文，核稿只寫決定及意見，會套用到當下最新的同一份送審稿。指派狀態轉換、審核狀態或作者異動需重新讀取 | LineOperationsTest、ManuscriptAuthorizationTest、ConcurrentScheduleTest |
| LIFF、工作台 | 每欄各有包含席位及賽事身分的驗證碼。伺服器合併後回傳給編輯器的版本仍以使用者看見的文字為準，避免下一次自動存稿覆蓋尚未看見的後台改稿 | WorkbenchAutosaveTest、GameEditFieldConflictTest |
| 開放、取消代班 | 比對指派與開關。WP 對帳另驗文章、內容摘要及請求 | LineOperationsTest、LongNumberSwapTest |
| 補號、長文換號 | 單獨改號比對號碼、對戰與時間，只更新編號。混合編輯按實際改動比對短文欄位，保護要回寫的賽事設定和名單。沒有可信欄位基準的舊表單仍須重新讀取。WP 寫入會重送文件，故仍驗證被寫入的文件及模板；獨立移除長文只比對長文相關席位、文章與稿件 | UploadLotteryNumberTest、LongNumberSyncLegacyParityTest、LongNumberSwapTest、LongPostDeletionTest |
| 帳號、權限及綁定 | 姓名和登入名可分別保留。密碼、啟用狀態及角色是授權邊界。角色權限以集合為單位。LINE 綁定排除評級等無關屬性，待綁定排除時間戳 | AdminLandingTest、LineAnalystAdminTest、LinePendingContactsTest |

新舊表單的版本格式不同。部署前已開啟的舊頁面若出現衝突，請先保留尚未送出的文字再重新載入。沒有資料庫 migration。
