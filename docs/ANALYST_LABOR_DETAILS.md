# 分析師編輯頁：勞報資料

入口仍為 `/admin/analysts/{analyst}/edit`，只有 `LaborAccess::allowed()`（啟用中的 owner）會看到「勞報資料」按鈕。按鈕開啟 dialog，讀取與儲存均在視窗內完成，儲存成功另開可關閉的後台風格提示 dialog，不跳頁、不使用 alert、不插入頁面成功訊息。原分析師編輯權限不變。

所有 JSON 讀寫及正／反面圖片路由都套用既有 `PpbLaborOwner`，非 owner 即使有分析師編輯權限也不能存取。回應設定 private/no-store；JSON 不回傳儲存路徑。圖片使用既有不公開的 `labor_private` disk（`storage/app/private/labor/analyst-details/{id}/`），隨機檔名、private visibility，不在 public。JPEG/PNG 每面最多 5 MiB，可只上傳一面；再次上傳只替換該面，提交成功後刪除被替換檔案，另一面保留。

## 資料與部署

新增 `2026_12_26_000036_create_ppb_analyst_labor_details.php`，每個 analyst_id 唯一、外鍵 restrict。姓名、電話、身分證、兩種地址、帳戶、支領方式共七欄以 Laravel Crypt 加密 JSON 保存於 `details_encrypted`，不增改 ppb_analysts 欄位。首次未存過時姓名讀主檔 name；已存的空白姓名維持空白。支領方式可不選，或 bank（銀行轉帳）／cash（現金）。正反面檔案路徑各一欄。

正式部署前需備份及依既有 migration gate 核准套用這個 create-only migration；本 PR 不對正式 DB 執行。release.json migrate=false 維持不變，未變更自動發布設定。請妥善保留原 APP_KEY，資料依賴該金鑰解密；備份需同時包含私人圖片與資料庫。down() 僅允許空表移除；有資料先拒絕，必須先完成授權備份與另行規劃回復，不默默刪私人資料。

儲存只接受 JSON 回應的請求，驗證失敗回 422，不閃存私人欄位到 old input。不記錄欄位、圖片、HTTP body 或金鑰。寫入以分析師主列鎖與唯一鍵確保同人一列。

這次未串接任何勞報 PDF 填寫、薪資 PDF、LINE；沒有改勞報簽署紀錄月份。測試採既有記憶體 SQLite／私人 fake disk；用「元」作測試資料庫顯示姓名，其他個資為合成資料，圖片為合成 PNG 與既有公開 banner JPEG，不是身分證實件。未讀取或修改正式個資。
