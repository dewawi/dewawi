"""Exercise both real manager HTML editors with local PHP, files and real browser engines."""
import argparse
import ast
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time
import urllib.request
import urllib.error
import urllib.parse

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

ROOT = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--browser', choices=['chromium', 'firefox', 'webkit'], default='chromium')
parser.add_argument('--driver', type=Path)
parser.add_argument('--report', type=Path, required=True)
args = parser.parse_args()
spec = importlib.util.spec_from_file_location('manager_browser', ROOT/'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)
# Reuse the existing cross-engine driver without running that module's fixtures.
source = ast.parse((ROOT/'tests/ui/jquery-migration.py').read_text())
node = next(n for n in source.body if isinstance(n, ast.ClassDef) and n.name == 'AlternativeDriver')
exec(compile(ast.Module(body=[node], type_ignores=[]), 'existing-jquery-driver', 'exec'))
source = ast.parse((ROOT/'tests/security/configuration-http.py').read_text())
assignment = next(n for n in source.body if isinstance(n, ast.Assign) and any(isinstance(t, ast.Name) and t.id == 'front' for t in n.targets))
front = ast.literal_eval(assignment.value.func.value).replace('ROOT_PATH', repr(str(ROOT)))
front = front.replace("$_SERVER['HTTP_X_MANAGER_FIXTURE'] ?? 'guest'", "$_SERVER['HTTP_X_MANAGER_FIXTURE'] ?? ($_COOKIE['editor_fixture_mode'] ?? 'guest')")
front = front.replace("$_SERVER['HTTP_X_MANAGER_FIXTURE'] ?? ''", "$_SERVER['HTTP_X_MANAGER_FIXTURE'] ?? ($_COOKIE['editor_fixture_mode'] ?? '')")
trace = '''if (($_GET['action'] ?? '') === 'save_text_file') { file_put_contents(__DIR__.'/editor-attempts.log', "attempt\\n", FILE_APPEND | LOCK_EX); if (!empty($_COOKIE['editor_fixture_delay'])) usleep(400000); }'''
front = front.replace('<?php', '<?php '+trace, 1)
results = []
checks = 0

def check(value, message):
    global checks
    checks += 1
    if not value:
        raise AssertionError(message)


def local_post(url, fields, mode='admin', token='a'*64):
    req = urllib.request.Request(url, data=urllib.parse.urlencode(fields).encode(), headers={'X-Manager-Fixture': mode, 'X-CSRF-Token': token})
    try:
        with urllib.request.urlopen(req, timeout=10) as response:
            return response.status, response.read()
    except urllib.error.HTTPError as error:
        return error.code, error.read()


driver = None
try:
    driver = browser.WebDriver() if args.browser == 'chromium' else AlternativeDriver()
    with tempfile.TemporaryDirectory(prefix='dewawi-manager-editor-') as directory:
        work = Path(directory)
        for prefix in ['', '/erp']:
            site = work/('root' if not prefix else 'nested')
            app = site/prefix.lstrip('/')
            app.mkdir(parents=True)
            for name in ['FileManager', 'MediaManager', 'ManagerAssets', 'TinyMCE']:
                shutil.copytree(ROOT/'library'/name, app/'library'/name)
            (app/'library/jQuery').mkdir()
            shutil.copyfile(ROOT/'library/jQuery/jquery-4.1.0.min.js', app/'library/jQuery/jquery-4.1.0.min.js')
            (app/'js').mkdir()
            for name in ['editor.js', 'filemanager.js']:
                shutil.copyfile(ROOT/'js'/name, app/'js'/name)
            (app/'session').mkdir()
            (app/'cache').mkdir()
            (app/'fixture.html').write_text('<!doctype html><title>Isolated manager editor</title>')
            error_capture = '<script>window.fixtureErrors=[];addEventListener("error",function(e){if(e.message)fixtureErrors.push(e.error&&e.error.stack||e.message)});addEventListener("unhandledrejection",function(e){fixtureErrors.push(String(e.reason))});</script>'
            for manager in ['FileManager', 'MediaManager']:
                file = app/'library'/manager/'dialog.php'
                file.write_text(file.read_text().replace('<head>', '<head>'+error_capture, 1))
            (app/'index.php').write_text(front)
            (site/'router.php').write_text('<?php $p=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH); if(is_file(__DIR__.$p) && !str_ends_with($p,".php")) return false; $_SERVER["SCRIPT_NAME"]='+repr(prefix+'/index.php')+'; $_SERVER["PHP_SELF"]=$_SERVER["SCRIPT_NAME"]; $_SERVER["SCRIPT_FILENAME"]='+repr(str(app/'index.php'))+'; require $_SERVER["SCRIPT_FILENAME"];')
            server_port = browser.free_port()
            origin = f'http://127.0.0.1:{server_port}'
            log = (site/'php.log').open('w')
            server = subprocess.Popen(['php', '-d', 'output_buffering=0', '-S', f'127.0.0.1:{server_port}', '-t', str(site), str(site/'router.php')], stdout=log, stderr=log)
            try:
                time.sleep(.3)
                for manager in ['FileManager', 'MediaManager']:
                    start_checks = checks
                    folder = 'contacts/7/0/7/1/0/10' if manager == 'FileManager' else '7/0/7'
                    base = app/('files' if manager == 'FileManager' else 'media')/folder
                    base.mkdir(parents=True, exist_ok=True)
                    original = '<p class="keep">Original \\path ä 日本語</p>\n'
                    full = '<!doctype html>\n<html><head><title>Retained</title></head><body><p>Full \\document</p></body></html>\n'
                    for name, content in [('fragment.html', original), ('document.html', full), ('plain.txt', 'Plain \\source\n')]:
                        (base/name).write_text(content)
                    driver.navigate(origin+prefix+'/fixture.html')
                    driver.add_cookie('editor_fixture_mode', 'owner' if manager == 'FileManager' else 'admin')
                    driver.command('DELETE', '/cookie/editor_fixture_delay')
                    endpoint = origin+prefix+'/library/'+manager+'/'
                    language = 'en_EN' if not prefix else 'de'
                    driver.navigate(endpoint+'dialog.php?type=0&popup=1&lang='+language)
                    driver.wait("return !!(window.dewawiSaveTextFile && window.DewawiEditor && document.querySelector('figure[data-name=\"fragment.html\"]'))", timeout=20)
                    check(not driver.execute('return !!window.tinymce'), 'Manager loaded TinyMCE without a fragment editor')

                    def open_file(name, rich):
                        driver.execute('''var figure=document.querySelector('figure[data-name="'''+name+'''"]');figure.scrollIntoView();var rect=figure.getBoundingClientRect();jQuery(figure).trigger(jQuery.Event('contextmenu',{pageX:rect.left+10,pageY:rect.top+10}));''')
                        driver.wait('return jQuery(".context-menu-item:visible").filter(function(){return jQuery(this).text().trim()===jQuery("#lang_edit_file").val()}).length===1', timeout=10)
                        driver.execute('jQuery(".context-menu-item:visible").filter(function(){return jQuery(this).text().trim()===jQuery("#lang_edit_file").val()}).trigger("mouseup")')
                        driver.wait('return !!document.getElementById("textfile_edit_area")', timeout=10)
                        if rich:
                            driver.wait('return !!(window.tinymce&&tinymce.get("textfile_edit_area")&&tinymce.get("textfile_edit_area").initialized&&!document.getElementById("textfile_edit_area").hasAttribute("data-dewawi-editor-loading"))', timeout=15)
                        else:
                            check(not driver.execute('return !!(window.tinymce&&tinymce.get("textfile_edit_area"))'), 'Raw source was converted to fragment editor')

                    def click_save():
                        driver.execute('document.getElementById("textfile_edit_area").closest(".modal").querySelector(".modal-footer .btn-inverse").click()')

                    def close_alert():
                        driver.execute('jQuery(".modal").last().modal("hide")')
                        time.sleep(.4)

                    open_file('fragment.html', True)
                    check(driver.execute('return tinymce.majorVersion+"."+tinymce.minorVersion') == '8.11.1', 'Manager editor version')
                    check(driver.execute('return tinymce.get("textfile_edit_area").options.get("license_key")') == 'gpl', 'Manager GPL setting')
                    check(driver.execute('return tinymce.get("textfile_edit_area").translate("Bold")') == ('Bold' if not prefix else 'Fett'), 'Manager language')
                    driver.execute('tinymce.get("textfile_edit_area").execCommand("mceCodeEditor")')
                    driver.wait('return !!document.querySelector(".tox-dialog textarea")', timeout=10)
                    driver.execute('document.querySelector(".tox-dialog textarea").focus()')
                    check(driver.execute('return document.activeElement===document.querySelector(".tox-dialog textarea")'), 'Bootstrap trapped the source dialog focus: '+repr(driver.execute('return {active:document.activeElement.outerHTML.slice(0,300),dialog:!!document.querySelector(".tox-dialog")}')))
                    driver.execute('var e=tinymce.get("textfile_edit_area");[...document.querySelectorAll(".tox-dialog button")].find(b=>b.textContent.trim()===e.translate("Cancel")).click()')
                    driver.wait('return !document.querySelector(".tox-dialog")', timeout=10)
                    initial_frame_resources = driver.execute('return [...document.querySelectorAll("iframe")].flatMap(f=>f.contentWindow.performance.getEntriesByType("resource").map(e=>({url:e.name,bytes:e.encodedBodySize,transfer:e.transferSize})))')
                    check((base/'fragment.html').read_text() == original, 'Opening fragment changed file')
                    check(driver.execute('return document.getElementById("textfile_edit_area").value') == original, 'Opening stripped backslashes or normalized file')
                    click_save()
                    driver.wait('return !document.getElementById("textfile_edit_area")', timeout=10)
                    check((base/'fragment.html').read_text() == original, 'Saving untouched fragment normalized stored bytes')
                    close_alert()
                    open_file('fragment.html', True)
                    driver.execute('tinymce.get("textfile_edit_area").execCommand("mceCodeEditor")')
                    driver.wait('return !!document.querySelector(".tox-dialog textarea")', timeout=10)
                    driver.execute('var e=tinymce.get("textfile_edit_area"),source=document.querySelector(".tox-dialog textarea");source.value="<p><strong>Changed ä</strong></p>";source.dispatchEvent(new Event("input",{bubbles:true}));[...document.querySelectorAll(".tox-dialog button")].find(b=>b.textContent.trim()===e.translate("Save")).click()')
                    driver.wait('return !document.querySelector(".tox-dialog")', timeout=10)
                    check(driver.execute('return tinymce.get("textfile_edit_area").getBody().textContent').strip() == 'Changed ä', 'Source dialog did not update actual manager editor')
                    time.sleep(1.15)
                    check((base/'fragment.html').read_text() == original, 'Manager fragment autosaved')
                    check(driver.execute('return tinymce.get("textfile_edit_area").isDirty()'), 'Explicit editor not dirty before save')
                    driver.execute('window.fixtureBadToken=true;jQuery.ajaxPrefilter(function(options,original,xhr){if(window.fixtureBadToken&&options.url.indexOf("save_text_file")!==-1)xhr.setRequestHeader("X-CSRF-Token","invalid")})')
                    click_save()
                    driver.wait('return !!document.querySelector("#textfile_edit_area[data-autosave-unsaved]:not([aria-busy])")', timeout=10)
                    check((base/'fragment.html').read_text() == original, 'Rejected CSRF changed file')
                    check(driver.execute('return tinymce.get("textfile_edit_area").isDirty()'), 'Rejected manager save cleared dirty state')
                    check(driver.execute('return !!document.querySelector("[data-file-save-status][role=alert]")'), 'Rejected save has no inline error')
                    driver.execute('window.fixtureBadToken=false')
                    (base/'fragment.html').chmod(0o444)
                    click_save()
                    driver.wait('return !!document.querySelector("#textfile_edit_area[data-autosave-unsaved]:not([aria-busy])")', timeout=10)
                    check((base/'fragment.html').read_text() == original, 'Unwritable file changed')
                    check(driver.execute('return tinymce.get("textfile_edit_area").isDirty()'), 'HTTP-200 write error marked saved')
                    (base/'fragment.html').chmod(0o644)
                    check(driver.execute('return !!document.querySelector("[data-file-save-status][role=alert]")'), 'Write error has no inline status')
                    driver.add_cookie('editor_fixture_delay', 'yes')
                    attempts = app/'editor-attempts.log'
                    count_before = len(attempts.read_text().splitlines())
                    click_save();click_save()
                    driver.execute('var e=tinymce.get("textfile_edit_area");e.setContent("<p>Latest pending value</p>");e.dispatch("input")')
                    driver.wait('return !!document.querySelector("#textfile_edit_area[data-autosave-unsaved]:not([aria-busy])")', timeout=10)
                    check(len(attempts.read_text().splitlines()) == count_before+1, 'Duplicate explicit manager requests')
                    check((base/'fragment.html').read_text() == '<p><strong>Changed &auml;</strong></p>', 'Server did not persist submitted snapshot')
                    check(driver.execute('return tinymce.get("textfile_edit_area").isDirty()'), 'Older response cleared newer input')
                    check(driver.execute('return document.querySelector("[data-file-save-status]").textContent') in ['Newer changes have not been saved yet.', 'Neuere Änderungen sind noch nicht gespeichert.'], 'Newer unsaved value not explained')
                    driver.command('DELETE', '/cookie/editor_fixture_delay')
                    click_save();driver.wait('return !document.getElementById("textfile_edit_area")', timeout=10)
                    check((base/'fragment.html').read_text() == '<p>Latest pending value</p>', 'Latest explicit manager value not saved')
                    close_alert()
                    open_file('fragment.html', True)
                    driver.execute('var e=tinymce.get("textfile_edit_area");e.setContent("<p>Cancel pending</p>");e.dispatch("input");jQuery(document.getElementById("textfile_edit_area").closest(".modal")).modal("hide")')
                    driver.wait('return !document.getElementById("textfile_edit_area")', timeout=10)
                    time.sleep(1.1)
                    check((base/'fragment.html').read_text() == '<p>Latest pending value</p>', 'Cancel wrote pending content')
                    open_file('document.html', False)
                    check(driver.execute('return document.getElementById("textfile_edit_area").value') == full, 'Complete document source lost')
                    click_save();driver.wait('return !document.getElementById("textfile_edit_area")', timeout=10)
                    check((base/'document.html').read_text() == full, 'Full document headers or backslashes changed')
                    close_alert()
                    open_file('plain.txt', False)
                    driver.execute('document.getElementById("textfile_edit_area").value="Plain changed \\\\path"')
                    click_save();driver.wait('return !document.getElementById("textfile_edit_area")', timeout=10)
                    check((base/'plain.txt').read_text() == 'Plain changed \\path', 'Plain text workflow changed')
                    close_alert()
                    for mode, path, token in [('guest', folder+'/fragment.html', 'a'*64), ('readonly', folder+'/fragment.html', 'a'*64), ('switched', folder+'/fragment.html', 'a'*64), ('foreign', folder+'/fragment.html', 'a'*64), ('owner' if manager == 'FileManager' else 'admin', '../foreign.html', 'a'*64), ('owner' if manager == 'FileManager' else 'admin', folder+'/fragment.html', 'wrong')]:
                        status, body = local_post(endpoint+'execute.php?action=save_text_file', {'path': path, 'new_content': 'Denied'}, mode, token)
                        check(status == 403, 'Manager HTML auth/scope/CSRF negative case accepted: '+repr((mode,path,status,body[:160])))
                    check((base/'fragment.html').read_text() == '<p>Latest pending value</p>', 'Denied request mutated existing fragment')
                    resources = driver.execute('return performance.getEntriesByType("resource").map(e=>({url:e.name,bytes:e.encodedBodySize,transfer:e.transferSize}))')
                    frame_resources = driver.execute('return [...document.querySelectorAll("iframe")].flatMap(f=>f.contentWindow.performance.getEntriesByType("resource").map(e=>({url:e.name,bytes:e.encodedBodySize,transfer:e.transferSize})))')
                    check(all(not r['url'].startswith(('http:', 'https:')) or r['url'].startswith(origin+'/') for r in resources+frame_resources), 'External manager editor request')
                    check(not driver.execute('return !!window.ClassicEditor'), 'CKEditor still present')
                    errors = driver.execute('return window.fixtureErrors')
                    check(not errors, errors)
                    check(len([r for r in resources if '/TinyMCE/tinymce.min.js' in r['url']]) == 1, 'Repeated manager core loading')
                    for name in ['source.html', 'license.md', 'COPYING.GPL3.txt', 'source/tinymce-source-8.11.1.tar.gz', 'source/dompurify-source-3.5.0.tar.gz', 'source/dewawi-editor-integration.tar.gz']:
                        with urllib.request.urlopen(origin+prefix+'/library/TinyMCE/'+name, timeout=10) as response:
                            downloaded = response.read()
                        check(hashlib.sha256(downloaded).digest() == hashlib.sha256((app/'library/TinyMCE'/name).read_bytes()).digest(), 'Local license/source download differs: '+name)
                    results.append({'manager': manager, 'prefix': prefix, 'browser': args.browser, 'checks': checks-start_checks, 'errors': errors, 'resources': resources, 'frame_resources': frame_resources, 'initial_frame_resources': initial_frame_resources})
                    print('PASS:', manager, prefix or '/', checks-start_checks, 'real HTML/source/explicit-save/CSRF/scope checks', flush=True)
            except Exception:
                print('PHP diagnostics:', (site/'php.log').read_text()[-1600:], flush=True)
                try:
                    print('Browser diagnostics:', driver.execute('return {text:document.body.innerText.slice(0,600),errors:window.fixtureErrors}'), flush=True)
                except Exception:
                    pass
                raise
            finally:
                server.terminate();server.wait(timeout=10);log.close()
except urllib.error.HTTPError as error:
    raise RuntimeError(error.read().decode()) from error
finally:
    if driver:
        driver.close()
    args.report.write_text(json.dumps({'checks': checks, 'results': results}, indent=2)+'\n')
print('PASS:', checks, 'manager editor checks across both managers and base paths')
