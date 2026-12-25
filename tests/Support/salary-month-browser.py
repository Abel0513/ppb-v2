"""Verify controller-rendered monthly salary pages offline; all requests intercepted.
Usage: python3 tests/Support/salary-month-browser.py november.html october.html output-directory
"""
import json,mimetypes,pathlib,sys
from urllib.parse import urlparse,parse_qs
from playwright.sync_api import sync_playwright
pages={month:pathlib.Path(path).read_text() for month,path in zip(['2026-11','2026-10'],sys.argv[1:3])}
assert all('Synthetic' not in html and '測試' not in html for html in pages.values())
public=pathlib.Path('public').resolve();output=pathlib.Path(sys.argv[3]);output.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox','--disable-dev-shm-usage'])
    try:
        page=browser.new_page(viewport={'width':1440,'height':1000},service_workers='block');requests=[]
        def handle(route):
            assert route.request.method=='GET'
            url=urlparse(route.request.url);requests.append(url.path)
            if url.path=='/admin/labor-reports':
                month=parse_qs(url.query).get('salary_month',['2026-11'])[0]
                return route.fulfill(status=200,content_type='text/html',body=pages[month])
            asset=(public/url.path.lstrip('/')).resolve()
            if asset.is_relative_to(public) and asset.is_file():return route.fulfill(status=200,content_type=mimetypes.guess_type(str(asset))[0] or 'application/octet-stream',body=asset.read_bytes())
            return route.fulfill(status=204,body='')
        page.route('**/*',handle);page.goto('https://v2.csdatw.xyz/admin/labor-reports');page.evaluate('document.fonts.ready')
        section=page.locator('section[aria-labelledby="laborSalaryTitle"]')
        assert page.locator('#salaryMonth').input_value()=='2026-11'
        assert section.locator('tbody tr').count()==2
        assert section.locator('tbody tr td:nth-child(2)').all_inner_texts()==['2026-11','2026-11']
        assert sorted(section.locator('tbody tr td:first-child').all_inner_texts())==sorted(['元','子乃花'])
        signatures=page.locator('section[aria-labelledby="laborSignatureTitle"] tbody').inner_text()
        page.screenshot(path=str(output/'salary-month-2026-11.png'),full_page=True)
        page.locator('#salaryMonth').select_option('2026-11');section.get_by_role('button',name='查看',exact=True).click()
        assert parse_qs(urlparse(page.url).query)['salary_month']==['2026-11']
        page.goto('https://v2.csdatw.xyz/admin/labor-reports?salary_month=2026-10')
        assert page.locator('#salaryMonth').input_value()=='2026-10'
        assert '尚未產生勞務報酬單。' in section.locator('tbody').inner_text()
        assert section.locator('tbody tr td:nth-child(2)').count()==0
        assert page.locator('section[aria-labelledby="laborSignatureTitle"] tbody').inner_text()==signatures
        page.screenshot(path=str(output/'salary-month-2026-10.png'),full_page=True)
        assert not any('/send' in path or '/submit' in path for path in requests)
        print(json.dumps({'result':'PASS one selected month, real analyst names, GET switch, signatures unchanged, no LINE delivery'}))
    finally:browser.close()
