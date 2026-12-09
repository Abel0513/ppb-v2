# PR163 發布賽事時間與原稿標題（2026-12-08）

由 Codex 撰寫。依使用者提供的12/8舊系統唯讀證據，不讀取或修改舊系統／WP／LINE。

- 發布時間順序：ppb_games.starts_at → 僅依fixture_id綁定的ppb_sport_fixtures.starts_at → recommended_at。UTC讀取、台北顯示。
- 原有starts_at空白但fixture_id有效的賽事，直接在組發布內容時使用fixture時間；不回填正式資料，不按隊名找另一場。
- fixture有完整客主隊名時，發布內容使用該綁定列的隊名；找不到或缺隊名時保留game.matchup_text。
- 原稿第一行含已確認的「運彩分析解盤》」標記時，保護該行為發布標題；GPT改寫標題會被原稿覆蓋，已校正的正文仍使用。GPT省掉標題時補回原標題，保留全部校正正文。
- 無可辨識原標題時，保留既有V2格式化／產生標題的行為。舊originalTitle/protectTitle類本體未取得，沒有猜測其他標題語法。
- 不處理本輪明確排除的「<截斷」、核對重設WP ID、戰績日期範圍、代班切換時間等問題。
- LINE／GPT／發布旗標預設值不改，migrate=false、Draft、不合併不部署。沒有migration或新增同步。

回歸：LineMatchPublicationParityTest，檢查綁定ID（同隊另場不誤用）、缺值逐層退回、台北顯示、資料不回填、Fake GPT真正改到正文但不能換原標題、無原標題維持原行為、GPT關閉／省略標題。外部HTTP僅fake，無WP或正式OpenAI呼叫。
