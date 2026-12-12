# 單人評鑑頁：業主 2026-12-12 決策

## 路由與保留範圍

`GET /admin/evaluations/{legacy|v2}/{id}` 直接輸出 analyststats 的完整獨立文件，不套 V2 layout、頂欄、側欄或 iframe，也不另開 `/page`。保留 auth、secure host、active、evaluations.view 與 private/no-store。標題「{姓名} - 分析師個人戰績」。

刪除 `/admin/evaluations` 與其列表 view/index action；刪除 evaluations-preview 三路由、controller、report、兩 view、JS、測試與 acceptance 的兩筆預覽檢查；刪除薪資 report 的作業欄、側欄「月評鑑與薪酬」與預覽項目。`format=csv/summary` 明確 404。

原 `EvaluationController::save` 的 manual/rate/rebuild/input/salary_snapshot、scheduleRating、videoReceipt、EvaluationWriter/Service/Report/Subjects、所有原資料表與資料均保留。出缺勤／影片頁、LIFF、排程評分 modal、分析師列表與公開排行榜不改。

注意：單人頁的出勤與影片輸入 UI 已依要求移除，原寫入 API 仍存在；出缺勤頁原先指向 `#evaluation-attendance` 的更正連結仍保留，但此錨點已不存在，待批次3處理。

## 舊來源與呈現

來源為本次附件 analyststats.tpl（第4–7份），重組 1720 行，原 CRLF SHA256 `31dc2ae332a2581f2fcb3a5ecaea91a2d41e6d5dc4d03c01ecb775eacf3c197b`。僅此模板存為測試夾具；第8–11份舊 PHP 程式碼未存入 repo。inline CSS 完全相同。

資料由原 EvaluationService::load 產生，LegacyEvaluationPage 只做顯示映射：subject.label、analyst_level（null/0＝新銳）、目前 rating_level 的 rank 圖（未知預設 C，ADM:2910–2918）、既有 performance/view/manual。結果列沿用 selected records/absences，再按 ADM:2696–2772 過濾已結算短文、截至今日長文與缺勤，日期 m/d(週)、既有三區評分加總與原徽章。沒有稿件內容顯示空白，沒有賽事對戰顯示 `-`。

對戰以 `notes.legacy_source_schedule_id` 對應。000015 與 SnapshotImporter 均允許主鍵衝突時分配不同 V2 ID，禁止假設 V2 id 等於舊 schedule id；多個對應時不猜其中一個。

### 與舊模板逐字不同之處（資料／安全接線）

1. PHP echo 改 Blade 的 escaped output；JS 內由 Js::from 編碼；DECIMAL 字串先轉數字，保留舊 PHP 直接輸出數字的加法語意，避免字串相加。頭像 onerror 的首字也安全編碼，避免把姓名插入可執行字串。沒有引入 favicon、外部 CSS／JS 或新圖片。
2. U() 改 V2 既有 route。返回仍優先 from=AnalystRating、其次 referer analystlist、最後排行榜；V2 列表的實際 `/admin/analyst-list` 亦映射同一返回目的地（URL 接線），沒有改 window.top。換月仍 window.location.href，不保留 from，照舊。
3. analystId 改主體字串、data-pick-id 改來源字串；GET 評分附目前月份，否則無法套 V2 當月歸屬檢查。
4. POST 附 CSRF header、每次新 UUID、revision、source_sha256、月份；revision/source 隱藏值由伺服器渲染。仍 alert/reload。
5. 舊 GET ensureEvaluationExists 不移植；頁面與月份／評分 GET 只有 SELECT，不寫預設列。
6. 薪資短文／長文明細 JSON 增加 gameNoUnverified 僅供 tooltip，缺值時對應儲存格標待查證，不改可見編號；renderer 其餘原文不變。
7. 有原始 legacy 編號就逐字顯示；未回填時保留既有 V2 顯示並以 title 標「待查證：賽事編號來源」。這是業主後續修訂，不能用現在的 schedule 編號假造原值。

## 四支 JSON 舊 AJAX 對應

| V2 同主體路徑 | 舊來源 | 行為 |
|---|---|---|
| GET months | ADM:2847–2886 | LegacyReader 以既有受限 SELECT 分頁讀實際 recommended_time：舊 strtotime(-6 months) 的月份起點至本月底，分組倒序最多6個；保留 PHP 月底 overflow 語意。V2 新增稿使用同一主體的原 loadLocal authored records 判定月份，非固定六顆。無資料 code0/data[] |
| GET rating?pick_id= | ADM:2158–2207 | 僅當月該主體 selected.records；回原九評分欄位及 code/msg/data；全零＝尚無評鑑資料 |
| POST saveRating | ADM:2213–2261 | 原 EvaluationWriter rate、同交易重算 cached；不寫舊庫 |
| POST saveEvaluation | ADM:2920–2998 | 原 writer manual；W5 字串 `"null"` 轉 0，刻意照舊 PHP floatval 行為，會影響平均；勝率加分不採前端值 |

GET 均需 evaluations.view；POST 仍需 evaluations.manage、節流30/分鐘。V2 比舊免登入 getRating/months 更嚴格。無 manage 回 `{code:0,msg:'沒有評鑑儲存權限'}`；409 回 `{code:0,msg:'資料已被更新，請重新整理後再試'}`。這兩句是規格指定的 V2 安全差異。格式錯誤、來源失敗不暴露 SQL 或內文。

## 原始編號：只透過 cutover，不擴權

業主確認 ppb_legacy_ro 無 pay_analyst_pick.game_id SELECT 權限，catalog.data_columns 亦沒有。**未改 evaluation-snapshot.php、evaluationSafeRows、catalog 或任何舊庫權限。**

- 切換匯出 SELECT 加 `p.game_id AS pick_game_code`；只讀來源，與 p.gid（賽程 FK）分開。
- 新 migration `2026_12_14_000026_add_legacy_pick_game_code.php` 僅加 nullable varchar(30) 欄位 `ppb_legacy_pick_contents.legacy_pick_game_code`，不回填，不改原欄位或資料。
- SnapshotImporter 在原備份／apply 閘門內原樣寫入：不 trim、不推算、不改前綴、不依格式改值；僅檢查型別與欄位長度。缺此可選欄位的舊快照不覆蓋已存值。新格式有此欄位但 migration 未完成時 fail-closed，不自行建欄。
- migration 前、cutover 匯入前，顯示 fallback，不宣稱取得儲存值。既有切換匯入具 dry-run、backup receipt、明確 apply、冪等保障。
- migration 走原 gate；release.json migrate=false，這次不執行正式 migration、匯出、回填或部署。down() 只移除此新增欄位，會失去已匯入的原始編號，回復前須依原備份流程保留它。
- 單人結果表與薪資短文/BONUS/長文明細共用 LegacyPickGameCode。V2 原生維持目前 G/E＋game_number。其他頁／LIFF 不改。
- 薪資出缺勤明細依 AnalystRating:768/812 顯示 schedule.game_id 純數字，沒有 G/E；與 pick.game_id 是不同欄位。

## #195 修正與待核清單

F1：SSR 所有 pending/failed 金額、評分、評級／異動及總計與 progressive JS 一致；失敗優先，再載入中，不拿0冒充未載入。F2 空列一律「目前沒有資料」。F3 三薪資內頁移除 favicon，其他頁保留。F4 legacy 對應只 SELECT 所需 key，JSON_VALID 保護非 JSON notes，本次明細涉及的 native／legacy key 各批次讀取一次並快取，重複對應不猜；不再每列讀全表到 PHP。F5 已移除列表側欄。F6 出缺勤純數字按新確認修改。

未核而不臆造：
- 姓名沿用 subject.label，未證明每位和舊 analyst_name 相同。
- 切換前新舊資料覆蓋範圍、舊稿內容缺漏照空值；原始編號缺值照 fallback/title，不把舊站查核筆數當成 V2 匯入驗收結果。
- bonus 舊 modal 可調 -10..10，本批新 JSON adapter 依規格暫用 V2 0..10，負分回 code0；原共用寫入路徑不擴張或改動。
- 頭像與 rank_s/a/b/c.png 只寫舊路徑，圖片由業主另行提交；不生成或換用 people 素材。
- /Admin/AnalystPerformance/index 暫轉 ppb.performance，仍標未驗證；三個 AnalystRating 轉址已核且保留 month。
- 舊排行榜來源有姓名連結與既有 V2 fixture 不一致，本批不改排行榜，也不改分析師列表的權限條件。

回復 UI 可 revert 本 PR；資料欄位由獨立 gated migration 管理，不自動清除歷史資料。
