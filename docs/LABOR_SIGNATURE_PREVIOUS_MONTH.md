# 勞報簽署紀錄歸屬上月（業主 2026-12-26 決定）

簽署紀錄與報酬單均預設 `SalaryRewardData::previousMonth()`（台北上月），不再依最新紀錄決定預設月。月份清單取已有紀錄、上月及明確選取的月份，不硬加當月。

新紀錄的 `created_at` 取產生當下台北時間減一個月（`subMonthNoOverflow`），保留日與時刻；若該日不存在則取上月最後一天，最後換成 UTC 儲存。例：2027-03-31 22:37:41 台北 → 2027-02-28 14:37:41 UTC。重用既有紀錄、重發時均不改建立時間。空白範本及 PDF 內容完全不變。

## 部署套用

本 PR 沒有操作正式資料庫。新增 `2026_12_26_000035_shift_labor_signature_created_month.php`，需經既有 migration 閘門於核准後套用；`resources/ppb/release.json` 維持 `migrate=false`，沒有自動執行設定變更。

僅對以下精確匹配執行更新（時間均 UTC）：

| id | analyst_id | 原 created_at | 新 created_at |
|---|---|---|---|
| 1 | 49 | 2026-12-25 09:28:43 | 2026-11-25 09:28:43 |
| 3 | 3 | 2026-12-25 14:37:41 | 2026-11-25 14:37:41 |

只寫 `created_at`，不寫 `updated_at`、`signed_at`、`sent_at`、`expires_at` 或檔案。不存在或原時間不同就略過；重複執行無額外改動。`down()` 只將上述兩筆仍精確符合新時間者還原成原時間。套用前依既有流程備份，並核對兩筆與 migration 狀態；本 PR 不部署、不發 LINE、不重新產 PDF。
