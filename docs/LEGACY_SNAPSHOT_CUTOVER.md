# 切換前一次性舊資料重匯入

業主 2026-12-12 決議：正式切換前人工重匯一次，涵蓋 2026-07 起（包含 7～9 月）。不是定時同步，不新增 migration、不註冊排程、不改 release.json；`migrate=false`。本 PR 沒有執行正式匯出／匯入，也沒有取得新的正式資料。

## V2 指令

```sh
php artisan ppb:import-legacy-snapshot /private/cutover-snapshot
php artisan ppb:import-legacy-snapshot /private/cutover-snapshot --apply --confirm-v2-backup --backup-receipt=/private/db-backups/receipt-COMMIT.json
# 只有明確允許覆蓋影音差異時才附加：--update-changed-videos
```

第一行預設 dry-run，只在 RAM 的 `sqlite::memory:` 副本執行規劃；V2 連線只有 SELECT／schema inspection，不使用寫入後 rollback，不消耗 V2 自增序號。執行 CLI 需 `pdo_sqlite`；缺少時拒絕，不自行安裝。副本不複製正式 LINE ID、帳號憑證或 LINE 密文；複製相關 primary/unique indexes（包含 source_pick_id、fixture source/source_id、指派與賽事鍵），不再只複製 scope unique。涉及被排除欄位且會影響 LINE 顯示名稱寫入的 unique index 不支援時拒絕預覽。stdout 僅模式、各表新增／更新／略過數、衝突分類筆數與逐筆影音差異的舊 ID／週次／欄位名（不含欄位值），錯誤僅固定代碼；不輸出稿件、姓名、LINE ID、SQL、路徑或 exception。與歷史 migration 不同，不把明細寫進 Laravel log。

apply 先驗證既有私有備份回條格式（參照 `ops/deploy/isolation/lifecycle.py:165-172`）：

```json
{"file":"v2.sql.gz","database":"V2_DATABASE_NAME","commit":"40位小寫commit SHA","created_at":0,"sha256":"備份檔SHA256"}
```

- 操作者必須先用既有核准流程產生**完整 V2 專用備份**，確認可回復，再給 `--confirm-v2-backup`。本指令不建立／偽造回條，不備份舊庫。
- 回條及備份須同目錄、私人權限（0600 或更嚴格）、非 symlink；檔名不得跨目錄；備份非空、SHA 相同、database 等於目前 V2 連線，時間在過去一小時內，commit 必須等於目前部署 runtime 的 `PPB_V2_RELEASE_COMMIT`（同 `PpbRuntimeCheck` 與 lifecycle.py:170 的比對），缺少或不符一律拒絕。不從本機 git HEAD 推定部署版本，也不另增可繞過的 commit 參數。
- 檔案 hash 不能證明備份的邏輯完整性；完整性／還原演練仍由原備份流程與操作者確認，不能拿任意檔案當備份。
- 正式切換前先停止舊站與 V2 業務寫入，保持匯出／dry-run／apply 期間資料穩定；一次只執行一個人工 cutover。此 PR 不操作停機、維護模式或 Cron。
- apply 在單一 V2 transaction 重新比對現況、取得既有 scope／row lock，失敗 rollback；不呼叫 WP／LINE／GPT／JBOT。dry-run 是當下估計，不是預先授權後續覆寫。

## 格式與保護

核心抽自 frozen `2026_11_26_000015`，原 migration 保持不變、也不重跑：`games/picks/fixtures/videos/analysts.json` 五檔，manifest 每檔 `rows` 與 `sha256` 必須吻合，來源 ID 不重複；分析師 LINE 名稱可附 `analyst_line_names.json` 並列入同一 manifest。

- game：`notes.legacy_source_schedule_id`；pick：`legacy_source_pick_id`／`source_pick_id`；fixture：`source + source_id`。PK 碰到 V2 新資料時不佔用／刪除它，依原匯入規則重新分配 ID，來源 ID 另存。
- 保留 000015 的保守合併：已變動的場次／編號位置、非 legacy_imported 稿件、作者歸屬衝突皆保留 V2 並報衝突；不清空不在快照裡的 V2 資料。不重建已有 archive 但無 submission 的既有處置。尊重 `manuscript.legacy_removed`，不復活已清空的舊稿。
- fixture 若已綁定 V2 賽事而來源內容變動，保留現有 fixture 並報衝突，避免覆蓋官方賽程與開賽時間。
- 000016/000017：既有對應優先、LINE **顯示名稱**僅填 V2 空欄；保留既有非空名稱。沿用已證實的 3988→15／slot4、4008→11／slot5 修正，遇到 V2 改派不強制覆寫。不是任意按同名 ID 改派。
- 000018：透過 `EvaluationSubjects::mappings()` 沿用已安裝的 explicit links，優先於推導／同名；不重跑 migration，不擅自新增、覆寫分析師或重配評鑑主體。
- 不匯入 `csda_users`、正式 LINE ID、OA 綁定或登入資料；000016 的個人／群組帳號搬移不是本次公開戰績與輪值資料重匯的範圍。
- video 首次沿用 000015 日期＋週次配對；只有現有內容完全吻合才接納既有列，否則列衝突。之後以既有 `ppb_schedule_events` 的 `snapshot.video_link` 存 legacy ID→V2 ID 與指紋（`game_id=0` 為匯入工具 metadata，不是賽事），來源改期也不重建。指紋含取消／修訂狀態；V2 改過或刪除時保留並報衝突。任何既有影音內容／日期差異預設均不覆蓋；`video_differences` 逐筆列 source_id、week_no、差異欄位與 local_revision_changed，不含姓名或欄位值。只有明確傳 `--update-changed-videos` 才允許更新可配對的既有列；dry-run 帶此選項仍只做預覽。已刪除、目的週次被佔用或來源 ID 歧義仍不允許覆蓋。事件只含 ID 與 SHA，不含姓名／內文。不新增表或 migration。
- 不把舊長文的 WP ID／網址當原稿、不重發 WP、不建立已驗證 publication 或 WP lock。

## 舊 DB 唯讀匯出：已核實投影規則

來源：業主提供的舊碼唯讀證據（CR 換行轉 LF 後行號）與 2026-12-12 查證的 `pay` DB／`pay_` schema。以下 `ADM`＝`Application/Admin/Controller/AdminScheduleController.class.php`、`SHIFT`＝`Application/Admin/View/AdminSchedule/shift.tpl`、`LSR`＝`Application/Common/Library/LegacyScheduleRepair.php`、`VIDEO`＝`Application/Admin/View/AdminSchedule/videoschedule.tpl`。

```sh
php scripts/legacy/export-cutover-snapshot.php /private/new-cutover-snapshot
# 459已預設允許；其他ID仍須另行確認後才明確加入，例如：
php scripts/legacy/export-cutover-snapshot.php /private/new-cutover-snapshot --accept-matchup-split=460
# 影音預設2026-07，可明確覆寫起始月份：
php scripts/legacy/export-cutover-snapshot.php /private/new-cutover-snapshot --videos-from=2026-06
```

所有 SQL 都是程式內固定 SELECT 白名單，不讀外部契約，不接受任意 SQL。使用另行提供的 SELECT-only 帳號；憑證只取 `PPB_LEGACY_EXPORT_DSN`、`PPB_LEGACY_EXPORT_USER`、`PPB_LEGACY_EXPORT_PASSWORD`（不列值、不修改 .env）。DSN 必須指定 `pay`；不執行 SET／BEGIN／臨時表／DB寫入，不更改 grants。

輸出0700新目錄、0600 JSON＋manifest；stdout 僅筆數。錯誤只允許固定代碼、未核對項目名稱、或明確要求的 matchup **賽事ID清單**；不輸出 SQL、分析師姓名、LINE ID、稿件或 PDO exception。LINE ID 不 SELECT、不匯入、不進 log。本 PR 不接正式 DB，不執行正式匯出／匯入。

### 範圍、型別與拒絕條件

- games 只限 `recommended_time >= 2026-07-01 00:00:00`，無上限，包含未來班次；picks JOIN 該批 `schedule.id=pick.gid`，不另猜 pick 日期條件。
- analysts：`user_type IN (0,1,2)`；LINE名稱：`user_type IN (0,1)`。`COUNT(*)` 已核對為39筆，先前43是 information_schema 估計值，已更正；對應35位分析師、33位LINE名稱，不以固定 ID 白名單取代 user_type 條件。
- 整數／布林轉換延續11/26格式，nullable數值保留null；`market_type/play_value/lottery_no` 的**空字串**轉null。lottery_no非空值保留前導0；稿件內容不壓縮內部連續空白。無效整數／溢位／日期／旗標／玩法／URL拒絕，不猜值。
- reviewer為0或NULL：`EXPORT_UNVERIFIED_EMPTY_VALUE:reviewer`，整批拒絕，沒有選擇預設核稿人。
- `is_win` 原值0／1／2／null輸出；只有1、2視為已結算（SnapshotImporter::importGame）。`market_type` **2＝三路盤，其他＝兩路盤**（GasApiController.class.php:59-65（業主提供之檔名／行號））；僅註明意義，匯出不改碼。
- `writeSnapshot()` 為private，保留內部UNVERIFIED檢查機制；本次月份政策已由業主決定，UNVERIFIED為空。外部直接呼叫私有writer仍然失敗。
- SELECT-only 不能保證跨表一致性；正式cutover仍須先凍結業務寫入。本 PR 不操作停機或 Cron。

### 輸出欄位 ← 舊表.欄位／已核實規則／舊碼出處

直接欄位來源以業主唯讀schema與下表所列舊頁讀取路徑為依據；不把「直接欄位」誤稱為新推導。所有五檔與LINE名稱檔的欄位均列出；raw fixture_snapshot、is_bonus/is_long、recommend_pick/short_analysis只供判斷，最後移除，不產生額外JSON欄位。

| 輸出欄位 | 舊表.欄位／規則 | 舊碼證據 |
|---|---|---|
| `games.id` | pay_schedule.id（來源主鍵） | ADM:800-808 |
| `games.expert_id` | pay_schedule.expert_id，PDO數字字串→整數；空字串→null，0保留 | 業主2026-12-12唯讀核對499場／494有ID；僅供明確啟用的Expert身份步驟 |
| `games.game_type` | pay_schedule.game_type | ADM:1290-1305 |
| `games.game_number` | pay_schedule.game_id（展示編號） | ADM:1290-1305 |
| `games.recommended_time` | pay_schedule.recommended_time 原值 | ADM:1290-1305 |
| `games.lottery_no` | pay_schedule.lottery_no；空字串→null | WordPressApiController.class.php:325；業主(a) |
| `games.matchup` | pay_schedule.matchup 頭尾trim，內部空白保留 | ADM:1299-1305/1599-1605 |
| `games.league` | fixture_snapshot 有三個字串鍵則直接取；否則嚴格拆分規則見下 | LSR:115；ADM:1299-1305/1599-1605；業主(11) |
| `games.away` | 同上 | 同上 |
| `games.home` | 同上 | 同上 |
| `games.prediction` | play_type 4：推＋value；5：value；1/2/3：推＋讓分/不讓分/大小分＋value，最後空白正規化；其他拒絕 | SHIFT:866-876 |
| `games.play_type` | pay_schedule.play_type，僅1～5 | SHIFT:866-876；業主(3) |
| `games.play_value` | pay_schedule.play_value；空字串→null | SHIFT:866-876；業主(a) |
| `games.market_type` | pay_schedule.market_type；空字串→null，不轉換盤型代碼 | GasApiController.class.php:59-65；業主(a)/(e) |
| `games.reviewer_id` | pay_schedule.reviewer；0或null拒絕 | 業主(b)；唯讀schema |
| `games.cancelled` | 固定false：舊表無狀態欄，取消以實體刪除處理 | ADM:1722-1792 |
| `games.has_long` | EXISTS pick WHERE gid=s.id AND is_long=1；輸出bool | ADM:800-808 |
| `picks.id` | pay_analyst_pick.id | ADM shift:252/287/313-314；shiftPublic:1159/1189/1214 |
| `picks.game_id` | pay_analyst_pick.gid（不是pick.game_id展示編號） | 同上 |
| `picks.pick_game_code`（新增、可選） | pay_analyst_pick.game_id 的儲存值，原樣不 trim／不重算 | 業主 2026-12-12 r19m；新增 nullable archive 欄位須先走 migration gate，詳 EVALUATION_LEGACY_SINGLE_PAGE.md |
| `picks.kind` | is_long=1優先long，其次is_bonus=1為bonus，否則short；兩旗標只接受0/1 | 同上；業主(4) |
| `picks.slot` | 同gid／kind內依pick.id ASC從1起算；查詢ORDER BY p.game_id,p.id | 同上；業主(10)與892/892快照核對 |
| `picks.analyst_id` | pay_analyst_pick.analyst_name（數字ID） | ADM shift:252/287/313-314 |
| `picks.is_substitute` | pay_analyst_pick.is_substitute 原整數 | ADM shiftPublic:1159/1189/1214 |
| `picks.is_win` | pay_analyst_pick.is_win：0/1/2/null，不重算 | 同上；SnapshotImporter::importGame；業主(e) |
| `picks.recommend` | 非長文recommend_pick；null／空字串→null，trim並CRLF/CR→LF；長文null | SHIFT:897/899/921/923/945/947/969/971；業主(5) |
| `picks.analysis` | 非長文short_analysis，同上；長文一律null，WP ID不可當原稿 | ADM:1463附近；SHIFT同上 |
| `picks.long_url` | 只有長文且recommend_pick非空才輸出原值，只允許https://csdatw.com或https://www.csdatw.com的完整host；其餘null | ADM:326/1225/1546；SHIFT:1034-1035 |
| `analysts.id` | pay_analyst_profiles.id；user_type IN (0,1,2) | ADM:37-41/53-57 |
| `analysts.name` | pay_analyst_profiles.analyst_name；同一範圍 | 同上 |
| `fixtures.id` | pay_sport_schedule.id | 唯讀schema；LSR:115（league/away/home組成）；ADM:1305/1605 |
| `fixtures.game_time` | pay_sport_schedule.game_time | 唯讀schema；LSR:115（league/away/home組成）；ADM:1305/1605 |
| `fixtures.sport` | pay_sport_schedule.sport | 唯讀schema；LSR:115（league/away/home組成）；ADM:1305/1605 |
| `fixtures.league` | pay_sport_schedule.league | 唯讀schema；LSR:115（league/away/home組成）；ADM:1305/1605 |
| `fixtures.away` | pay_sport_schedule.away | 唯讀schema；LSR:115（league/away/home組成）；ADM:1305/1605 |
| `fixtures.home` | pay_sport_schedule.home | 唯讀schema；LSR:115（league/away/home組成）；ADM:1305/1605 |
| `videos.id` | pay_video_schedule.id | ADM::videoschedule:1813；唯讀schema |
| `videos.month` | DATE_FORMAT(schedule_date,'%Y-%m') | ADM:1813 |
| `videos.date` | schedule_date→YYYY-MM-DD；不移動日曆日期 | ADM:1813；前輪業主日期格式決議 |
| `videos.week_label` | pay_video_schedule.schedule_week 原值 | 唯讀schema；VIDEO:417-418頁面資料列 |
| `videos.sport_tag` | TRIM(pay_video_schedule.matchup)，不改寫球種；nba/epl僅CSS | VIDEO:417-418 |
| `videos.host` | pay_video_schedule.host_name | 同上頁面資料列；唯讀schema |
| `videos.guest1` | pay_video_schedule.guest_1_name | 同上 |
| `videos.guest2` | pay_video_schedule.guest_2_name | 同上 |
| `videos.guest3` | pay_video_schedule.guest_3_name | 同上 |
| `videos.editor` | pay_video_schedule.editor_name | 同上 |
| `analyst_line_names.legacy_analyst_id` | pay_analyst_profiles.id；user_type IN (0,1) | ADM:3150-3152/3309-3311；AnalystRatingController:1152-1154；AnalystPerformanceController:58-61 |
| `analyst_line_names.line_name` | pay_analyst_profiles.line_name，PHP trim；同上範圍 | 同上；SnapshotImporter::lineNames |

### 嚴格對戰拆分與明確例外

A：fixture_snapshot為JSON物件且具league/away/home字串鍵，直接取三值，不回頭拆matchup；聯賽名／隊名可含空白。該三鍵已存在但型別無法判定則拒絕。

matchup輸出前先做頭尾trim，不壓縮內部空白。B：其他情況，matchup以第一個@切開；左側trim後以連續空白切，恰2段才取league/away；右側trim為home。支援文字含空白的 `A @ B` 分隔。缺@、缺值、或左側3段以上，整批丟 `EXPORT_UNVERIFIED_MATCHUP_SPLIT:<id清單>`，不輸出預設值。

業主已確認459，預設允許「第一個空白前為league、其餘為away」；對戰為「WTA美國網球公開賽雙打 詹皓晴 / M.瓊特@謝淑薇 / 奧斯塔佩科」，取league「WTA美國網球公開賽雙打」、away「詹皓晴 / M.瓊特」、home「謝淑薇 / 奧斯塔佩科」。`--accept-matchup-split=<id,id>` 可額外加入其他已確認ID，不取代預設459；其餘不符2-token規則的列仍拒絕。缺@等情況即使在允許名單內仍拒絕。這是業主確認的parse.py相容策略，不冒稱舊控制器曾反向拆matchup。

prediction 的正數讓分加號使用同組PHP `is_numeric(value)`、`value > 0`、`strpos(value,'+') === false`，不換成自訂數字regex；market_type不參與文案。最後 `trim(preg_replace('/\s+/u',' ',...))`。短文則只trim＋正規化CR，不壓縮內部空白或刪空行，不替換資料庫內的字串為模板占位文字。

### 業主已定案：影音預設2026-07起

`--videos-from` 預設 `2026-07`（本次匯入7～12月歷史影音），仍可明確覆寫。只改既有開始月份參數，不新增其他日期條件；篩選仍為 `schedule_date >= 該月1日00:00:00`。月份格式驗證不變。`videos.month_range` 未核對gate已移除，`UNVERIFIED=[]` 保留機制，來源有影音不再阻擋匯出。

### 快照比對與現場限制

`VerifiedCutoverExportTest`：prediction 133/133、has_long 138/138、league/away/home 138/138、影音month/sport_tag 24/24、亂序picks slot 892/892；合成profiles依已核實user_type條件取得與快照相同35／33個ID。測試不記錄真實分析師名字或LINE ID；來源SQLite為記憶體，DATE_FORMAT只在測試註冊與MySQL同格式的函式。

合成來源另驗證kind、NULL、CRLF/CR、長文WP ID不可當原稿、URL、特殊玩法、空字串null、reviewer拒絕、對戰例外、CLI參數、私有writer、影音預設與參數覆寫，以及真實SQL匯出後重匯零衝突。11/26有5場play_type未成功解析為1～3，所以prediction快照基準是已核實的133場；實際來源play_type不在1～5時明確拒絕，不為了通過測試補值。

業主提供歷史筆數：07 93/601、08 93/601、09 91/590、10 93/602、11 90/581、12至今39/252（schedule/pick），只供對帳，不寫死為門檻。正式權限、備份還原、部署commit注入、現場筆數／影音差異未在本PR執行；459拆法採業主明確決議。

## 驗收與復原

記憶體小型 fixture：dry-run 的 V2 SQL 全程零寫入、apply 冪等、來源勝負更新、V2 原生稿保護、manifest 防竄改、備份閘門、explicit links／正式 LINE 綁定不變、已核實改派、July～December 公開月份、SELECT 匯出與匯入 round-trip、拒絕危險 SQL。測試不接正式端點或舊 DB。

正式 cutover 尚需： 停止業務寫入 → 真實 V2 備份／還原驗證 → 私人匯出 → dry-run 審查衝突 → 人工 apply → 比對筆數與公開頁 → 切換。衝突不強制覆寫。apply 已提交後不提供自動反向刪資料；回復使用該次 V2 專用備份與既有核准復原程序。本 PR 不執行其中的正式操作。


## 可選切換步驟：沿用舊 Expert ID（D8）

業主 2026-12-12 唯讀確認：2026-07 起 499 場中，494 場有 `pay_schedule.expert_id`（28284–30847），沒有跨場重複。本 PR **沒有實際匯出或匯入正式資料**，上述是業主提供的來源現況，不是本次執行結果。匯出改為將此欄位納入既有 `games.json` 與 manifest SHA／筆數；SQL 仍僅固定 SELECT，輸出型別仍經 normalizeRows，沒有新查詢端點。

```sh
# 原切換匯出指令不變，新 games.json 會包含 expert_id
php scripts/legacy/export-cutover-snapshot.php /private/new-cutover-snapshot

# 預設 dry-run：預覽整份快照與可新增的舊 Expert ID；V2 正式連線沒有寫入
php artisan ppb:import-legacy-snapshot /private/new-cutover-snapshot --import-expert-ids

# 寫入同一套來源映射結果，兩道確認和原備份回條都不可缺
php artisan ppb:import-legacy-snapshot /private/new-cutover-snapshot \
  --apply --import-expert-ids --confirm-expert-ids \
  --confirm-v2-backup --backup-receipt=/private/v2-backup/receipt.json
```

未帶 `--import-expert-ids` 時原流程完全不建立 Expert 紀錄；帶此選項且 `--apply` 時，缺 `--confirm-expert-ids` 先拒絕，再沿用原本備份真實檔 SHA／權限／一小時／資料庫及部署 commit 一致性閘門。不新增環境變數、不開任何發文旗標、不註冊排程、不自動執行。舊 snapshot 沒有 expert_id 時明列 `field_missing`，不從長文網址或其他ID推測。

### 既有表／狀態證據

| 寫入 | 現有程式證據 |
|---|---|
| 表 `ppb_game_expert_publications` | migration `2026_12_11_000024_create_ppb_game_expert_publications.php:10` |
| `game_id` 唯一且 FK 指向 `ppb_games` | 同檔:12 |
| `wp_site`／`wp_expert_id` | 同檔:13；同站同文章 unique 在:16 |
| `status='published'` | `ExpertPublisher::publish` 成功後寫入的現有值，非新狀態 |
| `wp_request_id`／`payload_sha256` 可 null | 同 migration:14-15，未做 HTTP 就不偽造請求或 payload 證明 |
| 已有 `wp_expert_id` 走 PUT 原篇 | `ExpertPublisher::publish` 的 `$id!==null` 分支，不改該類別 |

以 `SnapshotImporter::importGame` 回傳的 game ID 作為唯一目標（舊 schedule ID 在 notes.legacy_source_schedule_id），相同月份／類型／原編號／推薦時間與改派衝突檢查完全沿用原 cutover 流程；不直接把 source ID 當 V2 PK。映射衝突／刪除來源不會強接到其他賽事。

只新增沒有任何既存列的目標：`wp_site=https://csdatw.com`、原 Expert ID、`status=published`、timestamps。**既有列一律不改**，包括 ID=null、pending、processing、uncertain、published、其他既存站點或不同ID；不補欄、不改狀態／SHA／request／時間。空／0略過。沒有聲稱本步驟曾向 WP 讀回驗證，不新增 `ppb_publications` 或 `wp_locked_at`，不影響 #177 長文補號與其鎖。

`expert_ids.counts` 與 `tables.ppb_game_expert_publications` 會回報 inserted／updated（固定0）／skipped；`expert_ids.skipped_reasons` 累計 `existing_row`、`empty_or_zero`、`field_missing`、`game_mapping_conflict`。dry-run 的 inserted 是「若 apply 將新增」，實際只寫暫存的記憶體副本。副本包含現有 Expert 表的所有唯一索引，避免預覽少算衝突。

整批先檢查同一 Expert ID 是否出現在多個來源 schedule，再檢查該ID是否已由站內其他 V2 game 持有；任一衝突即拒絕整批，不做部分套用，CLI exit1 的 JSON 列數值 Expert／來源 schedule／V2 game ID 與固定原因，`planned_writes=0`。不輸出分析師姓名、LINE ID、稿件、SQL或帳密。來源格式錯誤 fail closed。匯入取 game lock 再檢查既存列，與 ExpertPublisher claim 順序一致，unique 約束仍是競爭下的最後守門；重跑完全不覆蓋。

此步驟完全不呼叫 WP、GPT、ExpertPublisher 或其他網路服務，不改任何發文旗標。必須已有原 000024 表，否則 `V2_EXPERT_ID_SCHEMA_REQUIRED`，工具不建立表、不跑 migration。`release.json` 的 migrate 維持 false。

## 批次 3a 出缺勤與公開編號

出缺勤可選匯入及完整 legacy id 保留清單見 [批次 3a 文件](BATCH3A_LEGACY_PAGES.md)。新增輸出：attendance 的 id/gid/uid/attendance_status 逐欄來自 pay_attendance_record 同名欄；analyst_public_ids.id 來自 pay_analyst_profiles.id（全部列，不能套 roster user_type 篩選）。既有匯入預設不寫出缺勤；需 --import-attendance 與 apply 的明確確認旗標。
