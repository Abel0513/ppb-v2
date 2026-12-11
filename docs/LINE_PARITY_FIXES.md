# PR163 稽核修正對照（基準823cbeb）

> 2026-12-11 更新：下方為歷史批次記錄；有衝突時以 [VERIFIED_LEGACY_PARITY.md](VERIFIED_LEGACY_PARITY.md) 的來源 v8、D8／D13／D15／D16 與本批 18 項對照為準。

使用者明確決議優先於附檔建議。附件是稽核證據，不授權操作舊系統／WP。
本輪維持 Draft／所有旗標預設關／migrate=false，000020、000021 仍 gated，無新增或修改 migration。
沒有部署、合併、正式服務呼叫或正式綁定異動。測試只用 SQLite 記憶體、可拋棄 MySQL TEMPORARY tables。

以下方法皆以 `test_` 開頭，保留完整名稱供定位；路徑均在 tests/Feature。

| 項目 | 狀態／行為 | 回歸測試類別::方法 |
| --- | --- | --- |
| 1 | 已修；短文只接 pick/bonus，開放長文只入長文頁與端點、只驗下限 | LineLegacyRulesTest::test_open_long_only_uses_long_page_and_endpoint_with_no_upper_limit |
| 2 | 已修；owner自己的開放短／長文清單隱藏、POST404、無缺勤 | LineParityCorrectionsTest::test_owner_cannot_claim_own_open_short_or_long_and_no_absence_is_written |
| 3 | 已修；當次送出類型及已存submission/assignment兩kind須一致，long才發WP | LineParityCorrectionsTest::test_effects_require_matching_saved_kind_and_submitted_type_before_wp |
| 4 | 已修；15分鐘逾時指令、受權管理端GET核對、採用或重設與占位釋放、重送pending但未核對不盲發 | LineOperationsTest::test_expiry_command_only_marks_older_than_fifteen_minutes_and_is_scheduled_but_off_by_default；test_reconcile_absent_resets_pending_and_releases_placeholder_without_publishing；test_reconcile_adopts_only_verified_own_published_slug_and_latches_number；test_uncertain_resubmit_becomes_pending_but_cannot_blindly_repost_before_lookup |
| 5 | 已修；效果例外不改已成功保存結果，只記固定事件 | LineParityCorrectionsTest::test_effect_exception_cannot_turn_committed_manuscript_into_500_or_log_secret_text |
| 6 | 已修；標題純文字，A&B不二次跳脫、標籤移除 | LineManuscriptEffectsTest::test_wp_title_is_plain_text_without_double_escaping |
| 7 | 已修；兩種歷史檢查友善拒絕、空白關閉pending可交易內清除 | LineOperationsTest::test_empty_open_or_uncertain_states_reject_slot_removal_and_game_deletion_friendly；test_closed_empty_pending_metadata_is_removed_before_slot_delete |
| 8 | 已修；賽事詳情入口、schedules.manage／flag／版本／無投稿無被接限制及事件 | LineOperationsTest::test_offer_routes_enforce_permission_flag_version_and_no_submission_or_claim；test_management_page_renders_offer_and_reconcile_controls_only_for_authorized_enabled_staff |
| 9 | 已修；單一 NativeAttribution，三處一致納入精確豁免，不改公式或舊數字算法 | LineAttributionMysql57Test::test_native_month_recent_and_portal_share_author_mapping_and_exact_game_subject_submission_waiver |
| a | 已修；人工actor出勤完全保留，事件記實際值及未套用的requested_status | LineParityCorrectionsTest::test_claim_preserves_manual_attendance_and_records_that_decision |
| b | 已修；合法submitted狀態＋需重新核准顯示＋事件；保留原核稿紀錄 | LineParityCorrectionsTest::test_approved_overwrite_is_labelled_for_reapproval_preserving_review_history |
| c | 已修；代班者班表保留場次、標【代班】 | LineLegacyRulesTest::test_schedule_has_no_future_month_ceiling_and_includes_claimed_substitutions |
| d | 已修；哨兵時間下限、id1出勤正證據；不確定非開放 | LineParityCorrectionsTest::test_ambiguous_sentinel_requires_attendance_evidence_and_lower_window |
| e | 已修；字數比0.6–1.6含端點，超出回原文；flag仍關 | LineManuscriptEffectsTest::test_gpt_adjustment_length_ratio_is_inclusive_and_falls_back |

## 額外安全回歸

- LineOperationsTest::test_reconcile_permission_test_realm_wrong_author_draft_and_transport_failure_do_not_reset：真實權限、test realm無HTTP，作者不符／draft／錯誤格式皆不解鎖。
- LineManuscriptEffectsTest::test_late_worker_cannot_overwrite_expired_or_reconciled_state：晚到worker不能把新核對狀態蓋掉。
- 原認證、session負向、一次性、allowlist、節流、XML UTF16／zip／PDF、TEXT JSON_VALID 防護保留。
- MySQL測試實跑 SHA2/JSON_ARRAY 及新歸屬判定；僅 mock「TEMPORARY表不出現在information_schema」的選配表發現，沒有mock SQL／歸屬函式。

## Mutation 證據

本輪實際以逐一檔案唯讀 bind mount 的隔離 mutant 執行 14 種變體（1–9、a–e），
**14/14 全部被對應回歸抓到**，包括真實 MySQL 的第9項。第7項重現 FK QueryException，
其餘變體是明確斷言失敗；沒有以語法錯誤充數。工作分支原碼未被 mutation 改寫。

## 文字衝突／實作界定

1. 第9項明確要求 stats 納入豁免，可能改變這類 V2 個案計數；視為「不動數字」的具體例外。
   不改 EvaluationPerformance 的勝敗公式、戰績頁欄位、舊歷史或既存薪酬快照，不宣稱與舊頁對帳完成。
2. status=any 可能找到 draft/private 等非publish文章；只因找到文章就記published不符合 VerifiedWpRecorder 的已發布證據要求。
   因此只採唯一、slug/作者相符且status=publish者；其餘保留待核對、寫拒絕事件，不對WP發POST。
3. uncertain重送須回pending，但若同時直接重發將可能重複建文。因此保留未核對占位收據，先核對成功後才解除再次發布限制。
4. 「需重新核准」沿用既有 submitted 待核稿狀態並保留上次review欄位、顯示指定中文與獨立事件，避免新增既有核稿器不接受的狀態碼。

## 未取得的外部證據（不在本輪猜測或補做）

完整舊戰績頁原碼／樣本數字、WP接收器與實際回應、正式V2 FPM上傳限制／解析工具能力收據仍待取得。
dashboard／廣播／世足／savePick 不在本輪。V2排程僅原始碼註冊，未改主機Cron或部署啟動。
最終head與三組exact-head CI結果記於PR163說明。
