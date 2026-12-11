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

## 舊 DB 唯讀匯出：內建 SQL，不需外部契約

依業主 2026-12-12 05:10 唯讀查證：DB `pay`、前綴 `pay_`。`scripts/legacy/export-cutover-snapshot.php::queries()` 內建 SELECT；不再讀取 reviewed-source-contract.json，也不接受操作者自訂 SQL。只使用 SELECT-only 帳號、不執行 SET／BEGIN／寫入／排程，不更改 grants。

```sh
php scripts/legacy/export-cutover-snapshot.php /private/new-cutover-snapshot
```

憑證僅從 `PPB_LEGACY_EXPORT_DSN`、`PPB_LEGACY_EXPORT_USER`、`PPB_LEGACY_EXPORT_PASSWORD` 讀取（不修改 .env、不列值）；DSN 必須明確指定 dbname=pay。輸出新建0700目錄、0600 JSON＋manifest；stdout 只有筆數，錯誤只給固定代碼或下列未核對的**欄位名**，不輸出 SQL、姓名、LINE ID、資料本文或 PDO exception。LINE ID 本批完全不 SELECT、不匯入；沒有將其加入 stdout/log。若後續需另存，只可私有檔案，不能改正式綁定。

### 已定案範圍

- games：`pay_schedule.recommended_time >= '2026-07-01 00:00:00'`，**無上限**，包含已排好的未來班次。
- picks：JOIN `pay_schedule.id = pay_analyst_pick.gid`，以同一 schedule 條件篩選，不另外限制 pick 的時間。
- analysts／fixtures／videos／LINE 顯示名稱直接 SELECT；不憑猜測替其他表增加日期篩選。影音 `month` 尚未核對，因此有影音就拒絕產生完整快照。
- SELECT-only 無法保證跨表讀取一致，正式 cutover 仍須先凍結業務寫入。本 PR 不操作正式環境。

### 輸出欄位 ← 舊表.欄位

以下涵蓋 `database/data/legacy-import-20261126` 五檔全部欄位及選用 LINE 名稱檔。來源只有已查證 schema、舊快照與業主本輪確認的型別／日期規格；**有欄位不代表已證實轉換演算法**。標「未核對」者遇到相關非空資料即讓整次匯出失敗，無預設值、無半份 manifest；錯誤列出待確認欄位，不含資料值。

| 輸出欄位 | 舊表.欄位／狀態 |
|---|---|
| `games.id` | pay_schedule.id |
| `games.game_type` | pay_schedule.game_type |
| `games.game_number` | pay_schedule.game_id |
| `games.recommended_time` | pay_schedule.recommended_time |
| `games.lottery_no` | pay_schedule.lottery_no |
| `games.matchup` | pay_schedule.matchup |
| `games.league` | 未核對：不能由 matchup／fixture_snapshot 猜拆分 |
| `games.away` | 未核對：不能由 matchup／fixture_snapshot 猜拆分 |
| `games.home` | 未核對：不能由 matchup／fixture_snapshot 猜拆分 |
| `games.prediction` | 未核對：schema 無同名欄位，不猜 play_type/play_value 的文案 |
| `games.play_type` | pay_schedule.play_type |
| `games.play_value` | pay_schedule.play_value |
| `games.market_type` | pay_schedule.market_type |
| `games.reviewer_id` | pay_schedule.reviewer |
| `games.cancelled` | 未核對：schema 未提供對應，不預設 false |
| `games.has_long` | 未核對：是否由 analyst_pick 推算及條件待舊碼，不預設 false |
| `picks.id` | pay_analyst_pick.id |
| `picks.game_id` | pay_analyst_pick.gid（來源 schedule ID，非 pick.game_id 展示編號） |
| `picks.kind` | 未核對：is_bonus/is_long 優先順序與互斥規則未證實 |
| `picks.slot` | 未核對：槽位編排／排序演算法未證實 |
| `picks.analyst_id` | pay_analyst_pick.analyst_name（數字分析師 ID） |
| `picks.is_substitute` | pay_analyst_pick.is_substitute |
| `picks.is_win` | pay_analyst_pick.is_win |
| `picks.recommend` | 未核對：recommend_pick 的種類分流／空值規則 |
| `picks.analysis` | 未核對：short_analysis 的種類分流；長文可能是 WP ID，不可當原稿 |
| `picks.long_url` | 未核對：recommend_pick 的長文網址分流規則 |
| `analysts.id` | pay_analyst_profiles.id；**收錄範圍未核對** |
| `analysts.name` | pay_analyst_profiles.analyst_name；**收錄範圍未核對** |
| `fixtures.id` | pay_sport_schedule.id |
| `fixtures.game_time` | pay_sport_schedule.game_time |
| `fixtures.sport` | pay_sport_schedule.sport |
| `fixtures.league` | pay_sport_schedule.league |
| `fixtures.away` | pay_sport_schedule.away |
| `fixtures.home` | pay_sport_schedule.home |
| `videos.id` | pay_video_schedule.id |
| `videos.month` | 未核對：需推算或舊碼指定，不能自行取日期前7字 |
| `videos.date` | pay_video_schedule.schedule_date → YYYY-MM-DD；本輪業主確認，去除 DATETIME 時分秒，先驗證日期有效性，不做 UTC 日期位移 |
| `videos.week_label` | pay_video_schedule.schedule_week（原值，不將數字猜成第一周等標籤） |
| `videos.sport_tag` | 未核對：不能僅憑欄位名把 matchup 當 sport_tag |
| `videos.host` | pay_video_schedule.host_name |
| `videos.guest1` | pay_video_schedule.guest_1_name |
| `videos.guest2` | pay_video_schedule.guest_2_name |
| `videos.guest3` | pay_video_schedule.guest_3_name |
| `videos.editor` | pay_video_schedule.editor_name |
| `analyst_line_names.legacy_analyst_id` | pay_analyst_profiles.id；**收錄範圍未核對** |
| `analyst_line_names.line_name` | pay_analyst_profiles.line_name；**收錄範圍未核對** |

### 11/26 型別與影音日期（第二輪修正）

序列化統一經 `normalizeRows()`：id、legacy_analyst_id、game_id、game_type、game_number、play_type、market_type、reviewer_id、slot、analyst_id、is_substitute、is_win（以及若投影有提供的 is_bonus/is_long）輸出 integer；原本為 null 者保留 null。cancelled／has_long 僅接受 0/1、字串 0/1 或 bool，輸出 boolean。拒絕小數、非整數字串與超過 PHP_INT_MAX 的值；不以猜測值代替錯誤。lottery_no、play_value 與稿件文字不轉數字、不修剪，前導0／換行保留。

videos.date 接受有效 YYYY-MM-DD 或 YYYY-MM-DD HH:mm:ss，固定輸出 YYYY-MM-DD；不讓 importer 再接時間後形成雙重時間。月份規則仍未核對，**日期格式已確認並不代表可自行推導 month**。

字串來源回歸使用 PDO 字串型別的**合成、已投影 fixture**，經同一序列化／manifest 路徑後匯入兩次，確認零作者改派衝突；沒有為測試加入正式 CLI 的跳過未核對閘門選項，也沒有聲稱已完成尚未知的來源欄位投影。

### 分析師兩份清單的實際範圍：未核對

| 清單／觀察時間 | 已證實的範圍 | 本輪行為 |
|---|---|---|
| 本次 pay_analyst_profiles 全表 | 業主唯讀觀察43筆 | 不當作歷史清單的正確收錄範圍 |
| 11/26 analysts.json | 35位；已知未收錄的31～34為 user_type=3 | `analysts.inclusion_scope` 未核對；有資料即拒絕匯出 |
| 11/26b analyst_line_names.json | 33位；相較35位清單再少35、36，為 user_type=2 | `analyst_line_names.inclusion_scope` 未核對；有資料即拒絕匯出 |

43與35是不同時間／來源的觀察，不自行解釋其全部差集；不能僅憑上述例子就寫 user_type IN／NOT IN，也不猜新增、停用或日期條件。兩個 scope 標記是**收錄規則的錯誤代碼，不是 JSON 資料欄位**。SQL 保留唯讀觀察能力，但正式 export 在建立輸出目錄／manifest 前拒絕，等待業主舊碼核對。測試鎖住 user_type 0／1／2／3 一律受此閘門保護，沒有偷偷選一組名單。

待核對共13個欄位＋2個分析師收錄規則：games 6欄、picks 5欄、videos 2欄，以及 analysts.inclusion_scope／analyst_line_names.inclusion_scope（與程式 UNVERIFIED 清單一致）。這表示**含 games/picks/videos 或任一分析師清單資料的真實快照目前會明確拒絕匯出**，不是已可直接做正式完整匯出的承諾。下一步只需業主提供這些欄位的舊碼規則，再在同分支實作；不再需要操作者編寫 SQL 或額外契約。

業主提供的歷史唯讀筆數（供對帳，非程式寫死的驗收門檻）：2026-07 93/601、08 93/601、09 91/590、10 93/602、11 90/581、12至今39/252（schedule/pick）。未來班次與新上傳可令筆數變動，本 PR 未實際連線重數。其餘仍待現場驗證：正式 SELECT-only 權限、V2 pdo_sqlite／私有備份讀取權限、部署 runtime commit 注入、真實備份還原與影音差異清單。

## 驗收與復原

記憶體小型 fixture：dry-run 的 V2 SQL 全程零寫入、apply 冪等、來源勝負更新、V2 原生稿保護、manifest 防竄改、備份閘門、explicit links／正式 LINE 綁定不變、已核實改派、July～December 公開月份、SELECT 匯出與匯入 round-trip、拒絕危險 SQL。測試不接正式端點或舊 DB。

正式 cutover 尚需：核實13欄與2份分析師收錄規則 → 停止業務寫入 → 真實 V2 備份／還原驗證 → 私人匯出 → dry-run 審查衝突 → 人工 apply → 比對筆數與公開頁 → 切換。衝突不強制覆寫。apply 已提交後不提供自動反向刪資料；回復使用該次 V2 專用備份與既有核准復原程序。本 PR 不執行其中的正式操作。
