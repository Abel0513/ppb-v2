# V2 寶塔計劃任務清單

**切換前五項全部停用，正式切換時才在寶塔逐項啟用。** 第 4 項分三條規則，其他指令各建立一個 Shell 任務。時間均為 Asia/Taipei（UTC+8），請先確認寶塔使用的時區。兩個時段的任務以同一條多小時規則設定。下列 cron 表達式供核對時間，執行內容只貼各自的 Shell 指令。

停用寶塔任務只會停止後續觸發。手動執行指令仍會處理資料，請勿在正式站以「立即執行」測試。這五項不再由 Laravel scheduler 觸發，也不再有 Laravel 排程的重疊鎖。請在寶塔使用防重複執行設定，避免同一任務並行。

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
