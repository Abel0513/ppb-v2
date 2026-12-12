# #198 合併後修正（main 45e5c35）

本批僅 (a)–(d)，無 migration、不修改 workflows、.env、IAM、release.json、舊系統與舊庫權限。不處理 minor 2/5，也不更動賽事 matchup「-」的既有限制。

| 項目 | 舊碼／查證依據 | V2 | 回歸 |
|---|---|---|---|
| (a) 同場多列順序 | ADM:2702–2729 分組 SELECT；2738 array_merge；2741–2743 usort；網頁 PHP 5.6.40 | LegacyPhp56Sort 忠實移植 Zend/zend_qsort.c::zend_qsort_r；LegacyEvaluationPage::records 共用於單人與 LIFF | LegacyPhp56SortTest 四組真實 SQL 回傳序列、14 列完整序列、輸入順序差異、純函式及邊界；LegacyAdminUiTest::test_fix198_php56_same_game_order_is_shared_by_the_single_and_liff_page_adapter（含長文 rowid 輸入） |
| (b) 刪除錯誤與 modal | attendanceRecord.tpl:337 onload 先 closeModal；ADM:604–643 訊息 | ppb-attendance.js 所有 onload/onerror 先 close；bootstrap/app.php 僅該端點 AJAX/JSON 錯誤轉舊格式，保留原 HTTP 狀態與權限/CSRF/交易 | test_fix198_attendance_json_missing_row_parameters_and_generic_failures；Node attendance-delete-test.cjs 實跑 10 種回應/網路分支並斷言 close 先於 alert/reload |
| (c) 名稱兩階段 | probe-r19q:73；DBA_ONCE:149；db-worker PRIVATE_JOIN_SCOPE_DENIED；20:50 不增授權 | attendance 僅用既有 verified legacy→native mapping 批次讀取 V2 ppb_analysts.name/display_name（包括不在 user_type 0/1 名單的匯入者）；找不到對應維持 unmappedAnalyst/未知 | test_fix198_imported_name_for_non_roster_profile_uses_only_v2_mapping |
| (d) loadLocal 目前評級 | #198 CurrentRating 與 EvaluationService::load 的既有規則 | loadLocal 呼叫同一解析，legacy 才 SELECT reader->ratingHistory；回傳 subject.current_rating_level，供相同 presenter/summary 讀取 | test_fix198_loadlocal_current_rating_matches_full_load_for_legacy_and_native，並驗證 V2 更新值 0 不被 fallback 蓋掉 |

## 排序補充單 2（取代補充單 1 的輸入順序未證明段落）

已對照官方 PHP-5.6.40/Zend/zend_qsort.c。最終排序刻意不穩定，只比較 recommended_time，不加 id/gid/BONUS 次要鍵，也不按場次分桶。

目前舊寬表（含 TEXT）的 MySQL 5.7.44 SELECT * 無 LIMIT 採 rowid filesort。官方 sql/filesort.cc 的「The reference to the record is considered as an additional sorted field」及 `sort_length += ref_length` 為依據；InnoDB ref 是舊 pick id 的四位元組小端表示。A 一般＋BONUS、B 長文、C 曠職各自以 `(recommended_time, pack('V', 舊來源 id))` 排序，binary key 用 strcmp 比較，再 array_merge(A,B,C)，最後跑 PHP5.6 quicksort。B 的月初至今天 23:59:59 範圍不變。

業主補充單已提供官方 MySQL 5.7.44 的 12/12 查詢及 400/400 隨機群組驗證；這是業主提供的查證結果，非本輪重新操作舊庫。四組原始 SQL fixture 共 59 列保持不變，本輪測試打亂各組輸入，驗證 12 個查詢順序及合併後四組頁面順序。id 9 的 4099→4094、id 10 的 4609→4607 已由 rowid 規則重現，不再列為已知差異。規則僅針對目前舊表；若改為窄欄位 addon 模式，次序會改變，不宣稱超出上述驗證範圍。

僅 legacy 使用舊 `_source_id` 的位元組鍵；V2 原生新列沒有舊順序可比，採 `(recommended_time, id)`。混合來源同時間不新增來源優先級，保留各來源既有位置、分別重排同來源列。單人頁與 LIFF 共用 LegacyEvaluationPage；線上快照 SQL、白名單、catalog、worker、權限均不改。

原 14 列頁面測試已改用補充單原始資料：G1 曠職、G4 一般、G4 BONUS、G5 BONUS、G5 一般、G9 一般、G13 分析文、G13 BONUS、G13 一般、G16 一般、G19 一般、G22 一般、G27 曠職、G29 一般。

## 錯誤格式與名稱邊界

刪除 AJAX/JSON：404→`{status:0,msg:'資料不存在'}`；422→`{status:0,msg:'缺少參數'}`；其他錯誤→`{status:0,msg:'刪除失敗'}`，HTTP 狀態不改。成功及 request_id 收據不變。舊即時列維持 `{status:0,msg:'舊資料轉入後才能刪除'}`。錯誤 renderer 不套用其他端點或一般 HTML 回應。

切換前無 V2 名稱對應者，維持既有 unmappedAnalyst 標籤；沒有 profile 才顯示未知。切換後已匯入、且存在可信 mapping 的 ppb_analysts 名稱優先（沿用顯示名/姓名規則），沒有對應則不推測。**未把 analyst_name 加入 LegacyReader::profiles，未讀 private join 名稱，未改 catalog、worker、授權或線上快照。** 賽事「-」同樣不要求增加舊 schedule.matchup 權限。
