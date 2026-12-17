# V2 寶塔計劃任務清單

**切換前五項全部停用，正式切換時才在寶塔逐項啟用。** 每支指令建立一個 Shell 任務。時間均為 Asia/Taipei（UTC+8），請先確認寶塔使用的時區。兩個時段的任務以同一條多小時規則設定。下列 cron 表達式供核對時間，執行內容只貼各自的 Shell 指令。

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

## 4. D22 遲到紀錄

每日 11:15、16:15（`15 11,16 * * *`）。指令只在這兩分鐘內記錄遲到，逾時執行不補登。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:record-late'
```

## 5. 自動判勝負

每小時整點（`0 * * * *`）。依[判定規則](AUTO_JUDGE.md)處理開賽後 4 至 24 小時的未結算推薦。

```sh
su -s /bin/sh ppb-v2 -c 'cd /www/wwwroot/ppbaos.com && /www/server/php/84/bin/php artisan ppb:auto-judge'
```
