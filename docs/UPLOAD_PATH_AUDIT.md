# 上傳路徑補齊（main 7dd9cd0）

後續 D21 已由業主指定由[寶塔](BT_CRON.md)每日台北時間 11:00／16:00 觸發；D18/D19/D20/D22 以 [OWNER_UPLOAD_DECISIONS.md](OWNER_UPLOAD_DECISIONS.md) 為準。下文是 #179 當批交付紀錄。

本批只實作業主提供的三項缺口，舊站未額外探測。沒有新增 migration、排程或對外動作旗標；`release.json` 不變、`migrate=false`。所有既有對外動作旗標預設仍為 false。

| 項目 | 業主提供的舊碼依據 | V2 實作 | 回歸測試 |
|---|---|---|---|
| 獨立文指定作者清單 | `Application/User/Controller/LiffController.class.php:219-224`；`User/View/Liff/dashboard.tpl:1943-1955` | `LinePortalController.php:27-28` 在 active、author_id>0 上加 user_type IN (0,1)，維持 id 升冪；`portal.blade.php:31-32` 使用「— 請選擇作者 —」 | `StandalonePostTest::test_ulf_219_author_picker_only_lists_active_wp_authors_of_type_zero_or_one_in_id_order` |
| 指定作者伺服器驗證 | 舊 `Application/Line/Controller/LiffController.class.php:307-322` 僅驗證存在；user_type 驗證是本輪明確指定的 V2 防護 | `StandalonePosts.php:18-22` 保留選作者權限，對非空 author_analyst_id 加同一 user_type 條件；未指定仍沿用本人流程。mayChooseAuthor 與預設名單 3,5,35,49 不變 | `StandalonePostTest::test_selected_author_outside_ulf_types_is_hidden_and_rejected_before_any_store_or_http`、`test_non_picker_analyst_has_no_author_field_and_forged_selection_is_denied` |
| Expert 時間窗口指令 | `Application/Line/Controller/TaskController.class.php:44-65,319-339`；D8 每場固定 Expert ID | `PpbExpertWindowPublish.php:14-39`；`ExpertPublisher.php:19-24` 共用全部 enabled 閘門 | `ExpertWindowPublishTest`：含邊界、台北跨日、排序、取消略過、首次 POST／再次 PUT、各閘門零 HTTP／零 publication、拋錯／uncertain 後繼續、未註冊排程 |
| 只換號成功後重發既有 Expert | `Application/Admin/Controller/AdminScheduleController.class.php:1446-1453,1482-1485` | `GameController.php:672-677` 在 change 返回、交易結束後重新讀 game，再 republishExisting；無變更提早返回與例外路徑不動 | `LongNumberSwapTest::test_adm_1446_then_1482_successful_swap_updates_existing_expert_with_fresh_number`；無 Expert、SWAP 封鎖、無變更、Expert 旗標關閉的負向測試 |

## 指令與閘門

`php artisan ppb:expert-window-publish` 只查 `ppb_games.recommended_at` 在當下 Asia/Taipei 的前後 5400 秒（兩端包含）；以 UTC 邊界查 V2 儲存值，依 recommended_at、同時刻 id 排序。只略過 status 非 scheduled 的賽事，不擴張其他資格條件。沒有註冊到 `routes/console.php`，頻率仍待業主決定。本批只在 fake HTTP、隔離資料環境執行。

使用既有 `ExpertPublisher::enabled()`：LINE enabled、mode=production、LinePolicy ready、WP publish／Expert publish 開關、expert REST base、固定 WP site、WP 使用者與憑證全部需符合；本批不設定任何真實值。關閉時指令不查窗口、不寫 publication、零 HTTP。每場獨立呼叫 publisher；既有 processing／uncertain 不重送，單場拋錯只輸出 game_id 並繼續下一場，最後以非零退出碼回報拋錯，不輸出例外／本文／憑證。

## 本輪不改

工作台／自動存檔、後台換人或清空有稿班次、刪除與取消賽事的 WP 行為、開放代班限制、遲到自動紀錄、短文 GPT 失敗分數、Expert 排程頻率，以及 #106／#115。既有 WP／LINE／舊庫與正式綁定沒有操作。

## 回復

停用既有外部發布旗標後回復本批程式提交即可；無 schema 變更。若未來經核准執行此指令，已建立的 Expert ID 仍須保留於既有 publication 表，不能刪除後重建。本輪沒有執行正式指令或發布。
