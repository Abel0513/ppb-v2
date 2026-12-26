# 分析師綁定總覽欄位間距修正

修正 PR #310 的 fixed table layout：姓名及 LINE 顯示名稱沒有指定固定欄寬，會吸收整張寬表的剩餘空間，導致後續欄位被拉遠。

僅改 `/admin/analysts` 的 `#analystBindingTable` 局部 CSS：

- 使用 `table-layout:auto` 與 `width:max-content`，依內容決定表格寬度。多餘空間留在表格右側，不塞進姓名兩欄。
- 移除先前各表頭的固定寬度與總覽最小 860px 寬度限制。桌機 `max-width:100%`，避免長內容不斷撐大表格；姓名與 LINE 顯示名稱可折行、上限180px，不刪內容。
- 按鈕保持不縮字、8px 間距，可在空間不足時換行。1280、1366、1440 標準檢查均不需橫向捲動，三顆完整可見。
- 手機不硬把內容縮進畫面，保留自然欄寬及表格局部捲動，整頁不橫向溢出。

總覽仍是八欄，不加回 LINE ID。LINE 顯示名稱、綁定狀態、綁定／換綁／解除、勞報按鈕、編輯視窗及獨立編輯頁完全沿用。沒有改後端、資料庫、共用 CSS、下方待綁定清單或其 LINE ID 欄；也沒有修改自動發布／nginx 或發 LINE。

## 驗證

採用既有隔離測試方式，以元、子乃花的顯示名稱產生實際 Blade／CSS 畫面；不是正式資料操作。瀏覽器資料請求及儲存均攔截，真實後端由記憶體 HTTP 測試驗證。

Chromium／Playwright 逐一檢查 1280×720、1366×768、1440×900、1920×1080、2560×1440、420×800。桌機在未點擊、自動 scrollIntoView 尚未發生且 scrollLeft=0 時量測已綁定子乃花列：

| 項目 | 1280／1366／1440／1920／2560 結果 |
|---|---|
| 姓名欄寬 | 約71.02px，沒有隨畫面變寬 |
| 姓名文字至身份文字的間距 | 32px |
| LINE 顯示名稱欄寬 | 110px，沒有隨畫面變寬 |
| LINE 顯示名稱文字至綁定狀態間距 | 約56.91px |
| 三顆按鈕 | 全部在容器內，間距8px，不需橫捲 |

同樣測試對前版 #310 渲染畫面會在1440檢出姓名欄吸收剩餘寬度，修正後六尺寸均通過。原編輯視窗仍可開啟／並排／儲存、取消留在列表，勞報視窗仍由正確列開啟，底部操作列可見。

相關 PHPUnit 回歸 **111 tests / 2979 assertions 通過**，`git diff --check` 通過。可重跑方式沿用 [ANALYST_LIST_DIALOGS.md](ANALYST_LIST_DIALOGS.md) 的兩個 evidence scripts，瀏覽器腳本已加入欄寬及文字間距斷言與1920／2560尺寸。

畫面：[1280×720](evidence/analyst-overview-spacing/overview-1280x720.png)、[1366×768](evidence/analyst-overview-spacing/overview-1366x768.png)、[1440×900](evidence/analyst-overview-spacing/overview-1440x900.png)、[1920×1080](evidence/analyst-overview-spacing/overview-1920x1080.png)、[420×800](evidence/analyst-overview-spacing/overview-420x800.png)。

只開 Draft PR，不合併、不部署。沒有 migration 或正式資料修改。
