"""Render both real managers offline, using the existing isolated HTTP security fixture."""
import ast
import argparse
import base64
import hashlib
import html
import json
import os
from pathlib import Path
import re
import shutil
import signal
import socket
import subprocess
import tempfile
import time
import urllib.request
import urllib.error
import urllib.parse

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

ROOT = Path(__file__).resolve().parents[2]
STORED_FOLDERS = ['x" data-injected="1', '<img src=x onerror=alert(1)>', "Müller's Notizen & Co"]
# Files keep their stored names: raw names from earlier archives or server copies, and names the manager stored HTML-encoded.
STORED_FILES = ["x' onmouseover='alert(2).png", '<img src=x onerror=alert(3)>.png', 'Preise &amp; Konditionen.png', 'Müller&#039;s Notizen.png', '&lt;svg onload=alert(4)&gt;.png', 'Übersicht Größe.png']
RENAMED = {'from': 'Preise &amp; Konditionen.png', 'to': 'Preise & Bedingungen', 'stored': 'Preise &amp; Bedingungen.png'}
REMOVED = 'Müller&#039;s Notizen.png'


def port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


def request(url, data=None):
    body = None if data is None else json.dumps(data).encode()
    req = urllib.request.Request(url, data=body, headers={'Content-Type': 'application/json'})
    try:
        with urllib.request.urlopen(req, timeout=45) as response:
            return json.load(response)
    except urllib.error.HTTPError as error:
        raise RuntimeError(error.read().decode()) from error


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--csp-report-only', action='store_true')
    parser.add_argument('--manager', choices=['FileManager', 'MediaManager'])
    parser.add_argument('--jquery', type=Path)
    parser.add_argument('--migrate', type=Path)
    parser.add_argument('--report', type=Path)
    parser.add_argument('--touch', action='store_true')
    parser.add_argument('--output-buffering', choices=['0', '4096'], default='0')
    args = parser.parse_args()
    report_only = args.csp_report_only
    results = []
    managers = [args.manager] if args.manager else ['FileManager', 'MediaManager']
    versions = {'FileManager': ('4.1.0', '1.14.2'), 'MediaManager': ('4.1.0', '1.14.2')}
    override = args.jquery.read_bytes() if args.jquery else None
    override_version = re.search(rb'jQuery(?: JavaScript Library)?\s+v([\d.]+)', override).group(1).decode() if override else None
    parent_core = re.search(r'/library/jQuery/(jquery-[\d.]+\.min\.js)', (ROOT/'application/layouts/scripts/layout.phtml').read_text()).group(1)
    source = ast.parse((ROOT/'tests/security/configuration-http.py').read_text())
    assignment = next(n for n in source.body if isinstance(n, ast.Assign) and any(isinstance(t, ast.Name) and t.id == 'front' for t in n.targets))
    front = ast.literal_eval(assignment.value.func.value).replace('ROOT_PATH', "'"+str(ROOT)+"'")
    manifest = json.loads((ROOT/'library/ManagerAssets/sources.json').read_text())
    files = [f for package in manifest['packages'] for f in package['files']] + manifest['additional_licenses'] + manifest['additional_resources']
    for entry in files:
        assert hashlib.sha256((ROOT/entry['file']).read_bytes()).hexdigest() == entry['sha256'], entry['file']
    checks = len(files)
    with tempfile.TemporaryDirectory(prefix='dewawi-manager-assets-') as directory:
        work = Path(directory)
        driver_port = port()
        driver_log = (work/'driver.log').open('w')
        # Its own TMPDIR and process group: the browser's profile and singleton directories and the browser itself end with the run.
        driver = subprocess.Popen(['chromedriver', '--port='+str(driver_port)], stdout=driver_log, stderr=driver_log, env=dict(os.environ, TMPDIR=str(work)), start_new_session=True)
        endpoint = f'http://127.0.0.1:{driver_port}'
        try:
            for _ in range(100):
                try:
                    request(endpoint+'/status')
                    break
                except OSError:
                    time.sleep(.05)
            capabilities = {'capabilities': {'alwaysMatch': {'browserName': 'chrome', 'goog:chromeOptions': {'binary': shutil.which('chromium'), 'args': ['--headless', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1']}, 'goog:loggingPrefs': {'performance': 'ALL', 'browser': 'ALL'}}}}
            if args.touch:
                capabilities['capabilities']['alwaysMatch']['goog:chromeOptions']['mobileEmulation'] = {'deviceMetrics': {'width': 390, 'height': 844, 'pixelRatio': 1, 'touch': True}}
            session = request(endpoint+'/session', capabilities)['value']['sessionId']
            browser = endpoint+'/session/'+session
            # Record dialogs instead of opening them, so that markup executed from a name is reported as such.
            request(browser+'/goog/cdp/execute', {'cmd': 'Page.addScriptToEvaluateOnNewDocument', 'params': {'source': 'window.__alerts=[];window.alert=function(m){window.__alerts.push(String(m))};'}})

            def execute(script, asynchronous=False):
                return request(browser+('/execute/async' if asynchronous else '/execute/sync'), {'script': script, 'args': []})['value']

            for prefix in ['', '/erp']:
                site = work/('root' if not prefix else 'nested')
                app = site/prefix.lstrip('/')
                app.mkdir(parents=True)
                for name in ['FileManager', 'MediaManager', 'ManagerAssets', 'TinyMCE']:
                    shutil.copytree(ROOT/'library'/name, app/'library'/name)
                (app/'library/jQuery').mkdir()
                for core in (ROOT/'library/jQuery').glob('jquery-[0-9]*.min.js'):
                    shutil.copyfile(core, app/'library/jQuery'/core.name)
                if override:
                    (app/'library/jQuery/jquery-fixture.js').write_bytes(override)
                if args.migrate:
                    shutil.copyfile(args.migrate, app/'library/jQuery/migrate-fixture.js')
                for manager in managers:
                    dialog = app/'library'/manager/'dialog.php'
                    markup = dialog.read_text()
                    if args.migrate:
                        markup = re.sub(r'(<script src="\.\./jQuery/jquery-[\d.]+\.min\.js"[^>]*></script>)', r'\1<script src="../jQuery/migrate-fixture.js"></script>', markup, count=1)
                    if override:
                        sri = 'sha256-'+base64.b64encode(hashlib.sha256(override).digest()).decode()
                        markup = re.sub(r'<script src="\.\./jQuery/jquery-[\d.]+\.min\.js"[^>]*></script>', '<script src="../jQuery/jquery-fixture.js" integrity="'+sri+'" crossorigin="anonymous"></script>', markup, count=1)
                    dialog.write_text(markup)
                (app/'js').mkdir()
                shutil.copyfile(ROOT/'js/filemanager.js', app/'js/filemanager.js')
                shutil.copyfile(ROOT/'js/editor.js', app/'js/editor.js')
                shutil.copyfile(ROOT/'js/global.js', app/'js/global.js')
                shutil.copyfile(ROOT/'library/jQuery/jquery.autosize.min.js', app/'library/jQuery/jquery.autosize.min.js')
                (app/'library/jQuery/datepicker').mkdir(exist_ok=True)
                shutil.copyfile(ROOT/'library/jQuery/datepicker/datepicker.js', app/'library/jQuery/datepicker/datepicker.js')
                (app/'session').mkdir()
                (app/'cache').mkdir()
                png = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=')
                for folder in ['files/contacts/7/0/7/1/0/10', 'media/7/0/7']:
                    (app/folder).mkdir(parents=True)
                    (app/folder/'fixture.png').write_bytes(png)
                    (app/folder/'large.pdf').write_bytes(b'%PDF-1.4\n'+b'0'*65536+b'\n%%EOF\n')
                    # Folders extracted from archives before their names were checked must still list as plain names.
                    for name in STORED_FOLDERS:
                        (app/folder/name).mkdir()
                    for name in STORED_FILES:
                        (app/folder/name).write_bytes(png)
                policy = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; connect-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; report-uri "+prefix+'/_fixture/csp'
                page_source = front.replace('<?php', '<?php header('+json.dumps('Content-Security-Policy-Report-Only: '+policy)+');', 1) if report_only else front
                (app/'index.php').write_text(page_source)
                reporter = 'if($p==='+json.dumps(prefix+'/_fixture/csp')+'){ $b=file_get_contents("php://input",false,null,0,4096); file_put_contents('+json.dumps(str(app/'csp-reports.jsonl'))+',$b."\\n",FILE_APPEND|LOCK_EX); http_response_code(204); exit; }'
                (site/'router.php').write_text('<?php $p=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH); '+(reporter if report_only else '')+' if(is_file(__DIR__.rawurldecode($p)) && !str_ends_with($p,".php")) return false; $_SERVER["SCRIPT_NAME"]='+repr(prefix+'/index.php')+'; $_SERVER["PHP_SELF"]=$_SERVER["SCRIPT_NAME"]; $_SERVER["SCRIPT_FILENAME"]='+repr(str(app/'index.php'))+'; require $_SERVER["SCRIPT_FILENAME"];')
                server_port = port()
                log = (site/'server.log').open('w')
                server = subprocess.Popen(['php', '-d', 'output_buffering='+args.output_buffering, '-S', f'127.0.0.1:{server_port}', '-t', str(site), str(site/'router.php')], stdout=log, stderr=log)
                try:
                    time.sleep(.3)
                    for manager in managers:
                        request(browser+'/goog/cdp/execute', {'cmd': 'Network.enable', 'params': {}})
                        request(browser+'/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Manager-Fixture': 'admin' if manager == 'MediaManager' else 'owner'}}})
                        downloads = site/'downloads'/manager
                        downloads.mkdir(parents=True)
                        request(browser+'/goog/cdp/execute', {'cmd': 'Browser.setDownloadBehavior', 'params': {'behavior': 'allow', 'downloadPath': str(downloads)}})
                        # A real parent field exercises the manager's existing selection callback.
                        url = f'http://127.0.0.1:{server_port}{prefix}/library/{manager}/dialog.php?type=1&field_id=chosen&lang=en_EN'
                        parent = '<meta name="dewawi-csrf-token" content="fixture-token"><div id="messages"></div><div class="edit"><form><input id="chosen" name="image" data-filemanager="'+('media' if manager == 'MediaManager' else 'files')+'"></form></div>'
                        parent += '<script src="'+prefix+'/library/jQuery/'+parent_core+'"></script><script src="'+prefix+'/library/jQuery/datepicker/datepicker.js"></script><script src="'+prefix+'/library/jQuery/jquery.autosize.min.js"></script>'
                        parent += '<script>var baseUrl='+json.dumps(prefix)+',module="items",controller="item",action="edit",id=1,language="en-US",cookiePath=baseUrl;window.pickerSaves=[];window.responsive_filemanager_callback=function(){window.selected=true};jQuery.ajaxTransport("+*",function(options){return {send:function(headers,done){pickerSaves.push({url:options.url,method:options.type,data:options.data,csrf:headers["X-DEWAWI-CSRF"]});done(200,"OK",{text:\'{"ok":true,"saved":true}\'},"Content-Type: application/json");},abort:function(){}};});</script><script src="'+prefix+'/js/global.js"></script>'
                        parent += '<iframe id="manager" style="width:1200px;height:900px" src="'+url+'"></iframe>'
                        (app/'parent.html').write_text(parent)
                        if args.touch:
                            (app/'parent.html').write_text((app/'parent.html').read_text().replace('width:1200px', 'width:100%'))
                        request(browser+'/url', {'url': f'http://127.0.0.1:{server_port}{prefix}/parent.html'})
                        for _ in range(100):
                            if execute('return !!(frames[0] && frames[0].imageEditor && frames[0].document.querySelector(".tui-image-editor-container"));'):
                                break
                            time.sleep(.1)
                        else:
                            raise AssertionError(manager+': editor not initialized: '+execute('return frames[0].document.body.innerText.slice(0,800)'))
                        result = execute('''var done=arguments[arguments.length-1], w=frames[0];
                            w.imageEditor.loadImageFromURL(w.location.origin+'''+json.dumps(prefix+('/media/7/0/7/fixture.png' if manager == 'MediaManager' else '/files/contacts/7/0/7/1/0/10/fixture.png'))+''', 'fixture.png')
                            .then(function(){return w.imageEditor.addShape('rect',{left:0,top:0,width:1,height:1,fill:'#ff0000'});})
                            .then(function(){return w.imageEditor.rotate(90);})
                            .then(function(){done({png:w.imageEditor.toDataURL(),jquery:w.jQuery.fn.jquery,ui:w.jQuery.ui.version,player:typeof w.jQuery.fn.jPlayer,templates:typeof w.tmpl,template:w.tmpl('<b>{%=o.name%}</b>',{name:'Fixture'}),loadImage:typeof w.loadImage,blob:typeof w.HTMLCanvasElement.prototype.toBlob});})
                            .catch(function(e){done({error:String(e),stack:e.stack});});''', True)
                        assert result.get('png', '').startswith('data:image/png;base64,'), result
                        assert result['jquery'] == (override_version or versions[manager][0]) and result['ui'] == versions[manager][1], result
                        assert all(result[k] == 'function' for k in ['player', 'templates', 'loadImage', 'blob']), result
                        assert result['template'] == '<b>Fixture</b>', result
                        listed = execute('var d=frames[0].document;return {names:Array.from(d.querySelectorAll("h4 a.folder-link")).map(a=>a.textContent),data:Array.from(d.querySelectorAll("figure.directory")).map(f=>f.getAttribute("data-name")),injected:d.querySelectorAll("[data-injected],img[src=x]").length}')
                        assert listed['injected'] == 0 and all(name in listed['names'] and name in listed['data'] for name in STORED_FOLDERS), (manager, listed)
                        checks += 1
                        folder = app/('media/7/0/7' if manager == 'MediaManager' else 'files/contacts/7/0/7/1/0/10')
                        # Listing neither renames nor encodes stored names again.
                        assert all((folder/name).is_file() for name in STORED_FILES) and not [n for n in (p.name for p in folder.iterdir()) if '&amp;amp;' in n or '&amp;#' in n or n.endswith('].png')], sorted(p.name for p in folder.iterdir())
                        form = execute('var f=frames[0].jQuery("figure").filter(function(){return this.getAttribute("data-name")==='+json.dumps(RENAMED['from'])+'}).find(".download-form");return {path:f.find("input[name=path]").val(),name:f.find("input[name=name]").val(),token:frames[0].dewawiFileManagerToken}')
                        cookies = '; '.join(c['name']+'='+c['value'] for c in request(browser+'/cookie')['value'])
                        download_request = urllib.request.Request(url.split('dialog.php')[0]+'force_download.php', data=urllib.parse.urlencode({'path': form['path'], 'name': form['name'], 'csrf_token': form['token']}).encode(), headers={'X-Manager-Fixture': 'admin' if manager == 'MediaManager' else 'owner', 'Cookie': cookies})
                        with urllib.request.urlopen(download_request) as response:
                            assert response.read() == png, 'Stored name download failed'
                        script = (ROOT/'tests/security/manager-legacy-names.js').read_text().replace('__STORED__', json.dumps({name: html.unescape(name) for name in STORED_FILES})).replace('__RENAMED__', json.dumps(RENAMED)).replace('__REMOVED__', json.dumps(REMOVED))
                        legacy = execute(script, True)
                        assert not legacy.get('error'), legacy
                        names = {p.name for p in folder.iterdir()}
                        assert RENAMED['stored'] in names and RENAMED['from'] not in names and REMOVED not in names, sorted(names)
                        assert all(name in names for name in STORED_FILES if name not in (RENAMED['from'], REMOVED)), sorted(names)
                        checks += legacy['checks'] + 5
                        print('LEGACY_NAMES:', manager, prefix or '/', json.dumps(legacy), flush=True)
                        if args.touch:
                            assert execute('return frames[0].jQuery.support.touch === true'), 'Touch widgets were not enabled'
                        selection = execute('''var w=frames[0], item=w.jQuery('a.link').filter(function(){return String(w.jQuery(this).attr('data-file')).indexOf('fixture.png')!==-1;}).first();
                            if(!item.length)return false; w.apply_img(item,'chosen'); return !!document.getElementById('chosen').value && window.selected===true;''')
                        assert selection, manager+': image selection failed'
                        picker = execute('return {saves:pickerSaves.length,csrf:pickerSaves.every(r=>r.csrf==="fixture-token"),post:pickerSaves.every(r=>r.method==="POST"),image:pickerSaves.every(r=>/image=/.test(r.data))}')
                        print('PICKER:', manager, prefix or '/', json.dumps(picker), flush=True)
                        assert picker == {'saves': 1, 'csrf': True, 'post': True, 'image': True}, 'Picker value did not reach the parent ERP autosave once with CSRF'
                        workflow = execute((ROOT/'tests/security/manager-workflow.js').read_text(), True)
                        assert not workflow.get('error'), workflow
                        folder = app/('media/7/0/7' if manager == 'MediaManager' else 'files/contacts/7/0/7/1/0/10')
                        data = urllib.parse.urlencode({'path': str(folder.relative_to(app)).split('/', 1)[1]+'/', 'name': 'large.pdf', 'csrf_token': execute('return frames[0].dewawiFileManagerToken')}).encode()
                        cookies = '; '.join(c['name']+'='+c['value'] for c in request(browser+'/cookie')['value'])
                        download_request = urllib.request.Request(url.split('dialog.php')[0]+'force_download.php', data=data, headers={'X-Manager-Fixture': 'admin' if manager == 'MediaManager' else 'owner', 'Cookie': cookies})
                        with urllib.request.urlopen(download_request) as response:
                            assert response.read() == (folder/'large.pdf').read_bytes(), 'Large streamed download changed bytes'
                            assert 'attachment' in response.headers['Content-Disposition'] and 'no-store' in response.headers['Cache-Control']
                            assert response.headers['X-Content-Type-Options'] == 'nosniff'
                        checks += 2
                        assert (folder/'phase3-two.png').is_file() and (folder/'phase3-three.png').is_file() and (folder/'phase3-folder').is_dir()
                        assert (folder/'phase3-copy.png').read_bytes() == (folder/'phase3-two.png').read_bytes()
                        assert not (folder/'phase3-one.png').exists() and not (folder/'phase3-renamed.png').exists()
                        for _ in range(100):
                            if (downloads/'fixture.png').is_file():
                                break
                            time.sleep(.05)
                        assert (downloads/'fixture.png').read_bytes() == png, 'Native authorized download changed bytes'
                        checks += workflow['checks'] + 4
                        print('WORKFLOW:', manager, prefix or '/', json.dumps(workflow), flush=True)
                        warnings = execute('return frames[0].jQuery.migrateWarnings || []')
                        resources = execute('return frames[0].performance.getEntriesByType("resource").map(function(e){return e.name;})')
                        execute('frames[0].location.reload(); return true')
                        for _ in range(100):
                            if execute('return !!(frames[0].jQuery && frames[0].jQuery("a.folder-link[data-file=phase3-folder]").length)'):
                                break
                            time.sleep(.1)
                        warnings += execute('return frames[0].jQuery.migrateWarnings || []')
                        resources += execute('return frames[0].performance.getEntriesByType("resource").map(function(e){return e.name;})')
                        assert execute('var a=frames[0].document.querySelector("a.folder-link[data-file=phase3-folder]");if(!a)return false;a.click();return true'), 'Created folder has no navigation link'
                        for _ in range(100):
                            if execute('return !!(frames[0].jQuery && String(frames[0].jQuery("#fldr_value").val()).endsWith("phase3-folder/"))'):
                                break
                            time.sleep(.1)
                        assert execute('return String(frames[0].jQuery("#fldr_value").val()).endsWith("phase3-folder/")'), 'Folder navigation failed'
                        assert execute('return frames[0].jQuery.fn.jquery') == (override_version or versions[manager][0])
                        checks += 3
                        warnings += execute('return frames[0].jQuery.migrateWarnings || []')
                        resources += execute('return frames[0].performance.getEntriesByType("resource").map(function(e){return e.name;})')
                        parent_window = request(browser+'/window')['value']
                        execute('window.pickerPopup=window.open("about:blank","picker-fixture");return !!pickerPopup')
                        popup_window = next(h for h in request(browser+'/window/handles')['value'] if h != parent_window)
                        request(browser+'/window', {'handle': popup_window})
                        request(browser+'/goog/cdp/execute', {'cmd': 'Network.enable', 'params': {}})
                        request(browser+'/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Manager-Fixture': 'admin' if manager == 'MediaManager' else 'owner'}}})
                        request(browser+'/url', {'url': url+'&popup=1'})
                        for _ in range(100):
                            if execute('return !!window.imageEditor'):
                                break
                            time.sleep(.1)
                        popup = execute('''window.close=function(){window.fixtureClosed=true};
                            var item=jQuery('a.link[data-file="fixture.png"]').first();
                            apply_img(item,'chosen');
                            return {closed:window.fixtureClosed===true,saves:opener.pickerSaves.length,
                                csrf:opener.pickerSaves.every(r=>r.csrf==="fixture-token"),jquery:jQuery.fn.jquery};''')
                        assert popup == {'closed': True, 'saves': 2, 'csrf': True, 'jquery': override_version or versions[manager][0]}, popup
                        warnings += execute('return jQuery.migrateWarnings || []')
                        resources += execute('return performance.getEntriesByType("resource").map(e=>e.name)')
                        popup_logs = request(browser+'/log', {'type': 'browser'})['value']
                        assert not [x for x in popup_logs if x['level'] == 'SEVERE' and not (report_only and 'report-only' in x['message'].lower())], popup_logs
                        with urllib.request.urlopen(urllib.request.Request(browser+'/window', method='DELETE')):
                            pass
                        request(browser+'/window', {'handle': parent_window})
                        checks += 2
                        assert not [u for u in resources if u.startswith(('http:', 'https:')) and not u.startswith(f'http://127.0.0.1:{server_port}/')], resources
                        assert execute('return [...frames[0].document.scripts].filter(s=>/jquery-(?:[0-9]|fixture)/.test(s.src)).length') == 1
                        results.append({'manager': manager, 'prefix': prefix, 'jquery': result['jquery'], 'ui': result['ui'], 'migrate_warnings': warnings})
                        if args.migrate:
                            print('MIGRATE:', json.dumps(results[-1]), flush=True)
                            assert not warnings, warnings
                        logs = request(browser+'/log', {'type': 'browser'})['value']
                        legacy = [x for x in logs if x['source'] == 'violation' and 'unload is not allowed' in x['message']]
                        csp = [x for x in logs if report_only and 'report-only' in x['message'].lower()]
                        assert not [x for x in logs if x['level'] == 'SEVERE' and x not in legacy and x not in csp], logs
                        checks += 8
                        print('PASS:', manager, prefix or '/', 'offline editor, image selection, dependencies and console; legacy jQuery unload notices:', len(legacy), flush=True)
                    if report_only:
                        time.sleep(.3)
                        reports = [json.loads(line)['csp-report'] for line in (app/'csp-reports.jsonl').read_text().splitlines()]
                        assert reports and any(r['blocked-uri'] == 'eval' for r in reports), reports
                        print('CSP_REPORT_ONLY:', json.dumps({'prefix': prefix, 'reports': len(reports), 'directives': sorted({r['effective-directive'] for r in reports}), 'blocked_types': sorted({r['blocked-uri'] for r in reports})}), flush=True)
                except Exception:
                    log.flush()
                    print((site/'server.log').read_text()[-6000:], flush=True)
                    raise
                finally:
                    server.terminate()
                    server.wait(timeout=10)
                    log.close()
            print('PASS:', checks, 'asset integrity and offline manager checks')
        finally:
            group = os.getpgid(driver.pid)
            own_group = group == driver.pid and group != os.getpgrp()
            if own_group:
                os.killpg(group, signal.SIGTERM)
            else:
                driver.terminate()
            driver.wait(timeout=10)
            if own_group:
                try:
                    os.killpg(group, signal.SIGKILL)  # a browser that outlived chromedriver
                except ProcessLookupError:
                    pass
            driver_log.close()
            if args.report:
                args.report.write_text(json.dumps(results, indent=2))


if __name__ == '__main__':
    main()
