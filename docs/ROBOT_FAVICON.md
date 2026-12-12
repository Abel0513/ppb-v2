# 機器人 favicon

業主 2026-12-12 指定既有 `public/assets/ppb/robot.webp`（242×282 透明底），只做保留比例、置中縮放與編碼，不重繪、不加字、不改來源檔。此批與戰績排行榜分開，不對舊站登入、寫入或取用未驗證的後台圖示。

產物：favicon.ico（16／32／48 三個 **PNG** frame）、favicon-16x16.png、favicon-32x32.png、apple-touch-icon.png（180 白底）及 icon-192.png。共用 `ppb.partials.favicon` 用 `asset()` 加 `v=20261212-robot`，列 ICO sizes=any、兩個 PNG 及 Apple icon；所有含 head 的 11 個 Blade 引入。沒有新增 route、manifest、config 或 favicon 設計。

可重建：`python3 scripts/assets/build-robot-favicon.py`（需 ImageMagick 7 的 magick）。脚本僅從本地 robot.webp 重採樣，在暫存目錄放48 frame後直接包成ICO；不需網路或憑證。更新圖檔時同步改 partial 版本。

RobotFaviconTest 檢查 head 清單／partial 與版本網址、PNG magic／尺寸、ICO header／目錄／16-32-48 PNG內容及真實 public-root 靜態 GET /favicon.ico 200、非空、內容一致。另以 ImageMagick 檢查 Apple 四角白色；不把原來0位元組ICO或測試替代圖當成完成。測試 HTTP 只連本機隔離伺服器。

排行榜原始 CSS／HTML／JS 缺失不在本 PR 猜測重建。舊站後台登入後有無 favicon 未驗證，本批不據此推論。
