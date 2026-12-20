# V2 寶塔計劃任務清單

**切換前七項（共九條規則）全部停用，正式切換時才在寶塔逐項啟用。** 第 4 項分三條規則，其他指令各建立一個 Shell 任務。時間均為 Asia/Taipei（UTC+8），請先確認寶塔使用的時區。兩個時段的任務以同一條多小時規則設定。下列 cron 表達式供核對時間，執行內容只貼各自的 Shell 指令。

停用寶塔任務只會停止後續觸發。手動執行指令仍會處理資料，請勿在正式站以「立即執行」測試。這七項均由寶塔觸發，未註冊 Laravel scheduler，也沒有 Laravel 排程的重疊鎖。請在寶塔使用防重複執行設定，避免同一任務並行。

## 1. LINE 發布逾時檢查

每 5 分鐘（`*/5 * * * *`）。將超過 15 分鐘的 processing 改成 uncertain，不重發。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:line-expire-processing'
```

## 2. 官方賽程同步

每 10 分鐘（`*/10 * * * *`）。預設 preview 會抓取並檢查賽程。自動套用需使用 apply 模式，首次及異常變動仍需[審核](OFFICIAL_SCHEDULE_SYNC.md)。請勿將審核參數填入週期任務。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:sync-official-schedule'
```

## 3. D21 Expert 發布

每日 11:00、16:00（`0 11,16 * * *`）。寶塔是此指令唯一的啟停控制。指令只檢查 REST base 為 `expert`、站台為 `https://csdatw.com` 且 WP 使用者與應用程式密碼非空白。

**即使 LINE 關閉、處於測試模式或 WP 發布總開關關閉，手動執行也可能正式發文。** 切換前不要執行。後台存檔重發仍受 LINE、正式模式、LinePolicy 及 WP 發布總開關限制。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:expert-window-publish'
```

## 4. 截稿提醒、考勤與代班

切換時停用舊站 getNotificationsForLine 全八條（10:00、10:50、11:00、11:15、15:00、15:50、16:00、16:15）及任何獨立預先補稿任務。保留第 3 項 V2 正常 Expert 發布。以這三條規則取代原有遲到任務，全部執行下方同一支指令。若改用每分鐘執行，只建一個任務，程式會略過其他分鐘。

| 台北時間 | 寶塔 cron | 動作 |
|---|---|---|
| 10:30、15:30 | `30 10,15 * * *` | 提醒，無考勤寫入 |
| 11:15、16:15 | `15 11,16 * * *` | 記遲到並警告，允許補交 |
| 11:30、16:30 | `30 11,16 * * *` | 記曠職、鎖定缺稿、通知並接續代班 |

三次都以當日 11:00 或 16:00 為中心，取 recommended_at 前後 90 分鐘含邊界，只處理 scheduled 且尚未開賽的賽事。保留手動豁免和既有代班。緩衝期無額外任務。

在部署前，請於正式機 V2 的私有 `.env` 設定以下兩個不同的群組值，隨部署重建 config cache。請勿貼出、提交、或將完整設定印到 Cron 日誌。

| 變數 | 舊 TaskController.class.php | 名單 |
|---|---|---|
| `PPB_LINE_REMINDER_GROUP_LEVEL_0` | 第 139 行 level_0 | analyst_level 0 或 NULL（一階） |
| `PPB_LINE_REMINDER_GROUP_LEVEL_1` | 第 140 行 level_1 | analyst_level 1（二階） |

使用原始 C 加 32 位小寫十六進位群組 ID，不能使用遮罩指紋或 U 開頭的個人 ID。核實兩群對應、正式機器人在兩群內且有推播權限。只在 production 推播，沿用登入、Webhook、Messaging 發送開關、LinePolicy ready、正式頻道比對及 token 檢查。依缺稿指派讀取 name 與 analyst_level，名單不依賴個人綁定或登入白名單。場次以 G/E 展示編號與對戰文字呈現，各類缺稿統一沿用「推薦+短文 姓名」格式，同場同人只列一次。空群不送，沒有私訊備援。

有缺稿但該群 ID 缺失、無效、兩群相同、正式發送閘門關閉或推播失敗時，指令會在完成其他工作後以非零狀態結束。依輸出的 level_0／level_1 排查。兩群各有 60 秒處理鎖，僅 HTTP 2xx 才寫入一小時成功記號，需使用共用且支援原子鎖的快取。2xx 表示 LINE 已受理，不保證每位成員讀取。網路逾時或 receipt unavailable 可能已受理，重送前先核對。只在同一排程分鐘重跑才會處理該階段，重跑會重查當時缺稿，已成功的群略過。沒有跨分鐘補發。不要為測試按「立即執行」。

考勤不依賴推播開關。鎖定以 ppb_schedule_events 的 absence.recorded 識別原分析師和個別席位。缺稿的推薦與 BONUS 由 [代班指令](SUBSTITUTE.md) 準備，成功後依 production、LinePolicy、WP 發布開關與憑證發布 Expert。長文不由該指令生成。若指令回傳非零，依 game ID 檢查失敗場次與 WP 發布狀態，切勿盲目重發。回退時先停用這三條規則並安排人工考勤及代班，前版會私訊，禁止直接恢復前版排程。既有考勤與對外發送不自動撤回。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:record-late'
```

## 5. 自動判勝負

每小時整點（`0 * * * *`）。依[判定規則](AUTO_JUDGE.md)處理開賽後 4 至 24 小時的未結算推薦。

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
- 先備齊全部資料並驗證 JSON。空名冊或空姓名會中止。先 POST `/wp-json/yl/v1/delete-analyst-entries`，必須 HTTP 200 才繼續。再逐位 POST `/wp-json/yl/v1/add-analyst`，檢查 2xx。拒絕重新導向及明示失敗回應。每筆記錄 V2 分析師 ID 與狀態，任一失敗回傳非零，單筆新增失敗仍會處理其餘分析師。
- WP 兩步驟無跨請求交易。若清空後中斷或新增失敗，官網可能是空榜或缺人。先停排程並確認 WP 實際資料，再依[切換及復原步驟](LOCAL_CUTOVER.md#6-月評鑑與官網排行榜排程切換)處理，禁止只憑逾時訊息盲目重送。
