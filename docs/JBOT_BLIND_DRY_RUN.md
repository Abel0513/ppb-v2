# JBOT 勝負盲判操作

在獨立的 V2 CLI 工作目錄執行 PR #231 的版本，保留同一個 shell。使用非 root 帳號、現有 PHP 8.4、pdo_mysql、mbstring 和該版 vendor。不要切換正式站分支、共用正式站的 storage 或 bootstrap/cache、清除正式快取、跑 migration 或啟動 worker。兩支指令只用固定 SELECT，沒有寫回、發布或排程功能。

## 執行條件

- Laravel 的 `ppb_schedule.jbot_token` 從現有的 `PPB_JBOT_TOKEN` 取得。確認 CLI 工作目錄也可讀到設定。不要把憑證放在指令、終端輸出或報表。
- 沿用 `scripts/legacy/export-cutover-snapshot.php` 的 SELECT-only 連線設定。由伺服器在 PHP 程序環境提供 `PPB_LEGACY_EXPORT_DSN`、`PPB_LEGACY_EXPORT_USER`、`PPB_LEGACY_EXPORT_PASSWORD`。DSN 使用 mysql、dbname=pay、charset=utf8mb4。這三項用 getenv 讀取，僅放 Laravel dotenv 不保證生效。只用已授權的舊庫唯讀帳號。程式不修改授權，也不自動使用正式 Laravel DB 或舊站應用帳號。
- 第一階段需讀 pay_schedule 的 id、recommended_time、matchup、fixture_snapshot、play_type、play_value，以及 pay_analyst_pick 的 id、gid、is_long、is_bonus、recommend_pick。第二階段只需要 pay_analyst_pick 的 id、gid、is_long、is_win。現有 ppb_legacy_ro 固定 reader 的文件未涵蓋推薦文字，若帳號也無該欄位權限就無法執行。不要以 root 或可寫入的帳號替代。
- JBOT 方案上限每日 300 次，與正式站共用。先確認剩餘額度。每批預設最多 30 次請求，同 sport 和台北日期只取一次，至少間隔 5 秒。本地額度及鎖只寫入此工作目錄的 storage/framework/jbot-dry-run，無法同步其他主機的即時用量。若 API 回傳 user.day_used 會向上修正。傳輸、授權、配額或格式錯誤會停止，請勿連續重試。

## 第一階段：只推算

```bash
umask 077
run_dir=$(mktemp -d /tmp/ppb-jbot.XXXXXXXX)
php artisan ppb:jbot-judge --dry-run --before=751 --n=30 --max-calls=30 \
  --output="$run_dir/predictions.json"
```

從 pay_schedule.id < 751 依 id 遞減，取已到 recommended_time 且有非空短文或 BONUS 的賽事。依 docs/LEGACY_SNAPSHOT_CUTOVER.md 第 78–84、90–97、123–125 行解讀欄位。台北查詢日取 recommended_time 的日期，聯賽依 ppb_schedule.jbot_sport_map.leagues 並補韓國職籃 BSK 和英超 FTB。無對照、未完賽、聯賽及主客隊無法唯一吻合的場次列為 excluded，繼續往前找。只有 /v2/scores 的 Final 納入。未確認實際 API 外層 JSON 及歷史聯賽覆蓋率。若不足 30 場，會標明實際場數並傳回非零狀態。若 API 失敗，不產生完成檔。

每筆列出 gid、pick_id、短文或 BONUS、解析玩法、主客方向、盤口、全場客主比分及 auto（1 勝、2 敗、abstain 無法判定）。第一階段不讀人工答案，不能保證 30 場皆已由人工判完。結尾記下 SHA256，保留原輸出。檔案只建立一次，權限 0400。摘要可確認兩次使用相同檔案，無法證明產生者身分。

## 第二階段：獨立核對

同一個 shell 執行，貼上第一階段印出的 64 位 SHA256。不要重算摘要取代原紀錄。

```bash
read -r -p 'SHA256: ' digest
php artisan ppb:jbot-report --input="$run_dir/predictions.json" --sha256="$digest"
```

報表驗證檔案後才連線，以 gid 與 pick_id 比對人工狀態，不呼叫 JBOT、不重跑解析。呈現整體、實際玩法、short、bonus 的一致率及所有 MISMATCH、ABSTAIN、UNJUDGED。分母只計雙方皆有勝負的推薦。人工缺漏及自動棄判分列，另列整場人工判完數，僅涵蓋本批非空短文和 BONUS。人工未判不換場，不因結果調整 parser。兩次 SELECT 之間若有人更改人工結果，報表以第二階段讀到的值為準。
