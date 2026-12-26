# 分析師綁定總覽：全寬與欄位比例

依 PR #311 複審修正：表格必須鋪滿卡片，不能以 `width:max-content` 把整張表縮到左側；也不能只讓姓名與 LINE 顯示名稱吸收剩餘寬度。

僅改 `/admin/analysts` 的 `#analystBindingTable` 局部 CSS：`width:100%`、`table-layout:fixed`，八個欄位全部指定比例（合計100%），不留未指定寬度的欄位。比例以欄位基本內容與三個操作按鈕需要的空間分配：

| 欄位 | 比例 |
|---|---:|
| ID | 7.48% |
| 姓名 | 9.35% |
| 身份 | 12.85% |
| 狀態 | 8.88% |
| 編輯 | 7.24% |
| LINE 顯示名稱 | 14.02% |
| 綁定狀態 | 11.68% |
| 操作 | 28.50% |

操作表頭與按鈕組靠右，最後一顆按鈕對齊表格右側內距16px；按鈕間距8px、不縮字，必要時可換行。名字可折行，不刪內容。最小表寬856px以保留可讀欄寬；1280以上不需橫向捲動，手機保留表格局部捲動，整頁不橫向溢出。

總覽仍為八欄，不加回 LINE ID。下方 LINE 待綁定清單及其 LINE ID 欄完全未改；後端、綁定資料、編輯與勞報視窗、共用 CSS、自動發布與 nginx 都未改。沒有 migration、沒有正式資料操作、沒有發 LINE。

## 驗證

沿用隔離記憶體資料庫與實際 Blade/CSS 渲染，以元、子乃花作顯示名稱；不是正式資料驗收。瀏覽器資料請求及儲存攔截，後端以既有 HTTP feature 測試覆蓋。

Chromium／Playwright 檢查 **1280×720、1366×768、1440×900、1920×1080、2511×1440、2560×1440、420×800**：

- 點擊及自動 scrollIntoView 前，檢查表格寬度與卡片內容區相同、scrollLeft=0、桌機無多餘水平捲軸。
- 逐一量測八個欄位，確認每欄都符合比例，不會只剩兩欄分配剩餘寬度。
- 已綁定子乃花列三顆操作完整在容器內且間距保留；勞報資料按鈕右緣距表格右緣16px，寬螢幕操作不再停在左半部。
- 總覽不含LINE ID欄；編輯依舊開啟並排視窗，不含LINE ID輸入，儲存／取消與勞報視窗流程均正常。
- 對原 `max-content` 渲染畫面跑同樣的全寬檢查會失敗，確保檢查能抓到本輪退回問題。

相關回歸 **111 tests / 2979 assertions 通過**；`git diff --check` 通過。可重跑方式沿用 [ANALYST_LIST_DIALOGS.md](ANALYST_LIST_DIALOGS.md) 的 evidence scripts；瀏覽器腳本已新增表格鋪滿、八欄比例與操作右緣的斷言。

畫面：[1280×720](evidence/analyst-overview-spacing/overview-1280x720.png)、[1366×768](evidence/analyst-overview-spacing/overview-1366x768.png)、[1440×900](evidence/analyst-overview-spacing/overview-1440x900.png)、[1920×1080](evidence/analyst-overview-spacing/overview-1920x1080.png)、[2511×1440](evidence/analyst-overview-spacing/overview-2511x1440.png)、[2560×1440](evidence/analyst-overview-spacing/overview-2560x1440.png)、[420×800](evidence/analyst-overview-spacing/overview-420x800.png)。

只更新原 Draft PR #311，不合併、不部署。
