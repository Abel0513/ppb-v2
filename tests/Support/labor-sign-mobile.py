"""Real Chromium UI check against rendered Blade HTML; intercept EVERY request, no live LINE/backend traffic.
Run: python3 tests/Support/labor-sign-mobile.py /path/to/rendered-sign.html [screenshot-directory]
Requires an existing Playwright + Chromium installation. Backend/PDF behavior is separately tested in PHPUnit.
"""
import json, pathlib, sys
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright

html=pathlib.Path(sys.argv[1]).read_text()
js=pathlib.Path('public/assets/ppb/labor-sign.js').read_text()
output=pathlib.Path(sys.argv[2]) if len(sys.argv)>2 else None
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox','--disable-dev-shm-usage'])
    try:
        for width,height in [(390,844),(1280,900)]:
            context=browser.new_context(viewport={'width':width,'height':height},is_mobile=width<500,has_touch=True,service_workers='block')
            page=context.new_page(); sent=[]
            def handle(route):
                req=route.request; path=urlparse(req.url).path
                assert 'a'*64 not in req.url
                if path=='/labor-sign' and req.method=='GET':return route.fulfill(status=200,content_type='text/html',body=html)
                if path=='/assets/ppb/labor-sign.js':return route.fulfill(status=200,content_type='application/javascript',body=js)
                if path=='/labor-sign/open':
                    assert req.post_data_json['sign_token']=='a'*64
                    assert req.headers.get('x-csrf-token')
                    return route.fulfill(status=200,content_type='application/json',body='{"ok":true}')
                if path=='/labor-sign/submit':
                    sent.append(req.post_data_json)
                    return route.fulfill(status=200,content_type='application/json',body=json.dumps({'ok':True,'message':'簽名已完成，謝謝。'},ensure_ascii=False))
                return route.fulfill(status=204,body='')
            page.route('**/*',handle)
            page.goto('https://v2.csdatw.xyz/labor-sign#'+'a'*64)
            page.locator('#laborForm').wait_for(state='visible')
            assert page.evaluate('location.hash')==''
            assert page.evaluate('document.documentElement.scrollWidth')<=width
            page.on('dialog',lambda d:d.accept())
            page.locator('#laborSubmit').click();assert not sent
            box=page.locator('#laborCanvas').bounding_box();assert box['width']<=width
            cdp=context.new_cdp_session(page)
            def draw():
                for index,(x,y) in enumerate([(0.08,0.6),(0.25,0.2),(0.4,0.8),(0.7,0.3),(0.9,0.6)]):
                    cdp.send('Input.dispatchTouchEvent',{'type':'touchStart' if index==0 else 'touchMove','touchPoints':[{'x':box['x']+x*box['width'],'y':box['y']+y*box['height'],'id':0,'force':1}]})
                cdp.send('Input.dispatchTouchEvent',{'type':'touchEnd','touchPoints':[]})
            ink="Array.from(document.querySelector('canvas').getContext('2d').getImageData(0,0,900,300).data).some((v,i)=>i%4===3&&v>0)"
            draw();assert page.evaluate(ink)
            page.locator('#laborClear').click();assert not page.evaluate(ink)
            page.locator('#laborSubmit').click();assert not sent
            draw()
            if output:page.screenshot(path=str(output/f'labor-sign-{width}.png'),full_page=True)
            page.locator('#laborSubmit').click();page.get_by_text('簽名已完成，謝謝。',exact=True).wait_for()
            assert len(sent)==1 and len(sent[0]['strokes'][0])>=2
            assert page.locator('#laborForm').is_hidden()
            context.close()
        print('PASS real Chromium: 390px touch + 1280px, no overflow, draw/clear/empty rejection/submit, fragment removed; all network intercepted')
    finally:browser.close()
