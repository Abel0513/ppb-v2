"""Render the actual test Blade; intercept every request, prohibit POST and never send LINE.
Usage: python3 tests/Support/labor-unified-list-browser.py page.html screenshot-directory
"""
from pathlib import Path
from urllib.parse import urlparse
import mimetypes,json,sys
from playwright.sync_api import sync_playwright
repo=Path.cwd();html=Path(sys.argv[1]).read_text();out=Path(sys.argv[2]);out.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
 b=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox','--disable-dev-shm-usage'])
 for width,height in [(1440,1000),(1280,900),(390,844)]:
  page=b.new_page(viewport={'width':width,'height':height},service_workers='block');requests=[]
  def serve(route):
   assert route.request.method=='GET', 'No mutation allowed in layout verification'
   path=urlparse(route.request.url).path;requests.append(path)
   if path=='/admin/labor-reports':return route.fulfill(status=200,content_type='text/html',body=html)
   if path.endswith('/preview'):return route.fulfill(status=200,content_type='application/pdf',body=(repo/'resources/ppb/private/labor-reward-template.pdf').read_bytes())
   asset=(repo/'public'/path.lstrip('/')).resolve()
   if asset.is_relative_to(repo/'public') and asset.is_file():return route.fulfill(status=200,content_type=mimetypes.guess_type(str(asset))[0] or 'application/octet-stream',body=asset.read_bytes())
   return route.fulfill(status=204,body='')
  page.route('**/*',serve);page.goto('https://v2.csdatw.xyz/admin/labor-reports');page.evaluate('document.fonts.ready')
  assert page.evaluate('document.documentElement.scrollWidth')<=width
  assert page.locator('table').count()==1
  assert page.locator('form[method=get]').count()==1
  assert page.locator('tbody tr').count()==3
  for who in ['元','子乃花','七七']:assert page.get_by_role('cell',name=who,exact=True).count()==1
  assert page.locator('tbody form').count()==3
  assert page.locator('tbody form button').all_text_contents()==['LINE 發送報酬單卡片']*3
  assert page.locator('tbody tr[data-analyst-id="7"] td').nth(3).inner_text().strip()=='已發送'
  assert page.locator('select[name=month]').count()==1
  assert page.locator('input[name=salary_page],select[name=signature_month],select[name=salary_month]').count()==0
  assert page.locator('tbody tr[data-analyst-id="7"]').get_by_role('link').count()==4
  assert page.locator('div[data-document=labor] a').all_text_contents()==['預覽','下載']*2
  assert page.locator('div[data-document=signed]').count()==0
  page.screenshot(path=str(out/f'page-{width}.png'),full_page=True)
  page.locator('tbody tr[data-analyst-id="7"] a[data-labor-preview]').first.click()
  assert page.locator('#laborPdfDialog').evaluate('(e)=>e.open')
  page.locator('#laborPdfClose').click()
  assert not any('/send' in r for r in requests)
  if width<768:page.screenshot(path=str(out/f'page-{width}-actions.png'),full_page=True)
  print(json.dumps({'viewport':[width,height],'result':'PASS one table/filter, three real display names, one send per row, private preview dialog, no mutations','table_width':page.locator('table').bounding_box()['width']}))
  page.close()
 b.close()
