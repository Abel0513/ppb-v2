"""Chromium check of rendered admin/sign Blade pages. Every request is intercepted.
Usage: python3 tests/Support/labor-preview-browser.py admin.html sign.html
Uses existing Playwright/Chromium; no real server, LINE delivery or business writes.
"""
import json, mimetypes, pathlib, sys
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright

admin, sign = [pathlib.Path(p).read_text() for p in sys.argv[1:3]]
salary_admin, salary_link = [pathlib.Path(p).read_text() for p in sys.argv[3:5]] if len(sys.argv)>4 else (None,None)
public = pathlib.Path('public').resolve()
pdf = pathlib.Path('resources/ppb/private/labor-reward-template.pdf').read_bytes()
def assert_labor_actions(page):
    select=page.locator('.labor-create-row select')
    assert select.bounding_box()['height']==34
    assert select.evaluate('(e)=>getComputedStyle(e).fontSize')=='12px'
    assert select.evaluate('(e)=>getComputedStyle(e).paddingLeft')=='13px'
    assert select.evaluate('(e)=>getComputedStyle(e).backgroundColor')=='rgb(255, 255, 255)'
    for button in page.locator('.labor-create-row .action, .labor-batch-actions .action').all():
        assert button.bounding_box()['height']==38
        assert button.evaluate('(e)=>getComputedStyle(e).fontSize')=='13px'
        assert button.evaluate('(e)=>getComputedStyle(e).borderRadius')=='10px'
        if 'labor-secondary' in button.get_attribute('class'):
            assert button.evaluate('(e)=>getComputedStyle(e).color')=='rgb(47, 67, 145)'
            assert button.evaluate('(e)=>getComputedStyle(e).backgroundColor')=='rgb(237, 240, 251)'
        else:
            assert button.evaluate('(e)=>getComputedStyle(e).color')=='rgb(255, 255, 255)'
            assert button.evaluate('(e)=>getComputedStyle(e).backgroundImage')=='linear-gradient(135deg, rgb(56, 82, 170), rgb(47, 67, 145))'
    for row in page.locator('.labor-section tbody tr').all():
        for control in row.locator('a, button').all():
            assert control.get_attribute('class')=='link'
            assert control.evaluate('(e)=>getComputedStyle(e).color')=='rgb(47, 67, 145)'
        for button in row.locator('button').all():
            assert button.evaluate('(e)=>getComputedStyle(e).backgroundColor')=='rgba(0, 0, 0, 0)'
            assert button.evaluate('(e)=>getComputedStyle(e).borderWidth')=='0px'
            assert button.evaluate('(e)=>getComputedStyle(e).padding')=='0px'

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path='/usr/bin/chromium', headless=True,
                                args=['--no-sandbox', '--disable-dev-shm-usage'])
    try:
        for width in [390, 1280]:
            context = browser.new_context(viewport={'width': width, 'height': 900}, service_workers='block')
            page = context.new_page()
            requests = []
            salary_error = False
            def handle(route):
                req = route.request
                path = urlparse(req.url).path
                if req.method != 'GET':
                    assert path == '/labor-salary/open'
                requests.append(path)
                if path == '/labor-salary/open':
                    assert req.post_data_json['document_token']=='a'*64
                    return route.fulfill(status=410 if salary_error else 200,content_type='application/json',body='{"ok":false}' if salary_error else '{"ok":true}')
                if path == '/admin/labor-reports/salary-page':
                    return route.fulfill(status=200,content_type='text/html',body=salary_admin)
                if path == '/labor-salary':
                    return route.fulfill(status=200,content_type='text/html',body=salary_link)
                if path == '/admin/labor-reports':
                    return route.fulfill(status=200, content_type='text/html', body=admin)
                if path == '/labor-sign':
                    return route.fulfill(status=200, content_type='text/html', body=sign)
                if path.endswith('/preview') or path in ['/labor-sign/document','/labor-salary/document']:
                    return route.fulfill(status=200, content_type='application/pdf', body=pdf,
                                         headers={'Content-Disposition': 'inline', 'X-Frame-Options': 'SAMEORIGIN'})
                # Avoid the signature-page POST/open flow: this test only exercises PDF preview.
                if path == '/assets/ppb/labor-sign.js':
                    return route.fulfill(status=200, content_type='application/javascript', body='')
                asset = (public / path.lstrip('/')).resolve()
                if asset.is_relative_to(public) and asset.is_file():
                    return route.fulfill(status=200, content_type=mimetypes.guess_type(str(asset))[0] or 'application/octet-stream', body=asset.read_bytes())
                return route.fulfill(status=204, body='')
            page.route('**/*', handle)
            page.goto('https://v2.csdatw.xyz/admin/labor-reports')
            assert page.locator('main h1').inner_text() == '勞報管理'
            assert page.title().startswith('勞報管理')
            assert page.locator('.labor-create-row label').inner_text() == '分析師'
            assert_labor_actions(page)
            assert page.locator('.labor-create-row select').bounding_box()['width']<320
            assert page.locator('.labor-create-row select').input_value() == ''
            assert page.locator('.labor-create-row button').nth(0).inner_text() == '產生上月勞務報酬單'
            assert page.locator('.labor-create-row button').nth(1).inner_text() == '產生簽名用空白勞報'
            gap = page.locator('.labor-create-row').evaluate('(e)=>getComputedStyle(e).gap')
            assert gap == '15px'
            boxes = [page.locator('.labor-create-row ' + selector).first.bounding_box() for selector in ['label', 'select', 'button']]
            for a, b in zip(boxes, boxes[1:]):
                assert b['x'] >= a['x']+a['width']+14 or b['y'] >= a['y']+a['height']+14
            assert page.locator('.labor-actions').evaluate('(e)=>getComputedStyle(e).gap') == '12px'
            links = page.locator('.labor-actions a')
            assert links.count() == 4
            assert page.locator('.labor-actions form').count() == 1
            for i in range(4):
                a = links.nth(i).bounding_box()
                for j in range(i+1, 4):
                    b = links.nth(j).bounding_box()
                    assert a['x']+a['width'] <= b['x'] or b['x']+b['width'] <= a['x'] or a['y']+a['height'] <= b['y'] or b['y']+b['height'] <= a['y']
            for index in [0, 1]:
                page.locator('a[data-labor-preview]').nth(index).click()
                assert page.locator('dialog').evaluate('(e)=>e.open')
                box = page.locator('dialog').bounding_box()
                assert box['width'] <= width and box['height'] <= 900
                assert page.locator('iframe').get_attribute('src').startswith('https://v2.csdatw.xyz/admin/labor-reports/1/preview')
                page.locator('#laborPdfClose').click()
                assert not page.locator('dialog').evaluate('(e)=>e.open')
                page.wait_for_function("!document.getElementById('laborPdfFrame').hasAttribute('src')")
            assert page.url == 'https://v2.csdatw.xyz/admin/labor-reports'
            page.goto('https://v2.csdatw.xyz/labor-sign')
            page.locator('#laborForm').evaluate('(e)=>e.hidden=false')
            page.locator('a[data-labor-preview]').click()
            assert page.locator('dialog').evaluate('(e)=>e.open')
            assert page.locator('iframe').get_attribute('src').endswith('/labor-sign/document')
            page.keyboard.press('Escape')
            assert not page.locator('dialog').evaluate('(e)=>e.open')
            page.wait_for_function("!document.getElementById('laborPdfFrame').hasAttribute('src')")
            if salary_admin:
                page.goto('https://v2.csdatw.xyz/admin/labor-reports/salary-page')
                assert_labor_actions(page)
                page.get_by_role('link',name='預覽',exact=True).click()
                assert page.locator('dialog').evaluate('(e)=>e.open')
                assert '/salary/1/preview' in page.locator('iframe').get_attribute('src')
                page.locator('#laborPdfClose').click()
                page.wait_for_function("!document.getElementById('laborPdfFrame').hasAttribute('src')")
                page.goto('https://v2.csdatw.xyz/labor-salary#'+'a'*64)
                page.wait_for_url('**/labor-salary/document')
                assert page.evaluate('location.hash')==''
                assert '/labor-salary/document' in requests
                assert requests.count('/labor-salary/open')==1
                salary_error = True
                page.goto('https://v2.csdatw.xyz/labor-salary#'+'a'*64)
                page.locator('#salaryLinkError').wait_for(state='visible')
                assert '已過期' in page.locator('#salaryLinkMessage').inner_text()
                assert page.url.endswith('/labor-salary')
                assert page.get_by_text('正在確認文件連結…').count()==0
                page.goto('https://v2.csdatw.xyz/labor-salary#invalid')
                page.locator('#salaryLinkError').wait_for(state='visible')
                assert '無效' in page.locator('#salaryLinkMessage').inner_text()
            assert not any('/send' in path or '/submit' in path for path in requests)
            print(json.dumps({'width': width, 'result': 'PASS management title, 38px primary/secondary controls, unchanged 34px select, unified inline links, spacing, short links, admin/signature dialog previews, direct salary PDF navigation without confirmation UI, visible invalid/expired errors, no delivery'}, ensure_ascii=False))
            context.close()
    finally:
        browser.close()
