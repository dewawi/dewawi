#!/usr/bin/env python3
"""Manufacturer documents through the real front controller with an isolated MariaDB and site copy: the link from the
import page, the choice of the manufacturer, the upload of several PDFs in parts through the page's own file input
(one of them larger than a part), a refused file with its message, the background step storing the uploads in the
documents and the case, and the list of the case refreshing itself to *read*, in Chromium at 1280/390 px in German.
Synthetic data only."""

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
DATABASE = "dewawi_source_page_test"

# A fresh installation (structure.sql, data.sql with its administrator) in a MariaDB server of this run, served from a
# site copy whose configs/database.ini names that server; the configuration of the checkout is never read.
work = Path(tempfile.mkdtemp(prefix="dewawi-source-page-http-"))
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


checks = 0
client_id = int(sql("SELECT clientid FROM user WHERE admin = 1 ORDER BY id LIMIT 1"))
sql(f"INSERT INTO manufacturer (name, clientid, deleted) VALUES ('Kaelte Nord', {client_id}, 0)")
manufacturer = int(sql("SELECT MAX(id) FROM manufacturer"))
# The document storage as a protection check of the administration leaves it: confirmed as not reachable from the web.
library = root / "files/library"
library.mkdir()
stat = library.stat()
(library / "protection.json").write_text(json.dumps({"place": f"{root.resolve()}|{stat.st_dev}:{stat.st_ino}", "state": "protected", "checked": "2026-12-29 10:00:00"}))
# Synthetic PDFs: one larger than two parts (4 MiB each), two small ones, and a text file named .pdf.
files = work / "upload"
files.mkdir()
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "file_put_contents($argv[1] . '/Katalog 2027.pdf', PdfTableFixtures::raw('BT /F1 9 Tf 50 780 Td (Katalog mit genug lesbarem Text fuer die Pruefung.) Tj ET', random_bytes(9 * 1048576)));"
                + "file_put_contents($argv[1] . '/Preisliste.pdf', PdfTableFixtures::pdf([[[20, 20, 'Preisliste Seite 1 mit genug lesbarem Text.']], [[20, 20, 'Preisliste Seite 2 mit genug lesbarem Text.']]]));"
                + "file_put_contents($argv[1] . '/Datenblatt.pdf', PdfTableFixtures::pdf([[[20, 20, 'Datenblatt mit genug lesbarem Text.']]]));"
                + "file_put_contents($argv[1] . '/Kein PDF.pdf', 'nur Text');", str(files)], check=True, cwd=repository)
# The background step as cron runs it in the installation: a copy of the script below the site, so it uses the site's
# configuration and files (the script finds the installation two folders above itself).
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


state = """var lines = [...document.querySelectorAll('.dw-source-progress li')];
    return {lines: lines.map(l => [l.getAttribute('data-state'), l.innerText]), rows: [...document.querySelectorAll('[data-source-state]')].map(r => [r.getAttribute('data-source-state'), r.innerText]),
        overflow: document.documentElement.scrollWidth - innerWidth, raw: /\\b(ITEMS|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText), errors: window.dwTestErrors,
        input: document.querySelector('#source-files') ? document.querySelector('#source-files').labels.length : -1, disabled: document.querySelector('#source-files') ? document.querySelector('#source-files').disabled : null};"""
shots = Path(os.environ["DEWAWI_SOURCE_SHOTS"]) if os.environ.get("DEWAWI_SOURCE_SHOTS") else None
try:
    driver = browser.WebDriver()
    try:
        driver.navigate(f"http://127.0.0.1:{port}/admin")
        driver.add_cookie("PHPSESSID", session_id)
        driver.command("POST", "/goog/cdp/execute", {"cmd": "Page.addScriptToEvaluateOnNewDocument", "params": {"source":
            "window.dwTestErrors = []; addEventListener('error', e => dwTestErrors.push(String(e.message))); addEventListener('unhandledrejection', e => dwTestErrors.push(String(e.reason)));"}})
        for width, upload in [(1280, ["Katalog 2027.pdf", "Preisliste.pdf", "Kein PDF.pdf"]), (390, ["Datenblatt.pdf"])]:
            driver.emulate_viewport(width)
            # The import page leads to the manufacturer documents; choosing the manufacturer shows its case.
            driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=excel")
            wait("return document.readyState === 'complete' && !!document.querySelector('a[href$=\"format=source\"]')", 10)
            driver.execute("document.querySelector('a[href$=\"format=source\"]').click();")
            wait("return location.search === '?format=source' && document.readyState === 'complete' && !!document.querySelector('#source-manufacturer')", 10)
            verify(not driver.execute("return !!document.querySelector('[data-source-upload]');"), "Upload offered before a manufacturer is chosen")
            driver.execute(f"var s = document.querySelector('#source-manufacturer'); s.value = '{manufacturer}'; s.dispatchEvent(new Event('change'));")
            wait(f"return location.search.indexOf('manufacturerid={manufacturer}') > 0 && document.readyState === 'complete' && !!document.querySelector('[data-source-upload]')", 10)
            checks += 1
            before = driver.execute(state)
            verify(before["overflow"] <= 1 and not before["raw"] and not before["errors"] and before["input"] == 1, f"The page at {width}px: {before}")
            # On a phone the manufacturer and the file choice are touch targets of 44 px.
            if width == 390:
                heights = driver.execute("return ['#source-manufacturer', '#source-files'].map(s => Math.round(document.querySelector(s).getBoundingClientRect().height));")
                verify(min(heights) >= 44, f"Touch targets at 390px: {heights}")
                checks += 1
            # Leaving the page while files are being sent asks first; once they are sent it no longer does.
            driver.execute("""window.dwLeave = []; var add = window.addEventListener, remove = window.removeEventListener;
                window.addEventListener = function (type) { if (type === 'beforeunload') dwLeave.push('add'); return add.apply(this, arguments); };
                window.removeEventListener = function (type) { if (type === 'beforeunload') dwLeave.push('remove'); return remove.apply(this, arguments); };""")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"source-start-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            # Several files at once through the page's own file input; they are sent one after the other.
            element = driver.element("#source-files")
            driver.command("POST", f"/element/{element}/value", {"text": "\n".join(str(files / name) for name in upload)})
            wait(f"return document.querySelectorAll('.dw-source-progress li').length === {len(upload)} && ![...document.querySelectorAll('.dw-source-progress li')].some(l => ['sending', null].includes(l.getAttribute('data-state'))) && !document.querySelector('#source-files').disabled", 120)
            sent = driver.execute(state)
            expected = [["sent", name + ": hochgeladen, wird gleich übernommen"] for name in upload if name != "Kein PDF.pdf"]
            verify([line for line in sent["lines"] if line[0] == "sent"] == expected, f"Sent at {width}px: {sent}")
            if width == 1280:
                verify(sent["lines"][2] == ["failed", "Kein PDF.pdf: Die Datei ist kein PDF."] and sent["rows"] == [], f"The refused file at {width}px: {sent}")
            verify(sent["overflow"] <= 1 and not sent["raw"] and not sent["errors"], f"After sending at {width}px: {sent}")
            leave = driver.execute("var e = new Event('beforeunload', {cancelable: true}); dispatchEvent(e); return {calls: dwLeave, asks: e.defaultPrevented};")
            verify(leave == {"calls": ["add", "remove"], "asks": False}, f"Leaving while sending at {width}px: {leave}")
            checks += 2
            # Nothing is stored before the background step.
            verify(sql("SELECT COUNT(*) FROM libraryversion") == ("0" if width == 1280 else "2"), "Stored during the request")
            result = worker()
            verify(result["uploads"]["stored"] == len([name for name in upload if name != "Kein PDF.pdf"]), f"The background step: {result}")
            verify(sql("SELECT COUNT(*) FROM libraryversion") == ("2" if width == 1280 else "3"), "Stored versions")
            checks += 1
            # The page follows each sent file until it is stored, then shows the list of the case with the files read.
            wait(f"return document.querySelectorAll('.dw-source-progress li[data-state=stored]').length === {len(expected)}", 30)
            wait(f"var rows = [...document.querySelectorAll('[data-source-state]')]; return rows.length === {2 if width == 1280 else 3} && rows.every(r => r.getAttribute('data-source-state') === 'done');", 30)
            read = driver.execute(state)
            verify(read["overflow"] <= 1 and not read["raw"] and not read["errors"] and all("Gelesen" in row[1] or "gelesen" in row[1] for row in read["rows"]), f"Read at {width}px: {read}")
            # A file name breaks after its separators, not inside a word.
            verify(driver.execute("return [...document.querySelectorAll('[data-source-state] td:first-child')].every(td => td.querySelector('wbr'));"), f"File names without break points at {width}px")
            # The list of the case fits its width without scrolling sideways.
            wide = driver.execute("var r = document.querySelector('[data-source-files] .dw-import-report__sheets'); return r.scrollWidth - r.clientWidth;")
            verify(wide <= 1, f"The list of the case scrolls sideways at {width}px: {wide}")
            checks += 1
            if shots:
                (shots / f"source-read-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
                driver.execute("document.querySelector('[data-source-files]').scrollIntoView({block: 'start'});")
                (shots / f"source-list-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
        verify(sql("SELECT COUNT(*) FROM sourcejob") == "1" and sql("SELECT COUNT(*) FROM sourcejobfile") == "3", "One case of the manufacturer with every file")
        verify(sql("SELECT COUNT(*) FROM librarydocument WHERE record IS NOT NULL") == "0", "The files are documents of the company, not of a record")
        checks += 1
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

print(f"PASS: {checks} real HTTP and Chromium checks of manufacturer documents (link, manufacturer, upload in parts, refused file, leaving while sending, background step, refresh, touch targets, 1280/390px)")
