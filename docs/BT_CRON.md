# V2 寶塔計劃任務清單

V2 定時任務統一由寶塔直接執行 artisan 指令。新增任務請在指令內以共用快取鎖防重疊，不註冊 Laravel Schedule、不使用 schedule:run，也不要重複設定 systemd timer。協會賽程拉取與每日複查的時間見 [協會每日賽事報介接](CSDA_FIXTURES.md)。

**切換前八項（共十條規則）全部停用，正式切換時才在寶塔逐項啟用。** 第 4 項分三條規則，其他指令各建立一個 Shell 任務。時間均為 Asia/Taipei（UTC+8），請先確認寶塔使用的時區。兩個時段的任務以同一條多小時規則設定。下列 cron 表達式供核對時間，執行內容只貼各自的 Shell 指令。

停用寶塔任務只會停止後續觸發。手動執行指令仍會處理資料，請勿在正式站以「立即執行」測試。這八項均由寶塔觸發，未註冊 Laravel scheduler，也沒有 Laravel 排程的重疊鎖。請在寶塔使用防重複執行設定，避免同一任務並行。

## 1. LINE 發布逾時檢查

每 5 分鐘（`*/5 * * * *`）。僅處理超過 15 分鐘的 processing，每表每次最多 500 筆，不呼叫 WP。賽事長文只在有本次請求的 preparing 或 prepared 紀錄時才解除占位並退回 pending。已獲發送權的 sending 或缺乏階段證據的舊紀錄一律保留 uncertain。請先在後台對帳再交新版。

Expert 與獨立長文僅在已確認站台和既有 WP ID 時退回 pending、submitted 以便更新原文。其餘轉 uncertain。獨立長文會保留請求識別，候選 ID 僅用於回讀核對。

獨立長文若為 uncertain，管理員可手動執行 `php artisan ppb:reconcile-standalone 123`，將 123 換成本地獨立長文編號。此指令只向官網發出 GET，優先查候選文章 ID，缺少 ID 時依[建文證據](VERIFIED_LEGACY_PARITY.md)核對原 slug 及 WP 撞名尾碼。核對作者、版本及內容指紋後才記為已發布。非零退出時請人工核對，尤其是缺少發布證據的舊紀錄，勿清空狀態重建。此指令不加入排程。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:line-expire-processing'
```

## 2. 官方賽程同步

每 10 分鐘（`*/10 * * * *`）。預設 preview 會抓取並檢查賽程。自動套用需使用 apply 模式，首次及異常變動仍需[審核](OFFICIAL_SCHEDULE_SYNC.md)。請勿將審核參數填入週期任務。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:sync-official-schedule'
```

## 3. D21 Expert 發布

每日 11:00、16:00（`0 11,16 * * *`）。切換前保留 `PPB_EXPERT_WINDOW_PUBLISH_ENABLED=false`（預設值）。先在專案目錄執行 `php artisan ppb:expert-window-publish --dry-run`，不需啟用開關、不寫入發布紀錄、不呼叫 WP 或 GPT。核對前後 90 分鐘內各場 game_id、expert_id 及 create／update 數量，已發布的場次不能列為 create。

停用舊站自動發布並核對完畢後，設定 `PPB_EXPERT_WINDOW_PUBLISH_ENABLED=true` 並依部署流程刷新設定快取，再啟用下方排程。另須 `APP_ENV=production`、`PPB_LINE_LOGIN_ENABLED=true`、`PPB_LINE_MODE=production`、正式 LINE 頻道及 provider 通過 LinePolicy、`PPB_LINE_WP_PUBLISH_ENABLED=true`、`PPB_LINE_WP_EXPERT_REST_BASE=expert` 和第 7 項的 WP 站台與憑證。專屬開關僅管定時指令，不改後台重發條件。

寶塔請對非零退出碼告警。created／updated 為成功，skipped 表示處理中或狀態已變更。pending 可用已知 ID 更新，uncertain 需先人工對帳，configuration_error 應核對設定。單場失敗會繼續其餘場次，最後彙報 failed。切勿以正式指令試跑。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:expert-window-publish'
```

## 4. 截稿提醒、考勤與代班

切換時停用舊站 getNotificationsForLine 全八條（10:00、10:50、11:00、11:15、15:00、15:50、16:00、16:15）及任何獨立預先補稿任務。保留第 3 項 V2 正常 Expert 發布。以這三條規則取代原有遲到任務，全部執行下方同一支指令。若改用每分鐘執行，只建一個任務，程式會略過其他分鐘。

| 台北時間 | 寶塔 cron | 動作 |
|---|---|---|
| 10:30–39、15:30–39 | `30-39 10,15 * * *` | 提醒，無考勤寫入 |
| 11:15–24、16:15–24 | `15-24 11,16 * * *` | 記遲到並警告，允許補交 |
| 11:30–39、16:30–39 | `30-39 11,16 * * *` | 記原負責人曠職，短文與 BONUS 由潔西接手投稿並發布後通知 |

三次都以當日 11:00 或 16:00 為中心，取 recommended_at 前後 90 分鐘含邊界，只處理 scheduled 且尚未開賽的賽事。保留手動豁免和既有代班。緩衝期無額外任務。

在部署前，請於正式機 V2 的私有 `.env` 設定以下兩個不同的群組值，隨部署重建 config cache。請勿貼出、提交、或將完整設定印到 Cron 日誌。

| 變數 | 舊 TaskController.class.php | 名單 |
|---|---|---|
| `PPB_LINE_REMINDER_GROUP_LEVEL_0` | 第 139 行 level_0 | analyst_level 0 或 NULL（一階） |
| `PPB_LINE_REMINDER_GROUP_LEVEL_1` | 第 140 行 level_1 | analyst_level 1（二階） |

使用原始 C 加 32 位小寫十六進位群組 ID，不能使用遮罩指紋或 U 開頭的個人 ID。核實兩群對應、正式機器人在兩群內且有推播權限。只在 production 推播，沿用登入、Webhook、Messaging 發送開關、LinePolicy ready、正式頻道比對及 token 檢查。依缺稿指派讀取 name 與 analyst_level，名單不依賴個人綁定或登入白名單。場次以 G/E 展示編號與對戰文字呈現，各類缺稿統一沿用「推薦+短文 姓名」格式，同場同人只列一次。空群不送，沒有私訊備援。

有缺稿但該群 ID 缺失、無效、兩群相同、正式發送閘門關閉或推播失敗時，指令會在完成其他工作後以非零狀態結束。依輸出的 level_0／level_1 排查。使用支援原子鎖的共用快取。批次與代班鎖最長 30 分鐘，兩群各有 60 秒發送鎖。依日期、批次、階段與場次記錄完成狀態 24 小時，群組各自只在 HTTP 2xx 後記錄成功。重跑會重新檢查未完成的場次，略過已成功的群組與場次。網路逾時或快取寫入失敗仍可能已送達，請先核對。

手動補跑可在下方指令末尾加上 `--stage=0`（提醒）、`--stage=1`（遲到）或 `--stage=2`（曠職及代班）。只補台北當日目前批次（13:00 前為 11:00，其後為 16:00），不允許提前執行。超過十分鐘仍可補跑，但已開賽的場次會略過。切勿為測試按「立即執行」。

代稿準備、Expert 發布與群組通知分別記錄進度。已知文章 ID 的 `pending` 可用 `--stage=2` 補跑更新。`uncertain` 請先對帳，禁止重新建文。每群提醒依場次分段，每則含提醒文字最多 4,800 個 UTF-16 單位。補跑時跳過已獲 LINE 受理且記錄成功的段落。

考勤不依賴推播開關。短文與 BONUS 的推薦和短文須同時非空才算交稿。原負責人與席位記在 absence.recorded。缺稿的推薦與 BONUS 由 [代班指令](SUBSTITUTE.md) 準備，成功後依 production、LinePolicy、WP 發布開關與憑證發布 Expert。長文不由該指令生成。若指令回傳非零，依 game ID 檢查失敗場次與 WP 發布狀態，切勿盲目重發。回退時先停用這三條規則並安排人工考勤及代班，前版會私訊，禁止直接恢復前版排程。既有考勤與對外發送不自動撤回。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:record-late'
```

## 5. 自動判勝負

每小時整點（`0 * * * *`）。依[判定規則](AUTO_JUDGE.md)處理開賽後 4 小時至 14 天（含兩端）的未結算推薦。摘要按推薦筆數統計，共用同一場比分也分別計算。無待判、未完賽或無符合賽事均正常略過。若需查比分的推薦全部遇到 JBOT 服務、設定或額度異常，指令回傳非零。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:auto-judge'
```

## 6. 建立當月評鑑

每月 1 日 01:30（`30 1 1 * *`），取台北當月。取代舊站 `/Line_Pipibao_createMonthlyEvaluations.html`。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:create-monthly-evaluations'
```

- 使用 V2 評鑑名冊（user_type 0、1，含停用與暫存）及既有 legacy／v2 身分對應。以身分種類、身分 ID、月份為唯一鍵，已有紀錄跳過，含人工評分與匯入紀錄。不重算評級或薪資。
- 沿用 EvaluationReport 初始值。交稿、合規、專業為 NULL，第一至第四週各 40，第五週在當月至少 29 天時為 40，否則 NULL。互動平均 40，回饋、主動性、勝率加分、額外調整均為 0。新列 revision 1、actor_id NULL，每筆有 monthly_create 事件。
- 輸出 month、created、skipped。補建指定月份可加 `--month=YYYY-MM`（替換為實際月份）。這會寫入 V2，重跑應為 created=0。若遇評鑑寫入鎖，等人工存檔結束後重跑同月。

## 7. 同步 WordPress 分析師排行榜

每日 02:00（`0 2 * * *`），取台北昨天所屬月份，故每月 1 日仍發布上月成績。取代舊站 `/WordPress_WordPressApi_updateAnalystRanking.html`。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:sync-analyst-ranking'
```

**上方指令會刪除並重建整份官網排行榜。** 只想核對資料時請務必加 `--dry-run`。讀取 V2 本機資料並輸出 JSON，不連 WP，不需要 WP 憑證。輸出含姓名，請保留在受控終端。兩種模式皆可用 `--month=YYYY-MM` 指定統計月，正式指定月份仍會替換同一份榜單。

- 既有正式設定須滿足 `APP_ENV=production`、`PPB_LINE_MODE=production`、`PPB_LINE_WP_PUBLISH_ENABLED=true`、`PPB_LINE_WP_SITE=https://csdatw.com`。Basic Auth 使用既有 `PPB_LINE_WP_USER` 及 `PPB_LINE_WP_APP_PASSWORD`，不要寫在任務或日誌內。無須開啟 LINE 私訊。使用共用快取的跨月份互斥鎖（最長一小時）。
- 名冊為 user_type 0、1（含停用），只排除姓名完全等於「暫存」者。取 name，依 submitted_analyst_id 歸屬，包含代班。沿用 AnalystResults 的 V2 勝負更正優先序、匯入推薦時間（台北）與原生賽事推薦時間（UTC 轉台北）。不計長文。
- 一般短文及 BONUS 月勝率只計勝、敗，四捨五入至整數百分比。當月無結算分別送 0%／0-0 與「未分析」。近十場跨月依推薦時間降冪取最新十筆一般短文，再分別計算勝與敗。未結算佔名額但不計勝敗，分母固定 10，未滿十筆兩欄均送「未達10場」。這與公開頁先排除代班及未結算的口徑不同。
- 先備齊全部資料並驗證 JSON。空名冊或空姓名會中止。同步與快照復原均沿用舊系統 `WordPressApiController` 的外掛回應欄位。
  - 清空榜單（`DeleteEntries`）先 POST `/wp-json/yl/v1/delete-analyst-entries`，僅接受 HTTP 200。JSON 的 `deleted` 須為非負整數，原本空榜回傳 `{"deleted":0}` 也算成功。
  - 逐位新增（`BatchAddEntries`）再 POST `/wp-json/yl/v1/add-analyst`，僅接受 HTTP 200 或 201。JSON 的 `entry_id` 須為正整數或代表正整數的十進位數字字串，如 `{"entry_id":101}` 或 `{"entry_id":"101"}`。
  - 兩步驟均可用明確成功旗標代替該步驟的結果欄位。`success`、`ok` 只接受布林值 `true`，`status` 只接受 `"ok"` 或 `"success"`。任一旗標不符或帶非空 `error`、`errors`，即使有合法筆數或 ID 也視為失敗。
  - 拒絕重新導向、空陣列與無法確認成功的回應。任一失敗立即停止並回傳非零，保留 `last-success`。
- WP 兩步驟無跨請求交易。若清空後中斷或新增失敗，官網可能是空榜或缺人。先停排程並確認 WP 實際資料，再依[切換及復原步驟](LOCAL_CUTOVER.md#6-月評鑑與官網排行榜排程切換)處理，禁止只憑逾時訊息盲目重送。

### 排行榜快照與復原

- 使用執行排程的同一台主機與服務帳號，確認 `storage/app/private/wp-ranking/` 可寫且跨部署保留。快照 `snapshots.enc` 以 APP_KEY 加密，請保護金鑰與檔案並一同納入備份計畫。首次執行前另備份 WP 榜單，V2 無法從外掛讀回舊榜。
- 一般同步在刪榜前寫入 pending（最近一次準備的名冊）並保留 last-success（最近完整成功批次）。檔案損壞或寫入失敗時停止。僅在所有新增回應成功且筆數符合時更新 last-success，上一份不同的成功榜保留為 previous。核對依據為 API 回應，仍須從官網抽驗。失敗後先停排程，避免新批次覆蓋 pending。
- 復原前確認 WP 沒有未完成請求，先預覽，再選一份完整重建。可將下方 last-success 換成 pending（重送本批）或 previous（回退上一版）。不可合用 `--month`。正式復原同樣會清空官網榜單，沿用相同互斥鎖與發布條件。

```sh
php artisan ppb:sync-analyst-ranking --restore=last-success --dry-run
# 確認內容與 WP 狀態後才執行
php artisan ppb:sync-analyst-ranking --restore=last-success
```

## 8. 補查台彩賽事編號

每小時第 10、40 分鐘（`10,40 * * * *`），啟用寶塔防重複執行。請將原有補號工作改時，不要新增第二份。若仍在整點啟動，指令會等到第 2 分鐘才掃描，避開整點判賽。請確認已啟用 JBOT 並與上傳流程共用快取。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:backfill-lottery-numbers'
```

掃描狀態為 scheduled、台彩編號空白或 8888 的綁定賽程與手動對戰。未來 48 小時（不含現在，含第 48 小時）先看賽事開賽時間，再看綁定賽程開賽時間，兩者皆缺則用[推薦後的對戰賽程](OFFICIAL_SCHEDULE_SYNC.md)找開賽時間。推薦時間已過但跨日賽程仍在未來 48 小時內也會掃描。查不到開賽時間時才用推薦時間篩選手動對戰，JBOT 回傳的開賽時間也必須在此範圍內。沿用上傳補號的 WP 保護與發布流程，已發布長文同步編號時一併重算賽事時間。

同一任務也掃描協會賽事報已綁定的賽程，含沒有 ppb_games 的場次。以開賽時間為準，範圍從過去 72 小時至未來 48 小時，取消場次略過。協會部分只使用 JBOT 賠率，不呼叫備用通道、建立排班或發布文章。沿用本節的寶塔任務，不新增第二條排程。詳見[協會補號](CSDA_FIXTURES.md#協會補號)。

備用查詢（運彩編號）：JBOT 這一步之後仍沒有編號時，只有在該場排班推薦時間（`ppb_games.recommended_at`，不是開賽時間）前 30 分鐘起，才會呼叫備用查詢接口 `GET {PPB_LOTTERY_BACKUP_URL}/lottery-numbers`（標頭 `Authorization: Bearer {PPB_LOTTERY_BACKUP_TOKEN}`）。推薦時間前 30 分鐘之前不會呼叫。`PPB_LOTTERY_BACKUP_URL` 或 `PPB_LOTTERY_BACKUP_TOKEN` 任一為空即停用備用查詢。網址與通行碼只放在正式環境設定，不寫進程式。隊名正規化後完全相同、且開賽時間在 15 分鐘內才套用；只找到唯一編號才寫入，寫入沿用原本補號流程與 WP 保護。分析師上傳與 `ppb:backfill-lottery-numbers` 都走同一個判斷。

共用 JBOT 球種與日期快取（有資料至少 10 分鐘）、8–9 秒間隔及每日 300 次額度。未開盤時保留原值。補號依球種與台北日期共用最近查詢時間，含空盤、無匹配及失敗。距開賽或推薦較近者超過 12 小時，每 3 小時查一次，3 至 12 小時每小時一次，3 小時內或推薦後 30 分鐘內恢復每輪。一般快取命中仍可使用，退避不影響運彩備援的原有條件。查 ppb_schedule_events 的 line.jbot_fill_skipped，依 game_id、created_at 和 detail_json.code 區分未開盤（JBOT_FILL_EMPTY）、無符合（JBOT_FILL_NO_MATCH）或多場符合（JBOT_FILL_AMBIGUOUS）。成功補號記錄 `ppb.lottery_number_filled` 和賽事 ID。執行摘要列出掃描、補號及略過場數。
