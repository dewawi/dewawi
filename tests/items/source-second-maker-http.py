#!/usr/bin/env python3
"""The manufacturer document flow through the pages for a second, invented maker whose documents are laid out unlike the
first pilot (source-second-maker-fixtures.php): the maker on its page, three PDFs uploaded at once and read, a format rule
per area built in the editor, new items, the previews and one confirmation per document, and a second price list as Excel
workbook through the link of the document page; every stored value is compared with the documents, every page checked at
390 and 1280 px. DEWAWI_SECOND_MAKER_REPORT and DEWAWI_SECOND_MAKER_SHOTS name an optional report file and screenshot
folder."""

from pathlib import Path
import atexit
import base64
import html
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
DATABASE = "dewawi_second_maker_test"

# A fresh installation (structure.sql, data.sql with its administrator) in a MariaDB server of this run, served from a
# site copy whose configs/database.ini names that server; the configuration of the checkout is never read.
work = Path(tempfile.mkdtemp(prefix="dewawi-second-maker-"))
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
# The browser loads scripts and styles as files; every other request goes through the real front controller, also for
# stored files under /media/, as the rewrite rules of .htaccess do.
(root / "router.php").write_text("<?php\n$file = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
                                 "if (preg_match('#^/(js|css|images|library)/#', $_SERVER['REQUEST_URI']) && is_file($file)) return false;\n"
                                 "$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';\n$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';\n"
                                 "require __DIR__ . '/index.php';\n")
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


def verify(condition, message):
    if not condition:
        raise RuntimeError(message)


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

spec = importlib.util.spec_from_file_location("source_page_browser", repository / "tests/site/accessibility-http.py")
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)


def sql(query):
    return subprocess.run(client + [DATABASE, "-N", "-B", "-e", query], check=True, capture_output=True, text=True).stdout.strip()




def raw_sql(query):
    return subprocess.run(client + [DATABASE, "-N", "-B", "-r", "-e", query], check=True, capture_output=True, text=True).stdout.strip()


client_id = int(sql("SELECT clientid FROM user WHERE admin = 1 ORDER BY id LIMIT 1"))
library = root / "files/library"
library.mkdir()
stat = library.stat()
(library / "protection.json").write_text(json.dumps({"place": f"{root.resolve()}|{stat.st_dev}:{stat.st_ino}", "state": "protected", "checked": "2026-12-29 10:00:00"}))
(root / "cron/cli").mkdir(parents=True)
shutil.copy(repository / "application/cli/source-worker.php", root / "cron/cli/source-worker.php")
shots = Path(os.environ["DEWAWI_SECOND_MAKER_SHOTS"]) if os.environ.get("DEWAWI_SECOND_MAKER_SHOTS") else None
out = Path(os.environ["DEWAWI_SECOND_MAKER_REPORT"]) if os.environ.get("DEWAWI_SECOND_MAKER_REPORT") else None
files = work / "documents"
generated = subprocess.run(["php", str(repository / "tests/items/source-second-maker-fixtures.php"), "--out=" + str(files)], capture_output=True, text=True)
verify(generated.returncode == 0, generated.stdout + generated.stderr)
expected = json.loads((files / "expected.json").read_text())
report = {"steps": {}, "overflow": {}, "worker_runs": [], "findings": []}

# The tenant's technical setup the flow relies on (not part of the document flow): a technical group with its template,
# two rating points and three items of the second maker; an item category for new items. The maker itself is made on
# its page below.
sql(f"INSERT INTO category (parentid, shopid, type, title, activated, clientid) VALUES (0, 0, 'technical', 'Kaltwassersaetze', 1, {client_id})")
group = int(sql("SELECT MAX(id) FROM category WHERE type = 'technical'"))
sql(f"INSERT INTO category (parentid, shopid, type, title, activated, clientid) VALUES (0, 0, 'item', 'Kaelteanlagen', 1, {client_id})")
item_category = int(sql("SELECT MAX(id) FROM category WHERE type = 'item'"))
sql(f"INSERT INTO itematrtemplate (clientid, categoryid, title, created, createdby) VALUES ({client_id}, {group}, 'Kaltwassersatz', NOW(), 1)")
template = int(sql("SELECT MAX(id) FROM itematrtemplate"))
for key, title, unit, kind in [("cooling_capacity", "Kaelteleistung", "kW", "rating_point_air_water"), ("sound_power", "Schallleistungspegel", "dBA", None), ("refrigerant_charge", "Kaeltemittelfuellung", "kg", None)]:
    sql(f"INSERT INTO itematrtemplateline (clientid, templateid, attrkey, settitle, title, datatype, unitcode, conditionkind, created, createdby) VALUES ({client_id}, {template}, '{key}', 'Technik', '{title}', 'number', '{unit}', {('NULL' if kind is None else repr(kind))}, NOW(), 1)")
for key, title, water in [("a35_w7", "A35/W7", "7"), ("a35_w18", "A35/W18", "18")]:
    parameters = json.dumps({"mode": "cooling", "air_in": "35", "water_out": water})
    sql(f"INSERT INTO itematrcondition (clientid, conditionkey, revision, kind, title, parameters_json, created, createdby) VALUES ({client_id}, '{key}', 1, 'rating_point_air_water', '{title}', '{parameters}', NOW(), 1)")
existing = expected["models"][:3]
for index, number in enumerate(existing):
    sql(f"INSERT INTO item (clientid, catid, shopid, sku, title, manufacturersku, currency, cost, price, deleted, techgroupid) VALUES ({client_id}, {item_category}, 0, 'K-10{index}', 'Kaltwassersatz luftgekühlt', '{number}', 'EUR', 0, 0, 0, {group})")


def worker():
    started = time.monotonic()
    result = subprocess.run([*php, "cron/cli/source-worker.php", "--seconds=120"], cwd=root, capture_output=True, text=True, timeout=600)
    verify(result.returncode == 0, result.stdout + result.stderr[-2000:])
    report["worker_runs"].append(round(time.monotonic() - started, 1))


base = f"http://127.0.0.1:{port}"
state = "return {text: document.body.innerText, status: [...document.querySelectorAll('[role=status]')].map(s => s.innerText), alerts: [...document.querySelectorAll('[role=alert]')].map(s => s.innerText), notes: [...document.querySelectorAll('[role=note]')].map(s => s.innerText)};"
ready = "return document.readyState === 'complete' && !window.dwBefore"


def submit(script, args=None, timeout=120):
    """Runs a script that leaves the page (a click or submit) and waits for the next page."""
    driver.execute("window.dwBefore = true; " + script, args or [])
    driver.wait(ready, timeout)
    errors = driver.execute("return window.dwTestErrors || [];")
    if errors:
        report["findings"].append({"where": driver.execute("return location.pathname + location.search;"), "js_errors": errors})


def widths(name):
    """The page at 390 and 1280 px: horizontal overflow and a screenshot of each."""
    result = {}
    for width in [390, 1280]:
        driver.emulate_viewport(width)
        result[width] = driver.execute("return document.documentElement.scrollWidth - innerWidth;")
        if shots:
            (shots / f"{name}-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
    report["overflow"][name] = result


def editor(area, meanings, settings, models=None):
    """Builds the rule of an area in the editor of the open file: a meaning (and unit, condition) per head, then saves."""
    submit("document.querySelector(\"[data-source-rules] a[href*='area=" + area + "']\").click();")
    if models is not None:
        submit("document.querySelector('#source-rule-models').value = arguments[0]; document.querySelector('#source-rule-models').form.submit();", [str(models)])
    heads = driver.execute("return [...document.querySelectorAll('.dw-source-rule-heads > li strong')].map(s => s.innerText.trim());")
    widths(f"editor-{area}")
    driver.emulate_viewport(1280)
    missing = [head for head in meanings if head not in heads]
    for head, (meaning, unit, condition) in meanings.items():
        driver.execute("var li = [...document.querySelectorAll('.dw-source-rule-heads > li')].find(l => l.querySelector('strong').innerText.trim() === arguments[0]); if (!li) return;"
                       " var s = li.querySelector('select[name^=meaning]'); s.value = arguments[1]; s.dispatchEvent(new Event('change', {bubbles: true}));"
                       " if (arguments[2]) li.querySelector('select[name^=unit]').value = arguments[2]; if (arguments[3]) li.querySelector('select[name^=condition]').value = arguments[3];", [head, meaning, unit, condition])
    chosen = driver.execute("return [...document.querySelectorAll('.dw-source-rule-heads > li')].map(l => [l.querySelector('strong').innerText.trim(), l.querySelector('select[name^=meaning]').value,"
                            " (l.querySelector('select[name^=unit]') || {}).value || '', (l.querySelector('select[name^=condition]') || {}).value || '']);")
    for selector, value in settings.items():
        driver.execute("var s = document.querySelector(arguments[0]); s.value = arguments[1]; s.dispatchEvent(new Event('change', {bubbles: true}));", [selector, value])
    submit("document.querySelector('button[name=step][value=rule]').click();")
    after = driver.execute(state)
    report["steps"][f"editor_{area}"] = {"heads": heads, "missing": missing, "chosen": chosen, "status": after["status"], "alerts": after["alerts"], "still_editor": driver.execute("return !!document.querySelector('#source-rule-name');")}
    verify(not report["steps"][f"editor_{area}"]["still_editor"], f"The {area} rule was not saved: {after['alerts']} {after['notes']}")


def open_file(name):
    driver.emulate_viewport(1280)
    driver.navigate(f"{base}/items/item/import?format=source&manufacturerid={manufacturer}")
    driver.wait(ready, 30)
    submit("[...document.querySelectorAll('[data-source-state] a')].find(a => a.innerText.replace(/\\s/g, '') === arguments[0]).click();", [name])
    verify(driver.execute("return !!document.querySelector('[data-source-rules]');"), f"The take-over of {name} did not open")


def confirm(name):
    """Opens every preview detail, records the preview, and takes over every offered area with the one confirmation."""
    driver.execute("document.querySelectorAll('details').forEach(d => d.open = true);")
    preview = driver.execute(state)
    widths(f"preview-{name}")
    driver.emulate_viewport(1280)
    takes = driver.execute("return [...document.querySelectorAll('input[name^=take]')].map(i => [i.name, i.checked]);")
    report["steps"][f"preview_{name}"] = {"text": preview["text"][:12000], "alerts": preview["alerts"], "takes": takes}
    verify(driver.execute("return !!document.querySelector('button[value=confirm]');"), f"Nothing to take over in {name}: {preview['alerts']} {preview['text'][:1500]}")
    driver.execute("document.querySelectorAll('input[name^=take]').forEach(i => i.checked = true);")
    submit("document.querySelector('button[value=confirm]').click();", timeout=300)
    done = driver.execute(state)
    report["steps"][f"done_{name}"] = {"status": done["status"], "alerts": done["alerts"]}


try:
    driver = browser.WebDriver()
    try:
        driver.navigate(f"{base}/admin")
        driver.add_cookie("PHPSESSID", session_id)
        driver.emulate_viewport(1280)
        # 1. The maker on its page: a new entry and its name, saved as the page saves its fields.
        driver.navigate(f"{base}/admin/manufacturer")
        driver.wait("return document.readyState === 'complete'", 30)
        report["steps"]["maker_list"] = driver.execute("return [...document.querySelectorAll('button, a.dw-btn')].map(b => [b.className, b.getAttribute('data-action'), (b.title || b.getAttribute('aria-label') || b.innerText).trim()]).slice(0, 30);")
        driver.execute("var b = [...document.querySelectorAll('button, a')].find(b => b.classList.contains('add') || /^Neu/.test((b.title || b.getAttribute('aria-label') || b.innerText).trim())); window.dwBefore = true; b.click();")
        driver.wait("return document.readyState === 'complete' && !!document.querySelector('input[name=name]')", 30)
        report["steps"]["maker_page"] = driver.execute("return location.pathname;")
        driver.execute("var n = document.querySelector('input[name=name]'); n.focus(); n.value = 'Synth-C Kältetechnik'; n.dispatchEvent(new Event('input', {bubbles: true})); n.dispatchEvent(new Event('change', {bubbles: true})); n.blur();")
        for _ in range(50):
            if sql("SELECT COUNT(*) FROM manufacturer WHERE name = 'Synth-C Kältetechnik' AND deleted = 0") == "1":
                break
            time.sleep(0.2)
        manufacturer = int(sql("SELECT id FROM manufacturer WHERE name = 'Synth-C Kältetechnik' AND deleted = 0") or 0)
        report["steps"]["maker"] = {"saved": manufacturer > 0, "url": driver.execute("return location.pathname;")}
        verify(manufacturer, "The maker was not saved on its page")
        sql(f"UPDATE item SET manufacturerid = {manufacturer} WHERE sku LIKE 'K-10%'")
        # 2. Its documents: chosen on the import page, three PDFs at once, followed until read.
        driver.navigate(f"{base}/items/item/import?format=source")
        driver.wait(ready, 30)
        submit("var s = document.querySelector('select[name=manufacturerid]'); s.value = arguments[0]; s.dispatchEvent(new Event('change', {bubbles: true}));", [str(manufacturer)])
        driver.wait("return !!document.querySelector('[data-source-upload]')", 30)
        widths("source-empty")
        driver.emulate_viewport(1280)
        pdfs = sorted(files.glob("*.pdf"))
        driver.command("POST", f"/element/{driver.element('#source-files')}/value", {"text": "\n".join(str(path) for path in pdfs)})
        driver.wait(f"return document.querySelectorAll('.dw-source-progress li').length === {len(pdfs)} && ![...document.querySelectorAll('.dw-source-progress li')].some(l => ['sending', 'waiting', null].includes(l.getAttribute('data-state'))) && !document.querySelector('#source-files').disabled", 120)
        report["steps"]["upload"] = driver.execute("return [...document.querySelectorAll('.dw-source-progress li')].map(l => [l.getAttribute('data-state'), l.innerText]);")
        for _ in range(20):
            worker()
            if sql("SELECT COUNT(*) FROM sourcejobfile WHERE state NOT IN ('pending', 'running')") == str(len(pdfs)):
                break
        driver.wait("var rows = [...document.querySelectorAll('[data-source-state]')]; return rows.length === %d && rows.every(r => !['pending', 'running'].includes(r.getAttribute('data-source-state')));" % len(pdfs), 60)
        report["steps"]["list"] = driver.execute("return [...document.querySelectorAll('[data-source-state]')].map(r => [r.getAttribute('data-source-state'), r.innerText]);")
        widths("source-list")

        # 3. Dimensions: item fields and new items (models C-20.4 and C-25.4 are not items yet).
        open_file("synth-c-abmessungen.pdf")
        editor("item", {"EAN": ("gtin", None, None), "Höhe [mm]": ("height", None, None), "Breite [mm]": ("width", None, None), "Tiefe [mm]": ("length", None, None),
                        "Gewicht [kg]": ("weight", None, None), "Bezeichnung": ("title", None, None), "Typ": ("manufacturersku", None, None)},
               {"#source-rule-unit-length": "mm", "#source-rule-unit-weight": "kg", "#source-rule-decimal": ",", "#source-rule-thousands": " "})
        if driver.execute("return !document.querySelector('[data-source-new-items]') && !!document.querySelector('[data-source-rules] button[type=submit]');"):
            submit("document.querySelector('[data-source-rules] button[type=submit]').click();")
        new = driver.execute("var s = document.querySelector('[data-source-new-items]'); return s ? s.innerText : null;")
        report["steps"]["new_items"] = new
        if new is not None and driver.execute("var c = document.querySelector('input[name=\"new[usemanufacturersku]\"]'); return !!c && !c.checked;"):
            submit("var c = document.querySelector('input[name=\"new[usemanufacturersku]\"]'); c.checked = true; c.dispatchEvent(new Event('change', {bubbles: true}));")
            report["steps"]["new_items_numbered"] = driver.execute("var s = document.querySelector('[data-source-new-items]'); return s ? s.innerText : null;")
        driver.execute("var s = document.querySelector('[data-source-new-items]'); if (s) s.scrollIntoView();")
        widths("new-items")
        driver.emulate_viewport(1280)
        if driver.execute("return !!document.querySelector('#source-new-catid');"):
            driver.execute("document.querySelector('#source-new-catid').value = arguments[0]; var t = document.querySelector('#source-new-taxid'); t.value = t.options[1].value;"
                           " var g = document.querySelector('#source-new-techgroupid'); if (g) g.value = arguments[1];", [str(item_category), str(group)])
            report["steps"]["new_techgroup_offered"] = driver.execute("return !!document.querySelector('#source-new-techgroupid');")
            submit("document.querySelector('button[name=step][value=new]').click();")
            report["steps"]["new_created"] = driver.execute(state)["status"]
        confirm("abmessungen")

        # 4. Data sheet: models as columns (row 0), two rating points in the row labels, decimal points.
        open_file("synth-c-datenblatt.pdf")
        editor("attribute", {"Typ": ("manufacturersku", None, None), "Kälteleistung (L35/W7) [kW]": ("attr:cooling_capacity", "kW", "a35_w7@1"),
                             "Kälteleistung (L35/W18) [kW]": ("attr:cooling_capacity", "kW", "a35_w18@1"), "Schallleistungspegel [dB(A)]": ("attr:sound_power", "dBA", None),
                             "Kältemittelfüllung R290 [kg]": ("attr:refrigerant_charge", "kg", None)},
               {"#source-rule-decimal": ".", "#source-rule-thousands": " "}, models=0)
        if driver.execute("return !document.querySelector('button[value=confirm]') && !!document.querySelector('[data-source-rules] button[type=submit]');"):
            submit("document.querySelector('[data-source-rules] button[type=submit]').click();")
        confirm("datenblatt")

        # 5. Price list as PDF: price first, apostrophes, two pages; the list header on the take-over page.
        open_file("synth-c-preisliste.pdf")
        editor("pricelist", {"Preis € netto": ("listprice", None, None), "Typ": ("manufacturersku", None, None)},
               {"#source-rule-currency": "EUR", "#source-rule-priceunit": "1", "#source-rule-decimal": ".", "#source-rule-thousands": "'"})
        driver.execute("var set = (id, v) => { var e = document.querySelector(id); if (e) e.value = v; }; set('#source-price-title', 'Synth-C Preisliste 2027/1'); set('#source-price-version', '2027/1'); set('#source-price-date', '2027-01-01');")
        submit("document.querySelector('[data-source-rules] button[type=submit]').click();")
        confirm("preisliste")

        # 6. The second price list as Excel workbook, through the link of the document page.
        driver.navigate(f"{base}/items/item/import?format=source&manufacturerid={manufacturer}")
        driver.wait(ready, 30)
        submit("[...document.querySelectorAll('a')].find(a => a.href.includes('format=pricelist') && a.href.includes('manufacturerid=')).click();")
        report["steps"]["excel_page"] = {"url": driver.execute("return location.search;"), "maker_chosen": driver.execute("var s = document.querySelector('#manufacturerid'); return s ? s.value : null;")}
        widths("excel-form")
        driver.emulate_viewport(1280)
        driver.execute("var set = (id, v) => { var e = document.querySelector(id); if (e) { e.value = v; e.dispatchEvent(new Event('change', {bubbles: true})); } };"
                       " set('#title', 'Synth-C Preisliste 2027/2'); set('#version', '2027/2'); set('#pricedate', '2027-07-01'); if (!document.querySelector('#manufacturerid').value) set('#manufacturerid', arguments[0]);", [str(manufacturer)])
        driver.command("POST", f"/element/{driver.element('input[type=file][name=file]')}/value", {"text": str(files / "synth-c-preisliste-2027-2.xlsx")})
        submit("document.querySelector('input[type=file][name=file]').form.querySelector('[type=submit]').click();", timeout=120)
        excel = driver.execute(state)
        start = excel["text"].find("Herstellerpreisliste")
        report["steps"]["excel_preview"] = {"text": excel["text"][max(start, 0):max(start, 0) + 6000], "alerts": excel["alerts"]}
        widths("excel-preview")
        driver.emulate_viewport(1280)
        if driver.execute("return !!document.querySelector('button[name=step][value=confirm]');"):
            submit("document.querySelector('button[name=step][value=confirm]').click();")
            report["steps"]["excel_done"] = driver.execute(state)["status"]
    finally:
        driver.close()

    # What was stored, compared with the documents.
    items = {row.split("\t")[0]: row.split("\t")[1:] for row in raw_sql("SELECT manufacturersku, id, sku, IFNULL(gtin, ''), IFNULL(length, ''), IFNULL(width, ''), IFNULL(height, ''), IFNULL(weight, ''), lifecycle, IFNULL(techgroupid, '') FROM item WHERE deleted = 0 AND manufacturersku LIKE 'C-%' ORDER BY manufacturersku").splitlines()}
    report["items"] = items
    report["attributes"] = raw_sql("SELECT i.manufacturersku, a.attrkey, a.value, IFNULL(a.unitcode, ''), IFNULL(c.conditionkey, ''), a.sourceversionid IS NOT NULL FROM itematr a JOIN item i ON i.id = a.itemid LEFT JOIN itematrcondition c ON c.id = a.conditionid WHERE a.deleted = 0 ORDER BY i.manufacturersku, a.attrkey, c.conditionkey").splitlines()
    report["prices"] = raw_sql("SELECT i.manufacturersku, p.type, p.amount, p.currency, IFNULL(l.title, ''), IFNULL(p.validfrom, '') FROM itemprice p JOIN item i ON i.id = p.itemid LEFT JOIN pricelist l ON l.id = p.pricelistid WHERE p.deleted = 0 ORDER BY l.id, i.manufacturersku, p.type").splitlines()
    report["sourcevalues"] = raw_sql("SELECT COUNT(*) FROM sourcejobvalue")
    # Every stored value against the documents: item fields in cm and kg, technical values per rating point, both lists.
    from decimal import Decimal
    number = lambda text, comma=False: Decimal(text.replace(" ", "").replace("'", "").replace(",", ".") if comma else text.replace(" ", "").replace("'", ""))
    mismatches = []
    for index, model in enumerate(expected["models"]):
        row = items.get(model)
        if not row:
            mismatches.append(f"{model}: no item")
            continue
        _, sku, gtin, length, width, height, weight, lifecycle, techgroup = row + [""] * (9 - len(row))
        want = {"gtin": expected["ean"][index], "length": number(expected["depth_mm"][index]) / 10, "width": number(expected["width_mm"][index]) / 10,
                "height": number(expected["height_mm"][index]) / 10, "weight": number(expected["weight_kg"][index], True)}
        got = {"gtin": gtin, "length": Decimal(length or "0"), "width": Decimal(width or "0"), "height": Decimal(height or "0"), "weight": Decimal(weight or "0")}
        mismatches += [f"{model} {key}: {got[key]} != {want[key]}" for key in want if got[key] != want[key]]
        if index >= 3 and (sku != model or lifecycle != "in_development" or techgroup != str(group)):
            mismatches.append(f"{model}: new item {sku} {lifecycle}")
        prices = {tuple(line.split("\t")[1:2] + line.split("\t")[4:5]): Decimal(line.split("\t")[2]) for line in report["prices"] if line.split("\t")[0] == model}
        if prices.get(("listprice", "Synth-C Preisliste 2027/1")) != number(expected["pdf_prices"][index]):
            mismatches.append(f"{model} PDF price {prices.get(('listprice', 'Synth-C Preisliste 2027/1'))}")
        if prices.get(("listprice", "Synth-C Preisliste 2027/2")) != Decimal(str(expected["excel_prices"][index])) or prices.get(("levy", "Synth-C Preisliste 2027/2")) != Decimal(str(expected["excel_levy"][index])):
            mismatches.append(f"{model} Excel price or fee")
        values = {(line.split("\t")[1], line.split("\t")[4]): line.split("\t")[2] for line in report["attributes"] if line.split("\t")[0] == model}
        want = {("cooling_capacity", "a35_w7"): expected["cooling_a35_w7"][index], ("cooling_capacity", "a35_w18"): expected["cooling_a35_w18"][index],
                ("sound_power", ""): expected["sound"][index], ("refrigerant_charge", ""): expected["charge"][index]}
        mismatches += [f"{model} {key}: {values.get(key)} != {value}" for key, value in want.items() if values.get(key) is None or Decimal(values[key]) != Decimal(value)]
    if any(line.split("\t")[0] in expected["accessories"] for line in report["prices"]):
        mismatches.append("an accessory without item got a price")
    # No step of a correct flow shows an alert: rules of other areas stay quiet where they find no table.
    mismatches += [f"{name}: {step['alerts']}" for name, step in report["steps"].items() if isinstance(step, dict) and step.get("alerts")]
    report["mismatches"] = mismatches
    report["php_log"] = (work / "php-server.log").read_text()[-4000:]
finally:
    if server.poll() is None:
        os.killpg(server.pid, signal.SIGTERM)
    try:
        server.wait(timeout=10)
    except subprocess.TimeoutExpired:
        os.killpg(server.pid, signal.SIGKILL)
        server.wait()
    server_log.close()
    (root / "session" / ("sess_" + session_id)).unlink(missing_ok=True)
    if out:
        descriptor = os.open(out, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        with os.fdopen(descriptor, "w") as handle:
            json.dump(report, handle, indent=1, ensure_ascii=False)
print("DONE", json.dumps({"steps": len(report["steps"]), "js_findings": len(report["findings"]), "mismatches": report.get("mismatches"), "overflow": max(max(v.values()) for v in report["overflow"].values())}))
if report.get("mismatches") is None or report["mismatches"] or report["findings"] or max(max(v.values()) for v in report["overflow"].values()) > 1:
    raise SystemExit(1)
print(f"PASS: second maker flow ({len(report['steps'])} steps, {sum(len(v) for v in report['overflow'].values())} page widths, stored values compared)")
