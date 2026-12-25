"""Run on real rendered Blade HTML; intercept all requests and never send LINE.
Usage: python3 tests/Support/labor-status-browser.py page.html screenshot-directory
"""
import json,mimetypes,pathlib,sys
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright
html=pathlib.Path(sys.argv[1]).read_text()
output=pathlib.Path(sys.argv[2]);output.mkdir(parents=True,exist_ok=True)
public=pathlib.Path('public').resolve()
pdf=pathlib.Path('resources/ppb/private/labor-reward-template.pdf').read_bytes()
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox','--disable-dev-shm-usage'])
    try:
        for width,height in [(1440,1000),(390,844)]:
            page=browser.new_page(viewport={'width':width,'height':height},service_workers='block')
            native=[];requests=[]
            def native_dialog(dialog):
                native.append(dialog.type);dialog.dismiss()
            page.on('dialog',native_dialog)
            def handle(route):
                assert route.request.method=='GET'
                path=urlparse(route.request.url).path;requests.append(path)
                if path=='/admin/labor-reports':return route.fulfill(status=200,content_type='text/html',body=html)
                if path.endswith('/preview'):return route.fulfill(status=200,content_type='application/pdf',body=pdf)
                asset=(public/path.lstrip('/')).resolve()
                if asset.is_relative_to(public) and asset.is_file():return route.fulfill(status=200,content_type=mimetypes.guess_type(str(asset))[0] or 'application/octet-stream',body=asset.read_bytes())
                return route.fulfill(status=204,body='')
            page.route('**/*',handle);page.goto('https://v2.csdatw.xyz/admin/labor-reports');page.evaluate('document.fonts.ready')
            dialog=page.locator('#laborStatusDialog')
            page.wait_for_function("document.getElementById('laborStatusDialog').open")
            assert page.get_by_role('dialog',name='操作提示').count()==1
            assert page.locator('#laborStatusMessage').inner_text()=='報酬單卡片已發送。'
            assert page.locator('main > div > p[role="status"]').count()==0
            box=dialog.bounding_box();assert box['x']>=0 and box['y']>=0 and box['x']+box['width']<=width
            assert dialog.evaluate('(e)=>getComputedStyle(e).borderRadius')=='12px'
            assert page.evaluate('document.activeElement.id')=='laborStatusClose'
            page.screenshot(path=str(output/f'labor-status-dialog-{width}.png'),full_page=True)
            dialog.get_by_role('button',name='關閉',exact=True).click()
            assert not dialog.evaluate('(e)=>e.open')
            dialog.evaluate('(e)=>e.showModal()');page.keyboard.press('Escape');assert not dialog.evaluate('(e)=>e.open')
            page.locator('a[data-labor-preview]').first.click();assert page.locator('#laborPdfDialog').evaluate('(e)=>e.open')
            page.locator('#laborPdfClose').click();assert not dialog.evaluate('(e)=>e.open')
            assert not native and not any('/send' in path or '/submit' in path for path in requests)
            print(json.dumps({'width':width,'result':'PASS automatic modal, unchanged message, no inline status/native alert, close/Escape, existing PDF preview, zero delivery'}))
            page.close()
    finally:browser.close()
