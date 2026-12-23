# 2026-12-11：經來源核對的 LINE／LIFF／Expert 對齊

依據業主提供的 `v2-guess-audit.md` v8、`guess-verify-output` 節錄及 `expert-recommend-gpt-prompt.txt`。只處理修正單 (1)–(18)，不將官網成品當作原稿規則的證據。程式註解採用 WPF／LLF／PIP／ADM／LSR 舊檔縮寫與行號。

## 業主決定

- **D8**：每場賽事只建立一篇 Expert，先保存第一次 POST 回傳的 ID，以後只 PUT 同一 ID。刻意不照舊排程反覆 POST、覆蓋 expert_id 的行為；本批不新增排程或自動發布。
- **D13**：分析師 1–5 的推薦、推薦投注與合盤推薦使用同一次 GPT 呼叫；prompt 逐字取自 WPF:644–711。模型 gpt-5.4，system、300 tokens、JSON response format、30 秒皆依來源。只由 Expert 發布流程呼叫，Expert 旗標關閉時不呼叫。
- **D15**：GPT 失敗時，有分析師座位的推薦／推薦投注與合盤推薦均為「特殊玩法」，Expert 繼續依發布旗標送出；空位依 D17 保持空字串。這是修正舊 PHP 5.6 將字串以文字鍵索引、取得第一個位元組的 bug，並非逐字沿用舊錯誤輸出。
- **D16**：保留 LLF:769 `/^[—－]/` **沒有 `u`** 的實際行為。`— 引文`、`－ 清單`、`▍ 小標`、`────` 都會被刪除。行首 `▍` 無法進入後面的 subheadingCSS；行中 `▍` 若未先被其他規則過濾，仍使用舊 subheadingCSS。不得自行加 `u` 修正。
- **D17**：沒有排分析師的空位，五個資料欄位一律為空字串；不讀取 GPT 結果。只有有分析師的座位才套用 D15，空位狀態仍為「正常」（WPF:422–430）。
- 排序同分時，舊碼沒有定義順序；V2 穩定保留原始 ID 順序。HTML 跳脫為業主要求保留的安全差異。

## 必要的 create-only migration 000024

只新增 `ppb_game_expert_publications`，`game_id` 唯一，保存 `wp_expert_id`、站點與發布 claim 狀態。**不改既有表、不改既有資料、不回填。**

不能直接沿用舊表的原因：

1. `database/migrations/2026_12_11_000023_create_ppb_manuscript_features.php:19–22` 將 `ppb_expert_publications.assignment_id` 設為非空、唯一、restrict-on-delete 外鍵。身分屬於單一分析師指派，沒有場次鍵，不能保證 D8 所要求的場次層級唯一身分；改指派或刪指派也不該改變 Expert ID。
2. `app/Services/Ppb/VerifiedWpRecorder.php:26` 明確拒絕非 `post` ID。`app/Models/PpbGame.php:28–35` 將一般 publications 視為發布鎖及待查證據。
3. `app/Services/Ppb/Line/LineOperations.php:17–29` 的 #177 補號檢查要求每筆有效 publication 恰好對應一筆已驗證的 long state。把 Expert 塞進這裡會阻擋長文補號，也會重新造成 Expert 鎖賽事的問題。

新 Expert 路徑不寫 `ppb_publications`、不呼叫一般 post recorder、不寫 `wp_locked_at`。#177 的號碼解析、baseline、只換編號與 proof 查詢維持原程式。Expert 與長文 post ID 不可混用。

`resources/ppb/release.json` 的 `migrate` 維持 **false**，000024 必須另走既有 migration 閘門；本 PR 不執行正式 migration，也不讓部署自動執行。

### down() 與回復

`down()` 只允許移除空的新增表；表內有任何紀錄時拋出 `PPB_GAME_EXPERT_REQUIRES_REVIEWED_RECOVERY`，不自動丟失 Expert 身分。正式回復應先關閉 Expert 發布旗標並停止相關操作，備份新表、核對所有已建立的 Expert ID 及 processing／uncertain 狀態，再經人工審查決定是否清理新表並執行空表 down。WP Expert 文章不由 down 刪除。保留非空表、回復應用程式版本也是可行的回復方式。此文件不是執行回復或刪資料的授權。

## 長文網址、對帳及排班總表

本次按業主提供的舊碼摘錄復原新建網址。舊版 ThinkPHP 檔案未包含在此工作區，排班對照採用專案留存的匯出程式和舊碼行號。

- 綁賽事長文依 `Application/WordPress/Controller/WordPressApiController.class.php` 第 924–954 行。LINE 私訊與 LIFF 共用台北當日 `md_L` 加序號，從 01 起算，至少兩位。計算推薦日期為台北今天、`is_long=1` 且 `recommend_pick != ''` 的筆數再加一。以發文當天決定日期前綴，計數不使用發文時間、文章 ID 或不重複網址數。
- 原生長文依 `ppb_submissions.kind=long`、非空 `recommend_pick` 及 `ppb_games.recommended_at`，將台北當日零時到次日零時的半開區間轉 UTC。匯入稿依 `ppb_legacy_pick_contents.legacy_recommended_time` 台北時間及封存的同名欄位。已有非空 V2 長文以 `legacy_source_pick_id` 對到 `source_pick_id` 時只計 V2 那筆。匯入時可能只有封存資料有網址，甚至沒有對應投稿，見 `SnapshotImporter.php` 第 470–543 行。
- 獨立長文依 `Application/Line/Controller/LiffController.class.php` 第 347–366 行，使用台北 `md_LHis`，例如 `0719_L190640`。兩類文章更新只送 `target_post_id`，不送 slug，不改既有文章網址。
- 排班長文位置對照 `Application/Admin/View/AdminSchedule/shift.tpl` 第 1034–1035 行及 `AdminScheduleController.class.php` 第 326、1225、1546 行。見 `scripts/legacy/export-cutover-snapshot.php` 第 155–173 行和 [舊資料欄位對照](LEGACY_SNAPSHOT_CUTOVER.md)。沿用原本的舊稿、已核對 WP 連結選擇規則，合併 V2 長文 `recommend_pick`，同場同網址只列一次。只使用經驗證的 csdatw.com 或 www.csdatw.com HTTPS 網址，文字與 href 同為網址並另開分頁。文章 ID 不組成網址。

### WordPress 撞名與逾時

UUID 保留在發布請求及稽核資料，網址允許 WP 轉小寫或加單一數字尾碼（從 `-2` 起）。已知文章 ID 或建文回應中的候選 ID 以 ID 讀回。候選 ID 在驗證前不能作更新目標。舊 UUID 請求仍用原 slug 精確查詢。

新請求若缺少 ID，WordPress 的精確 slug 查詢無法找到加尾碼的文章。以作者分頁唯讀查詢已發布文章，查詢起點預留一天涵蓋站點時區，再以 `date_gmt` 比對建文前保存的 UTC 時間。核對原 slug 或數字尾碼、作者、發布狀態、標題和內容指紋，排除已有稿件版本綁定的 WP ID。只有唯一相符並通過既有版本檢查才採用。未找到、無法核實或多筆相符均保留待核對，不重送建文。未改 WP 接收端，測試使用模擬回應。

## 功能與安全邊界

Expert：POST `/wp/v2/expert` 須 201；更新用 PUT；再 POST `/acf/v3/expert/{id}`，外層只有 `fields`。建立後先存 ID，再送 ACF；ACF 失敗保留 ID 並標 uncertain，不自動重建。沒有 author payload、沒有作者讀回比對。後台存檔僅重發已存在的 Expert，短文／BONUS 上傳不觸發 Expert。本批不新增首次發布入口或排程；不自動採用／回填舊表 ID。原有「處理中不可覆寫」改接到新表；Expert 稿件來源重複或 game／kind／分析師歸屬不符時，在 GPT／WP 外呼前拒絕。

長文：來源純文字保留在 V2；格式依 LLF:719–833，三行標頭用固定 `&thinsp;` 與舊 style。更新不送 slug，仍用 target_post_id。私訊於收稿及發布各校正一次，LIFF 一次；已保存的渲染快照在補號重發時繼續沿用，不重新 GPT。評分採完整五項原文，僅保存 typo／tone，缺鍵 20／10，低分不擋稿。

私訊／LIFF：採伺服器身分；原文切分保留推薦的前後空白及分析內部空行。選單最多十二選項加取消，超過才分頁。私訊自己的短文有 24 小時上限，開放代班沒有上限；LIFF 只列自己的短文非開放代班，沒有 24 小時上限。長文只列本人。開賽後禁止列出與提交維持 PR #169；時間窗於送出時重驗。代班將原負責人出勤覆寫為 2，不以出勤 1 判斷開放。

刪文：獨立 `PPB_LINE_WP_DELETE_ENABLED`，預設 false。僅 production、登入旗標與 policy ready、固定 WP 站點及設定憑證成立才可送出；只 POST `yl/v1/delete-post`，body 為 `{post_id, force:true}`。須 HTTP 成功且 `ok === true`；結果不明標 uncertain，不重試。刪整場時，只處理 WP 長文及其處理狀態／稽核，不刪任何 V2 賽事關聯資料、不改原 publication 證據；之後仍由 `ScheduleManager::delete` 的 scope 鎖、WP／投稿／歷史／取消狀態閘門決定能否刪除，並由原方法寫 game.deleted 與補號。取消同樣保留原發布與編號閘門。只處理 long，絕不送 Expert ID。管理員更正一般指派不標記為代班；長文是本人投稿，不走短文／BONUS 的代班缺勤程序。若長文仍被評鑑豁免引用，先阻擋，不自動破壞該關聯。原稿版本及 schedule audit 留存。

## 刻意保留與不處理項目

- 5 MiB／60,000 字及 LIFF 3000／60000／5120 KB 上限保留；舊碼沒有上限，待業主決定。
- PR #169 的開賽後禁止上傳及 HTML 跳脫保留。
- #177 的編號格式與修正不納入本批另改。
- `/help` 原有回覆維持；舊 Flex 按鈕連結不在本批。管理指令只照舊空殼回覆，不實作對外更新。
- v8 仍未驗證的 E2、G1、G5、G6、H4、H5、I1 維持原樣：V2 專屬錯誤文案、GAS 官方來源證據、聯賽映射證據、JBOT 調校值、月薪資篩選、#106 欄位語意、保留年限。保留既有 V2 節流與權限。
- 不改舊站、舊庫、正式 WP／LINE／LIFF 設定、正式綁定、Cron、IAM、workflow、GitHub variables 或 .env。所有會對外動作的開關維持預設 false。

## 修正單逐項對照與回歸測試

| 項目 | 舊碼出處 | V2 檔案 | 主要測試 |
|---|---|---|---|
| 1 Expert 建立／更新、ACF、場次唯一 ID、GPT、排序 | WPF:318–540、555–750；ADM:1482–1485；D8/D13/D15 | `ExpertPublisher.php`、`ExpertRecommendPrompt.php`、000024 | `ExpertPublishTest`：201、PUT 重用、ACF、失敗保留 ID、精確 prompt、fallback、排序、代班／同名、後台 HTTP 改稿 |
| 2 長文日期序號 slug，更新只送 target | WPF:924–954 | `LineManuscriptEffects.php` | `VerifiedLegacyParityTest::test_wpf_924_today_long_serials_and_update_omits_slug` |
| 3 三行標頭、thinsp、舊 style | WPF:888–902；LLF:739–743 | `LineManuscriptEffects.php`、`LongTextFormatter.php` | `VerifiedLegacyParityTest::test_wpf_900_header_is_exact_legacy_html_and_uses_matchup_split_without_fixture`；`LineMatchPublicationParityTest` |
| 4 長文舊演算法與獨立文；保留 HTML 跳脫 | LLF:719–833；LSR:149–161；WPF:906–921；D16 | `LongTextFormatter.php` | `LongPostRulesTest` 全部原對抗輸入＋3000 組來源 oracle 比對；`LongPostReviewTest` 的 D16 四種輸入 |
| 5 GPT 校正原文／範例、120 秒、模型與呼叫次數 | WPF:1098–1171；PIP:276/312；LLF:330 | `LegacyGptPrompts.php`、`LineManuscriptEffects.php`、`LineWebhook.php`、`StandalonePosts.php` | `VerifiedLegacyParityTest` 精確 JSON／timeout／短輸出／非 200；獨立文一次；`LineWebhookTest::test_pip_276_and_wpf_908_adjust_message_long_twice_only_in_production` |
| 6 五項評分、模型分流與缺鍵預設；不擋稿 | LLF:964–1009、122–128；WPF:1412 | `LegacyGptPrompts.php`、`LineManuscriptEffects.php`、`config/ppb_line.php` | `VerifiedLegacyParityTest::test_llf_964_and_wpf_1412_scoring_prompt_models_defaults_and_nonblocking_low_scores`；無效 JSON 預設；既有 test realm 零外呼測試 |
| 7 12 選項＋取消；舊標籤與後綴 | PIP:681–684、708–759、806–830 | `AnalystPortal.php`、`LineWebhook.php` | `LineWebhookTest::test_pip_742_eleven_choices_fit_one_page_with_cancel_last`；既有多頁／取消／失效測試 |
| 8 私訊／LIFF 各自時間窗與代班條件 | PIP:619–631、699–706、776–812；LLF:173–179、225–235 | `AnalystPortal.php` | `VerifiedLegacyParityTest::test_llf_short_has_no_24_hour_ceiling_and_excludes_foreign_open_offers`；`LineLegacyRulesTest`、`LineWebhookTest`、`UploadKickoffTest` |
| 9 代班覆寫缺勤；開放不看出勤 1 | PIP:443–459、781；LLF:130、145–161；attendanceRecord.tpl:539–541 | `AnalystPortal.php` | `LineParityCorrectionsTest::test_claim_overwrites_existing_late_or_manual_attendance_with_absence`、`test_legacy_sentinel_opens_without_querying_attendance` |
| 10 /help、查詢班表、暫存預設 | PIP:162、266、283 | `config/ppb_line.php`、`LineWebhook.php` | `LineWebhookTest::test_pip_verified_default_keywords_and_temporary_name_order` |
| 11 管理員空殼指令及順序 | PIP:160、326–357、376–378、569–570、832 | `LineWebhook.php` | `LineWebhookTest::test_pip_admin_stubs_precede_menu_and_never_perform_external_actions` |
| 12 後台短文／BONUS 可改；長文內容唯讀；其他欄位不因發布鎖住 | ADM:1365–1439、1482–1485 | `ManuscriptController.php`、`GameController.php`、`ScheduleManager.php`、`games-form.blade.php` | `ExpertPublishTest::test_existing_expert_backend_short_edit_stores_text_and_performs_one_put_and_acf`；`LongPostFormatTest::test_adm_1433_backend_cannot_edit_long_manuscript_content`；W2／排班並發回歸 |
| 13 刪長文專用旗標、ok 判斷；不刪 Expert | ADM:1460–1467、1754–1757；WPF:1084–1092 | `LongPostDeletion.php`、`GameController.php`、`config/ppb_line.php` | `LongPostDeletionTest`：清除長文、刪場次、endpoint/body、旗標／realm、失敗不重試、豁免關聯、後台 HTTP 與先驗證後外呼 |
| 14 獨立文時間 slug | LLF:347–366 | `StandalonePosts.php` | `VerifiedLegacyParityTest::test_llf_348_standalone_slug_is_taipei_date_and_time` |
| 15 私訊切分保留原行及分析空行 | PIP:633–658 | `LineWebhook.php` | `LineWebhookTest::test_pip_633_split_preserves_recommendation_and_inner_blank_lines`；既有空行測試依 PHP trim 原文更新 |
| 16 成功後解除長文處理鎖；保留 10 秒去重 | PIP:89–92、109–123 | `LineWebhook.php` | `LineWebhookTest::test_pip_processing_long_lock_replies_without_mutation_and_success_releases_lock`；既有重複 event／option、重送 WP ID、成功文字測試 |
| 17 固定分類下拉及空值訊息 | dashboard.tpl:1931–1941、2459；LLF:271–277 | `portal.blade.php`、`LinePortalController.php` | `VerifiedLegacyParityTest::test_standalone_category_select_has_only_owner_confirmed_options_and_empty_is_rejected` |
| 18 保留上限、開賽封鎖、HTML 跳脫；未驗證項不動 | 業主修正單 (18)、PR #169 | 既有 Reader／GameStartTime／middleware 保留 | `LongTextReaderTest`、`UploadKickoffTest`、`LinePortalSessionTest`、`LineMessagingRealmTest` 與完整回歸 |

原先 LongPostRules 的推測分類期望已由來源 oracle 取代，全部原對抗案例仍執行，另保留 3000 次隨機比對、冪等與 HTML 跳脫。LLF 前五行、推薦 index>5、PHP trim 與 D16 的實際行為，以來源為準；不再以先前提案的「守恆／錨定」規則作為驗收。

新增／分流的設定名稱：`PPB_LINE_WP_DELETE_ENABLED`、`PPB_LINE_GPT_SCORING_LIFF_MODEL`、`PPB_LINE_GPT_SCORING_MESSAGE_MODEL`。沿用 `PPB_LINE_GPT_ADJUSTMENT_MODEL`、`PPB_LINE_WP_EXPERT_REST_BASE` 及既有身分／WP 憑證設定。文件不列任何實際憑證值。

## PR #178 審查修正 B1–B4

- B1：移除 LongPostDeletion 的整場本地刪除分支；GameController 永遠交回原 ScheduleManager::delete。whole-game 模式保留 publication 的 published／verified_at，不能藉由先刪 WP 使 cancel 釋出既有編號。`LongPostDeletionTest::test_delete_game_deletes_long_post_but_never_the_expert_article` 改驗實際後台 DELETE 回原 422、所有原本本地資料保留、scope 路徑有執行；另驗取消仍保留編號與 game.cancelled 事件。
- B2：依 WPF:907/911，先取 originalTitle，再 fallback getTitle；formatter 與獨立來源 oracle 同步補齊。`VerifiedLegacyParityTest::test_wpf_907_first_line_date_matchup_by_becomes_wp_title_without_prefix` 驗證綁賽事及獨立文的實際 WP payload 標題，且標題行不重複留在內文。
- B3：依 WPF:745–746，空物件解碼成空陣列也視為失敗。`ExpertPublishTest::test_wpf_745_empty_gpt_object_is_failure_with_d15_and_d17_fields` 驗證 {} 使用失敗預設且照旗標送出 Expert。
- B4／D17：空位先寫五個空字串並 continue，不取 GPT 結果；既有失敗測試改為只對有分析師座位期待「特殊玩法」，另驗 GPT 成功卻對空位回非空內容時仍不可寫入。

本輪不改 migration、release.json、旗標預設值及 #177；migrate=false、Draft、不合併、不部署、不執行正式 migration。
