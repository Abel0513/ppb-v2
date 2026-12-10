# 新增／編輯賽事對齊（2026-12-08）

由 Codex 撰寫。依使用者提供的舊站唯讀核對結果；未修改或連線舊系統、WP、LINE、Cron、IAM或GitHub variables，沒有新增同步、migration或正式資料清理。

- 既有賽程模式：未填 starts_local 時保存選中 fixture.starts_at；明確輸入則保留，兩者皆轉為 UTC 儲存。
- 新建或變更 fixture／對戰／推薦時間時，fixture 開賽必須嚴格晚於台北日期的11:00／16:00推薦時間。缺少fixture時間直接以fixture_id驗證錯誤拒絕，即使填了starts_local也不能繞過此檢查。
- 手動模式不作fixture時間檢查、也不綁fixture。未變更對戰／推薦時間的歷史資料可繼續修改其他欄位，不額外追溯封鎖。
- 下拉顯示層以 sport、league、away_team、home_team、starts_at 的精確值去重；ID、source、source_id、顯示文字與匯入時間不作事件身分。不同開賽時間、運動、聯賽或隊伍皆保留。
- 相同組只保留一個option；已選的fixture_id優先作組代表，維持原ID，包含日期範圍外的既有選取。去重後才限制300個不同選項，另保留既有選取。HTML與日期更新JSON共用fixturesForDate。
- 不刪／改fixtures，不加唯一鍵；release.json維持migrate=false。PR Draft，不合併、不部署。
- main只有VerifiedWpRecorder整合契約，沒有實際長文發布路徑；發布時間退回及原稿標題保護分別在PR163處理，不把其功能帶入main。

回歸：tests/Feature/MatchFixtureParityTest.php，包括新建／編輯UTC保存、明確覆寫、11/16時段邊界、缺時間拒絕、手動模式、歷史未改對戰可編輯、HTML/JSON去重、保留重複列原ID、300個重複列及範圍外選取；僅SQLite記憶體資料。

## 編輯切換對戰的開賽時間補修（2026-12-09）

僅PR164：編輯時fixture_id改變，且送出的starts_local等於原先starts_at在台北時區、表單分鐘精度的預填字串，視為未另改時間，改用新fixture.starts_at。與原預填不同才沿用既有明確覆寫邏輯；空白仍用新fixture時間。
沒有換fixture、手動模式及新增流程均保留原處理，不依這次修正重設既存覆寫值。時間驗證、去重、PR163發布／標題、migration及migrate=false均不改；沒有正式資料回填。

新增回歸：test_edit_changed_fixture_uses_new_kickoff_when_old_time_is_form_prefill，從真實編輯HTML讀出舊預填值再切換fixture，包含儲存秒數與表單分鐘精度差異；另有test_edit_fixture_change_preserves_only_this_requests_explicit_kickoff的4個案例覆蓋明確覆寫、空白及不換fixture。

## 下拉開賽時間（HTML 與日期切換 JSON）

`FixtureLabel::format()` 為兩條路徑的共同來源：將 `starts_at` 的 UTC 值轉為
Asia/Taipei，顯示 `m/d HH:mm｜聯賽 客隊@主隊`；空值顯示
`時間未定｜聯賽 客隊@主隊`。同日同隊、不同時間的比賽仍為不同選項。
沒有改動五欄去重、fixture_id、data-stamp、日期切換 JS 或 VerifiedFixtureFilter。
目前綁定的過期／未驗證場次仍保留顯示；新增選取仍須驗證與正確 stamp。
