"""Use test-rendered Blade + local assets; intercept all requests, never call LINE or a DB.
python3 tests/Support/salary-other-fees-browser.py rendered-salary.html screenshot-dir
"""
import html,json,mimetypes,re,sys
from pathlib import Path
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright
repo=Path.cwd();source=Path(sys.argv[1]).read_text();out=Path(sys.argv[2]);out.mkdir(parents=True,exist_ok=True)
# Exercise delayed base-summary fetches too: added costs must not disappear or be double-counted.
def cold(match):
 data=json.loads(html.unescape(match.group(1)));data['_reload']=True
 return 'data-initial="'+html.escape(json.dumps(data,ensure_ascii=False),quote=True)+'"'
source=re.sub(r'data-initial="([^"]+)"',cold,source)
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox','--disable-dev-shm-usage'])
 for width,height in [(1440,1000),(1280,900),(390,844)]:
  page=browser.new_page(viewport={'width':width,'height':height},service_workers='block');errors=[];calls=[]
  fees=[{'id':1,'title':'TSNA','amount':5800,'include_in_labor':True,'revision':1},{'id':2,'title':'行政費','amount':30000,'include_in_labor':False,'revision':1}]
  page.on('pageerror',lambda err:errors.append(str(err)))
  def serve(route):
   req=route.request;url=urlparse(req.url);path=url.path;calls.append((req.method,path))
   if path=='/admin/rating/salary/page':return route.fulfill(status=200,content_type='text/html',body=source)
   if '/summary/' in path:return route.fulfill(status=200,content_type='application/json',body=json.dumps({'cells':{'short':0,'late':0,'absent':0,'long':0,'video':400,'total':400,'rating':'B','next_rating':'B','score_0':75,'score_1':75,'score_2':75}}))
   if '/other-fees/legacy/4' in path:
    if req.method!='GET':
     assert req.headers.get('x-csrf-token')
     body=req.post_data_json
     if req.method=='POST':fees.append({'id':3,'title':body['title'],'amount':int(body['amount']),'include_in_labor':body['include_in_labor'],'revision':1})
     else:
      target=next(x for x in fees if x['id']==int(path.split('/')[-1]));assert body['revision']==target['revision']
      if req.method=='DELETE':fees.remove(target)
      elif req.method=='PATCH':target.update(title=body['title'],amount=int(body['amount']),include_in_labor=body['include_in_labor'],revision=target['revision']+1)
      else:raise AssertionError(req.method)
    return route.fulfill(status=200,content_type='application/json',body=json.dumps({'rows':fees,'total':sum(x['amount'] for x in fees)}))
   assert req.method=='GET', 'No real mutation allowed'
   asset=(repo/'public'/path.lstrip('/')).resolve()
   if asset.is_relative_to(repo/'public') and asset.is_file():return route.fulfill(status=200,content_type=mimetypes.guess_type(str(asset))[0] or 'application/octet-stream',body=asset.read_bytes())
   return route.fulfill(status=204,body='')
  page.route('**/*',serve);page.goto('https://v2.csdatw.xyz/admin/rating/salary/page?month=2026-11')
  page.wait_for_function("Array.from(document.querySelectorAll('#tableBody tr')).every(r=>r.payState==='ready')")
  assert page.locator('#tableBody tr').first.locator('td').nth(7).inner_text().strip()=='36200'
  assert page.locator('tfoot td').nth(7).inner_text().strip()=='37600'
  assert page.evaluate('document.documentElement.scrollWidth')<=width
  page.screenshot(path=str(out/f'salary-{width}.png'),full_page=True)
  page.locator('[data-other-key="legacy:4"]').click();dialog=page.locator('#salaryOtherDialog')
  page.wait_for_function("document.querySelectorAll('#salaryOtherRows form').length===2")
  assert dialog.get_by_role('heading').inner_text()=='元｜其他費用'
  assert page.locator('#salaryOtherAdd input[type=checkbox]').is_checked()
  assert not page.locator('#salaryOtherRows input[type=checkbox]').nth(1).is_checked()
  box=dialog.bounding_box();assert box['x']>=0 and box['x']+box['width']<=width and box['y']+box['height']<=height
  assert dialog.locator('footer button').is_visible()
  page.screenshot(path=str(out/f'other-dialog-{width}.png'),full_page=True)
  create=page.locator('#salaryOtherAdd form');create.get_by_label('項目名稱',exact=True).fill('行政補助');create.get_by_label('金額',exact=True).fill('200');create.get_by_role('button',name='新增項目').click()
  page.wait_for_function("document.querySelector('#salaryOtherTotal').textContent==='36000'")
  assert page.locator('#tableBody tr').first.locator('td').nth(7).inner_text().strip()=='36400'
  first=page.locator('#salaryOtherRows form').first;first.get_by_label('金額',exact=True).fill('6000');first.get_by_role('button',name='儲存修改').click()
  page.wait_for_function("document.querySelector('#salaryOtherTotal').textContent==='36200'")
  page.on('dialog',lambda d:d.accept())
  page.locator('#salaryOtherRows form').last.get_by_role('button',name='刪除').click()
  page.wait_for_function("document.querySelector('#salaryOtherTotal').textContent==='36000'")
  assert page.locator('tfoot td').nth(7).inner_text().strip()=='37800'
  dialog.locator('footer button').click();assert not dialog.is_visible()
  assert not any('/send' in path or 'line.me' in path for _,path in calls);assert not errors,errors
  print(json.dumps({'viewport':[width,height],'result':'PASS salary + footer totals, asynchronous summary, modal create/edit/delete, default included, optional excluded, no real network','requests':len(calls)}))
  page.close()
 browser.close()
