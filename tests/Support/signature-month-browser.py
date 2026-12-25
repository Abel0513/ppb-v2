"""Offline checks of controller-rendered signature month pages. All requests intercepted.
Usage: python3 tests/Support/signature-month-browser.py december.html november.html screenshot-directory
"""
import json,mimetypes,pathlib,sys
from urllib.parse import urlparse,parse_qs
from playwright.sync_api import sync_playwright
pages={month:pathlib.Path(path).read_text() for month,path in zip(['2026-12','2026-11'],sys.argv[1:3])}
assert all('Synthetic' not in html and '測試' not in html for html in pages.values())
public=pathlib.Path('public').resolve();output=pathlib.Path(sys.argv[3]);output.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox','--disable-dev-shm-usage'])
    try:
        for width in [1440,390]:
            page=browser.new_page(viewport={'width':width,'height':1000},service_workers='block');requests=[]
            def handle(route):
                assert route.request.method=='GET'
                url=urlparse(route.request.url);requests.append(url.path)
                if url.path=='/admin/labor-reports':
                    month=parse_qs(url.query).get('signature_month',['2026-12'])[0]
                    return route.fulfill(status=200,content_type='text/html',body=pages[month])
                asset=(public/url.path.lstrip('/')).resolve()
                if asset.is_relative_to(public) and asset.is_file():return route.fulfill(status=200,content_type=mimetypes.guess_type(str(asset))[0] or 'application/octet-stream',body=asset.read_bytes())
                return route.fulfill(status=204,body='')
            page.route('**/*',handle);page.goto('https://v2.csdatw.xyz/admin/labor-reports');page.evaluate('document.fonts.ready')
            signatures=page.locator('section[aria-labelledby="laborSignatureTitle"]');salary=page.locator('section[aria-labelledby="laborSalaryTitle"]')
            assert page.locator('#signatureMonth').input_value()=='2026-12';assert page.locator('#salaryMonth').input_value()=='2026-11'
            assert signatures.locator('tbody tr').count()==2
            assert sorted(signatures.locator('tbody tr td:first-child').all_inner_texts())==sorted(['元','子乃花'])
            assert all(text.startswith('2026-12') for text in signatures.locator('tbody tr td:nth-child(2)').all_inner_texts())
            assert signatures.locator('tbody').inner_text().count('已簽名')==1
            assert signatures.get_by_role('link',name='預覽簽名',exact=True).count()==1
            salary_before=salary.locator('tbody').inner_text()
            assert salary.locator('tbody tr td:nth-child(2)').all_inner_texts()==['2026-11','2026-11']
            signatures.get_by_role('button',name='查看',exact=True).click()
            query=parse_qs(urlparse(page.url).query);assert query['signature_month']==['2026-12'] and query['salary_month']==['2026-11']
            if width==1440:page.screenshot(path=str(output/'signature-month-2026-12.png'),full_page=True)
            page.goto('https://v2.csdatw.xyz/admin/labor-reports?signature_month=2026-11')
            assert page.locator('#signatureMonth').input_value()=='2026-11';assert page.locator('#salaryMonth').input_value()=='2026-11'
            assert '尚未產生勞報。' in signatures.locator('tbody').inner_text()
            assert signatures.locator('tbody tr td:nth-child(2)').count()==0
            assert salary.locator('tbody').inner_text()==salary_before
            if width==1440:page.screenshot(path=str(output/'signature-month-2026-11.png'),full_page=True)
            page.locator('#signatureMonth').select_option('2026-12');signatures.get_by_role('button',name='查看',exact=True).click()
            assert signatures.locator('tbody tr').count()==2;assert salary.locator('tbody').inner_text()==salary_before
            assert not any('/send' in path or '/submit' in path for path in requests)
            print(json.dumps({'width':width,'result':'PASS default Taipei December, signature month GET form/switch, signed row retained, salary November unchanged, zero delivery'}))
            page.close()
    finally:browser.close()
