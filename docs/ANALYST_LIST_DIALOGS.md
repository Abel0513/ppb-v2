# 分析師列表操作視窗（Abel 2026-12-26 22:22 決定）

## 入口及權限

`/admin/analysts` 的「分析師綁定總覽」操作欄，在原本換綁／解除綁定旁加入該列的「勞報資料」。保留原按鈕、disabled 條件、確認訊息與表單，不改 LINE 寫入流程。勞報資料按鈕獨立由 `LaborAccess` 控制，不因綁定開關未啟用而停用。其他有分析師編輯權限的非 owner 不顯示，原私人接口仍以 `PpbLaborOwner` 擋下讀寫及圖片請求。

列表只有一份原有勞報資料 dialog。按鈕帶入各列的讀、寫、正面、反面接口；開啟先清掉上次內容與圖片，讀取完成才開放儲存。關閉或切換列會讓前一次尚未回來的讀取結果失效，避免錯列資料混入。欄位、國籍、兩面圖片、加密／私人儲存、成功提示與關閉規則都維持。勞報 JS 資產版本同步更新，避免瀏覽器沿用只認舊入口的程式。

獨立編輯頁 `/admin/analysts/{id}/edit` 最下方的勞報資料按鈕已移除，編輯視窗也沒有此按鈕。

## 編輯視窗

列表「編輯」是按鈕，開啟原生 dialog，以同來源 iframe 載入原編輯路由的 `?modal=1` 版型；列表不跳頁。編輯與新增共用抽出的同一份欄位 partial，既有值、選項、限制、隨機配色、說明及 CSRF／PUT 都保留。只有 modal 版型套用並排 CSS：姓名／狀態／身分類型三欄，配色、WordPress ID、初始級別／資歷各兩欄；備註全寬。小於等於 640px 回到單欄，不擠壓欄位。

視窗固定在螢幕可用高度內，只有中間欄位捲動，標題及儲存／取消操作不捲走。儲存仍 POST（`_method=PUT`）至既有 update action，原有驗證、交易、稽核、權限及欄位意義不變。只有儲存成功後的 modal 回應使用 `postMessage` 告知列表刷新；列表驗證同來源及來源必須是自己的 iframe。刷新保留列表目前的網址、搜尋／篩選／頁碼。取消關閉 iframe 不送出儲存；驗證錯誤沿用原本退回與保留輸入。原獨立頁的儲存／取消／新增仍照舊，不強制改成視窗。

| 帳號能力 | 列表編輯 | 勞報資料 |
|---|---|---|
| owner 且有 schedules.manage | 視窗 | 可看／讀／寫（另由 LaborAccess 判斷） |
| 非 owner，有 schedules.manage | 視窗 | 隱藏、直接呼叫403 |
| 只有 schedules.view | 不顯示，直接編輯403 | 非 owner 隱藏及403 |

原列表本身的登入及 schedules.view 權限保持不變。

## 隔離驗證

HTTP feature 測試使用既有記憶體 SQLite 及 fake 私人 disk，名稱採元、子乃花；不連線正式 DB、不送 LINE。涵蓋每列勞報接口、獨立頁移除入口、同一表單欄位／選項、modal 與原獨立頁儲存、驗證錯誤保留輸入、權限及原綁定操作。Node 實跑兩列切換、各自讀寫、舊回應不得覆蓋新列。

另以實際 Blade／後台 CSS 產生隔離的 HTML fixture，Chromium／Playwright 檢查 1440×900、1366×768、1280×720、420×800：各列勞報視窗內容正確；編輯未離開列表；桌機並排、手機直排；初始 scrollTop=0 時兩個底部按鈕完整可見，欄位捲到底按鈕座標不變；取消沒有寫入，儲存後原列表網址不變且文字更新。瀏覽器的資料請求／儲存使用攔截 fixture；真實後端儲存及拒絕則由前述 HTTP feature 測試驗證，不宣稱曾操作正式個資。

可在**隔離開發環境**重跑（需既有 PHP 測試相依套件、Playwright、Chromium；不可在正式站執行 evidence fixture）：

```sh
mkdir -p work/analyst-list-rendered
php tests/Support/render-analyst-list.php work/analyst-list-rendered
node tests/Support/analyst-list-layout-test.cjs work/analyst-list-rendered work/analyst-list-evidence
```

不改勞報簽署紀錄的資料導入或預設月份；無 migration，不碰 release.json、自動發布、.github 或 nginx。僅開 Draft PR，不合併、不部署。

最終結果：110 tests / 2968 assertions 通過；四尺寸瀏覽器驗證全部通過，儲存／取消／關閉可見、各列勞報資料切換正確，測試未發外部 LINE 請求。`git diff --check` 通過。

畫面證據：[桌機編輯](evidence/analyst-list-dialogs/edit-1440x900.png)、[1366×768](evidence/analyst-list-dialogs/edit-1366x768.png)、[1280×720](evidence/analyst-list-dialogs/edit-1280x720.png)、[手機編輯](evidence/analyst-list-dialogs/edit-420x800.png)、[列表開啟勞報資料](evidence/analyst-list-dialogs/labor-1440x900.png)、[手機勞報資料](evidence/analyst-list-dialogs/labor-420x800.png)。畫面來自隔離測試資料，不含正式私人勞報內容。
