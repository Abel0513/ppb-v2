"""Run from repo root with python3 tests/Support/labor-menu-mobile.py (Playwright + Chromium)."""
import subprocess
from pathlib import Path
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright


def render(view):
    return subprocess.check_output(['php', '-r', r"""
        require 'vendor/autoload.php';
        $app=require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        config(['session.driver'=>'array','cache.default'=>'array']);
        app('session')->start();
        echo view('ppb.labor.'.$argv[1])->render();
    """, view])


menu, sign = render('staff-link'), render('sign')
origin = 'http://127.0.0.1:8000'
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path='/usr/bin/chromium', args=['--no-sandbox'])
    # Two synthetic pages. No private documents or real network requests.
    printer = browser.new_page()
    printer.set_content('<h1 style="break-after:page">薪資單 123</h1><h1>勞報單 456</h1>')
    pdf = printer.pdf()
    printer.close()

    def intercept(route):
        request = route.request
        path = urlparse(request.url).path
        if path == '/labor-report/staff/open':
            assert request.method == 'POST'
            assert request.headers.get('x-csrf-token')
            assert request.post_data_json in [{'token': 'synthetic'}, {'resume': 'session'}]
            return route.fulfill(json=dict(name='元', month='2026-11', resume='session',
                                           urls=dict(reward='/reward', labor='/labor', sign='/sign')))
        if path in ['/labor-report/staff', '/sign']:
            return route.fulfill(content_type='text/html', body=sign if path == '/sign' else menu)
        if path in ['/reward', '/labor']:
            return route.fulfill(content_type='application/pdf', body=pdf)
        if path == '/assets/ppb/signer-profile.css':
            return route.fulfill(path='public'+path)
        if path.startswith('/assets/pdfjs-') or path == '/Public/ui/images/LOGO3.png':
            assert request.url.startswith(origin+'/')
            return route.fulfill(path='public'+path)
        route.abort()

    for width in (390, 320, 600, 1280):
        page = browser.new_page(viewport=dict(width=width, height=844), is_mobile=width<500,
                                device_scale_factor=2, service_workers='block')
        page.set_default_timeout(6000)
        page.route('**/*', intercept)
        page.goto(origin+'/labor-report/staff#synthetic')
        page.locator('#reward').wait_for()
        assert page.locator('[role=status]').inner_text() == '元　2026-11'
        brand = page.locator('.labor-brand')
        assert brand.inner_text().splitlines() == ['中華民國運動彩券發展協會',
                                                   'CHINESE SPORTS LOTTERY DEVELOPMENT ASSOCIATION']
        dimensions = """e=>[e.querySelector('img').width, e.querySelector('div').offsetHeight,
                             e.querySelector('small').offsetHeight,getComputedStyle(e).fontSize]"""
        size = brand.evaluate(dimensions)
        assert brand.evaluate('e=>e.scrollWidth<=e.clientWidth')
        white = 'rgb(255, 255, 255)'
        background = 'e=>getComputedStyle(e).backgroundColor'
        assert page.locator('body').evaluate(background) == white
        card = page.locator('main')
        if width <= 600:
            assert card.bounding_box()['y'] == 0
        height = page.locator('#reward').bounding_box()['height']
        for kind in ('reward', 'labor', 'sign'):
            page.click('#'+kind)
            assert card.bounding_box()['y'] == 0
            back = page.locator('#back')
            button = back.bounding_box()
            title = page.locator('h1').bounding_box()
            row = page.locator('.document-title').bounding_box()
            assert button['height'] < min(48, height)
            assert title['x'] + title['width'] < button['x']
            assert abs(button['x'] + button['width'] - row['x'] - row['width']) < 1
            assert abs(title['y'] + title['height']/2 - button['y'] - button['height']/2) < 1
            assert button['x'] + button['width'] <= width
            assert back.bounding_box()['y'] >= brand.bounding_box()['y'] + brand.bounding_box()['height']
            assert brand.evaluate(dimensions) == size
            assert page.locator('body').evaluate(background) == white
            if kind == 'sign':
                assert page.locator('#download').is_hidden()
                page.frame_locator('iframe').locator('h1').wait_for()
                assert page.frame_locator('iframe').locator('.labor-brand').is_hidden()
                frame = page.frame_locator('iframe')
                frame.locator('#profileDialog').evaluate('e=>e.showModal()')
                assert frame.locator('body').evaluate(background) == white
                assert frame.locator('section').evaluate('e=>getComputedStyle(e).boxShadow') == 'none'
                assert frame.locator('#profileDialog').evaluate('e=>getComputedStyle(e,"::backdrop").backgroundColor') == white
                signature = frame.locator('#laborCanvas')
                assert signature.evaluate(background) == white
                assert signature.evaluate('e=>getComputedStyle(e).borderTopWidth') == '2px'
                frame.locator('#profileDialog').evaluate('e=>e.close()')
            else:
                page.locator('#pages canvas').nth(1).wait_for()
                assert page.locator('iframe').is_hidden()
                assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
                for canvas in page.locator('#pages canvas').all():
                    canvas.scroll_into_view_if_needed()
                    assert canvas.evaluate("""e=>e.getContext('2d').getImageData(0,0,e.width,e.height)
                        .data.some((v,i)=>i%4===0 && v<100)""")
                    assert canvas.evaluate(background) == white
                    assert canvas.evaluate('e=>getComputedStyle(e).boxShadow') == 'none'
                last = page.locator('#pages canvas').last.bounding_box()
                assert page.locator('#download').bounding_box()['y'] >= last['y'] + last['height']
                with page.expect_download() as download:
                    page.click('#download')
                assert download.value.path().read_bytes() == pdf
            back.click()
            page.locator('#reward').wait_for()
            assert page.locator('#pages canvas').count() == 0
            assert not page.locator('#download').get_attribute('href')
        page.goto(origin+'/sign')
        assert brand.is_visible() and brand.evaluate(dimensions) == size
        assert brand.evaluate('e=>e.scrollWidth<=e.clientWidth')
        page.close()
        print('PASS', width, 'px menu, both multi-page PDFs, downloads and signature headers')
    browser.close()
