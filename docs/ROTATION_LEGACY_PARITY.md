# 公開分析師輪值表對齊

基準 main 97da317；只改 /analysts/rotation 的控制器方法、公開服務、Blade、CSS 與相關測試。舊 shift.tpl、控制器節錄、即時 HTML 僅供參考，未放進 repo。CSS 依業主要求原封不動移植。

CSS SHA-256：`cf222aff7f1b43951317dfa8c76b8cbc801fffc5fd4b7d69cb4a12d6e3d75bb1`（與 old-public-style.css 相同）。回應內原樣嵌入；不改色碼、斷點、class 或排版。

## L1–L16 對照

| 項目 | 舊來源 | 修改與測試 |
| --- | --- | --- |
| L1 match_no | shiftPublic:1003、1008–1018、1033 | 保留未 Trim 的查詢字串；PHP empty、prefix uppercase、數字 int 轉型；未知 prefix 仍是搜尋但不加條件，SQL 一律綁定。`test_t7_literal_prefix_intval_and_unknown_prefix_search_is_parameterized` |
| L2 match_date | :1004、1020–1024、1033 | 僅指定的年月日與八位格式、checkdate；無效值搜尋零筆、不重導。`test_t8_only_confirmed_calendar_formats_invalid_dates_empty_and_search_and` |
| L3 排序 | :1026–1045、1078–1117；_sortByTime:2142–2154 | 第1頁符合條件全部 ASC，不限筆數；其餘三鍵 DESC＋id 保險後切頁，再四鍵 ASC。`test_t9_t11_virtual_totals_p_intval_search_pages_and_full_tie_ordering` |
| L4 頁數 | :1050–1073 | virtualTotal 原式、ceil(total/r)，零筆 pages=0；顯示請求頁碼、頁碼窗口由既有 ThinkPageWindow 夾限。684/4、r=3、搜尋11、today25/total100、today0、p999 同上測試 |
| L5 p/r | :1000–1001、業主即時探測 | p=intval、低於1或高於1000000回404；r保留1–100整數防護改404；陣列型參數拒絕404。`test_t10_invalid_p_or_r_returns_404_not_a_redirect` 與 T9 |
| L6 時區 | 舊 PHP 時區無證據 | 保留 Asia/Taipei，T4 的 UTC 轉台北與 T8 零時邊界驗證 |
| L7 座位 | :1119–1239；tpl:878–1041 | 保留 slot_no 1–5＋BONUS，沒人仍輸出；長文只有可顯示分析師姓名存在才輸出；找不到分析師仍保留一般稿內容。既有 `test_review_regular_slots_keep_positions_one_to_five_independent_of_assignment_ids_and_gaps`、T1/T3、T6 |
| L8 代班／勝負 | :1174–1182、1200–1207；tpl:880、894–899 | 先接後綴再 PHP empty；保留兩種代班字樣、label-substitute、is-win-0/1/2；只顯示不存稿。`test_t6_suffix_before_empty_placeholder_and_safe_long_link_visibility_and_escaping`、既有匯入稿勝負測試 |
| L9 時間 | tpl:787–789、831–833 | 11:15 仍顯示11點；desktop兩個空白、mobile一個；11時time-11其餘time-16。`test_t4_t10_time_chips_hide_minutes_and_empty_zero_number_is_placeholder` |
| L10 彩券編號 | tpl:790–792、835–837 | null／空白／0顯示8888，不補資料；同上資料驅動測試 |
| L11 預測條 | tpl:866–876 | 原分支、正數讓分補+；未知type標籤空，不用 legacyPrediction fallback。`test_t5_no_prediction_fallback_and_exact_play_branches` |
| L12 核稿 | :1128–1130、1228–1236；tpl:799–804、856–863 | 桌機／手機各一份原style標記；mobile-reviewer依原CSS隱藏，scheduleColors與預設色保留。T6＋Chromium |
| L13 長文列 | tpl:1022–1041 | 原巢狀與class；保留 http(s)、noopener noreferrer；其他值顯示分析文網址…。T1/T3、T6 |
| L14 空狀態 | tpl:768 | 不新增空狀態；只有搜尋及頁碼列。T8、T9 |
| L15 搜尋表單 | tpl:745–765 | 原標記；hidden p=1、無action/r、不保留搜尋值，手機原CSS隱藏。`test_t1_t2_t3_t13_source_css_exact_hash_markup_labels_and_unretained_search_form` |
| L16 分頁 | tpl:1046–1054；:1066–1073 | 原pagination-bar/info/wrap與內層div、first/prev/num/next/end/current、段落間空白；V2查詢URL與窗口不改。T9與既有兩個pagination測試；末頁文字矛盾見下方 |

CSS／標記 T1–T3 一併鎖定沒有 Blade 指令外露、h1/main、aria-label、管理操作／modal／私有 pick id；head 及 HTML 結構按舊，favicon 保留。僅移植 tpl:1141–1166 的 adjustOverflowFontSize，Node 測試 6/7 字、640px、DOMContentLoaded/load/resize；管理 JS 不移植。

## 證據矛盾與保留差異

- L16：附即時 HTML 第1頁 end 文字是 `»`，規格舉第7頁為 `69`；既有 Page 原碼 lastSuffix=true 會每頁用總頁數，不符合第1頁。已詢問業主確切規則；目前保留原 V2 的 `»`，不猜何時切換數字。窗口／class／頁數已對齊，此文字尚待確認。
- T8 的「2026-12-3 → 同一天」和 L2 指定的日曆解析不符；依 L2 明確格式解析為12月3日，與12月13日分開測試，不偷偷改成13日。
- 舊內容是否HTML跳脫、PHP預設時區、同時間資料庫回傳座位順序皆無證據：維持 V2 跳脫、Asia/Taipei、slot_no；display_name ?: name 與驗證過的 scheduleColors 也保留。
- favicon 是業主另案指定保留；p上限與純量型參數檢查屬防護。無效r回404、http(s)連結限制等見Q1–Q5。

## Q1–Q5（原文／採指定預設，待業主）

Q1 r 參數：舊站完全不擋（r=0/負數照常 200，只是分頁只剩「1」），V2 預設擋成 404（UI 沒有 r 入口）。預設：擋。

Q2 分析文網址不是 http(s) 開頭的非空字串：舊站會當連結，V2 預設顯示「分析文網址…」（防 javascript: 連結）。預設：維持 V2 的限制。

Q3 盤口數字與 play_type 為空：V2 資料庫 play_value 是空的、部分賽事 play_type 也是空，舊站同一批有數字；需要在 CSD-36 匯入時補（SnapshotImporter.php:235、257-260 只在 V2 欄位為空且來源有值時補）。為何 V2 這批是空的：無證據。預設：畫面照舊規則，不加 fallback。

Q4 舊站 PHP 時區：無證據。預設：台北時區。

Q5 一般座位順序：舊站依資料庫回傳順序（無 ORDER BY），V2 依 slot_no。預設：保留 V2。

## 畫面驗證

本機合成資料，外部請求全攔截。1366×900／390×844 驗證 desktop/mobile header、搜尋列／核稿／短文在手機隱藏、短文標籤、姓名字級、沒有管理操作或橫向溢出。

![桌機](screenshots/rotation-parity-desktop.png)

![手機](screenshots/rotation-parity-mobile.png)

完整測試與CI結果列於PR。不改管理端、資料、匯入、migration、設定、LINE、LIFF、WP或舊系統。
