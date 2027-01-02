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
            page=context.new_page(); sent=[]; uploaded=set()
            def handle(route):
                req=route.request; path=urlparse(req.url).path
                assert 'a'*64 not in req.url
                if path=='/labor-sign' and req.method=='GET':return route.fulfill(status=200,content_type='text/html',body=html)
                if path=='/assets/ppb/labor-sign.js':return route.fulfill(status=200,content_type='application/javascript',body=js)
                if path in ['/assets/ppb/signer-profile.js','/assets/ppb/signer-profile.css']:
                    return route.fulfill(path='public'+path)
                if path=='/profile':
                    if req.method=='GET':
                        return route.fulfill(json={'details':{'name':'林安'},'images':[],'revision':'a'*64})
                    return route.fulfill(json={'missing':['身分證圖片正面','身分證圖片反面'] if len(uploaded)<2 else []})
                if path in ['/profile/front','/profile/back']:
                    if req.method=='POST':
                        uploaded.add(path)
                        return route.fulfill(json={})
                    return route.fulfill(content_type='image/svg+xml',body='<svg xmlns="http://www.w3.org/2000/svg" width="200" height="120"/>')
                if path=='/labor-sign/open':
                    assert req.post_data_json['sign_token']=='a'*64
                    assert req.headers.get('x-csrf-token')
                    return route.fulfill(status=200,content_type='application/json',body='{"ok":true,"profile":"/profile"}')
                if path=='/labor-sign/submit':
                    sent.append(req.post_data_json)
                    return route.fulfill(status=200,content_type='application/json',body=json.dumps({'ok':True,'message':'簽名已完成，謝謝。'},ensure_ascii=False))
                return route.fulfill(status=204,body='')
            page.route('**/*',handle)
            page.goto('https://v2.csdatw.xyz/labor-sign#'+'a'*64)
            page.locator('#laborForm').wait_for(state='visible')
            assert page.evaluate('location.hash')==''
            assert page.evaluate('document.documentElement.scrollWidth')<=width
            page.get_by_text('資料尚未完整').wait_for()
            assert page.locator('#laborSubmit').is_disabled()
            page.locator('#profileOpen').click()
            page.locator('#profileDialog[open]').wait_for()
            assert page.input_value('[name=name]')=='林安'
            page.select_option('[name=payment_method]','bank')
            assert page.locator('[name=account]').is_visible()
            if width == 390:
                page.evaluate('''() => {
                    const form = document.querySelector('#profileEdit');
                    form.scrollTop = (form.scrollHeight - form.clientHeight) / 2;
                }''')
                account = page.locator('label:has(input[name=account])').bounding_box()
                footer = page.locator('#profileEdit footer').bounding_box()
                assert 0 < account['y'] < account['y'] + account['height'] < min(height, footer['y'])
                fields = page.locator('.profileFields').bounding_box()
                assert footer['y'] >= fields['y'] + fields['height'] - 1
                assert footer['y'] > height
                if output: page.screenshot(path=str(output/'labor-account-390.png'))
            page.select_option('[name=payment_method]','cash')
            assert page.locator('[name=account]').is_hidden()
            for side in ['front','back']:
                page.locator(f'[data-side={side}] input').last.set_input_files({'name':'synthetic.png','mimeType':'image/png','buffer':b'demo'})
                page.locator(f'[data-side={side}] img').wait_for(state='visible')
            page.locator('#profileEdit button[type=submit]').click()
            page.get_by_text('勞報資料已完善').wait_for()
            assert page.locator('#profileOpen').is_enabled()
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
