"""Original stock/ledger MVC, HTTP search and Chromium; all SQL is memory-only SELECT."""
import base64
import importlib.util
import io
import json
import math
import os
from pathlib import Path
import re
import signal
import subprocess
import tempfile
import time
import urllib.request
from urllib.parse import urlencode

from PIL import Image

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('stock_browser', ROOT/'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec); spec.loader.exec_module(browser)
checks = 0
output = Path('/tmp/dewawi-stock-buttons'); output.mkdir(exist_ok=True)


def check(value, message):
    global checks
    checks += 1
    if not value: raise AssertionError(message)


with tempfile.TemporaryDirectory(prefix='dewawi-stock-button-sessions-') as sessions:
    forms = Path(sessions)/'forms/application/modules/items/forms'; forms.mkdir(parents=True)
    for name in ['ToolbarStock.php', 'ToolbarMovements.php']:
        (forms/name).write_bytes(subprocess.check_output(['git', 'show', 'cf452d9d:application/modules/items/forms/'+name], cwd=ROOT))
    port = browser.free_port(); origin = 'http://127.0.0.1:'+str(port)
    log = (output/'http.log').open('w')
    server = subprocess.Popen(['php', '-S', '127.0.0.1:'+str(port), str(ROOT/'tests/ui/button-page-integration.php')], cwd=ROOT,
                              env=dict(os.environ, DEWAWI_ICON_TEST_SESSIONS=sessions, DEWAWI_ICON_TEST_AREA_FORMS=str(Path(sessions)/'forms'), DEWAWI_ICON_TEST_COMPARE_AREAS='1'), stdout=log, stderr=log)
    driver = None
    try:
        for _ in range(100):
            try: urllib.request.urlopen(origin+'/css/ui.css', timeout=1).close(); break
            except OSError: time.sleep(.05)
        driver = browser.WebDriver()

        def paint(selector):
            rect = driver.execute('var s=document.querySelector(arguments[0]);s.scrollIntoView({block:"center"});var r=s.getBoundingClientRect();return {x:r.x,y:r.y,w:r.width,h:r.height,color:getComputedStyle(s).stroke,viewport:innerWidth}', [selector])
            picture = Image.open(io.BytesIO(base64.b64decode(driver.command('GET', '/screenshot')))).convert('RGB')
            scale = picture.width/rect['viewport']
            crop = picture.crop((math.ceil(rect['x']*scale), math.ceil(rect['y']*scale), math.floor((rect['x']+rect['w'])*scale), math.floor((rect['y']+rect['h'])*scale)))
            rgb = list(map(int, re.findall(r'\d+', rect['color'])[:3]))
            return sum(max(abs(c-t) for c,t in zip(pixel,rgb)) < 40 for pixel in crop.getdata())

        setup = '''window.calls=[];window.navigations=[];window.setLocation=u=>navigations.push(u);
        window.originalStockAjax=$.ajax;$.ajax=function(o){calls.push({url:o.url,data:o.data});
        if(!o.url.endsWith('/search'))throw Error('Unexpected business request '+o.url);
        o.headers=Object.assign({},o.headers,{'X-Icon-Fixture-Locale':document.documentElement.lang.replace('-','_')});return originalStockAjax(o);};'''
        snapshot = '''return {width:document.documentElement.scrollWidth,selected:document.querySelectorAll('input[type=checkbox]:checked').length,
        buttons:[...document.querySelectorAll('.dw-toolbar button')].map(b=>({attrs:Object.fromEntries([...b.attributes].map(a=>[a.name,a.value])),text:b.textContent.trim()}))}'''
        actions = {
            'stock': {'ledger': '/ledger/add/catid/all/warehouseid/3', 'incoming': '/stockplanning/add/type/incoming/catid/all/warehouseid/3',
                      'reservation': '/stockplanning/add/type/reservation/catid/all/warehouseid/3',
                      'stocktake': '/ledger/add/reason/inventory/catid/all/warehouseid/3', 'planning': '/ledger/index'},
            'ledger': {'receipt': '/ledger/add/type/inflow/reason/receipt/itemid/31/warehouseid/3',
                       'delivery': '/ledger/add/type/outflow/reason/delivery/itemid/31/warehouseid/3',
                       'correction': '/ledger/add/type/inflow/reason/correction/itemid/31/warehouseid/3',
                       'stocktake': '/ledger/add/type/inflow/reason/inventory/itemid/31/warehouseid/3',
                       'incoming': '/stockplanning/add/type/incoming/itemid/31/warehouseid/3',
                       'reservation': '/stockplanning/add/type/reservation/itemid/31/warehouseid/3'},
        }
        for locale in ['de_DE', 'en_US']:
            for controller in ['stock', 'ledger']:
                for historical in ([False, True] if controller == 'stock' else [False]):
                    params = {'fixture_locale': locale, 'keyword': 'needle', 'warehouseid': '3'}
                    if historical: params['stockdate'] = '2026-10-01'
                    if controller == 'ledger': params['itemid'] = '31'
                    path = '/erp/items/'+controller+'?'+urlencode(params)
                    for width in [320,390,1280]:
                        label = locale+'/'+controller+'/'+str(historical)+'/'+str(width)
                        driver.emulate_viewport(width,1100)
                        driver.navigate(origin+path+'&fixture_legacy=1'); driver.wait('return !!window.DewawiToolbar')
                        old = driver.execute(snapshot)
                        driver.navigate(origin+path); driver.wait('return !!window.DewawiToolbar')
                        driver.execute(setup)
                        new = driver.execute(snapshot)
                        check(new['width'] <= old['width'] and new['selected'] == old['selected'], label+': layout or selection changed')
                        # The stocktake action is new; every other button keeps its legacy contract.
                        check(sum(b['attrs'].get('name') == 'stocktake' for b in new['buttons']) == 1, label+': stocktake action missing')
                        new['buttons'] = [b for b in new['buttons'] if b['attrs'].get('name') != 'stocktake']
                        check(len(new['buttons']) == len(old['buttons']), label+': action visibility changed')
                        for a,b in zip(new['buttons'],old['buttons']):
                            aa,bb = dict(a['attrs']),dict(b['attrs']); ac,bc = set(aa.pop('class','').split()),set(bb.pop('class','').split())
                            # UI3 only adds the SVG filter disclosure, named filter chips (without the textual ×) and the Clear tooltip.
                            added = {k: v for k, v in aa.items() if k not in bb}
                            check({k: aa[k] for k in bb if k in aa} == bb and set(added) <= {'aria-controls', 'aria-expanded', 'aria-label', 'title'} and bc <= ac and a['text'] == re.sub(r'\s*×$', '', b['text']), label+': native/route/name/hook changed')
                        metric = driver.execute('''return {banks:document.querySelectorAll('.dw-icon-symbols').length,
                        controls:[...document.querySelectorAll('.dw-toolbar__main .dw-btn--control')].map(b=>{var s=b.querySelector('svg'),r=b.getBoundingClientRect();return {name:b.name,label:b.getAttribute('aria-label')||b.textContent.trim(),h:r.height,geometry:s.querySelector('use').getBBox().width,
                        stroke:getComputedStyle(s).stroke,color:getComputedStyle(b).color,decorative:s.getAttribute('aria-hidden')==='true'&&s.getAttribute('focusable')==='false'}})}''')
                        check(metric['banks'] == 1 and [c['name'] for c in metric['controls']][-4:] == ['filter', 'reset', 'export', 'clear'] and len(metric['controls']) == (9 if controller == 'stock' else 10), label+': SVG scope/symbol bank')
                        for item in metric['controls']:
                            check(item['geometry'] > 0 and item['h'] >= (44 if width < 768 else 32) and item['stroke'] == item['color'] and item['decorative'], label+': SVG geometry/size/color')
                            check(bool(item['label']) and not item['label'].startswith(('ITEMS_', 'TOOLBAR_', 'CLEAR')), label+': untranslated name')
                        first = next(iter(actions[controller]))
                        for name in [first, 'planning' if controller == 'stock' else 'clear']:
                            check(paint('.dw-toolbar__main button[name='+name+'] svg') > 3, label+': SVG paints no pixels')
                        selector = '.dw-toolbar__main button[name='+first+']'
                        driver.execute('document.querySelector(arguments[0]).focus()', [selector]); driver.keys('tab'); driver.shift_tab()
                        check(driver.execute('return document.activeElement.matches(arguments[0])&&document.activeElement.matches(":focus-visible")&&getComputedStyle(document.activeElement).outlineWidth==="2px"',[selector]), label+': keyboard focus')
                        for name,target in actions[controller].items():
                            driver.click('.dw-toolbar__main button[name='+name+'] svg')
                            check(driver.execute('return navigations[navigations.length-1]') == '/erp/items'+target, label+': wrong action destination '+name)
                        check(driver.execute('return !!document.querySelector("input[name=availabilitydate]")') == (controller == 'stock' and not historical), label+': historical availability restriction')
                        driver.click('.dw-toolbar__main button[name=filter]')
                        check(driver.execute('return $(".dw-filter-panel").hasClass("is-open")'), label+': filter failed')
                        driver.execute('window.beforeList=document.querySelector("tbody");$("input[name=keyword]").val("changed").trigger("input")')
                        driver.wait('return calls.length>0&&calls[calls.length-1].data.keyword==="changed"&&beforeList!==document.querySelector("tbody")',10)
                        check(driver.execute('return calls[calls.length-1].data.context_action==="index"&&document.querySelectorAll(".dw-icon-symbols").length===1'), label+': search context or symbols')
                        driver.click('.dw-toolbar__main button[name=clear]'+(' svg' if controller == 'ledger' else ''))
                        driver.wait('return calls[calls.length-1].data.keyword===""&&document.querySelector("input[name=keyword]").value===""',10)
                        check(driver.execute('return calls[calls.length-1].data.warehouseid==="3"'), label+': clear lost warehouse filter')
                        driver.click('.dw-toolbar__main button[name=reset]')
                        driver.wait('return calls[calls.length-1].data.warehouseid==="0"',10)
                        (output/(locale+'-'+controller+'-'+str(historical)+'-'+str(width)+'.png')).write_bytes(base64.b64decode(driver.command('GET','/screenshot')))
                    for role in ['readonly','denied']:
                        driver.navigate(origin+path+'&fixture_role='+role+'&fixture_legacy=1')
                        old_names = driver.execute('return [...document.querySelectorAll(".dw-toolbar button")].map(b=>b.name)')
                        driver.navigate(origin+path+'&fixture_role='+role)
                        check(driver.execute('return [...document.querySelectorAll(".dw-toolbar button")].map(b=>b.name)') == old_names, locale+'/'+controller+': role visibility changed '+role)
        print('PASS: '+str(checks)+' stock/movement MVC, HTTP search, targets, native attributes, historical/rights, DE/EN, focus and SVG pixel checks')
    finally:
        if driver: driver.close()
        server.terminate(); server.wait(timeout=10); log.close()
