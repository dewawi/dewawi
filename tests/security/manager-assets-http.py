"""Render both real managers offline, using the existing isolated HTTP security fixture."""
import ast
import base64
import hashlib
import json
from pathlib import Path
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request
import urllib.error

ROOT = Path(__file__).resolve().parents[2]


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
    report_only = '--csp-report-only' in sys.argv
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
        driver = subprocess.Popen(['chromedriver', '--port='+str(driver_port)], stdout=driver_log, stderr=driver_log)
        endpoint = f'http://127.0.0.1:{driver_port}'
        try:
            for _ in range(100):
                try:
                    request(endpoint+'/status')
                    break
                except OSError:
                    time.sleep(.05)
            capabilities = {'capabilities': {'alwaysMatch': {'browserName': 'chrome', 'goog:chromeOptions': {'binary': shutil.which('chromium'), 'args': ['--headless', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1']}, 'goog:loggingPrefs': {'performance': 'ALL', 'browser': 'ALL'}}}}
            session = request(endpoint+'/session', capabilities)['value']['sessionId']
            browser = endpoint+'/session/'+session

            def execute(script, asynchronous=False):
                return request(browser+('/execute/async' if asynchronous else '/execute/sync'), {'script': script, 'args': []})['value']

            for prefix in ['', '/erp']:
                site = work/('root' if not prefix else 'nested')
                app = site/prefix.lstrip('/')
                app.mkdir(parents=True)
                for name in ['FileManager', 'MediaManager', 'ManagerAssets']:
                    shutil.copytree(ROOT/'library'/name, app/'library'/name)
                (app/'library/jQuery').mkdir()
                shutil.copyfile(ROOT/'library/jQuery/jquery-1.12.4.min.js', app/'library/jQuery/jquery-1.12.4.min.js')
                (app/'js').mkdir()
                shutil.copyfile(ROOT/'js/filemanager.js', app/'js/filemanager.js')
                (app/'session').mkdir()
                (app/'cache').mkdir()
                png = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j8e0AAAAASUVORK5CYII=')
                for folder in ['files/contacts/7/0/7/1/0/10', 'media/7/0/7']:
                    (app/folder).mkdir(parents=True)
                    (app/folder/'fixture.png').write_bytes(png)
                policy = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; connect-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; report-uri "+prefix+'/_fixture/csp'
                page_source = front.replace('<?php', '<?php header('+json.dumps('Content-Security-Policy-Report-Only: '+policy)+');', 1) if report_only else front
                (app/'index.php').write_text(page_source)
                reporter = 'if($p==='+json.dumps(prefix+'/_fixture/csp')+'){ $b=file_get_contents("php://input",false,null,0,4096); file_put_contents('+json.dumps(str(app/'csp-reports.jsonl'))+',$b."\\n",FILE_APPEND|LOCK_EX); http_response_code(204); exit; }'
                (site/'router.php').write_text('<?php $p=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH); '+(reporter if report_only else '')+' if(is_file(__DIR__.$p) && !str_ends_with($p,".php")) return false; $_SERVER["SCRIPT_NAME"]='+repr(prefix+'/index.php')+'; $_SERVER["PHP_SELF"]=$_SERVER["SCRIPT_NAME"]; $_SERVER["SCRIPT_FILENAME"]='+repr(str(app/'index.php'))+'; require $_SERVER["SCRIPT_FILENAME"];')
                server_port = port()
                log = (site/'server.log').open('w')
                server = subprocess.Popen(['php', '-S', f'127.0.0.1:{server_port}', '-t', str(site), str(site/'router.php')], stdout=log, stderr=log)
                try:
                    time.sleep(.3)
                    for manager in ['FileManager', 'MediaManager']:
                        request(browser+'/goog/cdp/execute', {'cmd': 'Network.enable', 'params': {}})
                        request(browser+'/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Manager-Fixture': 'admin' if manager == 'MediaManager' else 'owner'}}})
                        # A real parent field exercises the manager's existing selection callback.
                        url = f'http://127.0.0.1:{server_port}{prefix}/library/{manager}/dialog.php?type=1&field_id=chosen&lang=en_EN'
                        (app/'parent.html').write_text('<input id="chosen"><script src="'+prefix+'/library/jQuery/jquery-1.12.4.min.js"></script><script>window.responsive_filemanager_callback=function(){window.selected=true};</script><iframe id="manager" style="width:1200px;height:900px" src="'+url+'"></iframe>')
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
                        assert result['jquery'] == '1.12.4' and result['ui'] == '1.12.1', result
                        assert all(result[k] == 'function' for k in ['player', 'templates', 'loadImage', 'blob']), result
                        assert result['template'] == '<b>Fixture</b>', result
                        selection = execute('''var w=frames[0], item=w.jQuery('a.link').filter(function(){return String(w.jQuery(this).attr('data-file')).indexOf('fixture.png')!==-1;}).first();
                            if(!item.length)return false; w.apply_img(item,'chosen'); return !!document.getElementById('chosen').value && window.selected===true;''')
                        assert selection, manager+': image selection failed'
                        resources = execute('return frames[0].performance.getEntriesByType("resource").map(function(e){return e.name;})')
                        assert not [u for u in resources if u.startswith(('http:', 'https:')) and not u.startswith(f'http://127.0.0.1:{server_port}/')], resources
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
                finally:
                    server.terminate()
                    server.wait(timeout=10)
                    log.close()
            print('PASS:', checks, 'asset integrity and offline manager checks')
        finally:
            driver.terminate()
            driver.wait(timeout=10)
            driver_log.close()


if __name__ == '__main__':
    main()
