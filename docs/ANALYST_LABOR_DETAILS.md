# 分析師編輯頁：勞報資料

入口改為 `/admin/analysts`「分析師綁定總覽」各列的操作欄，只有 `LaborAccess::allowed()`（啟用中的 owner）會看到「勞報資料」按鈕；獨立編輯頁與編輯視窗內都不再放此按鈕。按鈕開啟 dialog，讀取與儲存均在視窗內完成，儲存成功另開可關閉的後台風格提示 dialog，不跳頁、不使用 alert、不插入頁面成功訊息。原分析師編輯權限不變。

所有 JSON 讀寫及正／反面圖片路由都套用既有 `PpbLaborOwner`，非 owner 即使有分析師編輯權限也不能存取。回應設定 private/no-store；JSON 不回傳儲存路徑。圖片使用既有不公開的 `labor_private` disk（`storage/app/private/labor/analyst-details/{id}/`），隨機檔名、private visibility，不在 public。JPEG/PNG 每面最多 5 MiB，可只上傳一面；再次上傳只替換該面，提交成功後刪除被替換檔案，另一面保留。

## 資料與部署

新增 `2026_12_26_000036_create_ppb_analyst_labor_details.php`，每個 analyst_id 唯一、外鍵 restrict。姓名、電話、身分證、兩種地址、帳戶、支領方式、國籍共八欄以 Laravel Crypt 加密 JSON 保存於 `details_encrypted`，不增改 ppb_analysts 欄位。首次未存過時姓名讀主檔 name；已存的空白姓名維持空白。支領方式可不選，或 bank（銀行轉帳）／cash（現金）。正反面檔案路徑各一欄。

正式部署前需備份及依既有 migration gate 核准套用這個 create-only migration；本 PR 不對正式 DB 執行。release.json migrate=false 維持不變，未變更自動發布設定。請妥善保留原 APP_KEY，資料依賴該金鑰解密；備份需同時包含私人圖片與資料庫。down() 僅允許空表移除；有資料先拒絕，必須先完成授權備份與另行規劃回復，不默默刪私人資料。

儲存只接受 JSON 回應的請求，驗證失敗回 422，不閃存私人欄位到 old input。不記錄欄位、圖片、HTTP body 或金鑰。寫入以分析師主列鎖與唯一鍵確保同人一列。

這次未串接任何勞報 PDF 填寫、薪資 PDF、LINE；沒有改勞報簽署紀錄月份。測試採既有記憶體 SQLite／私人 fake disk；用「元」作測試資料庫顯示姓名，其他個資為合成資料，圖片為合成 PNG 與既有公開 banner JPEG，不是身分證實件。未讀取或修改正式個資。

## PR #308 審查修正

視窗標題與底部儲存／關閉留在不捲動的區域，僅欄位區獨立捲動；保留既有外部按鈕位置。國籍可不選或選本國籍、外國籍（在台滿 183 天）、外國籍（在台未滿 183 天），存於同一份加密 JSON。已存在、尚無國籍鍵的資料讀取時補空值，不需要新增 migration；不填入 PDF、不發 LINE。

### 本輪驗證與畫面

使用實際 Blade 與後台共用 CSS 渲染、Chromium / Playwright 實跑（姓名元，沿用既有測試資料方式，其餘私人欄位留白；沒有正式資料連線）。修正前 839be84 的相同視窗，1440×900 可重現 `save clipped`；修正後包含國籍欄位的四種尺寸均通過。每次開啟時欄位 `scrollTop=0`，完整 42px 高的儲存／關閉按鈕均在視窗及螢幕內；欄位捲到底後按鈕座標完全不變。

| 尺寸 | 視窗底緣 y | 兩按鈕上／下緣 y | 開啟不捲動可見 |
|---|---:|---:|---|
| 1440×900 | 832.5 | 766.5 / 808.5 | 完整 |
| 1366×768 | 710.39 | 644.39 / 686.39 | 完整 |
| 1280×720 | 666 | 600 / 642 | 完整 |
| 420×800 | 740 | 674 / 716 | 完整 |

截圖： [1440×900](evidence/pr308/analyst-dialog-1440x900.png)、[1366×768](evidence/pr308/analyst-dialog-1366x768.png)、[1280×720](evidence/pr308/analyst-dialog-1280x720.png)、[420×800](evidence/pr308/analyst-dialog-420x800.png)。畫面中尚未看到的下方欄位可在內容區捲動，操作列固定保留。

可重跑步驟（僅在隔離開發環境執行，需要既有 Playwright 與 Chromium，不新增正式相依套件）：

```sh
php tests/Support/render-analyst-labor-dialog.php > work/analyst-dialog.html
node tests/Support/analyst-labor-layout-test.cjs work/analyst-dialog.html work/analyst-dialog-evidence
```

`CHROMIUM_PATH` 可指定測試瀏覽器位置，預設 `/usr/bin/chromium`。腳本攔截並替代測試資料讀取，阻止其餘網路請求，不發 LINE、不碰正式資料。實跑 PHPUnit 相關回歸 73 tests / 2485 assertions 通過（含國籍三選項／可不選、舊加密資料缺鍵、存後重開、既有權限與正反面圖片），Node dialog 測試亦驗證國籍儲存再開仍一致。
