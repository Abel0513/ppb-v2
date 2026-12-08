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
