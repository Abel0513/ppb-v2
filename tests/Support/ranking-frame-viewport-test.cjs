// Optional real-browser layout regression. Requires Playwright and Chromium; all requests blocked.
const fs = require('fs');
const assert = require('assert');
const { chromium } = require('playwright');

(async () => {
    const view = fs.readFileSync(process.argv[2] || 'resources/views/ppb/legacy-admin/performance.blade.php', 'utf8');
    const local = view.match(/<style>([\s\S]*?)<\/style>/)[1];
    const css = fs.readFileSync('public/assets/ppb/ppb-admin-csda-source.css', 'utf8');
    const child = "<!DOCTYPE html><html><body style='margin:0'><div style='height:3000px'>Synthetic long table</div></body></html>";
    const shell = view.match(/<div class="admin-card ppb-ranking-shell">[\s\S]*?<\/div>/)[0]
        .replace(/src="\{\{[^]*?\}\}"/, `srcdoc="${child}"`);
    const browser = await chromium.launch({ executablePath: process.env.PPB_TEST_CHROMIUM || '/usr/bin/chromium', headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'] });
    try {
        for (const [width, height, collapsed] of [[1440,900,false], [1280,720,true], [900,700,false], [768,600,false], [390,540,false], [390,320,false]]) {
            const page = await browser.newPage({ viewport: { width, height } });
            await page.route('**/*', route => route.abort());
            await page.setContent(`<!DOCTYPE html><html><head><style>${css}</style><style>${local}</style></head>
                <body class="${collapsed ? 'admin-sidebar-collapsed' : ''}"><div class="admin-layout">
                <aside class="admin-sidebar">Synthetic navigation</aside><div class="admin-main">
                <header class="admin-topbar">Synthetic topbar</header><div class="admin-topbar-spacer"></div>
                <main class="admin-content"><div class="admin-content-inner">${shell}</div></main></div></div></body></html>`);
            await page.waitForFunction(() => document.querySelector('iframe').contentDocument?.scrollingElement && document.querySelector('iframe').contentDocument.body?.querySelector('div'));
            const m = await page.evaluate(() => {
                const root = document.scrollingElement;
                const bar = document.querySelector('.admin-topbar').getBoundingClientRect();
                const shell = document.querySelector('.ppb-ranking-shell');
                const rect = shell.getBoundingClientRect();
                const frame = document.querySelector('iframe');
                const inner = frame.contentDocument.scrollingElement;
                const style = getComputedStyle(shell);
                return {
                    rootH: root.scrollHeight, clientH: root.clientHeight, rootW: root.scrollWidth, clientW: root.clientWidth,
                    barBottom: bar.bottom, shellTop: rect.top, shellBottom: rect.bottom, frameH: frame.getBoundingClientRect().height,
                    innerH: inner.scrollHeight, innerClientH: inner.clientHeight,
                    bodyOverflow: getComputedStyle(document.body).overflow, shellOverflow: style.overflow,
                    background: style.backgroundColor, radius: style.borderRadius, border: style.borderTopWidth, shadow: style.boxShadow,
                };
            });
            assert(m.rootH <= m.clientH && m.rootW <= m.clientW, JSON.stringify(m));
            assert.equal(m.bodyOverflow, 'hidden');
            assert.equal(m.shellOverflow, 'hidden');
            assert.equal(m.shellTop, m.barBottom + 16);
            assert.equal(m.shellBottom, height - 16);
            assert(m.frameH > 0 && m.innerH > m.innerClientH);
            assert.equal(m.background, 'rgb(255, 255, 255)');
            assert(parseFloat(m.radius) > 0 && parseFloat(m.border) > 0 && m.shadow !== 'none');
            console.log(JSON.stringify({ width, height, collapsed, ...m }));
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
