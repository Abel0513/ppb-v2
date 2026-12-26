# 分析師綁定總覽：全寬、內容定寬的操作欄

PR #311 再審修正：保留全寬表格，但不再把操作欄設成28.5%且把按鈕推到右端。

僅改 `#analystBindingTable` 局部 CSS：

- `width:100%`、`table-layout:fixed`，保留卡片全寬。
- 操作欄固定232px，包含三顆按鈕約196px、左右各16px內距與約4px安全空間；表頭及按鈕均靠左，按鈕間距8px，不縮字。
- **其餘七欄等分剩餘寬度**，不再給姓名／LINE顯示名稱特殊的大份額。所有相鄰欄的空白隨畫面均衡變化，沒有另藏在操作欄內的巨大空白。
- 前七欄左右各12px內距，保留窄桌機的可讀空間；姓名、LINE顯示名稱及身份可折行。最小表寬856px保留手機局部捲動，整頁不橫向溢出。

沒有動後端、綁定資料、共用CSS、自動發布或nginx。總覽不加回LINE ID，下方LINE待綁定清單及其LINE ID欄完全未改。編輯視窗仍並排且不含LINE ID，勞報資料仍在各列操作欄，所有權限及儲存照舊。沒有migration、正式資料操作或LINE發送。

## 驗證

沿用隔離記憶體測試資料庫與實際Blade/CSS，以元、子乃花作顯示名稱。瀏覽器資料請求攔截，後端以既有HTTP feature覆蓋，不是正式個資驗收。

Chromium／Playwright 檢查1280×720、1366×768、1440×900、1920×1080、2511×1440、2560×1440、420×800，七尺寸通過。先在未點擊、scrollLeft=0時量測，避免自動scrollIntoView掩蓋裁切問題。

| 寬度 | 表格／卡片內容寬 | 操作欄寬 | 綁定狀態文字至換綁 | 其他相鄰文字間距範圍 |
|---|---:|---:|---:|---:|
| 1280 | 978／978 | 232 | 約60 | 約53–92 |
| 1366 | 1064／1064 | 232 | 約72 | 約66–104 |
| 1440 | 1138／1138 | 232 | 約82 | 約76–115 |
| 1920 | 1618／1618 | 232 | 約151 | 約145–184 |
| 2511 | 2209／2209 | 232 | 約235 | 約229–268 |
| 2560 | 2258／2258 | 232 | 約242 | 約236–275 |

單位皆px。新規則採業主允許的「剩餘寬度平均分到其他欄」，沒有把2511寬的所有間距固定成104px；而是讓綁定狀態至操作的間距與其他欄一致，不再出現特別大的619px操作空白。

檢查包含：表格全寬、操作欄固定232px、前七欄等寬、第一顆按鈕靠操作欄左內距、綁定至操作間距不得大於其他相鄰間距、三顆按鈕完整且不重疊。前版c0a943f渲染頁會在操作欄固定寬斷言失敗。原編輯／勞報視窗、儲存與取消流程及手機操作仍通過。

相關回歸 **111 tests / 2979 assertions 通過**，`git diff --check` 通過。重跑步驟沿用 [ANALYST_LIST_DIALOGS.md](ANALYST_LIST_DIALOGS.md) 的evidence scripts。

畫面：[1280](evidence/analyst-overview-spacing/overview-1280x720.png)、[1366](evidence/analyst-overview-spacing/overview-1366x768.png)、[1440](evidence/analyst-overview-spacing/overview-1440x900.png)、[1920](evidence/analyst-overview-spacing/overview-1920x1080.png)、[2511](evidence/analyst-overview-spacing/overview-2511x1440.png)、[2560](evidence/analyst-overview-spacing/overview-2560x1440.png)、[手機](evidence/analyst-overview-spacing/overview-420x800.png)。

只更新原Draft PR #311，不合併、不部署。
