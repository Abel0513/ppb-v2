# 後台側欄對齊（sidebar-spec.txt）

只修改側欄導覽；保留頁面內容、topbar、路由、資料來源、權限與現有收合功能。

| 項目 | 舊碼依據 | V2 對應 |
| --- | --- | --- |
| 首頁 | AdminScheduleController::shift :18 起；:343 指派 isAdmin=true。AdminController :21 的 publicPages 包含 shiftPublic、不包含 shift | authenticated /admin/games → GameController::index → ppb.games-index；不是唯讀或公開總覽 |
| 分析師輪值表 | AdminScheduleController::shiftPublic :999–1247，isAdmin=false，沿用 AdminSchedule:shift 模板 | routes/web.php /analysts/rotation → PublicAnalystController::rotation → PublicPages/AnalystRotation（既有 shiftPublic 對齊實作） |
| 公開排班總覽的區別 | scheduleOverview 是另一個舊 action | routes/ppb_admin.php 的 /schedule-overview 已明註對應舊 scheduleOverview，因此不作為首頁或輪值表 |
| 分析師工作台 | sidebar-workbench-fix.txt 修正 | 與 /help 第七顆共用 LinePolicy::liffId(analyst)，空字串隱藏；新分頁、noopener noreferrer；不新增設定或調整 LINE 設定 |

舊碼行號引用先前提供的唯讀來源（AdminScheduleController、AdminController 及批次 3b 原碼附件），不將舊碼副本存入 repo。

## 導覽與權限

- schedules.view：首頁；排班管理（賽事排班總覽、分析文排班總覽、影音排班、出缺勤紀錄表、分析師列表、戰績排行榜）；分析師頁面（分析師輪值表、戰績排行榜）；分析師工作台。
- evaluations.view：薪資評級（薪資/評級異動、分析師薪資、分析師評級異動）。
- active owner：最底部系統設定（帳號管理、角色與權限）。單有管理權限不能取代 owner 身分。
- 移除側欄的唯讀賽事、CSDA 用戶項目，但不刪路由或頁面。
- 兩個戰績排行榜入口都指向 /admin/performance，兩者同步標示目前所在。iframe 的 /page 路由、分析師管理子頁也保留父選單標示。
- 原有收合鍵 operations/rating/system 保留；舊 reports 組改為 analyst-pages。

## 驗證

SidebarNavigationTest 鎖定精確順序、15 個目的連結、唯一新分頁連結、權限矩陣及 18 種目前頁面標示。LegacyAdminUiTest 保留被移除入口的頁面／權限驗證，僅移除不存在側欄項目的 active 斷言。

截圖以本機實際 Blade、CSS、JS 與機器人圖片產生，使用合成 owner 身分，未連正式站或資料庫：

![側欄](screenshots/sidebar-navigation.png)

Chromium 驗證 15 個導覽連結及群組收合操作。完整回歸與 CI 結果列於 PR。
