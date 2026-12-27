"""Local test-rendered Blade and captured synthetic event JSON only; no real HTTP or POST.
python3 tests/Support/labor-signature-events-browser.py page.html history.json screenshot-dir
"""
from pathlib import Path
from urllib.parse import urlparse,parse_qs
from copy import deepcopy
import json,mimetypes,sys
from playwright.sync_api import sync_playwright
repo=Path.cwd();html=Path(sys.argv[1]).read_text();history=json.loads(Path(sys.argv[2]).read_text());out=Path(sys.argv[3]);out.mkdir(parents=True,exist_ok=True)
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox','--disable-dev-shm-usage'])
 for width,height in [(1440,1000),(1280,900),(390,844)]:
  page=browser.new_page(viewport={'width':width,'height':height},service_workers='block');mode='normal';requests=[];errors=[]
  page.on('pageerror',lambda e:errors.append(str(e)))
  def serve(route):
   req=route.request;url=urlparse(req.url);path=url.path;requests.append(path);assert req.method=='GET','No mutations or LINE sends allowed'
   if path=='/admin/labor-reports':return route.fulfill(status=200,content_type='text/html',body=html)
   if path.endswith('/signatures'):
    data=deepcopy(history)
    if mode=='empty':data.update(events=[],total=0)
    if mode=='unavailable':data.update(ready=False,events=[],total=0)
    if mode=='error':return route.fulfill(status=403,content_type='application/json',body='{}')
    if mode=='xss':data['events'][0]['user_agent']='<img src=x onerror="window.__historyXss=true">'
    if mode=='pagination':
     page_no=int(parse_qs(url.query).get('page',['1'])[0]);data.update(page=page_no,last_page=2,total=12)
     data['events']=[dict(history['events'][0],id=100-i) for i in range(10)] if page_no==1 else [dict(history['events'][1],id=i) for i in [90,89]]
    return route.fulfill(status=200,content_type='application/json',body=json.dumps(data))
   asset=(repo/'public'/path.lstrip('/')).resolve()
   if asset.is_relative_to(repo/'public') and asset.is_file():return route.fulfill(status=200,content_type=mimetypes.guess_type(str(asset))[0] or 'application/octet-stream',body=asset.read_bytes())
   return route.fulfill(status=204,body='')
  page.route('**/*',serve);page.goto('https://v2.csdatw.xyz/admin/labor-reports');page.evaluate('document.fonts.ready')
  assert page.locator('table').count()==1 and page.locator('tbody form button').all_text_contents()==['LINE 發送報酬單卡片']
  assert page.evaluate('document.documentElement.scrollWidth')<=width
  page.screenshot(path=str(out/f'page-{width}.png'),full_page=True)
  trigger=page.locator('[data-labor-signatures]');assert trigger.count()==1;trigger.click();dialog=page.locator('#laborSignatureHistory')
  page.wait_for_function("document.querySelectorAll('#laborSignatureHistoryContent article').length===2")
  assert dialog.get_by_role('heading').inner_text()=='元｜2026-11 簽名紀錄'
  assert dialog.locator('dd').all_text_contents()==[history['events'][0]['signed_at'],'2001:db8::42',history['events'][0]['user_agent'],history['events'][1]['signed_at'],'198.51.100.23',history['events'][1]['user_agent']]
  box=dialog.bounding_box();assert box['x']>=0 and box['x']+box['width']<=width and box['y']+box['height']<=height
  assert dialog.locator('footer [data-history-close]').is_visible()
  assert page.locator('#laborHistoryPrevious').is_disabled() and page.locator('#laborHistoryNext').is_disabled()
  page.screenshot(path=str(out/f'history-{width}.png'),full_page=True)
  dialog.locator('summary').first.click();assert history['events'][0]['signed_sha256'] in dialog.inner_text()
  dialog.locator('footer [data-history-close]').click();assert not dialog.is_visible()
  for check,text in [('empty','未補造'),('unavailable','資料表尚未建立'),('error','讀取失敗')]:
   mode=check;trigger.click();page.wait_for_function('(t)=>document.querySelector("#laborSignatureHistoryContent").textContent.includes(t)',arg=text)
   assert dialog.locator('article').count()==0;dialog.locator('footer [data-history-close]').click()
  mode='xss';trigger.click();page.wait_for_function("document.querySelectorAll('#laborSignatureHistoryContent article').length===2")
  assert dialog.locator('img').count()==0 and page.evaluate('window.__historyXss') is None
  assert '<img' in dialog.inner_text();dialog.locator('footer [data-history-close]').click()
  mode='pagination';trigger.click();page.wait_for_function("document.querySelectorAll('#laborSignatureHistoryContent article').length===10")
  page.locator('#laborHistoryNext').click();page.wait_for_function("document.querySelectorAll('#laborSignatureHistoryContent article').length===2")
  assert page.locator('#laborHistoryPrevious').is_enabled() and page.locator('#laborHistoryNext').is_disabled()
  page.locator('#laborHistoryPrevious').click();page.wait_for_function("document.querySelectorAll('#laborSignatureHistoryContent article').length===10")
  dialog.locator('footer [data-history-close]').click();assert not errors,errors
  assert not any('/send' in x or '/submit' in x for x in requests)
  print(json.dumps({'viewport':[width,height],'result':'PASS read-only event history, current/prior metadata, close, hashes, pagination, legacy/disabled/error states, UA XSS escaping, no mutations'}))
  page.close()
 browser.close()
