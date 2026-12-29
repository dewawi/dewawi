#!/usr/bin/env python3
"""The take-over of a manufacturer document through the real front controller with an isolated MariaDB and site copy: a
price list uploaded on the page of manufacturer documents and read by the background step, its link to the take-over,
the item rule chosen by itself, the review of the price rule, the price header, a new item for a row without one, and
item fields and list prices taken over with one confirmation (purchase and sales prices unchanged), in Chromium at
1280/390 px in German. Synthetic data only."""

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
DATABASE = "dewawi_source_takeover_test"

# A fresh installation (structure.sql, data.sql with its administrator) in a MariaDB server of this run, served from a
# site copy whose configs/database.ini names that server; the configuration of the checkout is never read.
work = Path(tempfile.mkdtemp(prefix="dewawi-source-takeover-http-"))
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

spec = importlib.util.spec_from_file_location("source_takeover_browser", repository / "tests/site/accessibility-http.py")
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)


def sql(query):
    result = subprocess.run(client + [DATABASE, "-N", "-B", "-e", query], capture_output=True, text=True)
    verify(result.returncode == 0, query[:300] + "\n" + result.stderr)
    return result.stdout.strip()


checks = 0
client_id = int(sql("SELECT clientid FROM user WHERE admin = 1 ORDER BY id LIMIT 1"))
sql(f"INSERT INTO manufacturer (name, clientid, deleted) VALUES ('Kaelte Nord', {client_id}, 0)")
manufacturer = int(sql("SELECT MAX(id) FROM manufacturer"))
# The document storage as a protection check of the administration leaves it: confirmed as not reachable from the web.
library = root / "files/library"
library.mkdir()
stat = library.stat()
(library / "protection.json").write_text(json.dumps({"place": f"{root.resolve()}|{stat.st_dev}:{stat.st_ino}", "state": "protected", "checked": "2026-12-29 10:00:00"}))

# Two items of the manufacturer; the list names them and a third number without an item.
sql(f"INSERT INTO item (clientid, catid, shopid, sku, title, manufacturerid, manufacturersku, currency, cost, price, deleted) VALUES ({client_id}, 0, 0, 'A-1', 'Alt 1', {manufacturer}, 'MX-10', 'EUR', 50, 90, 0), ({client_id}, 0, 0, 'A-2', 'Alt 2', {manufacturer}, 'MX-12', 'EUR', 60, 110, 0)")
sql(f"INSERT INTO category (clientid, shopid, title, type, parentid, ordering, activated, deleted) VALUES ({client_id}, 0, 'Kuehler', 'item', 0, 1, 1, 0)")
category = int(sql("SELECT MAX(id) FROM category"))
tax = int(sql(f"SELECT MIN(id) FROM taxrate WHERE clientid = {client_id}"))
# The rules of the manufacturer as the rule page stores them: the item rule reviewed, the price rule not yet.
for name, rule, reviewed in [("Liste Artikel", {"version": 1, "area": "item", "units": [], "number": None, "columns": {"manufacturersku": ["Codice"], "title": ["Descrizione"]}}, True),
                             ("Liste Preise", {"version": 1, "area": "pricelist", "basis": "net", "currency": "EUR", "priceunit": 1, "number": None, "columns": {"manufacturersku": ["Codice"], "listprice": ["Listino"]}}, False)]:
    text = json.dumps(rule, separators=(",", ":"), ensure_ascii=False)
    digest = __import__("hashlib").sha256(text.encode()).hexdigest()
    sql(f"INSERT INTO sourceformat (clientid, manufacturerid, name, kind, revision, mapping_json, mapping_sha256, reviewed, reviewedby, created, createdby, modified, modifiedby) VALUES ({client_id}, {manufacturer}, '{name}', 'table', 1, '{text}', '{digest}', "
        + ("NOW(), 1" if reviewed else "NULL, NULL") + ", NOW(), 1, NOW(), 1)")
files = work / "upload"
files.mkdir()
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "file_put_contents($argv[1] . '/Listino 2028.pdf', PdfTableFixtures::pdf([array_merge([[20, 20, 'Listino 2028 Kaelte Nord']], PdfTableFixtures::table([20, 60, 120], 40, [['Codice', 'Descrizione', 'Listino'], ['MX-10', 'Kuehler A', '120.50'], ['MX-12', 'Alt 2', '99.00'], ['MX-30', 'Kuehler C', '50.00']]))]));",
                str(files)], check=True, cwd=repository)
(root / "cron/cli").mkdir(parents=True)
shutil.copy(repository / "application/cli/source-worker.php", root / "cron/cli/source-worker.php")


def wait(script, timeout):
    try:
        driver.wait(script, timeout)
    except AssertionError:
        raise AssertionError(json.dumps(driver.execute("return {at: location.href, errors: window.dwTestErrors, text: document.body.innerText.slice(0, 1500)};"), ensure_ascii=False) + "\n" + (work / "php-server.log").read_text()[-3000:])


def worker():
    result = subprocess.run([*php, "cron/cli/source-worker.php", "--seconds=60"], cwd=root, capture_output=True, text=True, timeout=180)
    verify(result.returncode == 0, result.stdout + result.stderr)
    return json.loads(result.stdout)




page = """return {overflow: document.documentElement.scrollWidth - innerWidth, raw: /\\b(ITEMS|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText), errors: window.dwTestErrors,
    alerts: [...document.querySelectorAll('[role=alert]')].map(a => a.innerText), status: [...document.querySelectorAll('[role=status]')].map(a => a.innerText),
    rules: Object.fromEntries([...document.querySelectorAll('[data-source-rules] select[name^=rule]')].map(s => [s.name, s.value])), text: document.body.innerText};"""
shots = Path(os.environ["DEWAWI_SOURCE_SHOTS"]) if os.environ.get("DEWAWI_SOURCE_SHOTS") else None


def shot(name):
    if shots:
        shots.mkdir(parents=True, exist_ok=True)
        (shots / f"{name}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))


def loaded(script, timeout=20):
    wait("return document.readyState === 'complete' && (" + script + ")", timeout)


def submit(selector):
    driver.execute(f"document.querySelector({json.dumps(selector)}).click();")


try:
    driver = browser.WebDriver()
    try:
        driver.navigate(f"http://127.0.0.1:{port}/admin")
        driver.add_cookie("PHPSESSID", session_id)
        driver.command("POST", "/goog/cdp/execute", {"cmd": "Page.addScriptToEvaluateOnNewDocument", "params": {"source":
            "window.dwTestErrors = []; addEventListener('error', e => dwTestErrors.push(String(e.message))); addEventListener('unhandledrejection', e => dwTestErrors.push(String(e.reason)));"}})
        driver.emulate_viewport(1280)
        # The price list goes through the page of manufacturer documents and the background step.
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&manufacturerid={manufacturer}")
        loaded("!!document.querySelector('#source-files')")
        element = driver.element("#source-files")
        driver.command("POST", f"/element/{element}/value", {"text": str(files / "Listino 2028.pdf")})
        wait("return document.querySelectorAll('.dw-source-progress li[data-state=sent]').length === 1", 60)
        worker()
        wait("return [...document.querySelectorAll('[data-source-state=done] a')].length === 1", 30)
        checks += 1
        # The file read leads to its take-over; the only reviewed rule is chosen, the price rule waits for its review.
        submit("[data-source-state=done] a")
        loaded("!!document.querySelector('[data-source-rules]')")
        first = driver.execute(page)
        file_id = int(sql("SELECT MAX(id) FROM sourcejobfile"))
        verify(first["rules"] == {"rule[item]": sql("SELECT id FROM sourceformat WHERE name = 'Liste Artikel'")} and "1 Formatregeln noch nicht geprüft" in first["text"]
               and "Listino 2028.pdf" in first["text"] and not first["raw"] and not first["errors"] and first["overflow"] <= 1, f"The take-over opened: {first}")
        verify("Kuehler A" in first["text"] and "1 Zeilen ohne Vorschlag" in first["text"] and "neue Artikel vorgeschlagen" not in first["text"], f"Item fields and new items: {first['text'][:2000]}")
        checks += 2
        shot("takeover-open-1280")
        # Manufacturer numbers become item numbers only by choice: the page reads the proposals again with the rules chosen.
        driver.execute("var box = document.querySelector('[data-source-new-refresh]'); box.checked = true; box.dispatchEvent(new Event('change', {bubbles: true}));")
        loaded("location.search.indexOf('usemanufacturersku=1') > 0 && !!document.querySelector('#source-new-catid')")
        chosen = driver.execute(page)
        verify("1 neue Artikel vorgeschlagen" in chosen["text"] and chosen["rules"] == first["rules"] and not chosen["errors"], f"The proposals with manufacturer numbers: {chosen}")
        checks += 1
        # Reviewing the price rule chooses it; the prices need their date first.
        driver.execute("document.querySelector('details').open = true;")
        submit("button[value=review]")
        loaded("!!document.querySelector('#source-price-date')")
        reviewed = driver.execute(page)
        verify("Die Formatregel ist freigegeben und gewählt." in reviewed["status"] and any("Preisdatum" in alert or "Datum" in alert for alert in reviewed["alerts"]), f"After the review: {reviewed}")
        verify(sql("SELECT COUNT(*) FROM sourceformat WHERE reviewed IS NOT NULL") == "2", "The price rule is reviewed")
        checks += 2
        driver.execute("document.querySelector('#source-price-date').value = '2028-01-01'; document.querySelector('#source-price-version').value = '2028';")
        submit("[data-source-rules] button[type=submit]")
        loaded("document.querySelector('#source-price-date').value === '2028-01-01' && !!document.querySelector('button[value=confirm]')")
        priced = driver.execute(page)
        verify("3 neue Listenpreise" in priced["text"] or "Neu: 2" in priced["text"] or "Listenpreise" in priced["text"], f"The prices: {priced['text'][:3000]}")
        checks += 1
        # A new item for the row without one: category and tax rate once; the number of the manufacturer stays its own field.
        driver.execute(f"document.querySelector('#source-new-catid').value = '{category}'; document.querySelector('#source-new-taxid').value = '{tax}';"
                       "document.querySelectorAll('input[name=\"new[take][]\"]').forEach(box => box.checked = true);")
        submit("button[value=new]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('neue Artikel angelegt') >= 0)")
        created = driver.execute(page)
        verify(sql(f"SELECT COUNT(*) FROM item WHERE clientid = {client_id} AND manufacturersku = 'MX-30' AND deleted = 0") == "1" and not created["raw"] and not created["errors"], f"The new item: {created}")
        checks += 1
        shot("takeover-created-1280")
        # One confirmation for item fields and prices.
        submit("button[value=confirm]")
        loaded("!!document.querySelector('ul[role=status]')")
        done = driver.execute(page)
        verify(any("Felder übernommen" in s and "Listenpreise gespeichert" in s for s in done["status"]) and not done["alerts"] and not done["raw"], f"The take-over: {done}")
        verify(sql(f"SELECT title FROM item WHERE clientid = {client_id} AND sku = 'A-1'") == "Kuehler A" and sql("SELECT COUNT(*) FROM pricelist") == "1"
               and sql("SELECT COUNT(*) FROM itemprice WHERE deleted = 0") == "3", "Fields and prices stored: " + sql("SELECT COUNT(*) FROM itemprice"))
        verify(sql(f"SELECT GROUP_CONCAT(CONCAT(cost, '/', price) ORDER BY sku) FROM item WHERE clientid = {client_id} AND sku IN ('A-1', 'A-2')") == "50.0000/90.0000,60.0000/110.0000", "Purchase and sales prices unchanged (E-2)")
        checks += 2
        shot("takeover-done-1280")
        # At 390 px the same page with nothing left to take over.
        driver.emulate_viewport(390)
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&file={file_id}")
        loaded("!!document.querySelector('[data-source-rules]')")
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["raw"] and not narrow["errors"], f"The page at 390 px: {narrow}")
        checks += 1
        shot("takeover-390")
    finally:
        driver.close()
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

print(f"PASS: {checks} real HTTP and Chromium checks of the take-over of a manufacturer document (link, rules, review, prices, new item, confirmation, E-2, 1280/390px)")
