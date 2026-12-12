# Expert 重試與合成草稿驗證

本批只修改 ExpertPublisher 的失敗重試狀態，並提供獨立的 CLI 合成草稿驗證。一般發文 payload、GPT、啟用閘門、排程時間與窗口、匯入與部署流程不變；不新增 migration，不修改任何旗標預設值。

## 已知 ID 才重試

| 情況 | 失敗後狀態 | 下一次原有排程／後台存檔入口 |
|---|---|---|
| DB 已保存 wp_expert_id，PUT／ACF 失敗或連線不明 | pending，保留同一 ID | 原閘門／排程窗口符合時，PUT 同一篇，再送 ACF，不新建 |
| 首次 POST 201 並已保存 ID，接著 ACF 失敗 | pending | 同上，只 PUT 已保存的 ID |
| 新建 POST 逾時、非201或無有效整數 ID，DB 仍無 ID | uncertain | 保留不重送，避免重複文章 |
| 舊 uncertain 但已保存 ID | 領取後 processing | 可使用同一 ID 重試 PUT |
| processing | 不變 | 不搶占其他工作；本批不新增逾時重設邏輯 |

失敗分流以 DB 已保存的 ID 為準，不靠尚未保存的 HTTP 回應變數。原有 per-game lock 與 wp_request_id 防止修改其他工作的狀態；HTTP 仍在 DB transaction 外。事件只寫 line.expert_retry_pending 或 line.expert_uncertain 固定代碼，不寫例外／HTTP 內文／帳密。持續失敗仍保持 pending，等待下一次既有入口；不在同一次請求內循環重送。

## CLI

```sh
php artisan ppb:expert-live-draft-test
php artisan ppb:expert-live-draft-test --confirm
```

- 沒帶 --confirm：dry-run，零 HTTP、零 DB；即使有帳密也不動作。
- --confirm：只使用程式內一份合成的42欄 ACF，不讀真實 game／assignment／analyst，不呼叫 GPT，不建立或更新 V2 publication 紀錄。
- 沿用設定名稱 PPB_LINE_WP_SITE、PPB_LINE_WP_USER、PPB_LINE_WP_APP_PASSWORD；不列值、不修改 .env。site 必須等於 https://csdatw.com；不跟隨重新導向。
- 這是明確 opt-in 的專用 draft 驗證，不需要開啟一般發文旗標，也不暫時修改它們。所有寫入的 status 都是 draft，沒有 publish 路徑、外部 post ID 或真實場次參數。沒有註冊排程或 HTTP 路由。

流程：

1. 隨機 ppb-v2-expert-test-UUID 作 title／slug／content 標記，POST wp/v2/expert，要求201及有效整數 ID，只發一次。
2. GET wp/v2/expert/{id}?context=edit，確認 ID、type=expert、status=draft、slug、隨機 title/content 標記，才允許後續寫入。
3. POST acf/v3/expert/{id}，body 外層為 fields。
4. GET 文章與 ACF 讀回逐欄比對。ACF 接受明確的 acf 或 fields 物件；若同時存在則必須一致。不接受缺欄或未知回應結構。空欄的空字串／false／null、整數0與false視為 ACF 等價編碼；其餘 scalar 字串比較，物件／陣列不當成正確值。
5. PUT 同一個 Expert ID 一次，更新合成標題與內容且維持 draft，再讀回驗證文章及 ACF。
6. finally 再讀文章確認仍是本次標記的 draft，DELETE wp/v2/expert/{id}?force=true，必須 deleted=true，再 GET 確認404。若測試途中失敗，只要仍可確認本次草稿所有權也會清理。

只有整個驗證及刪除確認都成功才輸出 RESULT PASS EXPERT_DRAFT_POST_ACF_PUT_DELETE 並exit0。其餘exit1；輸出只有固定階段代碼／本次 WP ID，不輸出帳密、授權標頭、HTTP 本文或例外訊息。一般賽事刪除／取消仍不刪 Expert 文章，本指令只刪它自己建立、仍有本次標記的 draft。

若建立回應不明而沒有 ID，不猜 ID、不重新 POST、不刪其他文章；需人工在 WP 草稿中核對 ppb-v2-expert-test- 前綴。若標記／狀態改變或刪除未驗證，回報候選 ID／cleanup unverified，不宣稱清理成功。既有文章與真實場次完全不作為測試目標。

## 驗證範圍

回歸使用 Http::fake、合成資料與記憶體 SQLite；涵蓋已知ID重試（含連線失敗）、新建不明不重送、原processing鎖、排程與後台入口、draft完整往返、讀回不符、陌生文章／狀態改變時拒絕寫刪、刪除失敗／非404、帳密遮蔽與零DB／零GPT／旗標不變。

本PR沒有實際對官網執行 --confirm。正式站 ACF 讀回及刪除權限是否可用，須由管理員之後手動執行此 opt-in 指令驗證；不預先宣稱官網實測 PASS。
