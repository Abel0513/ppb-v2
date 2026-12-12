# 批次 3b（main 7e57b48）

依業主批次 3b 規格、四題答覆（含 01:54 決定）與 W4 答覆實作。保持 Draft；不合併、不部署、不執行 migration。不修改舊站／舊庫／WP／LINE／Cron／IAM／.env／workflow／release.json。

## 舊碼對照

| 項目 | 舊碼依據 | V2 實作 | 驗證 |
|---|---|---|---|
| 影音六個月、卡片與新增編輯視窗 | ADM:1800–2067；videoschedule.tpl:1–780 | VideoScheduleController、legacy-admin/videos.blade.php | LegacyAdminUiTest::test_batch3b_video_json_messages_validation_permissions_and_six_month_ui；test_videos_page_uses_old_system_cards |
| 影音實體刪除 | ADM:2070–2111；四題答覆 §4-4 | VideoScheduleController::delete、VideoOrigins | test_batch3b_video_add_edit_delete_use_writer_receipts_taipei_date_and_immutable_edit_fields；test_batch3b_legacy_video_both_provenance_forms_refuse_delete_without_any_writes |
| 日期與週次 | ADM:1903、1925、2027–2036；答覆 V1 | 新增取所選日期台北零時再存 UTC；編輯用原列月份、日期、週次（連秒數亦原樣保留） | 同上；惡意傳日期／週次不改原值，非顯示月份仍可新增 |
| 評分視窗 | shift_rating_modal.tpl:1–387；shift.tpl 評分 CSS（附件第10份） | schedule-rating partial／trigger、ppb-schedule-dialogs.js/css | Node batch3b-ui-test.cjs；既有 archive rating HTTP 測試 |
| 額外加分 −10..10 | MODAL:288–292；業主01:54決定 | EvaluationController、EvaluationLegacyController、單人頁 adjustPickBonus | test_batch3b_rating_negative_boundaries_are_saved_with_existing_revision_guards；EvaluationInterfaceTest::test_batch3b_single_page_bonus_accepts_minus_ten_zero_ten_and_rejects_both_outside_values |
| 分析師列表／搜尋／排序 | ADM:3125–3302；analystlist.tpl:1–376 | LegacyAdminController::analystList；legacy-admin/analyst-list.blade.php | 原有 UI 測試改驗獨立頁；test_batch3b_list_native_scope_order_null_level_links_and_actual_months；Node 實跑搜尋／重置／雙向排序／空值置底 |
| 列表計分 W4 | ADM:3164–3285；W4答覆§四 | AnalystListScore 只取 rating.total_score；無月評鑑列回60。EvaluationService 顯式提供 has_monthly_evaluation | AnalystListScoreTest；test_batch3b_w4_presence_is_reported_from_source_or_v2_without_get_writes |
| 已取消影音仍算費用 | ARC:712–722、735；01:54決定 | EvaluationInputs／EvaluationService／RatingPayDetails 忽略 cancelled；LINE 影音班表同樣可見 | test_v2_video_same_guest_in_multiple_slots_counts_once_and_cancelled_video_is_counted_by_owner_decision；既有 MySQL5.7 測試更新為仍400 |

## 模板與允許的差異

三份舊模板在轉換前均與附件 SHA256 完全一致：videoschedule `129f5018…`（780行）、shift_rating_modal `6c72f430…`（387行）、analystlist `a3c2aa56…`（376行）。保留其 CSS 字串、文案、欄位順序及操作。只做以下適配：

- ThinkPHP 控制標記改為 Blade；動態文字全部轉義。圖片失敗 fallback 用 `textContent` 取 alt 前兩字，評分推薦也用 `textContent`，不把分析師文字插成 HTML。
- U() 改 V2 具名路由；影音、列表的內部跳轉指向 /page；外層保留登入、側欄與 schedules.view。單人頁從列表 /page 進入時返回 /page，避免 iframe 內再嵌一層側欄；既有其他返回來源不變。只讀使用者沒有影音寫入按鈕，寫入仍須 evaluations.manage（現有 receipt 路徑亦保留 evaluations.view）。公開輪值表不含評分視窗。
- 獨立舊模板不新增 head 標記，與既有舊單人頁／薪資頁相同；外殼仍繼承 V2 favicon。清理空白行尾，不改可見內容。
- 影音 XHR 加 CSRF／request_id／revision／source_sha256／video_revision。先用既有唯讀 receipt 端點取得版本；編輯以原來第一位來賓與月份取 receipt，允許更換來賓。新增／編輯沿用 EvaluationWriter → EvaluationInputs，保留交易鎖、來源雜湊與版本衝突檢查。
- 評分 XHR 沿用 scheduleRating 與 EvaluationController::save，使用來源類型／id與版本收據；舊 data-pick-id 在此為 assignment id 的顯示上下文，真正寫入來源仍由伺服器 receipt 決定。舊未指派 alert 保留；送出無權限或無稿時不寫入。
- 刪除實體移除單列，在既有 EvaluationWriteLock 與同一交易內保存 `video.deleted` 收據（既有 ppb_schedule_events）；相同 request_id 重送不重複刪除，跨目標或操作者重用被拒絕。舊來源回 HTTP200/status0/「舊資料轉入後才能刪除」，不寫任何收據或事件。
- 列表首次同步算完輸出，不顯示載入中／失敗提示，不再讀舊列表 AJAX 快取。Line名稱對 schedules.view 使用者顯示，空值為 '-'，姓名連至既有受權限保護的單人頁並帶 month。從 V2 既有 line_name 欄位讀取，不讀 LINE ID、不擴增舊庫權限。

## 資料來源與範圍

人員下拉採 V2 ppb_analysts.user_type：主持3、來賓0/1、剪輯1/2。來賓姓名須唯一對應既有主體鍵；不推測模糊姓名。顯示色用既有 scheduleColors 驗證 #RRGGBB 與已知 legacy mapping 的顏色回退；缺欄位取舊模板原有預設色。頭像一律使用 `/Public/ui/images/{姓名}.png`，沒有生成或替換圖片。實際部署後的未匯入人員／缺圖名單需業主唯讀核對，程式無法從此 repo 證明正式資料完整度。

列表沿用 EvaluationSubjects 的 user_type0/1 名單及 sort_id 對應：legacy 用來源 sort_id；V2 原生沒有舊 sort_id，維持現有原生 id 順序且排在 legacy 後，不假造舊欄位。月份取既有 LegacyReader::availableMonths 的 SELECT 結果與 V2 本地稿件實際月份聯集，再限制最近六個月有資料者，最新六項。沒有修改 reader SQL／白名單／catalog／權限。

W4 不重算另一份公式，不改單人頁/LIFF的 view 或薪資/評級的 rating；只新增列存在 metadata 與列表欄位。`rating` 原本即排除代班，不是本批改動。有來源月評鑑列或 V2 本地列即算有列；互動 null 或沒有有效三項平均由原 calculator 回60。合成測試包含代班差2分、BONUS只進平均、曠職分母與補分、59.99/60/64.99/65/69.99/70/70.99/71、11/12場與取整。

## 已知限制（依業主答覆保留）

1. 未提供真實整月原始夾具，列表分數本批只做合成資料對照；部署後須業主以舊站同月列表唯讀對帳。
2. 舊單人頁 GET ensureEvaluationExists 有寫入副作用，V2 GET 不建月評鑑列；因此「看過單人頁後列表由60變實算」不重現。
3. 沒有 cutover 旗標，本批不增加；來源有 snapshot.video_link 或命中11/26日期＋週次鍵者一律不能刪。切換時另開小 PR 解除，並改本地計數。
4. 本批之前若已改日期、且沒有 link 的舊匯入影音，無法從現有資料辨認；由業主唯讀盤點。本批編輯不再改日期週次。
5. refresh 新列有 link 但不在11/26鍵清單時，切換前 legacy 的即時 video_counts 加本地數可能重複計；既有問題本批不改。刪除因有 link 仍被擋住，不會產生錯扣。SnapshotImporter／SnapshotRefresh 完全不改，不新增 tombstone 或 migration；切換後若仍要匯入，須在切換 PR 決定防復活方案。
6. 沒有權限或資料來源不足的欄位不自行查舊庫補值；未增加舊 analyst_name PRIVATE 欄位或 schedule.matchup 權限。
