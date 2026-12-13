# 公開分析師輪值表對齊

第一輪基準 main 97da317；第二輪從最新 main 90ed9cf（含 #207）開獨立分支，只做 A–E 程式修正。只改 /analysts/rotation 的控制器方法、公開服務、Blade、CSS 與相關測試。舊 shift.tpl、控制器節錄、即時 HTML 僅供參考，未放進 repo。CSS 依業主要求原封不動移植。

CSS SHA-256：`cf222aff7f1b43951317dfa8c76b8cbc801fffc5fd4b7d69cb4a12d6e3d75bb1`（與 old-public-style.css 相同）。回應內原樣嵌入；不改色碼、斷點、class 或排版。

## L1–L16 對照

| 項目 | 舊來源 | 修改與測試 |
| --- | --- | --- |
| L1 match_no | shiftPublic:1003、1008–1018、1033 | 保留未 Trim 的查詢字串；PHP empty、prefix uppercase、數字 int 轉型；未知 prefix 仍是搜尋但不加條件，SQL 一律綁定。`test_t7_literal_prefix_intval_and_unknown_prefix_search_is_parameterized` |
| L2 match_date | :1004、1020–1024、1033 | 僅指定的年月日與八位格式、checkdate；無效值搜尋零筆、不重導。`test_t8_only_confirmed_calendar_formats_invalid_dates_empty_and_search_and` |
| L3 排序 | :1026–1045、1078–1117；_sortByTime:2142–2154 | 第1頁符合條件全部 ASC，不限筆數；其餘三鍵 DESC＋id 保險後切頁，再四鍵 ASC。`test_t9_t11_virtual_totals_p_intval_search_pages_and_full_tie_ordering` |
| L4 頁數 | :1050–1073 | virtualTotal 原式、ceil(total/r)，零筆 pages=0；顯示請求頁碼、頁碼窗口由既有 ThinkPageWindow 夾限。684/4、r=3、搜尋11、today25/total100、today0、p999 同上測試 |
| L5 p/r | :1000–1001、業主即時探測 | 第二輪 C/D 取代：p/r 均舊式 int 轉型、不設100萬頁或1–100筆限制；只有非第1頁且負size／負offset、非純量參數回舊404。`test_t10_invalid_p_or_r_returns_404_not_a_redirect` 與 T9 |
| L6 時區 | 舊 PHP 時區無證據 | 保留 Asia/Taipei，T4 的 UTC 轉台北與 T8 零時邊界驗證 |
| L7 座位 | :1119–1239；tpl:878–1041 | 保留 slot_no 1–5＋BONUS，沒人仍輸出；長文只有可顯示分析師姓名存在才輸出；找不到分析師仍保留一般稿內容。既有 `test_review_regular_slots_keep_positions_one_to_five_independent_of_assignment_ids_and_gaps`、T1/T3、T6 |
| L8 代班／勝負 | :1174–1182、1200–1207；tpl:880、894–899 | 先接後綴再 PHP empty；保留兩種代班字樣、label-substitute、is-win-0/1/2；只顯示不存稿。`test_t6_suffix_before_empty_placeholder_and_safe_long_link_visibility_and_escaping`、既有匯入稿勝負測試 |
| L9 時間 | tpl:787–789、831–833 | 11:15 仍顯示11點；desktop兩個空白、mobile一個；11時time-11其餘time-16。`test_t4_t10_time_chips_hide_minutes_and_empty_zero_number_is_placeholder` |
| L10 彩券編號 | tpl:790–792、835–837 | null／空白／0顯示8888，不補資料；同上資料驅動測試 |
| L11 預測條 | tpl:866–876 | 原分支、正數讓分補+；第二輪 E 取代：不在1–5且有既有 legacyPrediction 才逐字用備援，不加「推」；其餘維持原分支。`test_t5_legacy_prediction_only_without_supported_play_type_and_exact_play_branches` |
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
- favicon 是業主另案指定保留；非純量參數仍404，舊r限制與p上限已由第二輪 C/D 取代。http(s)連結限制等見Q1–Q5。

## Q1–Q5（原文／採指定預設，待業主）

Q1（已由第二輪 C/D 取代）：依本輪已查證的 r=0、負數、大小size及相應p測試處理，詳下表；第一輪的r非法全擋404不再適用。

Q2 分析文網址不是 http(s) 開頭的非空字串：舊站會當連結，V2 預設顯示「分析文網址…」（防 javascript: 連結）。預設：維持 V2 的限制。

Q3 盤口數字與 play_type 為空：V2 資料庫 play_value 是空的、部分賽事 play_type 也是空，舊站同一批有數字；需要在 CSD-36 匯入時補（SnapshotImporter.php:235、257-260 只在 V2 欄位為空且來源有值時補）。為何 V2 這批是空的：無證據。第二輪 E 僅補已確認的「無有效play_type但notes有legacy_prediction」顯示備援；有有效type時不回灌快照，也不修改任何資料。

Q4 舊站 PHP 時區：無證據。預設：台北時區。

Q5 一般座位順序：舊站依資料庫回傳順序（無 ORDER BY），V2 依 slot_no。預設：保留 V2。

## 畫面驗證

本機合成資料，外部請求全攔截。1366×900／390×844 驗證 desktop/mobile header、搜尋列／核稿／短文在手機隱藏、短文標籤、姓名字級、沒有管理操作或橫向溢出。

![桌機](screenshots/rotation-parity-desktop.png)

![手機](screenshots/rotation-parity-mobile.png)

完整測試與CI結果列於PR。不改管理端、資料、匯入、migration、設定、LINE、LIFF、WP或舊系統。


## 第二輪 A–E 驗收（rotation-fix2-spec.txt）

| 項目 | 舊證據／實作 | 自動驗收 |
|---|---|---|
| A 後綴 | CTRL:1176–1181、1202–1207／AnalystRotation::recommendation，sub非空才反覆剝尾端指定兩種後綴，再附一次；不改資料 | PublicRotationReviewFixTest 的 test_a_*：一般／BONUS／重複／空稿／無代班「新世代」原樣、data-recommend與文字一致、DB不變 |
| B 顏色 | CTRL:1136–1146、1165–1173、1191–1199、1216–1236／page的顏色用一次reverse mapping，slot及reviewer皆帶legacy config備援 | test_b_*：legacy15→native7、35→native8；三種座位及桌機／手機核稿；自有色優先、缺映射保留預設。PpbAnalyst::scheduleColors未改 |
| C 404 | CTRL:1001、1078–1117與業主GET探測；PublicAnalystController直接讀原始HTML回404 | PublicRotationHttpTest：真PHP HTTP server，不經Laravel測試client。p=0/abc/-1/空/空白與負limit皆驗479bytes及sha256；百萬與近億頁200空卡、1.5等同1 |
| D r/分頁 | CTRL:1000、1060–1064、1078–1117；r0非第一頁不加limit；連結保留raw r；r<=0分頁按已給GET結果。Think\Page constructor將分頁nowPage夾至1，因此p0／負p且r0資訊列保留原p，分頁current為1 | test_c_d_* 規格query矩陣驗status／卡片數／info／元素tag-class-text／raw r連結；r10與預設逐位元組同、r5第二頁順序正確 |
| E legacy prediction | TPL:866–876、PpbGame::legacyPrediction既有方法 | test_e_*：無type有legacy原文、5/1仍用play、無legacy維持原文案、DB不變 |

### C 修正前的真實 HTTP 重現

使用 network=none 的既有 PHP 測試容器，在127.0.0.1:3187啟動PHP內建HTTP server＋Laravel Http Kernel；每次請求只建立SQLite :memory:合成fixture，沒有檔案資料庫或正式連線。

| query | 修正前status | bytes | sha256 |
|---|---|---:|---|
| p=1 | 200 | 24182 | 9336514bbb4dfc350569e8cf2504f5e29c8124875c0de87f8d945cb4182241c9 |
| p=0 | 404 | 6586 | 9ab203220eceaba031c9aa41b4b2d9aa6709c751b43bee4c084f7b41200364cf |

本機p=0是Laravel框架404頁、無卡片，沒有重現「404狀態但本文是第1頁」。正式站為何不同尚未核對，不能據此認定是Nginx或其他部署設定。本批不動部署層。修正後明確回傳附件原檔：`rotation-old-404.html`，479 bytes，sha256 `c870990950ca5802e260be6786d1e6a148b1acdfeed4fa9bb6acce744488c0b5`；Content-Type=text/html。

### 原測試變更

原T5「完全不准legacy fallback」只在有效type時保留；原T10 r0/abc/1.5/101、負r第1頁與百萬頁一律404的斷言按新證據取代；PublicAnalystPagesTest原r0=404改200。沒有移除其他原樣式、字型、排程排序、slot_no、勝負、XSS、網址與權限回歸。共同記憶體fixture抽出RotationFixture，避免複製／重跑父類測試。

### 未執行的正式驗收與範圍

未部署，因此A「正式所有頁重複後綴=0」、B「29位實際資料顏色對帳及未映射名單」留待部署後GET驗收，沒有用合成fixture冒稱正式通過。舊系統、正式V2資料、DB權限、匯入器、migrations、release.json、config、workflow、管理端均未動。切換資料D1–D5與「無證據請勿動」清單全部排除；含games-index顏色key亦不調查或修改。
