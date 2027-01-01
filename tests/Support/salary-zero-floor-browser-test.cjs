// HTML from SalaryOtherFeesTest::test_signed_base_reaches_salary_html_and_progressive_summary_before_flooring
const fs = require('node:fs');
const assert = require('node:assert/strict');
const {chromium} = require('playwright');

(async () => {
    const browser = await chromium.launch({executablePath:process.env.PPB_TEST_CHROMIUM || '/usr/bin/chromium', args:['--no-sandbox']});
    try {
        for (const month of ['2026-11', '2026-12']) {
            for (const reload of [false, true]) {
                const page = await browser.newPage();
                let html = fs.readFileSync(process.argv[2] + '/salary-' + month + '.html', 'utf8');
                if (reload) html = html.replace(/data-initial="([^"]+)"/, (_, encoded) => {
                    const row = JSON.parse(encoded.replace(/&quot;/g, '"').replace(/&amp;/g, '&'));
                    Object.assign(row, {_loading:true, _reload:true, signed_base:null, total_salary:null});
                    return 'data-initial="' + JSON.stringify(row).replace(/"/g, '&quot;') + '"';
                });
                await page.route('**/*', route => {
                    const path = new URL(route.request().url()).pathname;
                    if (path === '/salary') return route.fulfill({contentType:'text/html', body:html});
                    if (path.includes('/summary/')) return route.fulfill({json:{cells:{
                        short:0, long:0, video:0, late:-100, absent:-300, signed_base:-400, total:month === '2026-11' ? -400 : 0
                    }}});
                    return route.abort();
                });
                await page.goto('https://v2.csdatw.xyz/salary');
                await page.waitForFunction(() => document.querySelector('#tableBody tr').payState === 'ready');
                const amounts = () => page.locator('#tableBody tr td:last-child, tfoot tr td:last-child')
                    .evaluateAll(cells => cells.map(cell => Number(cell.textContent)));
                const otherRow = month === '2026-11' ? -400 : 0;
                for (const fee of [null, 0, 300, 500, 0]) {
                    if (fee !== null) await page.evaluate(total => window.dispatchEvent(
                        new CustomEvent('ppb-salary-other-updated', {detail:{key:'legacy:4', total}})
                    ), fee);
                    const raw = -400 + (fee ?? 300);
                    const first = month === '2026-11' ? raw : Math.max(0, raw);
                    assert.deepEqual(await amounts(), [first, otherRow, first + otherRow]);
                }
                await page.close();
                console.log('PASS', month, reload ? 'summary reload' : 'initial HTML');
            }
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
