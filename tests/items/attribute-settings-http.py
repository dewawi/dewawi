#!/usr/bin/env python3
"""Comparison and visibility of item attributes on the item edit page through the real front controller, with an isolated
MariaDB and site copy: grouped display at 1280 and 390 px, saving level, group level, key, unit, reference condition and
source, refused number type, unit and reference without key, and a reader without access, also to the template page. DEWAWI_SHOTS=<dir> keeps screenshots and the measurements."""

from pathlib import Path
import atexit
import base64
import importlib.util
import http.client
import json
import os
import re
import shutil
import signal
import socket
import subprocess
import tempfile
import time
from urllib.parse import urlencode

# Stopping the run (SIGTERM) ends the script like Ctrl+C, so the cleanup below still runs.
signal.signal(signal.SIGTERM, signal.default_int_handler)

repository = Path(__file__).resolve().parents[2]
DATABASE = "dewawi_item_attribute_settings_test"

# A fresh installation (structure.sql, data.sql with its administrator) in a MariaDB server of this run, served from a
# site copy whose configs/database.ini names that server; the configuration of the checkout is never read.
work = Path(tempfile.mkdtemp(prefix="dewawi-item-attribute-settings-"))
sock = str(work / "mysql.sock")
database = None


def cleanup():
    if database and database.poll() is None:
        database.terminate()
        database.wait(timeout=60)
    shutil.rmtree(work, ignore_errors=True)


atexit.register(cleanup)
subprocess.run(["mariadb-install-db", "--no-defaults", "--datadir=" + str(work / "data"), "--tmpdir=" + str(work),
                "--auth-root-authentication-method=normal", "--skip-test-db"], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
database = subprocess.Popen(["mariadbd", "--no-defaults", "--datadir=" + str(work / "data"), "--socket=" + sock, "--skip-networking",
                             "--tmpdir=" + str(work), "--pid-file=" + str(work / "server.pid"), "--log-error=" + str(work / "server.log"),
                             "--innodb-buffer-pool-size=32M", "--innodb-log-file-size=8M"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
for _ in range(100):
    if database.poll() is not None:
        raise RuntimeError((work / "server.log").read_text())
    if subprocess.run(["mariadb-admin", "--no-defaults", "--socket=" + sock, "--user=root", "ping"], capture_output=True).returncode == 0:
        break
    time.sleep(0.1)
else:
    raise RuntimeError("The isolated MariaDB server did not start")
client = ["mariadb", "--no-defaults", "--socket=" + sock, "--user=root", "--default-character-set=utf8mb4"]
subprocess.run(client + ["-e", f"CREATE DATABASE {DATABASE} CHARACTER SET utf8mb4"], check=True)
for name in ["structure.sql", "data.sql"]:
    with open(repository / "install/config" / name, "rb") as sql_file:
        subprocess.run(client + [DATABASE], stdin=sql_file, check=True)
# The administrator of data.sql still has the default password, whose sessions are sent to the password change first.
password = subprocess.run(["php", "-r", "echo password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);"], check=True, capture_output=True, text=True).stdout
subprocess.run(client + [DATABASE, "-e", f"UPDATE user SET password = '{password}' WHERE admin = 1"], check=True)

root = work / "site"
for folder in ["cache", "session", "logs", "files", "media", "configs"]:
    (root / folder).mkdir(parents=True)
for name in ["application", "library", "languages", "templates", "js", "css", "images"]:
    (root / name).symlink_to(repository / name, target_is_directory=True)
for name in ["application.ini", "version.php"]:
    (root / "configs" / name).symlink_to(repository / "configs" / name)
shutil.copy(repository / "index.php", root / "index.php")
# The browser loads scripts and styles as files; every other request goes through the real front controller.
(root / "router.php").write_text("<?php\n$file = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
                                 "if (preg_match('#^/(js|css|images|library)/#', $_SERVER['REQUEST_URI']) && is_file($file)) return false;\nrequire __DIR__ . '/index.php';\n")
(root / "configs/database.ini").write_text("[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\n"
                                           "resources.db.params.username = root\nresources.db.params.password = \"\"\n"
                                           f"resources.db.params.dbname = {DATABASE}\nresources.db.params.charset = utf8mb4\n")
php = [os.environ.get("PHP_BINARY", "php"), "-d", "pdo_mysql.default_socket=" + sock, "-d", "mysqli.default_socket=" + sock]

session_script = r'''<?php
define('BASE_PATH', ROOT_PATH);
define('APPLICATION_PATH', BASE_PATH . '/application');
set_include_path(BASE_PATH . '/library' . PATH_SEPARATOR . get_include_path());
require_once 'Zend/Application.php';
$application = new Zend_Application('production', [
    'config' => [BASE_PATH . '/configs/application.ini', BASE_PATH . '/configs/database.ini'],
]);
$bootstrap = $application->getBootstrap();
$bootstrap->bootstrap('db');
$db = $bootstrap->getResource('db');
$user = $db->fetchRow(
    'SELECT u.id, u.clientid FROM user u '
    . 'INNER JOIN client c ON c.id = u.clientid AND c.deleted = 0 '
    . 'WHERE u.admin = 1 AND u.activated = 1 AND u.deleted = 0 '
    . 'ORDER BY u.id ASC LIMIT 1'
);
if (!$user) {
    fwrite(STDERR, "No active administrator is available for the HTTP integration test.\n");
    exit(77);
}
$bootstrap->bootstrap('DeecSession');
Zend_Session::start();
$sessionId = Zend_Session::getId();
$auth = Zend_Auth::getInstance();
$auth->setStorage(new Zend_Auth_Storage_Session());
$auth->getStorage()->write((object)[
    'id' => (int)$user['id'],
    'clientid' => (int)$user['clientid'],
    'language' => 'de_DE',
]);
$_SESSION[DEEC_Session::REMEMBER_KEY] = false;
session_write_close();
echo json_encode([
    'session_id' => $sessionId,
]);
'''.replace("ROOT_PATH", "'" + str(root).replace("'", "\\'") + "'")


checks = 0


def verify(condition, message):
    global checks
    if not condition:
        raise RuntimeError(message)
    checks += 1


session = subprocess.run(
    [*php, "-r", session_script.removeprefix("<?php\n")],
    cwd=root,
    text=True,
    capture_output=True,
    timeout=60,
)
if session.returncode == 77:
    raise SystemExit("SKIP: " + session.stderr.strip())
verify(session.returncode == 0, session.stderr or "Unable to create the integration session")
session_data = json.loads(session.stdout)
session_id = session_data.get("session_id", "")
verify(session_id, "The integration session has no ID")

with socket.socket() as listener:
    listener.bind(("127.0.0.1", 0))
    port = listener.getsockname()[1]

# The server log goes to a file: a pipe read only at the end fills after a few hundred requests and blocks the server.
server_log = open(work / "php-server.log", "w")
server = subprocess.Popen(
    [*php, "-d", "opcache.enable_cli=0", "-S", f"127.0.0.1:{port}", "router.php"],
    cwd=root,
    stdout=subprocess.DEVNULL,
    stderr=server_log,
    start_new_session=True,
)


# The session token of the pages, which global.js sends with every POST, as the browser does.
csrf_token = ""
location = ""


def request(path, data=None, ajax=False, expected=200):
    global csrf_token, location
    headers = {"Cookie": "PHPSESSID=" + session_id}
    body = None
    method = "GET"
    if data is not None:
        method = "POST"
        body = urlencode(data)
        headers["Content-Type"] = "application/x-www-form-urlencoded"
        headers["X-DEWAWI-CSRF"] = csrf_token
    if ajax:
        headers["X-Requested-With"] = "XMLHttpRequest"
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=60)
    connection.request(method, path, body=body, headers=headers)
    response = connection.getresponse()
    content = response.read().decode("utf-8", "replace")
    status = response.status
    location = response.getheader("Location", "")
    connection.close()
    error = re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", content)).strip()
    verify(expected is None or status == expected, f"{path} returned HTTP {status}: {error[:2000]}")
    if token := re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', content):
        csrf_token = token.group(1)
    return content



spec = importlib.util.spec_from_file_location("master_data_browser", repository / "tests/site/accessibility-http.py")
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)


def sql(query):
    return subprocess.run(client + [DATABASE, "-N", "-B", "-e", query], check=True, capture_output=True, text=True).stdout.strip()


def created(path):
    request(path, {}, expected=302)
    found = re.search(r"/id/(\d+)", location)
    verify(found, f"{path} did not open the new record: {location}")
    return int(found.group(1))


def save(path, values):
    return json.loads(request(path, values, ajax=True))


try:
    for _ in range(100):
        if server.poll() is not None:
            raise RuntimeError((work / "php-server.log").read_text() or "The local PHP server stopped during startup")
        try:
            with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                break
        except OSError:
            time.sleep(0.05)
    else:
        raise RuntimeError("The local PHP server did not start")

    client_id = int(sql("SELECT clientid FROM user WHERE admin = 1 ORDER BY id LIMIT 1"))
    request("/admin")
    item = created("/items/item/add")
    request(f"/items/item/edit/id/{item}")
    save(f"/items/item/edit/id/{item}", {"title": "Verflüssigungssatz KV-001", "sku": "ATR-001"})
    other = created("/items/item/add")
    request(f"/items/item/edit/id/{other}")
    save(f"/items/item/edit/id/{other}", {"title": "Verflüssigungssatz KV-002", "sku": "ATR-002"})
    now = "NOW()"
    sql(f"INSERT INTO itematrset (parentid, title, ordering, clientid, created, visibility) VALUES ({item}, 'Leistungsdaten', 1, {client_id}, {now}, NULL), ({item}, 'Interne Kalkulation', 2, {client_id}, {now}, 'internal')")
    perf, calc = [int(x) for x in sql(f"SELECT id FROM itematrset WHERE parentid = {item} ORDER BY ordering").split()]
    sql(f"""INSERT INTO itematr (parentid, atrsetid, title, value, description, uom, ordering, clientid, created, visibility) VALUES
        ({item}, {perf}, 'Kälteleistung', '12.5', '12,5 kW bei -10 °C / 32 °C', 'kW', 1, {client_id}, {now}, 'public'),
        ({item}, {perf}, 'Schalldruckpegel in 10 m Entfernung bei Volllast', '38', '38 dB(A)', 'dB(A)', 2, {client_id}, {now}, NULL),
        ({item}, {perf}, 'Kältemittel', 'R290', 'R290', NULL, 3, {client_id}, {now}, NULL),
        ({item}, {calc}, 'Einkaufsnotiz', 'Rahmenvertrag 2026', 'Rahmenvertrag 2026', NULL, 1, {client_id}, {now}, 'public'),
        ({item}, 0, 'Farbe', 'RAL 7035', 'RAL 7035', NULL, 1, {client_id}, {now}, 'documents'),
        ({item}, 0, 'Gewicht', '42', '', 'kg', 2, {client_id}, {now}, NULL),
        ({other}, 0, 'Kälteleistung', '9', '9 kW', 'kW', 1, {client_id}, {now}, NULL)""")
    sql(f"UPDATE itematr SET attrkey = 'cooling_capacity' WHERE parentid = {other}")
    # A number without a unit: the page hints that it cannot be compared, it is no error.
    sql(f"INSERT INTO itematr (parentid, atrsetid, title, value, description, uom, ordering, clientid, created, datatype) VALUES ({item}, {perf}, 'Nennstrom', '16', '', NULL, 4, {client_id}, {now}, 'number')")
    current = int(sql(f"SELECT id FROM itematr WHERE parentid = {item} AND title = 'Nennstrom'"))
    refrigerant = int(sql(f"SELECT id FROM itematr WHERE parentid = {item} AND title = 'Kältemittel'"))
    # Two reference conditions of the tenant and an approved technical revision of the item as source.
    sql(f"""INSERT INTO itematrcondition (clientid, conditionkey, revision, kind, title, basis, parameters_json, created, createdby) VALUES
        ({client_id}, 'a35_w7', 1, 'rating_point_air_water', 'Kühlen A35/W7', 'EN 14511', '{{"mode":"cooling","air_in":"35","water_out":"7"}}', {now}, 1),
        ({client_id}, 'supply_400', 1, 'electrical_supply', 'Netz 400 V', NULL, '{{"voltage":"400","phases":"3","frequency":"50"}}', {now}, 1)""")
    point = int(sql(f"SELECT id FROM itematrcondition WHERE conditionkey = 'a35_w7'"))
    # Sources need the right to see technical data, which the administrator of data.sql does not have yet.
    sql("""UPDATE permission SET items = JSON_SET(items, '$.technicaldataset', JSON_ARRAY('view')) WHERE userid = 1""")
    zero = "0" * 64
    sql(f"""INSERT INTO technicaldataset (clientid, dataset_key, revision, dataset_type, schema_version, manufacturer_name, source_json, payload_json, payload_sha256, status, created, createdby)
        VALUES ({client_id}, 'kv001_rating', 1, 'compressor_polynomial', 1, 'Beispiel GmbH', '{{}}', '{{}}', '{zero}', 'approved', {now}, 1)""")
    dataset = int(sql("SELECT id FROM technicaldataset WHERE dataset_key = 'kv001_rating'"))
    sql(f"""INSERT INTO itemtechnicalprofile (clientid, profile_key, revision, itemid, datasetid, role, binding_json, binding_sha256, status, created, createdby)
        VALUES ({client_id}, 'kv001', 1, {item}, {dataset}, 'compressor', '{{}}', '{zero}', 'approved', {now}, 1)""")
    out = Path(os.environ["DEWAWI_SHOTS"]) if os.environ.get("DEWAWI_SHOTS") else None
    if out:
        out.mkdir(parents=True, exist_ok=True)
    driver = browser.WebDriver()
    report = []
    METRICS = """
    var vw = window.innerWidth, de = document.documentElement, root = document.querySelector('.dw-item-attributes');
    var visible = e => e.checkVisibility ? e.checkVisibility({visibilityProperty: true}) : !!e.offsetParent;
    var ctrls = root ? [...root.querySelectorAll('select, summary, button')].filter(visible) : [];
    var outside = [...document.querySelectorAll('body *')].filter(visible).filter(e => { var r = e.getBoundingClientRect(); return r.width && (r.right > vw + 1 || r.left < -1) && !e.closest('.dw-tabs__nav, .dw-table-wrap'); }).map(e => e.className || e.tagName).slice(0, 8);
    var raw = ((root ? root.innerText : '').match(/\b[A-Z][A-Z0-9]+_[A-Z0-9_]{3,}\b/g) || []).slice(0, 8);
    return {overflow: de.scrollWidth - vw, outside: outside, raw: raw, errors: window.__errors || [], selects: root ? root.querySelectorAll('select').length : null,
            small: ctrls.filter(e => e.getBoundingClientRect().height < (vw < 768 ? 44 : 32)).map(e => e.id || e.tagName),
            summaries: root ? [...root.querySelectorAll('[data-attribute-summary]')].map(e => e.textContent.trim()) : []};
    """
    def shot(name):
        if not out:
            return
        size = driver.execute("return [document.documentElement.scrollWidth, Math.max(document.documentElement.scrollHeight, document.body.scrollHeight)]")
        image = driver.command("POST", "/goog/cdp/execute", {"cmd": "Page.captureScreenshot", "params": {"format": "png", "captureBeyondViewport": True, "clip": {"x": 0, "y": 0, "width": size[0], "height": min(size[1], 5000), "scale": 1}}})
        (out / f"{name}.png").write_bytes(base64.b64decode(image["data"]))
    def open_tab(width, label):
        driver.navigate(f"http://127.0.0.1:{port}/items/item/edit/id/{item}")
        driver.wait("return document.readyState === 'complete' && (!window.jQuery || jQuery.active === 0)", 15)
        driver.execute("var t = [...document.querySelectorAll('a.dw-tabs__link')].find(a => a.getAttribute('href').indexOf('attributes') >= 0); t.click(); t.scrollIntoView();")
        time.sleep(0.3)  # the tab colours change with a short transition
        m = driver.execute(METRICS); m.update({"page": label, "width": width}); report.append(m)
        verify(not m["errors"] and m["overflow"] <= 0 and not m["outside"] and not m["raw"], f"{label} {width}: {m}")
        return m
    def wait_idle():
        driver.wait("return !window.jQuery || jQuery.active === 0", 15)
    # The fields of the attributes save themselves; no generic position save may follow them, and the page stays clean
    # (VM-168: an unnamed field inside the positions area posted an empty position field and kept the page dirty).
    STRAY = """return {positions: performance.getEntriesByType('resource').map(e => e.name).filter(n => n.indexOf('/position/edit') >= 0).length, dirty: !!(window.Dewawi && Dewawi.isDirty), leave: !window.onbeforeunload || window.onbeforeunload({}) == null, message: (e => e && e.offsetParent ? e.textContent.trim() : '')(document.getElementById('messages'))};"""
    try:
        driver.navigate(f"http://127.0.0.1:{port}/admin")
        driver.add_cookie("PHPSESSID", session_id)
        driver.command("POST", "/goog/cdp/execute", {"cmd": "Page.addScriptToEvaluateOnNewDocument", "params": {"source": "window.__errors = []; window.addEventListener('error', e => window.__errors.push(String(e.message)));"}})
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            m = open_tab(width, "closed")
            verify(m["selects"] > 0, "no selects for an editor")
            verify(driver.execute("return !document.querySelector('[data-attribute-titles], [data-group-titles]')"), "titles in further languages offered without one")
            shot(f"attributes-closed-{width}")
            verify(driver.execute("return [...document.querySelectorAll('.dw-item-attribute__value')].some(e => e.textContent.trim() === '42 kg')"), "a value without display text lacks its unit")
            units = driver.execute(f"var s = document.getElementById('attribute-unit-{current}'); return {{groups: s.querySelectorAll('optgroup').length, hint: !document.getElementById('attribute-unit-hint-{current}').hidden, value: s.value}};")
            verify(units["groups"] >= 19 and units["hint"] and units["value"] == "", f"unit select or hint missing: {units}")
            verify(driver.execute(f"return document.getElementById('attribute-unit-{refrigerant}').closest('[data-attribute-unit]').hidden"), "a text attribute offers a unit")
            driver.execute("document.querySelectorAll('.dw-item-attribute__settings').forEach(d => d.open = true);")
            m = driver.execute(METRICS); m.update({"page": "open", "width": width}); report.append(m)
            verify(not m["errors"] and m["overflow"] <= 0 and not m["outside"], f"open {width}: {m}")
            shot(f"attributes-open-{width}")
        # Saving: the visibility of the attribute, the level of a group, a key, an invalid number type.
        driver.emulate_viewport(1280)
        open_tab(1280, "save")
        first = int(sql(f"SELECT id FROM itematr WHERE parentid = {item} AND title = 'Kälteleistung'"))
        noise = int(sql(f"SELECT id FROM itematr WHERE parentid = {item} AND title = 'Kältemittel'"))
        driver.execute(f"document.querySelectorAll('.dw-item-attribute__settings').forEach(d => d.open = true); var s = document.getElementById('attribute-visibility-{first}'); s.value = 'internal'; s.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        state = driver.execute(f"var li = document.querySelector('[data-attribute=\"{first}\"]'); return {{summary: li.querySelector('[data-attribute-summary]').textContent, valid: document.getElementById('attribute-visibility-{first}').classList.contains('is-valid'), failed: !!li.querySelector('.dw-field-error')}};")
        report.append({"visibility": state})
        verify(sql(f"SELECT visibility FROM itematr WHERE id = {first}") == "internal" and "nein" in state["summary"] and not state["failed"], f"visibility not saved: {state}")
        driver.execute(f"var s = document.getElementById('attribute-group-{calc}'); s.value = 'public'; s.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        verify(sql(f"SELECT visibility FROM itematrset WHERE id = {calc}") == "public", "group level not saved")
        driver.execute(f"var s = document.getElementById('attribute-key-{first}'); s.focus(); s.value = 'cooling_capacity'; s.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        key = driver.execute(f"var k = document.querySelector('[data-attribute=\"{first}\"] [data-attribute-key]'); return {{select: !!k.querySelector('select'), text: k.textContent.replace(/\\s+/g, ' ').trim(), focus: k.contains(document.activeElement)}};")
        report.append({"key": key})
        verify(sql(f"SELECT attrkey FROM itematr WHERE id = {first}") == "cooling_capacity" and not key["select"] and "cooling_capacity" in key["text"] and key["focus"], f"key not shown: {key}")
        # Reference condition and source: shown once the key is set, saved at once; without a key the server refuses them.
        hidden = driver.execute(f"return [['{noise}', 'condition'], ['{first}', 'condition'], ['{first}', 'source']].map(([id, field]) => {{ var e = document.querySelector('[data-attribute=\"' + id + '\"] [data-attribute-' + field + ']'); return e ? e.hidden : 'missing'; }})")
        verify(hidden == [True, False, False], f"reference fields not tied to the key: {hidden}")
        driver.execute(f"var s = document.getElementById('attribute-condition-{first}'); s.value = '{point}'; s.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        driver.execute(f"var s = document.getElementById('attribute-source-{first}'); s.value = '{dataset}'; s.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        refs = driver.execute(f"return [document.getElementById('attribute-condition-{first}').value, document.getElementById('attribute-source-{first}').value, document.getElementById('attribute-condition-{first}').selectedOptions[0].textContent, !!document.querySelector('[data-attribute=\"{first}\"] .dw-field-error')]")
        report.append({"references": refs})
        verify(sql(f"SELECT CONCAT(conditionid, '/', sourcedatasetid) FROM itematr WHERE id = {first}") == f"{point}/{dataset}" and refs[:2] == [str(point), str(dataset)] and "A35/W7" in refs[2] and not refs[3], f"references not saved: {refs}")
        nokey = save(f"/items/item/attribute/id/{item}", {"attribute": str(noise), "field": "conditionid", "value": str(point)})
        verify(not nokey.get("ok") and nokey.get("message") and sql(f"SELECT COALESCE(conditionid, '') FROM itematr WHERE id = {noise}") == "", f"reference without key not refused: {nokey}")
        driver.execute(f"var s = document.getElementById('attribute-datatype-{noise}'); s.value = 'number'; s.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        bad = driver.execute(f"var s = document.getElementById('attribute-datatype-{noise}'); var e = s.parentNode.querySelector('.dw-field-error'); return {{value: s.value, message: e ? e.textContent : null}};")
        report.append({"invalid": bad})
        verify(bad["value"] == "" and bad["message"] and sql(f"SELECT COALESCE(datatype, '') FROM itematr WHERE id = {noise}") == "", f"invalid number not refused: {bad}")
        # The unit: chosen from the catalog it shows with the value and ends the hint; an unknown code is refused; cleared,
        # the hint is back.
        driver.execute(f"var s = document.getElementById('attribute-unit-{current}'); s.value = 'A'; s.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        unit = driver.execute(f"var li = document.querySelector('[data-attribute=\"{current}\"]'); return {{value: li.querySelector('[data-attribute-value]').textContent.trim(), hint: !li.querySelector('[data-attribute-unit-hint]').hidden, valid: document.getElementById('attribute-unit-{current}').classList.contains('is-valid')}};")
        report.append({"unit": unit})
        verify(sql(f"SELECT unitcode FROM itematr WHERE id = {current}") == "A" and unit["value"] == "16 A" and not unit["hint"], f"unit not saved: {unit}")
        stray = driver.execute(STRAY)
        verify(stray["positions"] == 0 and stray["message"] == "", f"saving the unit also posted a position: {stray}")
        wrong = save(f"/items/item/attribute/id/{item}", {"attribute": str(current), "field": "unitcode", "value": "furlong"})
        verify(not wrong.get("ok") and wrong.get("message") and sql(f"SELECT unitcode FROM itematr WHERE id = {current}") == "A", f"unknown unit not refused: {wrong}")
        driver.execute(f"var s = document.getElementById('attribute-unit-{current}'); s.value = ''; s.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        cleared = driver.execute(f"var li = document.querySelector('[data-attribute=\"{current}\"]'); return {{value: li.querySelector('[data-attribute-value]').textContent.trim(), hint: !li.querySelector('[data-attribute-unit-hint]').hidden}};")
        verify(sql(f"SELECT COALESCE(unitcode, '') FROM itematr WHERE id = {current}") == "" and cleared["value"] == "16" and cleared["hint"], f"unit not cleared: {cleared}")
        driver.execute(f"var s = document.getElementById('attribute-unit-{current}'); s.value = 'A'; s.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        shot("attributes-saved-1280")
        driver.emulate_viewport(390)
        open_tab(390, "after")
        driver.execute("document.querySelectorAll('.dw-item-attribute__settings').forEach(d => d.open = true);")
        shot("attributes-saved-390")
        # Reference conditions: the page from the attribute tab, a new condition, a new revision of the used one, the move
        # of its values after a preview, and removing an unused one.
        manage = driver.execute(f"return document.querySelector('[data-attribute=\"{first}\"] [data-attribute-condition] a').getAttribute('href')")
        verify(manage.endswith(f"/items/item/condition?item={item}"), f"no way to the reference conditions: {manage}")
        def open_conditions(width):
            verify("data-condition-form" in request(manage), "the reference conditions page lacks its form")
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}{manage}")
            driver.wait("return document.readyState === 'complete' && (!window.jQuery || jQuery.active === 0)", 15)
            m = driver.execute(METRICS.replace(".dw-item-attributes", ".dw-item-catalog")); m.update({"page": "conditions", "width": width}); report.append(m)
            verify(not m["errors"] and m["overflow"] <= 0 and not m["outside"] and not m["raw"], f"conditions {width}: {m}")
        def condition_rows():
            return driver.execute("return [...document.querySelectorAll('[data-condition]')].map(r => [r.getAttribute('data-condition'), [...r.querySelectorAll('[data-condition-op]')].map(b => b.getAttribute('data-condition-op')).join(' ')])")
        # The same measurement conditions under another key: both rows name the other by title and revision, as a hint.
        sql(f"""INSERT INTO itematrcondition (clientid, conditionkey, revision, kind, title, basis, parameters_json, created, createdby) VALUES
            ({client_id}, 'a35_w7_copy', 1, 'rating_point_air_water', 'Kühlen A35/W7 Kopie', 'EN 14511', '{{"mode":"cooling","air_in":"35","water_out":"7"}}', {now}, 1)""")
        copy = sql("SELECT id FROM itematrcondition WHERE conditionkey = 'a35_w7_copy'")
        for width in [390, 1280]:
            open_conditions(width)
            same = driver.execute("return Object.fromEntries([...document.querySelectorAll('[data-condition]')].map(r => { var h = r.querySelector('[data-condition-same-point]'); return [r.getAttribute('data-condition'), h && h.checkVisibility() ? h.textContent.trim() : null]; }))")
            report.append({"samePoint": same, "width": width})
            verify(same == {str(point): "Dieselben Messbedingungen hat auch Kühlen A35/W7 Kopie (Revision 1). Werte unter verschiedenen Schlüsseln werden getrennt verglichen.",
                            copy: "Dieselben Messbedingungen hat auch Kühlen A35/W7 (Revision 1). Werte unter verschiedenen Schlüsseln werden getrennt verglichen.",
                            sql("SELECT id FROM itematrcondition WHERE conditionkey = 'supply_400'"): None}, f"same point hint at {width}: {same}")
            shot(f"conditions-same-point-{width}")
        sql(f"DELETE FROM itematrcondition WHERE id = {copy}")
        open_conditions(390)
        driver.execute("document.querySelector('[data-condition-new]').click()")
        shot("conditions-new-390")
        open_conditions(1280)
        rows = dict(condition_rows())
        verify(rows.get(str(point)) == "revise" and "update" in rows.get(next(k for k in rows if k != str(point)), ""), f"used condition offers changes: {rows}")
        driver.execute("document.querySelector('[data-condition-new]').click()")
        driver.execute("""var f = document.querySelector('[data-condition-form]'); f.elements.kind.value = 'electrical_supply'; f.elements.kind.dispatchEvent(new Event('change', {bubbles: true}));
            f.elements.title.value = 'Netz 230 V'; f.querySelector('[data-condition-parameters="electrical_supply"] [data-parameter="voltage"]').value = '230';
            f.querySelector('[data-condition-parameters="electrical_supply"] [data-parameter="phases"]').value = '1'; f.requestSubmit();""")
        driver.wait("return document.readyState === 'complete' && document.querySelectorAll('[data-condition]').length === 3", 15)
        verify(sql(f"SELECT CONCAT(kind, '/', conditionkey, '/', parameters_json) FROM itematrcondition WHERE title = 'Netz 230 V'").startswith("electrical_supply/"), "new condition not saved")
        # An invalid value stays in the form with the message of the server.
        driver.execute("document.querySelector('[data-condition-new]').click()")
        driver.execute("""var f = document.querySelector('[data-condition-form]'); f.elements.kind.value = 'electrical_supply'; f.elements.kind.dispatchEvent(new Event('change', {bubbles: true}));
            f.elements.title.value = 'Netz falsch'; f.querySelector('[data-condition-parameters="electrical_supply"] [data-parameter="voltage"]').value = '5000'; f.requestSubmit();""")
        wait_idle()
        error = driver.execute("var e = document.querySelector('[data-condition-error]'); return e.hidden ? null : e.textContent")
        verify(error and sql("SELECT COUNT(*) FROM itematrcondition WHERE title = 'Netz falsch'") == "0", f"invalid condition not refused: {error}")
        shot("conditions-error-1280")
        driver.execute(f"document.querySelector('[data-condition=\"{point}\"] [data-condition-op=\"revise\"]').click()")
        driver.execute("var f = document.querySelector('[data-condition-form]'); f.elements.title.value = 'Kühlen A35/W7 (2026)'; f.requestSubmit();")
        driver.wait("return document.readyState === 'complete' && document.querySelectorAll('[data-condition]').length === 4", 15)
        revised = int(sql("SELECT id FROM itematrcondition WHERE conditionkey = 'a35_w7' AND revision = 2"))
        driver.execute(f"document.querySelector('[data-condition=\"{point}\"] [data-condition-op=\"preview\"]').click()")
        wait_idle()
        preview = driver.execute("var s = document.querySelector('[data-condition-switch]'); return {shown: !s.hidden, text: s.querySelector('[data-condition-switch-text]').textContent, items: s.querySelectorAll('li').length}")
        report.append({"switchPreview": preview})
        verify(preview["shown"] and "Werte: 1," in preview["text"] and preview["items"] == 1, f"switch preview wrong: {preview}")
        shot("conditions-switch-1280")
        driver.execute("document.querySelector('[data-condition-switch-confirm]').click()")
        driver.wait("return document.readyState === 'complete' && !!document.querySelector('[data-condition]') && document.querySelector('[data-condition-switch]').hidden", 15)
        verify(sql(f"SELECT conditionid FROM itematr WHERE id = {first}") == str(revised), "values not moved to the new revision")
        # The older revision is unused now and may change, but kind and key stay with its further revision; a condition
        # with a single revision keeps both open.
        def form_locks(selector):
            driver.execute(f"document.querySelector('{selector} [data-condition-op=\"update\"]').click()")
            return driver.execute("var f = document.querySelector('[data-condition-form]'); return [f.elements.op.value, f.elements.kind.disabled, f.querySelector('.dw-item-catalog__key').hidden]")
        locks = [form_locks(f'[data-condition=\"{point}\"]'), form_locks('[data-condition=\"' + sql("SELECT id FROM itematrcondition WHERE title = 'Netz 230 V'") + '\"]')]
        verify(locks == [["update", True, True], ["update", False, False]], f"kind and key of a condition with revisions not fixed in the form: {locks}")
        form_locks(f'[data-condition=\"{point}\"]')
        driver.execute("var f = document.querySelector('[data-condition-form]'); f.elements.title.value = 'Kühlen A35/W7 (alt)'; f.requestSubmit();")
        driver.wait("return document.readyState === 'complete' && document.body.textContent.includes('Kühlen A35/W7 (alt)')", 15)
        verify(sql(f"SELECT CONCAT(kind, '/', conditionkey) FROM itematrcondition WHERE id = {point}") == sql(f"SELECT CONCAT(kind, '/', conditionkey) FROM itematrcondition WHERE id = {revised}"), "the change of the older revision lost its kind or key")
        supply = int(sql("SELECT id FROM itematrcondition WHERE conditionkey = 'supply_400'"))
        driver.execute(f"document.querySelector('[data-condition=\"{supply}\"] [data-condition-op=\"remove\"]').click()")
        driver.wait(f"return document.readyState === 'complete' && !document.querySelector('[data-condition=\"{supply}\"]')", 15)
        verify(sql(f"SELECT deleted FROM itematrcondition WHERE id = {supply}") == "1", "unused condition not removed")
        open_conditions(390)
        shot("conditions-390")
        # Translations (VM-93): without a further language the page offers none; with an English website each row offers
        # them, also the revision in use, and the form saves only the wording, never the condition itself.
        verify(driver.execute("return !document.querySelector('[data-condition-texts]') && !document.querySelector('[data-condition-op=\"texts\"]')"), "translations offered without a further language")
        sql(f"INSERT INTO shop (clientid, language, title, deleted) VALUES ({client_id}, 'en-US', 'English site', 0)")
        unchanged = f"SELECT CONCAT_WS('|', title, COALESCE(basis, ''), parameters_json, revision, published, deleted) FROM itematrcondition WHERE id = {revised}"
        before = sql(unchanged)
        for width in [390, 1280]:
            open_conditions(width)
            driver.execute(f"document.querySelector('[data-condition=\"{revised}\"] [data-condition-op=\"texts\"]').click()")
            state = driver.execute("""var f = document.querySelector('[data-condition-form]'), t = f.querySelector('[data-condition-texts]');
                return {op: f.elements.op.value, main: f.querySelector('[data-condition-main]').hidden, open: t.open, heading: f.querySelector('[data-condition-heading]').textContent,
                    focus: document.activeElement.name, legends: [...t.querySelectorAll('legend')].map(l => l.textContent), parameters: [...f.querySelectorAll('[data-condition-parameters]')].every(p => p.hidden && p.disabled),
                    inside: [...t.querySelectorAll('input, summary')].every(i => i.getBoundingClientRect().right <= document.documentElement.clientWidth)}""")
            report.append({"texts": state, "width": width})
            verify(state == {"op": "texts", "main": True, "open": True, "heading": "Übersetzungen von „Kühlen A35/W7 (2026)“", "focus": "texts[en_US][title]", "legends": ["Englisch"], "parameters": True, "inside": True}, f"translation form at {width}: {state}")
            shot(f"conditions-texts-{width}")
        driver.execute("var f = document.querySelector('[data-condition-form]'); f.elements['texts[en_US][title]'].value = 'Cooling A35/W7 (2026)'; f.elements['texts[en_US][title]'].dispatchEvent(new Event('input', {bubbles: true}));")
        count = driver.execute("return document.querySelector('[data-condition-texts-count]').textContent")
        driver.execute("document.querySelector('[data-condition-form]').requestSubmit();")
        driver.wait("return document.readyState === 'complete' && !!document.querySelector('[data-condition-worded]')", 15)
        worded = driver.execute(f"var w = document.querySelector('[data-condition=\"{revised}\"] [data-condition-worded]'); return w && w.checkVisibility() ? w.textContent.trim() : null")
        verify(count == "(1)" and worded == "Übersetzt: Englisch" and sql(f"SELECT CONCAT_WS('|', language, title, COALESCE(basis, '-'), createdby) FROM itematrconditiontext WHERE conditionid = {revised}") == "en_US|Cooling A35/W7 (2026)|-|1"
               and sql(unchanged) == before, f"translation not saved or the condition changed: {count} {worded} {sql(unchanged)}")
        # A new revision brings the translations along in its form; a language the tenant does not use is refused.
        driver.execute(f"document.querySelector('[data-condition=\"{revised}\"] [data-condition-op=\"revise\"]').click()")
        carried = driver.execute("var f = document.querySelector('[data-condition-form]'); return [f.elements.op.value, f.elements['texts[en_US][title]'].value, f.querySelector('[data-condition-main]').hidden]")
        verify(carried == ["revise", "Cooling A35/W7 (2026)", False], f"a new revision does not bring the translations: {carried}")
        refused = json.loads(request("/items/item/condition", {"op": "texts", "id": str(revised), "texts[it_IT][title]": "x"}, ajax=True, expected=422))
        verify(not refused["ok"] and refused["message"] == "Diese Sprache wird für Website und Belege nicht verwendet." and sql(f"SELECT COUNT(*) FROM itematrconditiontext WHERE conditionid = {revised}") == "1", f"a translation in another language accepted: {refused}")
        # Titles in further languages (VM-187): with the English site each keyed attribute and each group offer an English
        # title as high as the other fields, an attribute without key says it needs one; a title saves when its field is left and applies to the key or
        # group title of the whole tenant, while the page keeps the main-language title.
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            open_tab(width, "titles")
            driver.execute("document.querySelectorAll('.dw-item-attribute__settings, [data-group-titles]').forEach(d => d.open = true);")
            m = driver.execute(METRICS); m.update({"page": "titles", "width": width}); report.append(m)
            verify(not m["errors"] and m["overflow"] <= 0 and not m["outside"] and "SUMMARY" not in m["small"], f"titles {width}: {m}")
            fields = driver.execute(f"""var shown = e => !!e && e.getClientRects().length > 0, title = document.getElementById('attribute-title-{first}-en_US');
                return {{keyed: shown(title), unkeyed: shown(document.getElementById('attribute-title-{noise}-en_US')), hint: shown(document.querySelector('[data-attribute="{noise}"] [data-attribute-titles-none]')),
                         group: shown(document.getElementById('group-title-{perf}-en_US')), label: document.querySelector('label[for="attribute-title-{first}-en_US"]').textContent.trim(), placeholder: title.placeholder,
                         key: document.querySelector('[data-attribute="{first}"] [data-attribute-titles-key]').textContent.trim(), height: title.getBoundingClientRect().height - document.getElementById('attribute-visibility-{first}').getBoundingClientRect().height}};""")
            report.append({"titles": fields})
            verify(abs(fields.pop("height")) <= 1 and fields == {"keyed": True, "unkeyed": False, "hint": True, "group": True, "label": "Englisch", "placeholder": "Kälteleistung",
                   "key": "Gilt für alle Artikel mit dem Schlüssel cooling_capacity. Leer bleibt der Titel der Hauptsprache."}, f"title fields {width}: {fields}")
            shot(f"attributes-titles-{width}")
        driver.execute(f"var i = document.getElementById('attribute-title-{first}-en_US'); i.focus(); i.value = ' Cooling capacity '; i.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        driver.execute(f"var i = document.getElementById('group-title-{perf}-en_US'); i.value = 'Performance data'; i.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        titled = driver.execute(f"""return [document.getElementById('attribute-title-{first}-en_US').value, document.getElementById('group-title-{perf}-en_US').value,
            document.querySelector('[data-attribute="{first}"] .dw-item-attribute__title').firstChild.textContent.trim(), document.querySelector('[data-group="{perf}"] .dw-item-attributes__title').textContent.trim()]""")
        stored = sql("SELECT GROUP_CONCAT(CONCAT_WS('|', kind, name, language, title, createdby) ORDER BY kind) FROM itematrtitletext")
        verify(titled == ["Cooling capacity", "Performance data", "Kälteleistung", "Leistungsdaten"] and stored == "attribute|cooling_capacity|en_US|Cooling capacity|1,group|Leistungsdaten|en_US|Performance data|1", f"titles not saved: {titled} {stored}")
        stray = driver.execute(STRAY)
        verify(stray["positions"] == 0 and stray["message"] == "", f"saving a title also posted a position: {stray}")
        verify('value="Cooling capacity"' in request(f"/items/item/edit/id/{other}"), "the title of the key is missing on another item with it")
        nokey = save(f"/items/item/attribute/id/{item}", {"op": "title", "attribute": str(noise), "language": "en_US", "value": "Refrigerant"})
        foreign = save(f"/items/item/attribute/id/{item}", {"op": "title", "attribute": str(first), "language": "it_IT", "value": "x"})
        verify(not nokey["ok"] and nokey["message"] == "Ohne Schlüssel lässt sich der Titel nicht übersetzen. Wählen Sie zuerst einen Schlüssel." and not foreign["ok"] and foreign["message"] == "Diese Sprache wird für Website und Belege nicht verwendet."
               and sql("SELECT COUNT(*) FROM itematrtitletext") == "2", f"a title without key or in another language accepted: {nokey} {foreign}")
        cleared = save(f"/items/item/attribute/id/{item}", {"op": "title", "group": str(perf), "language": "en_US", "value": ""})
        verify(cleared == {"ok": True, "titles": []} and sql("SELECT COUNT(*) FROM itematrtitletext WHERE kind = 'group'") == "0", f"an empty group title not removed: {cleared}")
        sql(f"DELETE FROM itematrconditiontext; DELETE FROM itematrtitletext; DELETE FROM shop WHERE clientid = {client_id} AND title = 'English site'")
        open_conditions(390)
        # Public mark (E-5): every revision starts internal and is marked in its row, saved at once; the newest revision
        # names an older one that is still public; a refused mark falls back and says why.
        def publish_state():
            return driver.execute("""var vw = window.innerWidth; return {hint: [...document.querySelectorAll('.dw-item-catalog > p.dw-field__description')].map(p => p.textContent.trim()),
                rows: Object.fromEntries([...document.querySelectorAll('[data-condition]')].map(r => { var b = r.querySelector('[data-condition-publish]'), o = r.querySelector('[data-condition-public-older]'), s = r.querySelector('[data-condition-publish-status]');
                    var c = b.closest('td').getBoundingClientRect(), k = document.getElementById(b.getAttribute('aria-describedby')), kr = k ? k.getBoundingClientRect() : null, hit = e => { var a = e.getBoundingClientRect(); return a.width > 0 && a.left < c.right - 1 && c.left < a.right - 1 && a.top < c.bottom - 1 && c.top < a.bottom - 1; };
                    return [r.getAttribute('data-condition'), {key: k && k.closest('td') === b.closest('td') ? k.textContent.trim() : null, keyFits: !!kr && kr.left >= c.left - 1 && kr.right <= c.right + 1, checked: b.checked, disabled: b.disabled, older: o.hidden ? null : o.textContent.trim(), status: s.textContent.trim(), failed: s.classList.contains('is-error'),
                        height: Math.round(b.closest('.dw-checkbox').getBoundingClientRect().height), outside: c.right > vw + 1,
                        overlap: [...r.querySelectorAll('[data-condition-op]')].some(hit)}]; }))}""")
        def toggle(condition):
            driver.execute(f"document.querySelector('[data-condition=\"{condition}\"] [data-condition-publish]').click()")
            driver.wait(f"return !document.querySelector('[data-condition=\"{condition}\"]').hasAttribute('aria-busy') && (!window.jQuery || jQuery.active === 0)", 15)
            return publish_state()["rows"][str(condition)]
        published = lambda condition: sql(f"SELECT published FROM itematrcondition WHERE id = {condition}")
        state = publish_state()
        report.append({"publish390": state})
        keys = {str(c): sql(f"SELECT CONCAT(conditionkey, '@', revision) FROM itematrcondition WHERE id = {c}") for c in (point, revised)}
        verify(any(h.startswith("Werte an einer Bezugsbedingung erscheinen auf Website und Shop") and "Intern und in Kundenbelegen bleiben sie sichtbar." in h for h in state["hint"]) and all(state["rows"][c]["key"] == k for c, k in keys.items())
               and all(r["key"] and r["keyFits"] for r in state["rows"].values()) and all(not r["checked"] and not r["disabled"] and r["older"] is None and r["height"] >= 44 and not r["outside"] and not r["overlap"] for r in state["rows"].values()),
               f"public marks at 390 px: {state}")
        # A value at an internal reference condition (E-5 A) says so below the value, without opening its settings, and
        # leads to the row of the condition, in view at 390 px; once that revision is released the hint is gone. A value
        # that is internal anyway gets no hint: releasing the condition would show nothing.
        def internal_hint(width):
            driver.emulate_viewport(width)
            open_tab(width, f"condition-internal-{width}")
            return driver.execute(f"""var p = document.querySelector('[data-attribute="{first}"] [data-attribute-condition-internal]'); if (!p) return null;
                var r = p.getBoundingClientRect(), a = p.querySelector('a');
                return {{text: p.textContent.replace(/\\s+/g, ' ').trim(), href: a ? a.getAttribute('href') : null, shown: r.height > 0 && r.right <= innerWidth + 1 && !p.closest('details')}};""")
        verify(internal_hint(1280) is None, "hint at a value that is internal anyway")
        sql(f"UPDATE itematr SET visibility = 'public' WHERE id = {first}")
        title = sql(f"SELECT title FROM itematrcondition WHERE id = {revised}")
        for width in (1280, 390):
            hint = internal_hint(width)
            report.append({"conditionInternal": hint, "width": width})
            verify(hint and hint["shown"] and hint["text"] == f"Erscheint nicht auf Website und Shop: Die Bezugsbedingung „{title}“ (Revision 2) ist noch intern. Bezugsbedingung freigeben"
                   and hint["href"].endswith(f"/items/item/condition#condition-{revised}"), f"hint at a value of an internal condition at {width}: {hint}")
            shot(f"attributes-condition-internal-{width}")
        driver.execute(f"document.querySelector('[data-attribute=\"{first}\"] [data-attribute-condition-internal] a').click()")
        driver.wait("return document.readyState === 'complete' && location.pathname.endsWith('/condition') && (!window.jQuery || jQuery.active === 0)", 15)
        target = driver.execute("var r = document.querySelector('tr:target'), b = r && r.getBoundingClientRect(); return {hash: location.hash, row: r && r.getAttribute('data-condition'), inView: !!b && b.top >= 0 && b.top < innerHeight, marked: !!r && getComputedStyle(r.querySelector('td')).backgroundColor !== 'rgba(0, 0, 0, 0)'};")
        report.append({"conditionLink": target})
        verify(target["row"] == str(revised) and target["inView"] and target["marked"], f"link to the internal condition: {target}")
        shot("conditions-linked-390")
        open_conditions(390)
        row = toggle(point)
        verify(row["checked"] and row["status"] == "Änderungen gespeichert." and published(point) == "1" and publish_state()["rows"][str(revised)]["older"] == "Öffentlich ist noch Revision 1", f"older revision not marked public: {row}")
        shot("conditions-public-390")
        open_conditions(1280)
        state = publish_state()["rows"]
        verify(not any(r["overlap"] for r in state.values()) and all(r["key"] and r["keyFits"] for r in state.values()) and state[str(point)]["checked"] and not state[str(revised)]["checked"] and state[str(revised)]["older"] == "Öffentlich ist noch Revision 1" and state[str(point)]["older"] is None, f"public mark after reload: {state}")
        shot("conditions-public-1280")
        row = toggle(revised)
        verify(row["checked"] and row["older"] is None and published(revised) == "1", f"newest revision not marked public: {row}")
        verify(internal_hint(1280) is None, "hint stays after the condition was released")
        sql(f"UPDATE itematr SET visibility = 'internal' WHERE id = {first}")
        open_conditions(1280)
        row = toggle(point)
        verify(not row["checked"] and published(point) == "0" and published(revised) == "1", f"older revision not marked internal: {row}")
        # Switching values from a public revision to one that is still internal says that they leave website and shop; from
        # an internal revision it says nothing more.
        def switch_preview(public):
            sql(f"UPDATE itematr SET conditionid = {point} WHERE id = {first}")
            sql(f"UPDATE itematrcondition SET published = (id = {point} AND {int(public)}) WHERE id IN ({point}, {revised})")
            open_conditions(1280)
            driver.execute(f"document.querySelector('[data-condition=\"{point}\"] [data-condition-op=\"preview\"]').click()")
            driver.wait("return !document.querySelector('[data-condition-switch]').hidden && (!window.jQuery || jQuery.active === 0)", 15)
            return driver.execute("var p = document.querySelector('[data-condition-switch-public]'); return {shown: !p.hidden && p.getBoundingClientRect().height > 0, text: p.textContent.trim(), confirm: !document.querySelector('[data-condition-switch-confirm]').hidden};")
        preview = switch_preview(True)
        report.append({"switchPublic": preview})
        verify(preview["confirm"] and preview["shown"] and preview["text"] == "Revision 2 ist noch intern: Die umgestellten Werte erscheinen erst wieder auf Website und Shop, wenn diese Revision öffentlich ist.", f"switch from a public revision: {preview}")
        shot("conditions-switch-public-1280")
        preview = switch_preview(False)
        verify(preview["confirm"] and not preview["shown"], f"switch from an internal revision warns: {preview}")
        sql(f"UPDATE itematr SET conditionid = {revised} WHERE id = {first}")
        sql(f"UPDATE itematrcondition SET published = (id = {revised}) WHERE id IN ({point}, {revised})")
        open_conditions(1280)
        netz = sql("SELECT id FROM itematrcondition WHERE title = 'Netz 230 V'")
        driver.execute(f"var r = document.querySelector('[data-condition=\"{netz}\"]'), v = JSON.parse(r.getAttribute('data-values')); v.id = 999999; r.setAttribute('data-values', JSON.stringify(v));")
        row = toggle(netz)
        verify(not row["checked"] and row["failed"] and row["status"] and not row["disabled"] and not row["overlap"] and published(netz) == "0", f"refused public mark not shown: {row}")
        shot("conditions-public-error-1280")
        open_conditions(390)
        # Kinds of real data sheets at 390 px: a part load point at the bivalent temperature through the form, and the
        # air/water point with wet bulb and glycol fits the narrow form; a part load point without Tj is refused.
        driver.execute("document.querySelector('[data-condition-new]').click()")
        driver.execute("""var f = document.querySelector('[data-condition-form]'); f.elements.kind.value = 'part_load_point'; f.elements.kind.dispatchEvent(new Event('change', {bubbles: true}));
            f.elements.title.value = 'Teillast ohne Punkt'; var p = f.querySelector('[data-condition-parameters="part_load_point"]');
            p.querySelector('[data-parameter="standard"]').value = 'EN 14825'; p.querySelector('[data-parameter="climate"]').value = 'average'; p.querySelector('[data-parameter="application"]').value = '35';""")
        small = driver.execute("return [...document.querySelectorAll('[data-condition-parameters=\"part_load_point\"] [data-parameter]')].filter(e => e.getBoundingClientRect().height < 44).map(e => e.getAttribute('data-parameter'))")
        verify(not small, f"part load fields lower than 44 px at 390: {small}")
        rule = driver.execute("""var p = document.querySelector('[data-condition-parameters="part_load_point"]'), r = p.querySelector('#condition-part_load_point-rule');
            return {rule: r && r.checkVisibility() ? r.textContent.trim() : null, labels: ['outdoor', 'limit', 'application'].map(n => p.querySelector('[data-parameter="' + n + '"]').closest('.dw-field').querySelector('label').textContent.trim()),
                    described: ['outdoor', 'limit'].map(n => (p.querySelector('[data-parameter="' + n + '"]').getAttribute('aria-describedby') || '').split(' ').includes('condition-part_load_point-rule'))}""")
        report.append({"partLoadRule": rule})
        verify(rule["rule"] and rule["rule"].startswith("Entweder") and rule["labels"][:2] == ["Außentemperatur Tj", "Bezugspunkt"] and rule["described"] == [True, True], f"either-or rule of the part load point: {rule}")
        shot("conditions-part-load-390")
        driver.execute("document.querySelector('[data-condition-form]').requestSubmit()")
        wait_idle()
        error = driver.execute("var e = document.querySelector('[data-condition-error]'); return e.hidden ? null : e.textContent")
        verify(error and "Tj" in error and "TOL" in error and sql("SELECT COUNT(*) FROM itematrcondition WHERE title = 'Teillast ohne Punkt'") == "0", f"part load point without Tj not refused: {error}")
        shot("conditions-part-load-error-390")
        driver.execute("""var f = document.querySelector('[data-condition-form]'); f.elements.title.value = 'Teillast 35 °C mittel Tbiv';
            f.querySelector('[data-condition-parameters="part_load_point"] [data-parameter="limit"]').value = 'bivalent'; f.requestSubmit();""")
        driver.wait("return document.readyState === 'complete' && document.body.textContent.includes('EN 14825, 35 °C, Tbiv')", 15)
        verify(sql("SELECT CONCAT(kind, '/', parameters_json) FROM itematrcondition WHERE title = 'Teillast 35 °C mittel Tbiv'") == 'part_load_point/{"standard":"EN 14825","climate":"average","application":"35","limit":"bivalent"}', "part load point not saved")
        driver.execute("document.querySelector('[data-condition-new]').click()")
        driver.execute("var f = document.querySelector('[data-condition-form]'); f.elements.kind.value = 'rating_point_air_water'; f.elements.kind.dispatchEvent(new Event('change', {bubbles: true}));")
        form = driver.execute("""var p = document.querySelector('[data-condition-parameters="rating_point_air_water"]'), vw = window.innerWidth;
            var small = k => [...document.querySelectorAll('[data-condition-parameters="' + k + '"] [data-parameter]')].filter(e => e.getBoundingClientRect().height < 44).map(e => k + '.' + e.getAttribute('data-parameter'));
            return {names: [...p.querySelectorAll('[data-parameter]')].map(e => e.getAttribute('data-parameter')), fluids: [...p.querySelectorAll('[data-parameter="fluid"] option')].map(o => o.textContent.trim()),
                    note: document.getElementById(p.querySelector('[data-parameter="fluid_share"]').getAttribute('aria-describedby')).textContent.trim(),
                    small: small('rating_point_air_water'), outside: [...p.querySelectorAll('*')].filter(e => { var r = e.getBoundingClientRect(); return r.width && r.right > vw + 1; }).length, overflow: document.documentElement.scrollWidth - vw}""")
        report.append({"airWaterForm390": form})
        verify(form["names"][-3:] == ["air_wet", "fluid", "fluid_share"] and form["fluids"] == ["nicht angegeben", "Wasser", "Ethylenglykol", "Propylenglykol"] and form["note"] == "1 bis 100 %, nur bei Glykol"
               and not form["small"] and not form["outside"] and form["overflow"] <= 0, f"air/water form at 390 px: {form}")
        shot("conditions-air-water-390")
        driver.emulate_viewport(1280)
        shot("conditions-air-water-1280")
        # Template of the technical product group: created from the attribute tab, lines added in the form and by request,
        # a number without unit refused, a line changed and one removed; the item then lists its gaps and takes values over.
        sql(f"INSERT INTO category (parentid, shopid, title, type, clientid, created) VALUES (0, 0, 'Verflüssigungssätze', 'technical', {client_id}, {now})")
        group = int(sql("SELECT id FROM category WHERE type = 'technical'"))
        sql(f"UPDATE item SET techgroupid = {group} WHERE id = {item}")
        driver.emulate_viewport(1280)
        open_tab(1280, "template-none")
        section = driver.execute("var d = document.querySelector('[data-attribute-template]'); return d ? {gaps: d.querySelector('[data-template-gaps]').textContent.trim(), link: d.querySelector('a').getAttribute('href')} : null")
        verify(section and section["gaps"] == "noch ohne Merkmale" and section["link"].endswith(f"/items/item/template?group={group}&item={item}"), f"no way to the template: {section}")
        template = section["link"]
        def open_template(width):
            verify("data-template-form" in request(template), "the template page lacks its form")
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}{template}")
            driver.wait("return document.readyState === 'complete' && (!window.jQuery || jQuery.active === 0)", 15)
            m = driver.execute(METRICS.replace(".dw-item-attributes", ".dw-item-catalog")); m.update({"page": "template", "width": width}); report.append(m)
            verify(not m["errors"] and m["overflow"] <= 0 and not m["outside"] and not m["raw"], f"template {width}: {m}")
        def submit_line(script):
            driver.execute("var f = document.querySelector('[data-template-form]'); var set = (n, v) => { var e = f.elements['fields[' + n + ']']; e.value = v; e.dispatchEvent(new Event('change', {bubbles: true})); };" + script + " f.requestSubmit();")
        open_template(390)
        verify(driver.execute("return document.querySelector('[data-template-panel]').open && !document.querySelector('[data-template-comparable]').offsetParent"), "an empty template does not open its form, or text offers comparison")
        shot("template-empty-390")
        open_template(1280)
        submit_line("set('title', 'Nennspannung'); set('settitle', 'Leistungsdaten'); set('datatype', 'number');")
        wait_idle()
        missing = driver.execute("var e = document.querySelector('[data-template-error]'); return {message: e.hidden ? null : e.textContent, unit: !document.getElementById('template-unit').closest('[data-template-for]').hidden}")
        verify(missing["message"] and not re.fullmatch(r"[A-Z0-9_]+", missing["message"]) and missing["unit"] and sql("SELECT COUNT(*) FROM itematrtemplateline") == "0", f"a number without unit not refused: {missing}")
        shot("template-error-1280")
        submit_line("set('unitcode', 'V'); f.elements['fields[filterable]'].checked = true;")
        driver.wait("return document.readyState === 'complete' && document.querySelectorAll('[data-template-line]').length === 1", 15)
        verify(sql("SELECT CONCAT(attrkey, '/', datatype, '/', unitcode, '/', filterable, '/', visibility) FROM itematrtemplateline") == "nennspannung/number/V/1/internal", "number line not saved")
        driver.execute("document.querySelector('[data-template-new]').click()")
        verify(driver.execute("return document.querySelector('[data-template-form]').elements['fields[settitle]'].value") == "Leistungsdaten", "a new line does not keep the group of the last one")
        submit_line("set('title', 'Kältemittelgruppe'); set('datatype', 'enum'); document.getElementById('template-choices').value = 'A1\\nA3\\n';")
        driver.wait("return document.readyState === 'complete' && document.querySelectorAll('[data-template-line]').length === 2", 15)
        verify(sql("SELECT allowed_json FROM itematrtemplateline WHERE attrkey = 'kaeltemittelgruppe'") == '{"a1":"A1","a3":"A3"}', "choices not saved with codes")
        for fields in [{"title": "Schutzart", "settitle": "Leistungsdaten"}, {"title": "Gefahrstoff", "settitle": "Leistungsdaten", "datatype": "boolean"},
                       {"attrkey": "cooling_capacity", "title": "Kälteleistung", "settitle": "Leistungsdaten", "datatype": "number", "unitcode": "kW", "conditionkind": "rating_point_air_water"},
                       {"title": "Entfällt", "settitle": "Leistungsdaten"}]:
            saved = json.loads(request(template, {"op": "save", "line": "0", **{f"fields[{k}]": v for k, v in fields.items()}}, ajax=True))
            verify(saved.get("ok"), f"template line not saved: {saved}")
        open_template(1280)
        voltage = sql("SELECT id FROM itematrtemplateline WHERE attrkey = 'nennspannung'")
        driver.execute(f"document.querySelector('[data-template-line=\"{voltage}\"] [data-template-op=\"edit\"]').click()")
        edit = driver.execute("var f = document.querySelector('[data-template-form]'); return {title: f.elements['fields[title]'].value, unit: f.elements['fields[unitcode]'].value, key: document.querySelector('[data-template-key]').hidden, filter: f.elements['fields[filterable]'].checked}")
        verify(edit == {"title": "Nennspannung", "unit": "V", "key": True, "filter": True}, f"line not loaded into the form: {edit}")
        driver.execute("window.__before = true;")
        submit_line("set('visibility', 'public');")
        driver.wait("return document.readyState === 'complete' && !window.__before && document.querySelectorAll('[data-template-line]').length === 6", 15)
        verify(sql(f"SELECT CONCAT(attrkey, '/', visibility) FROM itematrtemplateline WHERE id = {voltage}") == "nennspannung/public", "line not changed")
        gone = sql("SELECT id FROM itematrtemplateline WHERE title = 'Entfällt'")
        driver.execute(f"document.querySelector('[data-template-line=\"{gone}\"] [data-template-op=\"remove\"]').click()")
        driver.wait(f"return document.readyState === 'complete' && !document.querySelector('[data-template-line=\"{gone}\"]')", 15)
        verify(sql(f"SELECT deleted FROM itematrtemplateline WHERE id = {gone}") == "1", "line not removed")
        shot("template-1280")
        open_template(390)
        shot("template-390")
        verify(sql("SELECT COUNT(*) FROM itematr WHERE attrkey IN ('nennspannung', 'kaeltemittelgruppe', 'schutzart', 'gefahrstoff')") == "0", "the template wrote values")
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            open_tab(width, "template-gaps")
            driver.execute("document.querySelector('[data-attribute-template]').open = true;")
            m = driver.execute(METRICS); m.update({"page": "template-open", "width": width}); report.append(m)
            verify(not m["errors"] and m["overflow"] <= 0 and not m["outside"] and not m["raw"], f"template section {width}: {m}")
            shot(f"attributes-template-{width}")
        gaps = driver.execute("var d = document.querySelector('[data-attribute-template]'); return {gaps: d.querySelector('[data-template-gaps]').textContent.trim(), lines: d.querySelectorAll('[data-template-line]').length, hints: [...d.querySelectorAll('.dw-item-template__hints li')].map(e => e.textContent.trim())}")
        report.append({"templateGaps": gaps})
        verify(gaps["gaps"] == "4 offen" and gaps["lines"] == 4 and any(h.startswith("Kälteleistung:") and "Einheit fehlt" in h for h in gaps["hints"]), f"gaps or hints wrong: {gaps}")
        line = lambda key: sql(f"SELECT id FROM itematrtemplateline WHERE attrkey = '{key}'")
        driver.execute(f"var e = document.querySelector('[data-template-line=\"{voltage}\"] [data-template-value]'); e.value = 'zweihundert'; e.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        wrong = driver.execute(f"var l = document.querySelector('[data-template-line=\"{voltage}\"]'); var e = l.querySelector('.dw-field-error'); return e ? e.textContent : null")
        verify(wrong and sql("SELECT COUNT(*) FROM itematr WHERE attrkey = 'nennspannung'") == "0", f"an invalid number was taken over: {wrong}")
        driver.execute(f"var e = document.querySelector('[data-template-line=\"{voltage}\"] [data-template-value]'); e.value = '230'; e.dispatchEvent(new Event('input', {{bubbles: true}})); e.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        driver.execute(f"var e = document.querySelector('[data-template-line=\"{line('kaeltemittelgruppe')}\"] [data-template-value]'); e.value = 'a3'; e.dispatchEvent(new Event('change', {{bubbles: true}}));")
        wait_idle()
        taken = driver.execute(f"var d = document.querySelector('[data-attribute-template]'); return {{gaps: d.querySelector('[data-template-gaps]').textContent.trim(), voltage: d.querySelector('[data-template-line=\"{voltage}\"] .dw-item-template__value').textContent, failed: !!d.querySelector('.dw-field-error')}}")
        report.append({"templateTaken": taken})
        verify(taken == {"gaps": "2 offen", "voltage": "230 V", "failed": False}, f"values not taken over: {taken}")
        stray = driver.execute(STRAY)
        verify(stray == {"positions": 0, "dirty": False, "leave": True, "message": ""}, f"a template value also posted a position or left the page dirty: {stray}")
        verify(sql(f"SELECT CONCAT(value, '/', unitcode, '/', visibility, '/', datatype, '/', origin) FROM itematr WHERE parentid = {item} AND attrkey = 'nennspannung'") == "230/V/public/number/manual"
               and sql(f"SELECT CONCAT(value, '/', description) FROM itematr WHERE parentid = {item} AND attrkey = 'kaeltemittelgruppe'") == "a3/A3", "taken values stored wrong")
        shot("attributes-template-taken-1280")
        empty = save(f"/items/item/attribute/id/{item}", {"op": "add", "line": line("schutzart"), "value": " "})
        verify(not empty.get("ok") and "ohne Wert" in empty.get("message", ""), f"an empty value was not refused: {empty}")
        # A template line for one reference point: the point select offers only points of the line's kind, the line and the
        # gap are named after the point, the same point twice is refused, and a point removed since stays named and marked.
        sql(f"""INSERT INTO itematrcondition (clientid, conditionkey, revision, kind, title, basis, parameters_json, created, createdby) VALUES
            ({client_id}, 'a7_w35', 1, 'rating_point_air_water', 'Heizen A7/W35', 'EN 14511', '{{"mode":"heating","air_in":"7","water_out":"35"}}', {now}, 1)""")
        POINT = """var f = document.querySelector('[data-template-form]'), s = f.elements['fields[conditionkey]'], w = s.closest('[data-template-point]');
            return {shown: !w.hidden, disabled: s.disabled, options: [...s.options].filter(o => !o.hidden && !o.disabled).map(o => o.value), height: s.getBoundingClientRect().height,
                kinds: [...s.options].filter(o => !o.hidden && !o.disabled && o.value).map(o => o.getAttribute('data-kind')),
                message: (e => e.hidden ? null : e.textContent)(f.querySelector('[data-template-error]'))};"""
        for width in [390, 1280]:
            open_template(width)
            driver.execute("document.querySelector('[data-template-new]').click()")
            none = driver.execute(POINT)
            submit_kind = "var f = document.querySelector('[data-template-form]'), k = f.elements['fields[conditionkind]']; k.value = arguments[0]; k.dispatchEvent(new Event('change', {bubbles: true}));"
            driver.execute(submit_kind, ["rating_point_air_water"])
            points = driver.execute(POINT)
            report.append({"templatePoint": points, "noKind": none, "width": width})
            verify(not none["shown"] and none["disabled"] and points["shown"] and not points["disabled"] and points["options"] == ["", "a35_w7", "a7_w35"]
                   and points["height"] >= (44 if width < 768 else 32), f"point select {width}: {none} {points}")
            driver.execute(submit_kind, ["electrical_supply"])
            supply = driver.execute(POINT)
            verify(len(supply["options"]) > 1 and "a7_w35" not in supply["options"] and set(supply["kinds"]) == {"electrical_supply"}, f"points of another kind offered: {supply}")
        driver.execute(submit_kind, ["rating_point_air_water"])
        submit_line("set('title', 'Heizleistung'); set('settitle', 'Leistungsdaten'); set('datatype', 'number'); set('unitcode', 'kW'); set('conditionkey', 'a7_w35');")
        driver.wait("return document.readyState === 'complete' && [...document.querySelectorAll('[data-template-line] strong')].some(e => e.textContent.startsWith('Heizleistung bei '))", 15)
        verify(sql("SELECT CONCAT(attrkey, '/', conditionkind, '/', conditionkey) FROM itematrtemplateline WHERE title = 'Heizleistung' AND deleted = 0") == "heizleistung/rating_point_air_water/a7_w35", "line for a point not saved")
        heating = sql("SELECT id FROM itematrtemplateline WHERE title = 'Heizleistung' AND deleted = 0")
        named = driver.execute(f"return document.querySelector('[data-template-line=\"{heating}\"] strong').textContent.trim()")
        verify(named.startswith("Heizleistung bei ") and "a7_w35" not in named, f"line not named after its point: {named}")
        driver.execute("document.querySelector('[data-template-new]').click()")
        driver.execute(submit_kind, ["rating_point_air_water"])
        submit_line("set('title', 'Heizleistung'); set('settitle', 'Leistungsdaten'); set('datatype', 'number'); set('unitcode', 'kW'); set('attrkey', 'heizleistung'); set('conditionkey', 'a7_w35');")
        wait_idle()
        twice = driver.execute(POINT)
        verify(twice["message"] and "schon" in twice["message"] and sql("SELECT COUNT(*) FROM itematrtemplateline WHERE title = 'Heizleistung' AND deleted = 0") == "1", f"the same point twice not refused: {twice}")
        shot("template-point-1280")
        open_tab(1280, "template-point-gap")
        driver.execute("document.querySelector('[data-attribute-template]').open = true;")
        gap = driver.execute(f"var l = document.querySelector('[data-template-line=\"{heating}\"]'); return l ? l.querySelector('label').firstChild.textContent.trim() : null")
        verify(gap == named, f"the gap does not name its point: {gap} / {named}")
        # The point removed: the gap keeps its name, says so and takes no input; the template marks the line and keeps the point.
        sql("UPDATE itematrcondition SET deleted = 1 WHERE conditionkey = 'a7_w35'")
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            open_tab(width, "template-point-removed")
            driver.execute("document.querySelector('[data-attribute-template]').open = true;")
            removed = driver.execute(f"""var l = document.querySelector('[data-template-line="{heating}"]'), i = l.querySelector('[data-template-value]'), d = document.getElementById(i.getAttribute('aria-describedby') || '');
                return {{name: l.querySelector('label').firstChild.textContent.trim(), disabled: i.disabled, hint: d ? d.textContent.trim() : null}};""")
            verify(removed == {"name": named, "disabled": True, "hint": "Bezugsbedingung nicht mehr aktiv"}, f"removed point at the item {width}: {removed}")
            shot(f"attributes-template-point-removed-{width}")
        open_template(390)
        driver.execute(f"document.querySelector('[data-template-line=\"{heating}\"] [data-template-op=\"edit\"]').click()")
        kept = driver.execute(f"""var f = document.querySelector('[data-template-form]'), s = f.elements['fields[conditionkey]'];
            return {{marked: !!document.querySelector('[data-template-line="{heating}"] [data-template-point-inactive]'), value: s.value, text: s.selectedOptions[0].textContent.trim()}};""")
        verify(kept["marked"] and kept["value"] == "a7_w35" and kept["text"] == "Heizen A7/W35 (nicht mehr aktiv)", f"removed point in the template: {kept}")
        shot("template-point-removed-390")
        verify(json.loads(request(template, {"op": "remove", "line": heating}, ajax=True)).get("ok"), "line for a point not removed")
        sql("UPDATE itematrcondition SET deleted = 0 WHERE conditionkey = 'a7_w35'")
        # Check of a value: an imported value is unchecked; marked as checked it names who checked it and offers to take the
        # check back; a change afterwards shows "Seit Prüfung geändert"; taken back, it is unchecked again.
        sql(f"UPDATE itematr SET origin = 'import' WHERE id = {refrigerant}")
        def review_state():
            return driver.execute(f"""var li = document.querySelector('[data-attribute="{refrigerant}"]'); return {{badges: [...li.querySelectorAll('[data-review-badge]')].filter(b => !b.hidden).map(b => b.textContent.trim()),
                text: li.querySelector('[data-review-text]').textContent.trim(), origin: (li.querySelector('.dw-item-attribute__origin') || {{}}).textContent || null,
                mark: !li.querySelector('[data-review="mark"]').hidden, unmark: !li.querySelector('[data-review="unmark"]').hidden,
                focus: document.activeElement ? document.activeElement.getAttribute('data-review') : null, failed: !!li.querySelector('.dw-field-error')}};""")
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            open_tab(width, "review")
        before = review_state()
        report.append({"reviewBefore": before})
        verify(before["badges"] == ["Ungeprüft"] and before["text"] == "Noch nicht geprüft" and before["origin"] == "Aus Import" and before["mark"] and not before["unmark"], f"unchecked import wrong: {before}")
        driver.execute(f"var li = document.querySelector('[data-attribute=\"{refrigerant}\"]'); li.querySelector('details').open = true; li.querySelector('[data-review=\"mark\"]').click();")
        wait_idle()
        marked = review_state()
        report.append({"reviewMarked": marked})
        verify(not marked["badges"] and re.fullmatch(r"Geprüft am \d\d\.\d\d\.\d{4} \d\d:\d\d von Admin", marked["text"]) and not marked["mark"] and marked["unmark"] and marked["focus"] == "unmark" and not marked["failed"]
               and sql(f"SELECT reviewed IS NOT NULL AND reviewhash IS NOT NULL FROM itematr WHERE id = {refrigerant}") == "1", f"mark wrong: {marked}")
        shot("attributes-review-1280")
        sql(f"UPDATE itematr SET value = 'R600a', description = 'R600a' WHERE id = {refrigerant}")
        open_tab(1280, "review-changed")
        changed = review_state()
        verify(changed["badges"] == ["Seit Prüfung geändert"] and "seitdem geändert" in changed["text"] and changed["mark"] and changed["unmark"], f"change after check not shown: {changed}")
        driver.execute(f"var li = document.querySelector('[data-attribute=\"{refrigerant}\"]'); li.querySelector('details').open = true; li.querySelector('[data-review=\"unmark\"]').click();")
        wait_idle()
        undone = review_state()
        verify(undone["badges"] == ["Ungeprüft"] and undone["text"] == "Noch nicht geprüft" and undone["focus"] == "mark"
               and sql(f"SELECT COALESCE(reviewed, '') FROM itematr WHERE id = {refrigerant}") == "", f"unmark wrong: {undone}")
        # A link to the attributes (#tabattributes, as from an import result) opens them at the first value still to check:
        # its settings open, the focus on "Als geprüft markieren", in view; the address drops the hash.
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/items/item")
            driver.navigate(f"http://127.0.0.1:{port}/items/item/edit/id/{item}#tabattributes")
            driver.wait("return document.readyState === 'complete' && (!window.jQuery || jQuery.active === 0)", 15)
            time.sleep(0.3)
            linked = driver.execute("""var first = [...document.querySelectorAll('#tabattributes [data-attribute]')].find(li => li.querySelector('[data-review-badge]:not([hidden])')),
                f = document.activeElement, r = f.getBoundingClientRect(), tab = document.querySelector('.dw-tabs__item.is-active > .dw-tabs__link'), at = f.closest('[data-attribute]');
                return {tab: tab && tab.getAttribute('href'), hash: location.hash, first: first ? first.getAttribute('data-attribute') : null, open: !!(first && first.querySelector('details').open),
                    focus: f.getAttribute('data-review'), at: at ? at.getAttribute('data-attribute') : null, visible: r.top >= 0 && r.bottom <= innerHeight, errors: window.__errors || []};""")
            report.append({"tabLinked": linked, "width": width})
            verify(linked["tab"] == "#tabattributes" and linked["hash"] == "" and linked["first"] and linked["open"] and linked["focus"] == "mark"
                   and linked["at"] == linked["first"] and linked["visible"] and not linked["errors"], f"tab link {width}: {linked}")
            shot(f"attributes-linked-{width}")
        # A link may name its target (?attributes=..., from the check of the item list): the template opens at its first gap;
        # an unknown target behaves like none; the address drops the parameter with the hash.
        LINKED = """var f = document.activeElement, r = f.getBoundingClientRect(), d = document.querySelector('[data-attribute-template]'), at = f.closest('[data-attribute]');
            return {search: location.search, hash: location.hash, templateOpen: !!(d && d.open), line: (f.closest('[data-template-line]') || {getAttribute: () => null}).getAttribute('data-template-line'),
                field: f.getAttribute('data-attribute-field') || f.getAttribute('data-review') || f.tagName.toLowerCase(), at: at ? at.getAttribute('data-attribute') : null,
                open: !!(at && at.querySelector('details').open), visible: r.top >= 0 && r.bottom <= innerHeight, errors: window.__errors || []};"""
        def follow(query):
            driver.navigate(f"http://127.0.0.1:{port}/items/item")
            driver.navigate(f"http://127.0.0.1:{port}/items/item/edit/id/{item}{query}#tabattributes")
            driver.wait("return document.readyState === 'complete' && (!window.jQuery || jQuery.active === 0)", 15)
            time.sleep(0.3)
            return driver.execute(LINKED)
        gap = driver.execute("var l = document.querySelector('[data-attribute-template] [data-template-line]'); return l && l.getAttribute('data-template-line')")
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            linked = follow("?attributes=template")
            report.append({"tabLinkedTemplate": linked, "width": width})
            verify(linked["search"] == "" and linked["hash"] == "" and linked["templateOpen"] and gap and linked["line"] == gap and linked["visible"] and not linked["errors"], f"template link {width}: {linked}")
            shot(f"attributes-linked-template-{width}")
        linked = follow("?attributes=elsewhere")
        verify(linked["search"] == "" and linked["field"] == "mark" and not linked["templateOpen"] and not linked["errors"], f"unknown link target: {linked}")
        # Values without their unit or in a contradiction carry data-attribute-check (set by the check of the item list): the
        # link opens the first of them, at its unit or at its settings.
        for target, attribute, field in [("unit", current, "unitcode"), ("unit", refrigerant, "datatype"), ("conflict", noise, "summary")]:
            driver.execute(f"""document.querySelectorAll('#tabattributes [data-attribute-check]').forEach(li => li.removeAttribute('data-attribute-check'));
                document.querySelector('[data-attribute="{attribute}"]').setAttribute('data-attribute-check', 'other {target}');
                document.querySelectorAll('#tabattributes details').forEach(d => d.open = false); history.replaceState(null, '', location.pathname + '?attributes={target}');
                jQuery('#tabattributes').trigger('dewawi:tab-linked');""")
            linked = driver.execute(LINKED)
            report.append({"tabLinkedCheck": linked, "target": target})
            verify(linked["search"] == "" and linked["at"] == str(attribute) and linked["open"] and linked["field"] == field and linked["visible"] and not linked["errors"], f"{target} link: {linked}")
            shot(f"attributes-linked-{target}-{field}-390")
        driver.emulate_viewport(390)
        open_tab(390, "review-390")
        driver.execute(f"document.querySelector('[data-attribute=\"{refrigerant}\"] details').open = true;")
        m = driver.execute(METRICS); m.update({"page": "review-open", "width": 390}); report.append(m)
        low = driver.execute(f"return [...document.querySelectorAll('[data-attribute=\"{refrigerant}\"] [data-review]')].filter(b => !b.hidden).map(b => b.getBoundingClientRect().height)")
        verify(not m["errors"] and m["overflow"] <= 0 and not m["outside"] and low and min(low) >= 44, f"review 390: {m} {low}")
        shot("attributes-review-390")
        # Units for numbers stored without one (K3a): the item page offers the unit its display text names, one click takes
        # it over; the page for all values of a text marks the text it was opened for and confirms them in one step.
        sql(f"""INSERT INTO itematr (parentid, atrsetid, title, value, description, uom, ordering, clientid, created, datatype) VALUES
            ({item}, {perf}, 'Leistungsaufnahme', '3.2', '', 'kW', 5, {client_id}, {now}, 'number'),
            ({item}, {perf}, 'Drehzahl', '1450', '', 'U/min', 6, {client_id}, {now}, 'number'),
            ({other}, 0, 'Leistungsaufnahme', '2.8', '', 'kW', 2, {client_id}, {now}, 'number')""")
        # Legacy values without a type: a numeric value whose text names one unit becomes a number with that unit.
        sql(f"""INSERT INTO itematr (parentid, atrsetid, title, value, description, uom, ordering, clientid, created, datatype) VALUES
            ({item}, {perf}, 'Nettogewicht', '12,5', '', 'kg', 7, {client_id}, {now}, NULL),
            ({other}, 0, 'Nettogewicht', '8', '', 'kg', 3, {client_id}, {now}, NULL)""")
        weight = int(sql(f"SELECT id FROM itematr WHERE parentid = {item} AND title = 'Nettogewicht'"))
        power = int(sql(f"SELECT id FROM itematr WHERE parentid = {item} AND title = 'Leistungsaufnahme'"))
        speed = int(sql(f"SELECT id FROM itematr WHERE parentid = {item} AND title = 'Drehzahl'"))
        other_power = int(sql(f"SELECT id FROM itematr WHERE parentid = {other} AND title = 'Leistungsaufnahme'"))
        sql(f"UPDATE itematr SET reviewed = NOW(), reviewedby = 1, reviewhash = '{zero}' WHERE id = {other_power}")
        def suggestion(attribute):
            return driver.execute(f"""var li = document.querySelector('[data-attribute="{attribute}"]'), s = li.querySelector('[data-attribute-unit-suggestion]'), a = s.querySelector('a');
                return {{shown: !s.hidden, text: s.querySelector('[data-attribute-unit-suggestion-text]').textContent.trim(), code: s.querySelector('[data-attribute-unit-apply]').value,
                    link: a ? a.getAttribute('href') : null, unit: li.querySelector('[data-attribute-field="unitcode"]').value,
                    at: s.closest('.dw-field').querySelector('[data-attribute-field]').getAttribute('data-attribute-field'), unitShown: !li.querySelector('[data-attribute-unit]').hidden,
                    typeHint: !li.querySelector('[data-attribute-datatype-hint]').hidden, refused: (s.querySelector('.dw-field-error') || {{}}).textContent || null,
                    heights: [...s.querySelectorAll('button')].map(b => b.getBoundingClientRect().height)}};""")
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            open_tab(width, "unit-suggestion")
            driver.execute(f"document.querySelector('[data-attribute=\"{power}\"] details').open = true; document.querySelector('[data-attribute=\"{weight}\"] details').open = true;")
            offered, none, untyped = suggestion(power), suggestion(speed), suggestion(weight)
            report.append({"unitSuggestion": offered, "unitNone": none, "unitUntyped": untyped, "width": width})
            verify(untyped["shown"] and untyped["text"] == "Zahl mit Einheit laut Anzeigetext: kg." and untyped["code"] and untyped["at"] == "datatype" and not untyped["unitShown"]
                   and not untyped["typeHint"] and untyped["link"] == f"/items/item/units?uom=kg&item={item}" and min(untyped["heights"]) >= (44 if width < 768 else 32), f"untyped suggestion {width}: {untyped}")
            verify(offered["shown"] and offered["text"] == "Einheit laut Anzeigetext: kW." and offered["code"] and offered["unit"] == "" and offered["at"] == "unitcode"
                   and offered["link"] == f"/items/item/units?uom=kW&item={item}" and min(offered["heights"]) >= (44 if width < 768 else 32), f"unit suggestion {width}: {offered}")
            verify(not none["shown"], f"a display text naming no unit offers one: {none}")
            m = driver.execute(METRICS); m.update({"page": "unit-suggestion-open", "width": width}); report.append(m)
            verify(not m["errors"] and m["overflow"] <= 0 and not m["outside"] and not m["raw"], f"unit suggestion layout {width}: {m}")
            shot(f"attributes-unit-suggestion-{width}")
        driver.execute(f"document.querySelector('[data-attribute=\"{power}\"] [data-attribute-unit-apply]').click();")
        wait_idle()
        applied = suggestion(power)
        verify(not applied["shown"] and applied["unit"] == offered["code"] and sql(f"SELECT unitcode FROM itematr WHERE id = {power}") == offered["code"]
               and driver.execute("return document.activeElement && document.activeElement.getAttribute('data-attribute-field')") == "unitcode", f"taking over the unit: {applied}")
        # A suggestion the server no longer makes is refused at the button, with its reason; nothing changes.
        driver.execute(f"var b = document.querySelector('[data-attribute=\"{weight}\"] [data-attribute-unit-apply]'); b.dataset.code = b.value; b.value = 'g'; b.click();")
        wait_idle()
        stale = suggestion(weight)
        verify(stale["shown"] and stale["refused"] and "keine eindeutige Einheit" in stale["refused"] and sql(f"SELECT CONCAT(value, '/', COALESCE(datatype, ''), '/', COALESCE(unitcode, '')) FROM itematr WHERE id = {weight}") == "12,5//",
               f"an outdated suggestion was taken over: {stale}")
        shot("attributes-unit-untyped-error-1280")
        driver.execute(f"var b = document.querySelector('[data-attribute=\"{weight}\"] [data-attribute-unit-apply]'); b.value = b.dataset.code; b.click();")
        wait_idle()
        typed = suggestion(weight)
        verify(not typed["shown"] and typed["unitShown"] and typed["unit"] == untyped["code"] and driver.execute("return document.activeElement && document.activeElement.getAttribute('data-attribute-field')") == "unitcode"
               and driver.execute(f"return document.querySelector('[data-attribute=\"{weight}\"] [data-attribute-field=\"datatype\"]').value") == "number"
               and sql(f"SELECT CONCAT(value, '/', datatype, '/', unitcode, '/', uom) FROM itematr WHERE id = {weight}") == f"12.5/number/{untyped['code']}/kg", f"taking over number and unit: {typed}")
        shot("attributes-unit-untyped-applied-1280")
        UNITS = """var rows = [...document.querySelectorAll('[data-unit-group]')];
            return {rows: rows.map(r => [r.getAttribute('data-unit-group'), r.classList.contains('is-current'), !!r.querySelector('[data-unit-confirm]'), r.innerText.replace(/\\s+/g, ' ').trim()]),
                focus: document.activeElement ? document.activeElement.hasAttribute('data-unit-confirm') && document.activeElement.closest('tr').getAttribute('data-unit-group') : null,
                heights: [...document.querySelectorAll('[data-unit-confirm]')].map(b => b.getBoundingClientRect().height), overflow: document.documentElement.scrollWidth - innerWidth,
                raw: (document.body.innerText.match(/\\b[A-Z][A-Z0-9]+_[A-Z0-9_]{3,}\\b/g) || []), errors: window.__errors || []};"""
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/items/item/units?uom=kW&item={item}")
            driver.wait("return document.readyState === 'complete'", 15)
            units = driver.execute(UNITS); units["width"] = width; report.append({"units": units})
            verify(not units["errors"] and units["overflow"] <= 0 and not units["raw"] and units["focus"] == "kW" and min(units["heights"]) >= (44 if width < 768 else 32), f"units page {width}: {units}")
            rows = {row[0]: row for row in units["rows"]}
            verify(rows["kW"][1] and rows["kW"][2] and "Werte: 3 · Artikel: 2" in rows["kW"][3] and "Davon geprüft: 1" in rows["kW"][3]
                   and not rows["U/min"][1] and not rows["U/min"][2] and "keine eindeutige Einheit" in rows["U/min"][3], f"units rows {width}: {rows}")
            # The legacy values without a type count with their text: "9 kW" and "12,5 kW …" under kW, "42 kg" and "8 kg" under kg.
            verify("Davon ohne Typ: 2 – werden beim Übernehmen zu Zahlen" in rows["kW"][3] and "Werte: 2 · Artikel: 2 Davon ohne Typ: 2" in rows["kg"][3] and rows["kg"][2]
                   and "Werte ohne Typ werden dabei zu Zahlen" in driver.execute("return document.querySelector('[data-units]').innerText"), f"untyped values on the units page {width}: {rows}")
            shot(f"units-{width}")
        driver.execute("document.querySelector('[data-unit-group=\"kW\"] [data-unit-confirm]').click();")
        wait_idle()
        done = driver.execute("""var r = document.querySelector('[data-unit-group="kW"]'), t = r.querySelector('[data-unit-result]');
            return {result: t.hidden ? null : t.textContent.trim(), button: !!r.querySelector('[data-unit-confirm]'), checked: !!r.querySelector('[data-unit-checked], [data-unit-untyped]'), focus: document.activeElement === t};""")
        report.append({"unitsConfirmed": done})
        verify(done == {"result": "Übernommen (kW): 3", "button": False, "checked": False, "focus": True} and sql(f"SELECT unitcode FROM itematr WHERE id = {other_power}") == offered["code"]
               and sql(f"SELECT CONCAT(value, '/', datatype, '/', unitcode, '/', description) FROM itematr WHERE parentid = {other} AND title = 'Kälteleistung'") == f"9/number/{offered['code']}/9 kW"
               and sql(f"SELECT COALESCE(unitcode, '') FROM itematr WHERE id = {speed}") == "", f"confirming a display text: {done}")
        shot("units-confirmed-390")
        # A display text that names no unit is refused with its reason; nothing changes.
        refused = json.loads(request("/items/item/units", {"op": "confirm", "uom": "U/min"}, ajax=True, expected=422))
        verify(not refused["ok"] and "keine eindeutige Einheit" in refused["message"] and sql(f"SELECT COALESCE(unitcode, '') FROM itematr WHERE id = {speed}") == "", f"a text without unit was confirmed: {refused}")
        driver.emulate_viewport(1280)
        driver.navigate(f"http://127.0.0.1:{port}/items/item/condition?item={item}")
        driver.wait("return document.readyState === 'complete'", 15)
        verify(driver.execute("return [...document.querySelectorAll('a')].some(a => a.getAttribute('href') === '/items/item/units?item=" + str(item) + "')"), "the conditions page lacks the way to the units page")
        # Without the right to see technical data the page names a source but offers none to choose.
        sql("CREATE TABLE permission_technical AS SELECT * FROM permission")
        sql("""UPDATE permission SET items = JSON_REMOVE(items, '$.technicaldataset') WHERE userid = 1""")
        try:
            page = request(f"/items/item/edit/id/{item}")
            verify('data-attribute-field="sourcedatasetid"' not in page and "nur mit Recht für technische Daten sichtbar" in page, "a source is offered without the right to see technical data")
        finally:
            sql("UPDATE permission p JOIN permission_technical b ON b.id = p.id SET p.items = b.items")
        # A public mark is exactly 1 or 0; anything else is refused and changes nothing (PIM-132 E-5).
        before = published(point)
        for value in ["yes", "", "01", "true", "1 "]:
            answer = request("/items/item/condition", {"op": "publish", "id": str(point), "published": value}, ajax=True, expected=None)
            verify('"ok":false' in answer.replace(" ", "") and published(point) == before, f"public mark {value!r} accepted: {answer[:160]}")
        # Readers have no edit page and no attributes; a save from them is refused and changes nothing.
        sql("CREATE TABLE permission_backup AS SELECT * FROM permission")
        sql("""UPDATE permission SET items = '{"item":["view"]}'""")
        try:
            page = request(f"/items/item/edit/id/{item}", expected=None)
            view = request(f"/items/item/view/id/{item}", expected=None)
            refused = request(f"/items/item/attribute/id/{item}", {"attribute": str(noise), "field": "visibility", "value": "public"}, ajax=True, expected=None)
            request(f"/items/item/review/id/{item}", {"attrid": str(refrigerant), "do": "mark"}, ajax=True, expected=None)
            units = request("/items/item/units", expected=None)
            unitsPost = request("/items/item/units", {"op": "confirm", "uom": "U/min"}, ajax=True, expected=None)
            verify("data-units" not in units and '"ok":true' not in unitsPost.replace(" ", ""), "a reader opens the units page")
            conditionPage = request("/items/item/condition", expected=None)
            conditionPost = request("/items/item/condition", {"op": "publish", "id": str(point), "published": "1"}, ajax=True, expected=None)
            report.append({"readerConditionPost": re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", conditionPost))[:160]})
            verify("data-condition-publish" not in conditionPage and '"ok":true' not in conditionPost.replace(" ", "") and published(point) == "0", "a reader marks a reference condition public")
            # The template page needs the edit right (VM-61): a reader is sent to the item list, and reading it as JSON,
            # adding, changing or removing a line is refused; no line changes.
            lines = "SELECT GROUP_CONCAT(CONCAT_WS('/', id, attrkey, title, visibility, deleted, COALESCE(modified, '')) ORDER BY id) FROM itematrtemplateline"
            before = sql(lines)
            templatePage = request(template, expected=302)
            verify("data-template-form" not in templatePage and location.rstrip("/").endswith("/items/item"), f"a reader opens the template page: {location}")
            for data in [None, {"op": "save", "line": "0", "fields[title]": "Leser", "fields[datatype]": "text"},
                         {"op": "save", "line": voltage, "fields[attrkey]": "nennspannung", "fields[title]": "Nennspannung", "fields[datatype]": "number", "fields[unitcode]": "V", "fields[visibility]": "internal"},
                         {"op": "remove", "line": voltage}]:
                answer = request(template, data, ajax=True, expected=403)
                verify('"ok":true' not in answer.replace(" ", "") and "data-template" not in answer, f"a reader's template request {data} answered: {answer[:160]}")
            verify(sql(lines) == before, "a reader's template request changed a line")
            report.append({"readerEdit": "data-attribute-settings" in page, "readerView": "data-attribute-settings" in view, "readerPost": re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", refused))[:160]})
            verify("data-attribute-settings" not in page and "data-attribute-settings" not in view, "a reader gets the attribute settings")
            verify(sql(f"SELECT COALESCE(visibility, '') FROM itematr WHERE id = {noise}") == "" and sql(f"SELECT COALESCE(reviewed, '') FROM itematr WHERE id = {refrigerant}") == "", "a reader's POST changed the attribute")
        finally:
            sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
    finally:
        driver.close()
    if out:
        (out / "report.json").write_text(json.dumps(report, indent=1, ensure_ascii=False))

finally:
    if server.poll() is None:
        os.killpg(server.pid, signal.SIGTERM)
    try:
        server.wait(timeout=10)
    except subprocess.TimeoutExpired:
        os.killpg(server.pid, signal.SIGKILL)
        server.wait()
    server_log.close()
    session_file = root / "session" / ("sess_" + session_id)
    session_file.unlink(missing_ok=True)

print(f"PASS: {checks} real HTTP attribute comparison and visibility checks (groups, channels, saving, key, unit, condition, source, reference conditions, same point, public mark, translations, titles in further languages, switch off public, internal condition hint, check status, tab link, link targets, template, template points, unit suggestions and their page, refused number, unit, reference and condition, reader incl. template page; DE 1280/390)")
