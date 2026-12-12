# 場次評鑑唯讀載入加速

基準 main 5f6a69f；舊碼依據 ADM getRating:2173。僅修改 EvaluationLegacyController 的 rating／months 讀取路徑，前端、畫面、寫入管線、評分公式、路由權限均不變。不新增快取，避免回傳過期分數。

## rating

舊：驗證 month／主體 → EvaluationService::load（兩份舊來源快照、目前評級、整月／歷史／薪酬／近況等）→ 從 selected.records 挑一筆。

新：驗證同一個 month／主體 → EvaluationRatingLookup::find：

- legacy：既有 fixed reader 的 select 操作，WHERE id、analyst_name、月份起訖，LIMIT 1；僅讀 id、analyst_name、recommended_time＋九項分數（恰12欄，符合既有 reader 上限）。不新增 catalog、grant、worker 或舊庫權限。先排除既有 manuscript.legacy_removed 標記。
- v2：依 submission id、submitted_analyst_id、game UTC 月界查單列，保留原 load()->nativeRows 的 assignment/game/kind 連結、status、submitted_at、非空作者、legacy_source_pick_id=NULL 條件；以既有一對一 mapping 確認作者主體。沒有擅加 game/assignment status 條件。
- 基礎分數維持 load() 的規則：legacy 讀舊來源九欄；v2 預設九個0。不可誤用 loadLocal() 的稿件/AI預設分數。
- 本地覆蓋仍以 subject_type/id ＋ source_type/id 查 ppb_evaluation_ratings，逐欄轉 int。和舊 load() 一樣，覆蓋列不另外限制 month（來源稿件本身已通過月份與作者檢查）。同 id 不同來源／不同作者不得互相套用。
- 缺參數／找不到／全0／例外的 JSON、欄位與文字保持原樣；全0包含0或null的既有判斷。評分保存仍由原 report()/EvaluationWriter 取得完整來源 hash／revision，未改成此輕量讀取。

## months

舊路徑每次逐月呼叫 loadLocal（通常7次），重複讀取稿件、評分、出勤、影音與計算。

新路徑保留 LegacyReader::availableMonths 的唯讀結果，再用一個 scoped native timestamp 查詢取得該主體真正投稿月份。SQL 與 LocalEvaluationData 的原生稿件條件相同，包含有 LINE manuscript state 的 legacy replacement；不把匯入舊稿當成原生稿。台北時區、subMonthsWithOverflow 的起點（例如8/31→3/1）、月底範圍、去重、新到舊、最多6個與 label/code/msg 全部保留。

## 驗證

- LegacyAdminUiTest::test_fast_rating_every_fixture_pick_equals_load_and_preserves_overrides_ownership_and_month：以原有 reportSnapshot 與原生稿件資料逐筆比較舊 load() 挑列的9個值與scalar型別；涵蓋本地覆蓋（含覆蓋列月份不同）、全0、負分、相同數字不同來源、別人稿件、原作者曾被代班、別月、台北月份邊界、draft與刪除標記。
- test_fast_rating_does_not_call_any_monthly_service_and_keeps_all_error_envelopes：禁止呼叫 load/loadLocal；固定reader的欄位/filters/limit，缺參數、無效 id、非法月份、錯誤來源、權限拒絕與未登入。
- test_fast_months_equal_the_old_month_by_month_selector_including_overflow_and_line_replacements：與原逐月 loadLocal 結果對照，含 legacy／v2／已映射主體、LINE replacement與8/31 overflow邊界。禁止新端點回頭呼叫月報。
- EvaluationMysql57Test 在既有 network=none／tmpfs 隔離容器、session TEMPORARY tables 中，對原生資料比較新 lookup 與完整 load 的欄位；不建立測試資料庫或持久表。
- EvaluationInterfaceTest 保留原 JSON／權限／前端契約，僅更新讀取依賴的 mock，移除「必須 loadLocal 7次」的舊效能反向斷言。

## 本機請求耗時（非正式機）

在相同測試應用、相同登入／權限與HTTP路由、SQLite :memory:、既有合成 reportSnapshot 夾具測量；舊橋接用記憶體假實作，沒有連正式 reader／舊庫。舊模式只把 lookup 替換成原先的 load()＋挑列，新模式使用實際 lookup；回傳逐次 assertSame。各模式先暖機一次，再量25次，不設易受環境影響的耗時門檻。

| 單次請求 | 改前 | 改後 |
|---|---:|---:|
| 中位數 | 3.545 ms | 1.902 ms |
| P95 | 3.842 ms | 2.157 ms |
| V2 SQL次數 | 19 | 9 |

測量來源：test_fast_rating_local_request_benchmark_preserves_the_exact_json，`RATING_LOCAL_BENCHMARK` 摘要。V2 SQL數不包含被假實作替代的舊來源RPC；不是宣稱正式機會有相同毫秒數。正式主機、真實網路／Unix socket／資料量的實際延遲未量測。months 的改善是消除逐月報表計算，沒有改其月份結果。

未改 migration、release.json（仍 migrate=false）、SnapshotImporter、前端JS或任何正式系統設定；不部署、不合併。
