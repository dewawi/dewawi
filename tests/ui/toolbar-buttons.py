"""Render the actual shared toolbar helpers, list footer and internal layouts without a database."""
from pathlib import Path
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from threading import Thread
from urllib.parse import unquote, urlparse
import base64
import importlib.util
import json
import mimetypes
import subprocess
import sys

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
tasks_mode = '--tasks' in sys.argv
remaining_mode = '--remaining' in sys.argv
modules = (['admin/' + c for c in ['country', 'uom', 'deliverytime', 'manufacturer', 'warehouse', 'shippingmethod']] + ['statistics/' + c for c in ['customer', 'quote', 'turnover']]) if remaining_mode else (['tasks'] if tasks_mode else ['contacts', 'items'])
case = next((arg.split('=', 1)[1] for arg in sys.argv if arg.startswith('--case=')), None)
if case:
    modules = [m for m in modules if m == case]
    if not modules:
        raise ValueError('Unknown toolbar test case')
spec = importlib.util.spec_from_file_location('shared_toolbar_driver', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)
checks = 0

def check(value, message):
    global checks
    checks += 1
    if not value:
        raise AssertionError(message)

pages, searches = {}, {}
profiles = [('index', 'layout'), ('select', 'plain'), ('edit', 'layout'), ('view', 'layout')]
for locale in ['de_DE', 'en_US']:
    searches[locale.replace('_', '-')] = {}
    for module in modules:
        for action, layout in (profiles if not module.startswith('statistics/') else [('index', 'layout')]):
            for state in ['', 'readonly']:
                r = subprocess.run(['php', str(root / 'tests/ui/toolbar-buttons.php'), 'render', locale, module, action, layout, state], capture_output=True, text=True, check=True)
                pages[f'/fixture/{locale}/{module}/{action}/{layout}/{state}'] = json.loads(r.stdout)['html'].encode()
        searches[locale.replace('_', '-')][module] = {}
        for context in (['index'] if module.startswith('statistics/') else ['index', 'select']):
            r = subprocess.run(['php', str(root / 'tests/ui/toolbar-buttons.php'), 'render', locale, module, 'search', 'layout', '', context], capture_output=True, text=True, check=True)
            searches[locale.replace('_', '-')][module][context] = json.loads(r.stdout)

if remaining_mode:
    r = subprocess.run(['php', str(root / 'tests/ui/toolbar-buttons.php'), 'render', 'en_US', 'statistics/turnover', 'index', 'layout', 'legacy-statistics'], capture_output=True, text=True, check=True)
    pages['/fixture/legacy/statistics-turnover'] = json.loads(r.stdout)['html'].encode()
    for locale in ['de_DE', 'en_US']:
        for controller in ['currency', 'taxrate', 'paymentmethod', 'config', 'user', 'category']:
            r = subprocess.run(['php', str(root / 'tests/ui/toolbar-buttons.php'), 'render', locale, 'admin/' + controller, 'index', 'layout'], capture_output=True, text=True, check=True)
            pages[f'/fixture/legacy/{locale}/{controller}'] = json.loads(r.stdout)['html'].encode()

setup = ('var fixtureSearches=' + json.dumps(searches).replace('<', '\\u003c') + ';' + r'''
window.calls=[];window.navigations=[];window.holdCopy=false;window.finishCopy=null;
$.ajax=function(options){
    calls.push({url:options.url,data:options.data,type:options.type});
    var fixtures=fixtureSearches[document.documentElement.lang], d=$.Deferred(), response=options.url.indexOf('/search')!==-1 ? (fixtures[module+'/'+controller]||fixtures[module])[options.data.context_action] : {ok:true,saved:true,id:117};
    function finish(){if(options.success)options.success(response);d.resolve(response);if(options.complete)options.complete();}
    if(holdCopy&&options.url.indexOf('/copy/')!==-1) finishCopy=finish;else finish();
    return d.promise({abort:function(){}});
};
window.setLocation=function(url){navigations.push(url);};
''').encode()

class ToolbarPages(BaseHTTPRequestHandler):
    def do_GET(self):
        path = unquote(urlparse(self.path).path)
        if path in pages:
            payload, kind = pages[path], 'text/html; charset=utf-8'
        elif path == '/fixture/toolbar-setup.js':
            payload, kind = setup, 'text/javascript'
        elif path.startswith(('/fixture/css/', '/fixture/js/', '/fixture/library/', '/fixture/images/')) or path == '/fixture/favicon.ico':
            asset = (root / path.removeprefix('/fixture/')).resolve()
            if not asset.is_relative_to(root) or asset.suffix.lower() not in ['.js', '.css', '.png', '.gif', '.svg', '.ico', '.jpg', '.woff', '.woff2'] or not asset.is_file():
                self.send_error(404)
                return
            payload, kind = asset.read_bytes(), mimetypes.guess_type(asset)[0] or 'application/octet-stream'
        else:
            self.send_error(404)
            return
        self.send_response(200)
        self.send_header('Content-Type', kind)
        self.send_header('Content-Security-Policy', "frame-ancestors 'self'")
        self.end_headers()
        self.wfile.write(payload)

    def log_message(self, *args):
        pass

server = ThreadingHTTPServer(('127.0.0.1', 0), ToolbarPages)
worker = Thread(target=server.serve_forever, daemon=True)
worker.start()
driver = None
try:
    driver = browser.WebDriver()
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.addScriptToEvaluateOnNewDocument', 'params': {'source': 'window.fixtureErrors=[];addEventListener("error",function(e){fixtureErrors.push(e.message||e.target.src||e.target.href||"resource error")},true)'}})
    if remaining_mode:
        driver.emulate_viewport(390, 1100)
        driver.navigate(f'http://127.0.0.1:{server.server_port}/fixture/legacy/statistics-turnover')
        driver.wait('return !!window.calls')
        legacy_report = driver.execute('return {width:document.documentElement.scrollWidth,controls:document.querySelectorAll(".dw-btn--control").length,overflow:[...document.querySelectorAll("#content h3")].filter(e=>e.scrollWidth>e.clientWidth).map(e=>e.textContent)}')
        check(legacy_report['controls'] == 0 and (legacy_report['width'] <= 390 or legacy_report['overflow']), 'Legacy report overflow reference changed; review its exception')
        print(f'REFERENCE: legacy en_US turnover at 390px: {legacy_report}')
    for locale in ['de_DE', 'en_US']:
        for module in modules:
            route = '/fixture/' + (module if '/' in module else module + '/' + {'contacts': 'contact', 'items': 'item', 'tasks': 'task'}[module])
            is_report = module.startswith('statistics/')
            for action, layout in (profiles if not is_report else [('index', 'layout')]):
                for width in [390, 768, 1280]:
                    context = f'{locale}/{module}/{action}/{layout}/{width}'
                    driver.emulate_viewport(width, 1100)
                    driver.navigate(f'http://127.0.0.1:{server.server_port}/fixture/{locale}/{module}/{action}/{layout}/')
                    driver.wait('return !!window.DewawiToolbar&&!!window.calls')
                    metrics = driver.execute(r'''
                        var controls=[...document.querySelectorAll('button.dw-btn--control')];
                        return {errors:fixtureErrors,overflow:document.documentElement.scrollWidth>innerWidth,pageWidth:document.documentElement.scrollWidth,
                            toolbarOverflow:[...document.querySelectorAll('.dw-toolbar button.dw-btn--control')].some(b=>{var row=b.closest('.dw-toolbar__actions'),r=b.getBoundingClientRect();
                                if(!row||getComputedStyle(row).overflowX!=='auto')return r.left<0||r.right>innerWidth;
                                // An action of the row that scrolls sideways on phones must lie wholly in the row and the viewport once scrolled to.
                                b.scrollIntoView({block:'nearest',inline:'nearest'});r=b.getBoundingClientRect();var c=row.getBoundingClientRect();row.scrollLeft=0;
                                return c.left<0||c.right>innerWidth||r.left<c.left-.5||r.right>c.right+.5||r.left<0||r.right>innerWidth}),
                            actions:(row=>row&&{display:getComputedStyle(row).display,rows:new Set([...row.children].map(b=>Math.round(b.getBoundingClientRect().top))).size,scrolls:row.scrollWidth>row.clientWidth})(document.querySelector('.dw-toolbar__actions')),
                            symbols:document.querySelectorAll('.dw-icon-symbols').length,
                            controls:controls.map(b=>{var i=b.querySelector('svg'),r=b.getBoundingClientRect(),ir=i.getBoundingClientRect(),l=b.querySelector('.dw-btn__label');return {
                                name:b.name,label:b.getAttribute('aria-label')||b.textContent.trim(),title:b.title,type:b.type,height:r.height,
                                geometry:i.querySelector('use').getBBox().width>0,stroke:getComputedStyle(i).stroke,color:getComputedStyle(b).color,
                                decorative:i.getAttribute('aria-hidden')==='true'&&i.getAttribute('focusable')==='false',
                                center:Math.abs(ir.top+ir.height/2-r.top-r.height/2),gap:l?l.getBoundingClientRect().left-ir.right:8
                            }})};
                    ''')
                    known_report_overflow = remaining_mode and module == 'statistics/turnover' and locale == 'en_US' and width == 390 and bool(legacy_report['overflow']) and metrics['pageWidth'] == legacy_report['width']
                    check(not metrics['errors'] and (not metrics['overflow'] or known_report_overflow) and not metrics['toolbarOverflow'] and metrics['symbols'] == 1, f'{context}: asset/layout/symbol failure: {metrics}')
                    expected_count = 3 if is_report else ({'contacts': 12, 'items': 13}.get(module, 11) if action == 'index' else (3 if action == 'select' and module in ['contacts', 'items'] else (2 if action == 'edit' else 1)))
                    # UI3: contacts index adds Tags, the item index its bulk edit and product export, reports add Export through the standard action icons.
                    check(len(metrics['controls']) == expected_count, f'{context}: wrong scope')
                    # List actions: one row that scrolls sideways on phones (VM-77), part of the wrapping toolbar row from 768 px on.
                    if action == 'index' and not is_report:
                        check(metrics['actions'] and (metrics['actions']['display'] == 'flex' and metrics['actions']['rows'] == 1 if width < 768 else metrics['actions']['display'] == 'contents'), f'{context}: list actions row: {metrics["actions"]}')
                    for b in metrics['controls']:
                        check(b['type'] == 'button' and b['geometry'] and b['stroke'] == b['color'] and b['decorative'], f'{context}: icon/type failure: {b}')
                        check(b['label'] and not b['label'].startswith(('TOOLBAR_', 'CONTACT_', 'CLEAR')) and not b['title'].startswith('TOOLBAR_'), f'{context}: technical accessible name: {b}')
                        check(b['height'] >= (44 if width < 768 else 36) and b['center'] < 1 and abs(b['gap']-8) < 1, f'{context}: size/alignment: {b}')
                    ax = driver.command('POST', '/goog/cdp/execute', {'cmd': 'Accessibility.getFullAXTree', 'params': {}})
                    names = {n.get('name', {}).get('value') for n in ax['nodes'] if n.get('role', {}).get('value') == 'button'}
                    check({b['label'] for b in metrics['controls']} <= names, f'{context}: AX name missing')
                    selector = '.dw-toolbar button[name=filter]' if is_report else ('.dw-toolbar button[name=add]' if action == 'index' else ('.dw-toolbar button[name=clear]' if action == 'select' else '.dw-toolbar button[name=copy]'))
                    driver.execute('document.querySelector(arguments[0]).focus()', [selector])
                    driver.keys('tab')
                    driver.shift_tab()
                    check(driver.execute('var b=document.activeElement;return b.matches(arguments[0])&&b.matches(":focus-visible")&&getComputedStyle(b).outlineWidth==="2px"', [selector]), f'{context}: focus absent')
                    driver.execute('window.hoverButton=document.querySelector(arguments[0]);hoverButton.scrollIntoView({block:"center"})', [selector])
                    point = driver.execute('var r=hoverButton.getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2}')
                    driver.command('POST', '/actions', {'actions': [{'type': 'pointer', 'id': 'mouse', 'parameters': {'pointerType': 'mouse'}, 'actions': [{'type': 'pointerMove', 'duration': 0, 'x': int(point['x']), 'y': int(point['y'])}]}]})
                    driver.execute('var p=document.createElement("span");p.style.color=getComputedStyle(hoverButton).getPropertyValue("--dw-btn-hover-background");document.body.append(p);window.hoverColor=getComputedStyle(p).color;p.remove()')
                    driver.wait('return hoverButton.matches(":hover")&&getComputedStyle(hoverButton).backgroundColor===hoverColor')
                    check(driver.execute('return hoverButton.matches(":hover")'), f'{context}: hover absent')
                    check(driver.execute(r'''
                        var b=$(arguments[0]),i=b.find('svg')[0],html=b.html();setButtonLoading(b,true);
                        var busy=b.prop('disabled')&&b.attr('aria-busy')==='true'&&getComputedStyle(i).display==='none';setButtonLoading(b,false);
                        setButtonLoading(b,true,'Loading');setButtonLoading(b,false);var restored=b.html()===html&&b.find('svg')[0]===i;
                        b.prop('disabled',true);calls=[];navigations=[];i.querySelector('use').dispatchEvent(new MouseEvent('click',{bubbles:true,cancelable:true}));
                        var blocked=!calls.length&&!navigations.length&&parseFloat(getComputedStyle(b[0]).opacity)<1;
                        setButtonLoading(b,true);setButtonLoading(b,false);var stillDisabled=b.prop('disabled');b.prop('disabled',false);
                        return busy&&restored&&blocked&&stillDisabled;
                    ''', [selector]), f'{context}: disabled/loading content or guard failed')
                    if action == 'index' and not is_report:
                        driver.execute('document.querySelector(".dw-toolbar button[name=add]").focus()')
                        driver.keys('enter')
                        check(driver.execute('return navigations.length===1&&navigations[0].indexOf(arguments[0]+"/add")===0', [route]), f'{context}: add route changed')
                        driver.execute('navigations=[];document.querySelector(".dw-toolbar button[name=edit]").click()')
                        check(driver.execute('return navigations.length===0'), f'{context}: edit ignored empty selection')
                        driver.execute('$("input[data-select-id]").first().prop("checked",true);document.querySelector(".dw-toolbar button[name=edit] use").dispatchEvent(new MouseEvent("click",{bubbles:true,cancelable:true}))')
                        check(driver.execute('return navigations.length===1&&navigations[0]===arguments[0]+"/edit/id/17"', [route]), f'{context}: wrong selected edit target')
                        driver.execute('calls=[];holdCopy=true;window.copyButton=document.querySelector(".dw-toolbar--bottom button[name=copy]");window.copyIcon=copyButton.querySelector("svg");copyIcon.dispatchEvent(new MouseEvent("click",{bubbles:true,cancelable:true}));copyIcon.dispatchEvent(new MouseEvent("click",{bubbles:true,cancelable:true}));document.querySelector(".dw-toolbar button[name=copy] use").dispatchEvent(new MouseEvent("click",{bubbles:true,cancelable:true}))')
                        check(driver.execute('return calls.length===1&&calls[0].url===arguments[0]+"/copy/id/17"&&copyButton.disabled&&copyButton.getAttribute("aria-busy")==="true"', [route]), f'{context}: copy target/lock failed')
                        driver.execute('holdCopy=false;finishCopy()')
                        driver.wait('return calls.some(c=>c.url.endsWith("/search"))')
                        check(driver.execute('return !copyButton.disabled&&copyButton.querySelector("svg")===copyIcon&&document.querySelectorAll(".dw-toolbar--bottom button[name=copy] svg use").length===1'), f'{context}: copy restore or dynamic footer failed')
                        driver.execute('calls=[];document.querySelector("button[name=filter]").focus()')
                        driver.keys('space')
                        check(driver.execute('return $(".dw-filter-panel").hasClass("is-open")'), f'{context}: filter keyboard failed')
                        if tasks_mode:
                            check(driver.execute('return JSON.stringify(collectToolbarData().states)===JSON.stringify(["100","101","102","103","104"])'), f'{context}: Task state defaults changed')
                            driver.execute('calls=[];$("input[name^=states][value=100]").prop("checked",false).trigger("change")')
                            driver.wait('return calls.length===1')
                            check(driver.execute('return JSON.stringify(calls[0].data.states)===JSON.stringify(["101","102","103","104"])'), f'{context}: Task state filter changed')
                            driver.execute('calls=[];$("input[name=daterange][value=custom]").prop("checked",true).trigger("change")')
                            driver.wait('return calls.length===1')
                            check(driver.execute('return calls[0].data.daterange==="custom"&&!$(".dw-filter-card.daterange").hasClass("is-hidden")'), f'{context}: custom date range changed')
                            driver.execute('calls=[];$("input[name=from]").val("2026-02-03").trigger("change")')
                            driver.wait('return calls.length===1')
                            check(driver.execute('return calls[0].data.from==="2026-02-03"&&calls[0].data.daterange==="custom"'), f'{context}: date field request changed')
                            driver.execute('calls=[]')
                        driver.execute('window.oldFooter=document.querySelector(".dw-toolbar--bottom");document.querySelector("button[name=reset]").focus()')
                        driver.keys('enter')
                        driver.wait('return calls.length===1')
                        check(driver.execute('return oldFooter!==document.querySelector(".dw-toolbar--bottom")&&calls[0].data.context_action==="index"'), f'{context}: reset/AJAX footer changed')
                        if tasks_mode:
                            check(driver.execute('return calls[0].data.daterange==="all"&&JSON.stringify(calls[0].data.states)===JSON.stringify(["100","101","102","103","104"])'), f'{context}: Task reset lost state/date defaults')
                    if is_report:
                        driver.execute('calls=[];document.querySelector("button[name=filter]").focus()')
                        driver.keys('space')
                        check(driver.execute('return $(".dw-filter-panel").hasClass("is-open")&&!document.querySelector(".dw-toolbar--bottom")'), f'{context}: report filter or unexpected footer')
                        driver.execute('calls=[];$("select[name=daterange]").val("custom").trigger("change")')
                        driver.wait('return calls.length===1')
                        check(driver.execute('return calls[0].url===arguments[0]+"/search"&&calls[0].data.daterange==="custom"&&!$(".dw-filter-card.daterange").hasClass("is-hidden")', [route]), f'{context}: report date range request changed')
                        driver.execute('calls=[];$("input[name=from]").val("2026-02-03").trigger("change")')
                        driver.wait('return calls.length===1')
                        check(driver.execute('return calls[0].data.from==="2026-02-03"&&calls[0].data.daterange==="custom"'), f'{context}: report date request changed')
                        driver.execute('calls=[];document.querySelector("button[name=reset]").focus()')
                        driver.keys('enter')
                        driver.wait('return calls.length===1')
                        check(driver.execute('return calls[0].data.context_action==="index"&&calls[0].data.daterange==="all"&&calls[0].data.country==="0"&&calls[0].data.catid==="all"'), f'{context}: report reset defaults changed')
                        # UI3 presents the report export through the standard Export action; it posts the current filters as a download form.
                        check(driver.execute('var b=document.querySelectorAll("button[name=export]");return b.length===1&&b[0].classList.contains("export")&&b[0].classList.contains("dw-btn--control")&&b[0].querySelector("use").getAttribute("href")==="#dw-icon-export"&&(b[0].getAttribute("aria-label")||b[0].textContent.trim())===arguments[0]', ['Exportieren' if locale == 'de_DE' else 'Export']), f'{context}: report export not the standard Export action')
                        driver.execute('window.submits=[];HTMLFormElement.prototype.submit=function(){submits.push({action:new URL(this.action).pathname,method:this.method,data:Object.fromEntries(new FormData(this))})};calls=[];navigations=[];document.querySelector("button[name=export] use").dispatchEvent(new MouseEvent("click",{bubbles:true,cancelable:true}))')
                        check(driver.execute('var s=submits[0];return submits.length===1&&!calls.length&&!navigations.length&&s.method==="post"&&s.action===arguments[0]+"/export"&&s.data.daterange==="all"&&s.data.country==="0"&&s.data.catid==="all"&&!document.querySelector("body > form[action$=\'/export\']")', [route]), f'{context}: report export request changed: {driver.execute("return submits")}')
                    elif action in ['index', 'select']:
                        driver.execute('calls=[];$("input[name=keyword]").val("query").trigger("input")')
                        driver.wait('return calls.length===1')
                        check(driver.execute('return calls[0].data.keyword==="query"&&calls[0].url===arguments[0]+"/search"', [route]), f'{context}: keyword search changed')
                        driver.execute('calls=[];$("input[name=keyword]").val("example");document.querySelector("button[name=clear]").focus()')
                        driver.keys('space')
                        driver.wait('return calls.length===1')
                        check(driver.execute('return $("input[name=keyword]").val()===""&&calls[0].data.context_action===arguments[0]', [action]), f'{context}: clear/context changed')
                    else:
                        driver.execute('calls=[];navigations=[];document.querySelector(".dw-toolbar button[name=copy]").focus()')
                        driver.keys('enter')
                        check(driver.execute('return calls.length===1&&calls[0].url===arguments[0]+"/copy/id/17"&&navigations[0]===arguments[0]+"/edit/id/117"', [route]), f'{context}: detail copy route changed')
                        if tasks_mode and action == 'edit':
                            driver.execute('calls=[];$(".dw-toolbar select[name=state]").val("101").trigger("change")')
                            check(driver.execute('return calls.length===1&&calls[0].data.state==="101"&&calls[0].url===arguments[0]+"/edit/id/17"', [route]), f'{context}: toolbar status save changed')
                            driver.execute('calls=[];$("#task-fields select[name=state]").val("102").trigger("change")')
                            check(driver.execute('return calls.length===1&&calls[0].data.state==="102"&&calls[0].url===arguments[0]+"/edit/id/17"', [route]), f'{context}: form status auto-save changed')
                            driver.execute('calls=[];$("#task-fields select[name=responsible]").val("43").trigger("change")')
                            check(driver.execute('return calls.length===1&&calls[0].data.responsible==="43"&&calls[0].url===arguments[0]+"/edit/id/17"', [route]), f'{context}: assignment auto-save changed')
                            driver.execute('calls=[];$("#task-fields").attr("data-autosave","false");$("#task-fields select[name=responsible]").val("42").trigger("change")')
                            check(driver.execute('return calls.length===0'), f'{context}: auto-save opt-out ignored')
                        if tasks_mode and action == 'view':
                            check(driver.execute('return [...document.querySelectorAll("#task-fields select")].every(s=>s.disabled)'), f'{context}: readonly Task fields enabled')
                        if module.startswith('admin/') and action == 'edit':
                            driver.execute('calls=[];$("#admin-fields input[type=text]").val("Fixture change").trigger("change")')
                            check(driver.execute('var f=document.querySelector("#admin-fields input[type=text]");return calls.length===1&&calls[0].data[f.name]==="Fixture change"&&calls[0].url===arguments[0]+"/edit/id/17"', [route]), f'{context}: admin form auto-save changed')
                            driver.execute('calls=[];$("#admin-fields").attr("data-autosave","false");$("#admin-fields input[type=text]").val("Opt out").trigger("change")')
                            check(driver.execute('return calls.length===0'), f'{context}: admin auto-save opt-out changed')
                        if module.startswith('admin/') and action == 'view':
                            check(driver.execute('return [...document.querySelectorAll("#admin-fields input[type=text]")].every(f=>f.disabled||f.readOnly)'), f'{context}: readonly admin field enabled')
                    check(driver.execute('return document.querySelectorAll(".dw-icon-symbols").length===1&&document.querySelectorAll("button.dw-btn--control").length===arguments[0]&&[...document.querySelectorAll(".dw-btn--control use")].every(i=>i.getBBox().width>0)&&fixtureErrors.length===0', [expected_count]), f'{context}: dynamic scope/geometry, duplicate symbols or script errors')
                    if locale == 'de_DE' and width in [390, 1280]:
                        driver.execute('window.scrollTo(0,0);$(".dw-filter-panel").removeClass("is-open")')
                        shot = driver.command('GET', '/screenshot')
                        Path(f'/tmp/dewawi-{"b7" if remaining_mode else ("b6" if tasks_mode else "b5")}-{module.replace("/", "-")}-{action}-{width}.png').write_bytes(base64.b64decode(shot))
                    print(f'PASS: {context} shared toolbar layout, keyboard, selection, requests and states')
            driver.navigate(f'http://127.0.0.1:{server.server_port}/fixture/{locale}/{module}/index/layout/readonly')
            driver.wait('return !!window.calls')
            check(driver.execute('return [...document.querySelectorAll(".dw-btn--control")].every(b=>b.disabled&&parseFloat(getComputedStyle(b).opacity)<1)'), f'{locale}/{module}: readonly enabled')
    if remaining_mode:
        for locale in ['de_DE', 'en_US']:
            for controller in ['currency', 'taxrate', 'paymentmethod', 'config', 'user', 'category']:
                for width in [390, 1280]:
                    driver.emulate_viewport(width, 1100)
                    driver.navigate(f'http://127.0.0.1:{server.server_port}/fixture/legacy/{locale}/{controller}')
                    driver.wait('return !!window.calls')
                    # UI3 moved every admin toolbar to the standard actions; none keeps a PNG button.
                    check(driver.execute('var b=document.querySelector("button[name=copy]"),t=[...document.querySelectorAll(".dw-toolbar button")];return document.querySelectorAll(".dw-icon-symbols").length===1&&!!b&&b.classList.contains("dw-btn--control")&&b.querySelector("use").getAttribute("href")==="#dw-icon-copy"&&b.textContent.trim()===arguments[0]&&document.querySelectorAll(".dw-btn--control").length===arguments[1]&&t.every(x=>x.classList.contains("dw-btn--control")&&!getComputedStyle(x).backgroundImage.includes("/images/"))&&fixtureErrors.length===0', ['Kopieren' if locale == 'de_DE' else 'Copy', 9 if controller == 'config' else 11]), f'{locale}/{controller}/{width}: admin toolbar not on the standard actions or broken')
    print(f'PASS: {checks} shared toolbar browser assertions')
finally:
    if driver:
        driver.close()
    server.shutdown()
    server.server_close()
    worker.join()
