# 舊測試 → V2 PHPUnit 對照

新增只補缺口；列為沿用的 main 測試方法與斷言不刪除、不放寬。所有外部請求為假 feed／Http::fake／注入介面。

| 編號 | 舊測試／規則 | 狀態 | V2 測試方法 |
|---|---|---|---|
| S01 | 三批錯誤時間 405→135 | 新增＋沿用 | LegacyScheduleParityTest::test_s01_three_mixed_offset_batches_converge_405_to_135_preserving_original_ids；OfficialSchedulePlannerTest::test_first_only_unique_offset_candidate_updates_without_replacing_id、test_exact_beats_offset_and_smallest_id_wins_regardless_of_input_order |
| S02 | 三次同步冪等 | 新增 | LegacyScheduleParityTest::test_s02_three_identical_reruns_are_unchanged_with_identical_ids_and_verified_keys |
| S03 | update／insert／delete 途中回滾 | 新增＋沿用 | LegacyScheduleParityTest::test_s03_mid_mutation_exception_rolls_back_fixtures_state_and_backup（3 cases）；OfficialScheduleSyncTest::test_verification_failure_rolls_back_state_and_fixture_mutations、test_uncertain_transaction_is_not_retried_and_next_run_replans_from_actual_state |
| S04 | 壞來源整份拒絕 | 新增＋沿用 | LegacyScheduleParityTest::test_s04_scalar_list_is_rejected_without_review_backup_or_fixture_writes；OfficialScheduleFeedTest::test_invalid_snapshot_rejects_every_row_without_writes（19 cases）、test_json_object_with_numeric_members_is_not_a_schedule_array |
| S05 | 舊／衝突快照 | 沿用 | OfficialScheduleSyncTest::test_older_and_conflicting_snapshot_fail_without_business_changes |
| S06 | 舊後新快照 | 新增 | LegacyScheduleParityTest::test_s06_rejected_old_snapshot_then_fresh_feed_applies_without_review_or_backup_residue |
| S07 | 三次舊後第四次新 | 新增 | LegacyScheduleParityTest::test_s07_three_old_snapshots_exit_cleanly_release_lock_then_fourth_applies |
| S08 | 其他錯誤不誤判 | 新增＋沿用 | LegacyScheduleParityTest::test_s08_real_http_errors_are_not_mislabeled_as_old_or_unchanged、test_s08_non_schedule_and_database_exceptions_remain_errors_and_release_lock；OfficialScheduleFeedTest::test_http_failures_are_sanitized_and_not_retried |
| S09 | 核准與不明交易閘 | 新增＋沿用 | LegacyScheduleParityTest::test_s09_preview_cannot_be_combined_with_approval_and_never_fetches；OfficialScheduleSyncTest::test_first_requires_review_and_exact_approval_applies_with_private_backup、test_thresholds_require_review、test_previous_removed_above_threshold_requires_review_even_without_row_count_drop、test_uncertain_transaction_is_not_retried_and_next_run_replans_from_actual_state |
| S10 | 台北跨日／月底 kdt | 新增＋沿用 | LegacyScheduleParityTest::test_s10_kdt_taipei_wall_clock_round_trips_midnight_and_month_boundary；OfficialScheduleFeedTest::test_feed_is_validated_deduplicated_sorted_and_taipei_wall_clock_converts_to_utc |
| S11 | 鎖 busy／例外釋放 | 新增＋沿用 | LegacyScheduleParityTest::test_s11_exception_releases_mutex_and_busy_caller_cannot_fetch_or_write；OfficialScheduleSyncTest::test_disabled_busy_and_history_retention_never_send_http |
| S12 | 私有備份與 30 份上限 | 沿用＋新增 0600 斷言 | OfficialScheduleSyncTest::test_first_requires_review_and_exact_approval_applies_with_private_backup、test_backups_are_bounded_to_thirty_and_updates_keep_import_provenance；LegacyScheduleParityTest::test_s01_three_mixed_offset_batches_converge_405_to_135_preserving_original_ids（0600） |
| S13 | HTML／JSON 時間、ID／stamp／推薦時段 | 新增＋沿用 | MatchFixtureParityTest::test_s13_html_json_night_labels_keep_fixture_ids_stamps_and_recommendation_slots、test_html_and_refreshed_json_deduplicate_only_identical_matches_and_retain_selected_id、test_duplicates_do_not_consume_three_hundred_unique_options_or_drop_selected_outside_window |
| S14 | 原始 UTC 保存／拒絕未驗證場次 | 新增＋沿用 | LegacyScheduleParityTest::test_s14_unmatched_fixture_is_absent_in_html_and_direct_post_is_rejected；MatchFixtureParityTest::test_create_and_edit_save_fixture_time_when_blank_but_keep_explicit_override；ScheduleSyncFormTest::test_new_selection_requires_current_stamp_even_without_accepted_state、test_existing_binding_still_visible_and_editable_outside_verified |
| S15 | payload 只沿 fixture_id | 新增＋沿用 | LineMatchPublicationParityTest::test_s15_payload_uses_bound_fixture_id_among_same_teams_with_different_times、test_publishing_blank_game_time_uses_bound_fixture_time_and_teams_without_backfill_or_guess |
| L01 | number only／wrapper／numeric | 本 PR 已有＋新增 | LongNumberSwapTest::test_number_only_bytes_identity_dates_backup_and_no_gpt、test_l13_l14_number_changes_preserve_structural_numeric_and_all_article_regions |
| L02 | already updated no-op | 本 PR 已有＋新增 | LongNumberSwapTest::test_same_number_is_idempotent_and_owned_clear_restores_only_number、test_l12_owned_full_sequence_and_l20_exactly_three_private_backups |
| L03 | old mismatch／舊文章無基線中文提示 | 本 PR 已有＋新增 | LongNumberSwapTest::test_each_blocker_prevents_any_wp_or_business_write（changed old number）、test_l03_admin_form_missing_baseline_has_clear_chinese_error_without_lazy_or_fallback |
| L04 | nonempty raw | 本 PR 已有 | LongNumberSwapTest::test_each_blocker_prevents_any_wp_or_business_write（raw content） |
| L05 | stale rendering | 本 PR 已有 | LongNumberSwapTest::test_each_blocker_prevents_any_wp_or_business_write（rendered mismatch） |
| L06 | custom layout | 本 PR 已有 | LongNumberSwapTest::test_each_blocker_prevents_any_wp_or_business_write（manual sibling／duplicate widget） |
| L07 | duplicate number | 本 PR 已有 | LongNumberSwapTest::test_placeholder_must_appear_exactly_once_in_the_expected_header |
| L08 | CSS／style | 本 PR 已有 | LongNumberSwapTest::test_each_blocker_prevents_any_wp_or_business_write（style text／bare CSS） |
| L09 | invalid number | 本 PR 已有 | LongNumberSwapTest::test_invalid_number_is_rejected_without_reads_or_writes（12A／11位／小數／負數／HTML／內含空白）、test_l09_legacy_numbers_normalize_and_replace_without_touching_other_digits、test_l09_old_nonnumeric_number_fails_closed_before_any_remote_read_or_write、test_l09_http_format_error_uses_owner_confirmed_chinese_message |
| L10 | custom page settings | 本 PR 已有 | LongNumberSwapTest::test_each_blocker_prevents_any_wp_or_business_write（custom page settings） |
| L11 | 模板 20855／指定 widget 相容 | 新增 | LongNumberSwapTest::test_l11_template_shape_and_expanded_widget_placeholder_are_checked |
| L12 | 8888→335→335→336→清空 | 新增 | LongNumberSwapTest::test_l12_owned_full_sequence_and_l20_exactly_three_private_backups、test_l12_admin_form_post_uses_guarded_swap_owned_change_noop_and_clear |
| L13 | Elementor 結構完整 | 新增 | LongNumberSwapTest::test_l13_l14_number_changes_preserve_structural_numeric_and_all_article_regions |
| L14 | 三段、推薦、署名及 identity | 新增 | LongNumberSwapTest::test_l13_l14_number_changes_preserve_structural_numeric_and_all_article_regions |
| L15 | rendered 編號不符即復原 | 新增 | LongNumberSwapTest::test_l15_wrong_rendered_number_compensates_without_changing_elementor_or_local_number |
| L16 | 日期漂移／0或1次還原／失敗 uncertain | 本 PR 已有＋新增 | LongNumberSwapTest::test_number_only_bytes_identity_dates_backup_and_no_gpt、test_l12_owned_full_sequence_and_l20_exactly_three_private_backups、test_date_restore_failure_stays_uncertain_even_after_compensation；LongNumberLiveDraftTest::test_live_draft_controlled_date_drift_is_exercised_only_on_own_draft |
| L17 | 異常／重複號與不同 game 同號 | 本 PR 已有＋新增 | LongNumberSwapTest::test_invalid_number_is_rejected_without_reads_or_writes、test_placeholder_must_appear_exactly_once_in_the_expected_header、test_l17_another_game_may_keep_the_same_lottery_number_under_existing_rules |
| L18 | 短文五位／BONUS／expert 不變 | 新增 | LongNumberSwapTest::test_l18_short_bonus_analysts_states_and_expert_publications_are_untouched |
| L19 | 備份補償、本地恢復、claim 可核對後重試 | 本 PR 已有＋新增 | LongNumberSwapTest::test_l19_compensation_restores_raw_notes_states_and_original_publication_without_retry、test_l19_uncertain_receipt_is_failed_and_manual_reconcile_allows_a_later_retry、test_l19_remember_reads_lottery_number_under_lock_and_rejects_racing_number、test_restore_failure_keeps_uncertain_claim_and_never_retries |
| L20 | 三次更新三份 0600 備份 | 新增＋本 PR 已有 | LongNumberSwapTest::test_l12_owned_full_sequence_and_l20_exactly_three_private_backups、test_backups_are_pruned_to_latest_thirty |
| L21 | flag=false 維持原流程 | 沿用＋本 PR 已有 | LongPostFormatTest::test_webhook_preserves_normalized_bytes_and_number_correction_replaces_same_post、test_durable_adjustment_snapshot_survives_cache_clear_and_number_correction、test_number_correction_fails_closed_without_exclusive_placeholder_proof、test_number_correction_republishes_approved_verified_long_but_cannot_first_publish_approved；LongPostMysql57Test::test_large_encrypted_snapshot_and_lottery_correction_on_mysql57_text_events；LongNumberSwapTest::test_flag_off_does_not_acquire_baseline_or_use_number_only_adapter |
| L22 | 無 GPT／無全域快取清除／固定端點 | 本 PR 已有＋新增 | LongNumberSwapTest::test_http_contract_uses_only_owner_confirmed_endpoints_and_never_global_cache_or_gpt；LongNumberLiveDraftTest::test_live_draft_full_sequence_reuses_production_publisher_and_cleans_own_draft（只另允許刪除本次自建草稿） |

## 草稿指令自動化測試

LongNumberLiveDraftTest 的 `test_live_draft_without_confirm_only_describes_plan_and_has_zero_http_or_sql`、`test_live_draft_preflight_failure_has_zero_http_writes`、`test_live_draft_full_sequence_reuses_production_publisher_and_cleans_own_draft`、`test_live_draft_controlled_date_drift_is_exercised_only_on_own_draft`、`test_live_draft_midway_failure_compensates_and_still_deletes_without_secret_output`、`test_live_draft_foreign_or_published_post_is_never_updated_or_deleted`，均為 Http::fake，沒有實際執行真站指令。

## L11 合約差異

目前模板以 `{{content}}` 接收稿件，本期依業主「若只能選一個，以展開後 widget 為主」的決定，必須證明展開後指定 editor 內舊號恰一次。原模板同時驗證 20855、路徑、唯一 id、widget 類型、唯一 content 槽；若原模板有重複的編號標頭，明確封鎖。模板僅有 `{{content}}`、沒有字面 8888 時不憑空改寫模板或強制加入 8888。

## L19 的交易與稽核

外部 HTTP 不在 DB transaction 內。失敗後以補償交易還原原始 notes／玩法與 state；原 verified publication 不刷新，該次 line-UUID receipt 保留並標 failed 供稽核。結果不明仍為 uncertain，必須先人工核對，不能自動重試；核對採用成功後才可再次送出。這個稽核 receipt 不因「本地回滾」而刪除。


## 舊碼編號格式核對後補強

依 LongNumberRepair.php:5–9、24、27、32–48、60 及 AdminScheduleController.class.php:1310、1446–1452：
- `LongNumberSwapTest::test_l09_number_scalar_contract_matches_legacy_for_both_arguments`：字串／數值、trim 與空／0 正規化。
- `test_l07_legacy_header_regex_preserves_whitespace_pipes_body_numbers_and_json_escapes`、`test_l07_header_digits_at_500_bytes_are_allowed_and_501_are_blocked`：唯一標頭、位置、保留其他數字及 JSON 位元組。
- `test_l02_remote_already_target_is_noop_with_zero_remote_writes_and_no_backup`、`test_l15_rendered_must_have_exactly_one_header_not_just_contain_the_new_number`：已是新號不寫 WP，rendered 僅可一個正確標頭。
- `test_l09_published_number_and_author_or_matchup_change_are_rejected_together`：已發布長文同步時，作者／對戰組合同改整筆拒絕。
- `MatchFixtureParityTest::test_unpublished_game_number_keeps_main_string_max255_validation_without_sync_format_rules`：一般新增／編輯維持 string／max:255，沒有加格式限制。
