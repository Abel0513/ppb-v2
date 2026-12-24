# 修改賽事：欄位衝突修正與唯讀排查

基準 main：`dba06efc6e60e1ed8c1da8864aa2b4793abff9aa`。本報告是程式碼與隔離測試結果，不是正式站重測。

## 本次修正

`/admin/games/{id}/edit`（含 modal）產生經 Laravel Crypt 驗證的 `edit_baseline`，內容只有 game ID、原 revision 與各表單欄位的 SHA-256，不包含原稿全文。不能由瀏覽器任意改寫、挪用到其他賽事或配上其他 revision。基線使用與畫面完全相同的 selected／slotContent 預填快照；即使 GET 渲染期間發生自動存稿，也不能重新查新稿後把畫面舊值誤認為使用者編輯。

PUT 時在既有 fixture → scope → game → assignments → offer/manuscript 的鎖定邊界內，比較三方：開窗值、本次表單值、目前值。只有本次實際修改的欄位又被其他寫入者改過，才回 409。未改欄位沿用目前值；未改的推薦／短文不送進改稿器。時間戳不參與欄位比對，notes 的其他 JSON metadata 也不參與。台彩編號是獨立欄位：未改就保留背景補號；管理員確實改編號時，仍防止覆蓋另一位寫入者的新編號。

換行按瀏覽器 input/textarea 的傳輸方式比較。未修改的隱藏開賽時間保留原精度，不能因分鐘精度的預填而重寫。稿件欄位若被修改，還要確認目前槽位作者沒換人，避免誤寫另一位分析師的稿。玩法類型／對戰模式切換會取代共用的資料欄位，因此也核對這些依賴值：不能用切換到 manual_play 來蓋掉另一人新改的 play_value，或用換賽程來蓋掉另一人新改的對戰。

一般儲存持鎖到交易完成；WP/Expert 副作用仍在 commit 之後。長文換號只在短交易內完成開窗資料合併，然後離開交易，沿用原本遠端 claim／重查／補償流程，不把 HTTP 放入 DB transaction。

舊版已開啟而沒有 `edit_baseline` 的表單／舊 API 呼叫者仍走原本嚴格 revision 檢查，必須重新開窗才能使用新合併方式。不能在沒有可信開窗欄位資料時猜使用者改了什麼。

## 審查修正：部署前舊表單的驗證重試

驗證失敗重顯時，若 session 有舊輸入，只沿用那份舊輸入的 `edit_baseline`；若舊表單原本沒有基線，就完全不輸出該 hidden input，繼續走原有嚴格 revision 檢查。只有沒有舊輸入的全新編輯頁才產生基線，不能把目前資料的基線配上舊 revision／舊欄位。

隔離 HTTP／真實 Blade 表單回歸已執行：

| 情境 | 測試 | 結果 |
|---|---|---|
| 舊表單無基線，核稿人空白退回 302；背景補號 804；修正核稿人再送 | `test_legacy_validation_retry_never_mints_a_baseline_or_overwrites_background_values` 的 number 案例 | 獨立頁、modal 都沒有補出基線，409 且保留 804 |
| 同上，背景改為分析師真實自動存新稿 | 同方法的 manuscript 案例 | 獨立頁、modal 都 409，新稿保留 |
| 舊表單驗證失敗後，沒有任何並發變動再存 | `test_legacy_form_validation_retry_without_concurrent_change_still_saves` | 獨立頁、modal 都可走原嚴格檢查成功儲存 |
| 新表單驗證失敗後，同時有背景補號與新稿 | `test_new_form_keeps_original_baseline_after_validation_and_merges_background_changes` | 獨立頁、modal 沿用原基線，成功合併且保留新編號／稿件 |
| 玩法與對戰模式無衝突切換 | `test_play_and_matchup_mode_switches_without_conflicts_save_and_preserve_number_and_body` | manual→fixture→manual、玩法切換成功，保留背景編號及稿件 |
| 開窗後自動存稿、同欄位衝突、未改欄位、模式切換衝突與 JSON retry | 同一測試類既有 14 案例與相關賽事／長文同步 suites | 相關 118 tests / 1,285 assertions 通過 |

修正前先執行舊表單重試測試：6 個案例因頁面錯誤補發基線而失敗；修正後再跑上述回歸。這不是正式站操作，沒有寫正式資料或呼叫正式 WP／LINE。

## 相關操作排查（只報告，本 PR 未修改）

以下是原碼可直接推導的觸發條件；沒有在正式資料上操作。是否放寬各操作的安全檢查，留待業主決定。

| 頁面／操作 | 觸發條件與程式位置 | 是否造成未寫入 |
|---|---|---|
| 賽事詳情／班表的刪除 | `ScheduleManager::delete`（`ScheduleManager.php:410–416`）仍用整場 `ScheduleVersion::game`；`ScheduleVersion.php:41–57` 包含稿件 updated_at、notes、game updated_at。工作台無內容變更的自動存稿、背景補號、時間戳更新都可能使已開頁面的刪除 token 過期。 | 是，409，交易回滾，刪除與 WP 刪文不執行。涉及刪稿與補位，本次不放寬。 |
| 後台 `/admin/manuscripts/{type}/{id}` 的短文／BONUS 編輯、核稿 | `ManuscriptController::revision`（`:68–81`）包含整筆稿與指派 updated_at，`:155–156` 與 `:234–235` 核對。分析師內容不變而自動存稿仍更新 submitted_at/updated_at（`WorkbenchAutosave.php:41–45`），會使開啟中的改稿／核稿 token 失效。 | 是，409，不寫稿／不核稿；其他席位或純 game.notes 補號不在此 revision 中，不會單獨觸發。 |
| `/admin/games`、`/admin/games/{id}` 的開放／取消代班、核對並重設 | `LineOperations::versionWithState`（`:65–67`）對整筆 manuscript state（含 updated_at、分數與 WP 狀態）取 hash；`:85`、`:180`、`:235` 仍檢查此 token。背景評分、同內容自動存稿的 syncState、發布／逾時狀態更新，都可能使按鈕 token 失效，即使 open_substitute 未變。 | 是，409；本次不改這些操作的發布／代班安全條件。 |
| 修改賽事中的已發布長文換號：送出之後的遠端 I/O 期間 | 開窗到按儲存的背景更新已由本次合併處理；但 `LongNumberSync.php:122,179` 在 WP 讀寫／claim 期間仍核對整場版本。期間另一席位自動存稿／game touch 仍可能封鎖換號，即使編號本身沒動。 | 是，既有 catch 轉驗證錯誤（422／表單錯誤），本機賽事不儲存；若已嘗試遠端寫入則走既有還原／uncertain。沒有把這個跨系統協調器改成忽略版本。 |
| 修改賽事或後台稿件：背景發布變成 processing/uncertain | `ScheduleManager.php` 的 `unresolvedWp` 檢查、`ManuscriptController.php:46–54` 是業務守門，而不是本次誤判。 | 是，422／表單錯誤；保留既有發布待查守門，不自行放寬。 |

`AssignmentController::store`（:38–48）也保留整場版本比較，但 `routes/ppb_admin.php` 沒有註冊此方法的路由，不能將它報成目前可操作頁面的拒寫問題。本次不改這個保留方法。

出缺勤、月評鑑、影音端點的 revision 主要保護各自的列，不使用本場 notes／稿件的整場 hash；本次沒有發現它們會僅因賽事背景補號或其他席位自動存稿而誤擋的程式依據。這不代表已對正式站所有並發情境實測。

## 驗證範圍

- `GameEditFieldConflictTest`：真實表單與真實 WorkbenchAutosave（SQLite 記憶體）驗證時間戳、背景補號、稿件合併、同欄位衝突、不同欄位合併、偽造基線、作者更換、代班狀態、隱藏時間精度。
- `LongNumberSyncLegacyParityTest::test_field_baseline_rebases_before_number_sync_without_remote_http_in_transaction`：舊開窗版本在另一席位只更新時間後，換號仍成功；Http::fake 驗證遠端呼叫始終在交易外。
- 未修改上述排查項目的程式，也未改 schema、旗標、release.json、部署、正式資料或外部設定。
