# 切換前一次性舊資料重匯入

業主 2026-12-12 決議：正式切換前人工重匯一次，涵蓋 2026-07 起（包含 7～9 月）。不是定時同步，不新增 migration、不註冊排程、不改 release.json；`migrate=false`。本 PR 沒有執行正式匯出／匯入，也沒有取得新的正式資料。

## V2 指令

```sh
php artisan ppb:import-legacy-snapshot /private/cutover-snapshot
php artisan ppb:import-legacy-snapshot /private/cutover-snapshot --apply --confirm-v2-backup --backup-receipt=/private/db-backups/receipt-COMMIT.json
```

第一行預設 dry-run，只在 RAM 的 `sqlite::memory:` 副本執行規劃；V2 連線只有 SELECT／schema inspection，不使用寫入後 rollback，不消耗 V2 自增序號。執行 CLI 需 `pdo_sqlite`；缺少時拒絕，不自行安裝。副本不複製正式 LINE ID、帳號憑證或 LINE 密文。stdout 僅模式、各表新增／更新／略過數及衝突分類筆數，錯誤僅固定代碼；不輸出稿件、姓名、LINE ID、SQL、路徑或 exception。與歷史 migration 不同，不把明細寫進 Laravel log。

apply 先驗證既有私有備份回條格式（參照 `ops/deploy/isolation/lifecycle.py:165-172`）：

```json
{"file":"v2.sql.gz","database":"V2_DATABASE_NAME","commit":"40位小寫commit SHA","created_at":0,"sha256":"備份檔SHA256"}
```

- 操作者必須先用既有核准流程產生**完整 V2 專用備份**，確認可回復，再給 `--confirm-v2-backup`。本指令不建立／偽造回條，不備份舊庫。
- 回條及備份須同目錄、私人權限（0600 或更嚴格）、非 symlink；檔名不得跨目錄；備份非空、SHA 相同、database 等於目前 V2 連線，時間在過去一小時內，commit 必須為40位 SHA。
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
- video 首次沿用 000015 日期＋週次配對；只有現有內容完全吻合才接納既有列，否則列衝突。之後以既有 `ppb_schedule_events` 的 `snapshot.video_link` 存 legacy ID→V2 ID 與指紋（`game_id=0` 為匯入工具 metadata，不是賽事），來源改期也不重建。指紋含取消／修訂狀態；V2 改過或刪除時保留並報衝突。事件只含 ID 與 SHA，不含姓名／內文。不新增表或 migration。
- 不把舊長文的 WP ID／網址當原稿、不重發 WP、不建立已驗證 publication 或 WP lock。

## 舊 DB 唯讀匯出工具與證據閘門

`scripts/legacy/export-cutover-snapshot.php` 是獨立 PDO CLI：只執行經審核契約內的 SELECT；拒絕非 SELECT、多語句、註解、寫檔／鎖／sleep／未列出的函式。不執行 SET、BEGIN、臨時表或任何 DB 寫入。使用既有 **SELECT-only 帳號**；不調整 grants。輸出新建0700目錄、0600 JSON＋manifest，完成前不提供可用 manifest。命令列和輸出不帶憑證，出錯不印 PDO exception。只輸出筆數；不可把資料目錄加入 git、PR 或一般日誌。

環境名稱（不列值）：`PPB_LEGACY_EXPORT_DSN`、`PPB_LEGACY_EXPORT_USER`、`PPB_LEGACY_EXPORT_PASSWORD`。不修改 `.env`。

```sh
php scripts/legacy/export-cutover-snapshot.php /private/reviewed-source-contract.json /private/new-cutover-snapshot
```

契約格式：

```json
{
  "reviewed": true,
  "start": "2026-07-01 00:00:00",
  "evidence": {
    "getAnalystList": "唯讀來源檔案:行號與擷取SHA",
    "shiftPublic": "唯讀來源檔案:行號與擷取SHA",
    "getAvailableMonths": "唯讀來源檔案:行號與擷取SHA"
  },
  "queries": {
    "games": "經核對、欄位投影為既有 games.json 格式的 SELECT",
    "picks": "經核對、欄位投影為既有 picks.json 格式的 SELECT",
    "analysts": "經核對的 SELECT",
    "fixtures": "經核對的 SELECT",
    "videos": "經核對的 SELECT",
    "analyst_line_names": "選用；只含 legacy_analyst_id 與 line_name 的 SELECT"
  }
}
```

`queries` 的 alias 必須逐一吻合工具的 `FIELDS` 白名單；不得有額外欄位（尤其 LINE ID）。可用 `:start/:end` 參數，`end` 固定為執行當下 Asia/Taipei，games 另做輸出日期邊界驗證。來源各表的日期／外鍵範圍與 slot 分組規則須先核對後填入 SQL；不是把上面的說明字串直接拿去執行。沒有核對契約就 fail closed。SELECT-only 不等於一致性快照，必須在人工 cutover 凍結來源寫入後匯出。

### 已有證據與未驗證項目（不得略過）

1. PR #132 說明證實 11/26 的五檔是 **GET 舊管理頁 HTML 解析**，不是直接 DB 匯出；000015 只保存正規化 JSON，因此不能從該 migration 推論所有來源 SQL／欄位。現有 `ops/legacy-readonly/evaluation-snapshot.php` 證實部分 `pay_schedule/pay_analyst_pick` 數值欄位與戰績條件，但沒有完整公開頁與正規化 exporter。
2. 使用者已核實：舊 `getAvailableMonths` 有 2026-07～12，並授權從 July 起。本 PR 測試六個月份，但**沒有拿到新正式快照**，不宣稱正式頁已補齊。
3. **切換前仍須補齊**舊 `getAnalystList/shiftPublic/getAvailableMonths` 原碼擷取（含 SHA／行號）、實際 schema、game_number 與 source schedule ID 分別對應、手動對戰拆分、play_type/market_type、cancelled/has_long、pick.kind/slot 的投影、video 日期／週次欄位、LINE 顯示名稱來源。未經確認的 SQL 不附預設值、不猜測。
4. 公開輪值表會列未來班次；本次業主指定「至匯出當下」。未來推薦時間但已建立的班次是否也要帶入，與嚴格推薦時間上限是否相容，尚待來源／業主核對。工具先遵守 games 推薦時間不晚於匯出當下，不自行擴大。
5. 舊站真實匯出筆數、既有 video 首次配對的衝突、正式 DB 權限與備份／還原有效性均未執行驗證。本 PR 不加 migration。

## 驗收與復原

記憶體小型 fixture：dry-run 的 V2 SQL 全程零寫入、apply 冪等、來源勝負更新、V2 原生稿保護、manifest 防竄改、備份閘門、explicit links／正式 LINE 綁定不變、已核實改派、July～December 公開月份、SELECT 匯出與匯入 round-trip、拒絕危險 SQL。測試不接正式端點或舊 DB。

正式 cutover 尚需：核實來源契約 → 停止業務寫入 → 真實 V2 備份／還原驗證 → 私人匯出 → dry-run 審查衝突 → 人工 apply → 比對筆數與公開頁 → 切換。衝突不強制覆寫。apply 已提交後不提供自動反向刪資料；回復使用該次 V2 專用備份與既有核准復原程序。本 PR 不執行其中的正式操作。
