#!/usr/bin/env python3
"""The take-over of a manufacturer document through the real front controller with an isolated MariaDB and site copy: a
price list uploaded on the page of manufacturer documents and read by the background step, its link to the take-over,
the format rules of a manufacturer without any built there from the columns read (item fields, list prices, technical
values), the price header, a new item for a row without one, for a model of a data sheet and for sizes of a series (P-C), and technical values, item fields and list prices taken
over with one confirmation (purchase and sales prices unchanged), and the spare parts of a device from a spare-part list
(P-D), accessories naming their devices per part (P-D2) and parts naming their device in the description (P-D3), in Chromium at 1280/390 px in German. Synthetic data only."""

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
# The technical group of both items with the weight in its attribute template; the manufacturer has no format rule yet.
sql(f"INSERT INTO category (clientid, shopid, title, type, parentid, ordering, activated, deleted) VALUES ({client_id}, 0, 'Kuehler technisch', 'technical', 0, 1, 1, 0)")
group = int(sql("SELECT MAX(id) FROM category"))
sql(f"INSERT INTO itematrtemplate (clientid, categoryid, title, created, createdby) VALUES ({client_id}, {group}, 'Vorlage', NOW(), 1)")
sql(f"INSERT INTO itematrtemplateline (clientid, templateid, attrkey, settitle, title, datatype, unitcode, ordering, created, createdby) VALUES ({client_id}, (SELECT MAX(id) FROM itematrtemplate), 'weight', 'Abmessungen', 'Gewicht', 'number', 'kg', 1, NOW(), 1)")
sql(f"UPDATE item SET techgroupid = {group} WHERE clientid = {client_id} AND sku IN ('A-1', 'A-2')")
# Two attributes of another group with the title of a head of the price list: that head gets no proposed meaning (KO A2).
sql(f"INSERT INTO category (clientid, shopid, title, type, parentid, ordering, activated, deleted) VALUES ({client_id}, 0, 'Waagen technisch', 'technical', 0, 2, 1, 0)")
sql(f"INSERT INTO itematrtemplate (clientid, categoryid, title, created, createdby) VALUES ({client_id}, (SELECT MAX(id) FROM category), 'Waagen', NOW(), 1)")
sql(f"INSERT INTO itematrtemplateline (clientid, templateid, attrkey, settitle, title, datatype, unitcode, ordering, created, createdby) VALUES ({client_id}, (SELECT MAX(id) FROM itematrtemplate), 'peso_netto', 'Gewichte', 'Peso kg', 'number', 'kg', 1, NOW(), 1),"
    f" ({client_id}, (SELECT MAX(id) FROM itematrtemplate), 'peso_lordo', 'Gewichte', 'Peso kg', 'number', 'kg', 2, NOW(), 1)")
# A series of the tenant: the attribute rule can limit its model names to its items (KO VM-160).
sql(f"INSERT INTO category (clientid, shopid, title, type, parentid, ordering, activated, deleted) VALUES ({client_id}, 0, 'Serie Nord', 'series', 0, 1, 1, 0)")
series = int(sql("SELECT MAX(id) FROM category"))
files = work / "upload"
files.mkdir()
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "file_put_contents($argv[1] . '/Listino 2028.pdf', PdfTableFixtures::pdf([array_merge([[20, 20, 'Listino 2028 Kaelte Nord'], [20, 120, 'Prezzi validi dal 01/01/2028']], PdfTableFixtures::table([20, 60, 110, 150], 40, [['Codice', 'Descrizione', 'Listino', 'Peso kg'], ['MX-10', 'Kuehler A', '120.50', '96'], ['MX-12', 'Alt 2', '99.00', '98'], ['MX-30', 'Kuehler C', '50.00', '40']]))]));",
                str(files)], check=True, cwd=repository)
# A data sheet with the models as columns and 300 rows of values on six pages, the last ending with the head 'Parametro'
# that names all others in part: 302 heads in the editor (VM-138, VM-139). 'circa' for MX-12 is a value held back (VM-132),
# '1 250' for MX-10 is read under the rule's space as thousands sign (E-7 F2); a seventh page names two models in one cell,
# held back as several numbers (VM-141).
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "$pages = []; foreach (array_chunk(range(1, 300), 50) as $i => $chunk) $pages[] = PdfTableFixtures::table([15, 80, 110], 20, array_merge([['Modello', 'MX-10', 'MX-12']], array_map(static fn($n) => [sprintf('Parametro %03d', $n), $n === 250 ? '1 250' : (string)$n, $n === 250 ? 'circa' : (string)($n + 1)], $chunk), $i === 5 ? [['Parametro', '0', '1']] : []), 5);"
                + "$pages[] = PdfTableFixtures::table([15, 80], 20, [['Modello', 'MX-10 / MX-12'], ['Parametro 249', '7'], ['Parametro 250', '8'], ['Parametro 251', '9']], 5);"
                + "file_put_contents($argv[1] . '/Dati tecnici.pdf', PdfTableFixtures::pdf($pages));", str(files)], check=True, cwd=repository)
# A second data sheet naming MX-40, which is no item, next to MX-10 (P-C).
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "file_put_contents($argv[1] . '/Dati MX-40.pdf', PdfTableFixtures::pdf([PdfTableFixtures::table([15, 80, 110], 20, [['Modello', 'MX-10', 'MX-40'], ['Parametro 250', '5', '6']], 5)]));", str(files)], check=True, cwd=repository)
# A data sheet of the series naming its devices only by size, in a head row without label (P-C).
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "file_put_contents($argv[1] . '/Dati Serie.pdf', PdfTableFixtures::pdf([PdfTableFixtures::table([15, 80, 110, 140], 20, [['', '25', '32', '40'], ['Parametro 250', '5', '6', '7']], 5)]));", str(files)], check=True, cwd=repository)
# A spare-part list of the device MX-10, named in its file name: two parts with an item, one without (P-D).
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "file_put_contents($argv[1] . '/Ersatzteile MX-10.pdf', PdfTableFixtures::pdf([array_merge([[20, 20, 'Ersatzteilliste MX-10']], PdfTableFixtures::table([20, 60, 120, 150], 40, [['Teilenummer', 'Beschreibung', 'Menge', 'Empfohlen'], ['MX-12', 'Ventil', '2', 'SI/YES'], ['MX-30', 'Dichtung', '1', 'NO'], ['MX-99', 'Fremd', '1', 'NO']]))]));",
                str(files)], check=True, cwd=repository)
# Accessories of the series naming their devices per part (P-D2): MX-30 fits MX-10, MX-12 and MX-77, which is no item.
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "file_put_contents($argv[1] . '/Zubehoer Serie MX.pdf', PdfTableFixtures::pdf([array_merge([[20, 20, 'Zubehoer Serie MX']], PdfTableFixtures::table([20, 60, 110], 40, [['Teilenummer', 'Beschreibung', 'Passend für'], ['MX-30', 'Dichtung', 'MX-10, MX-12, MX-77'], ['MX-99', 'Fremd', 'MX-10']]))]));",
                str(files)], check=True, cwd=repository)
# Spare parts of the series naming their device only in the description (P-D3): size 32 of the series, a range 25–32,
# MX-10 by its number, a measure of 32 mm that names no size, MX-99 without an item.
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "file_put_contents($argv[1] . '/Ersatzteile Serie Nord.pdf', PdfTableFixtures::pdf([array_merge([[20, 20, 'Ersatzteile Serie Nord']], PdfTableFixtures::table([20, 60, 150], 40, [['Teilenummer', 'Beschreibung', 'Menge'], ['MX-30', 'Dichtung für Baugröße 32', '1'], ['MX-40', 'Ventil für Baugrößen 25–32', '1'], ['MX-12', 'Halter für MX-10', '2'], ['MX-12', 'O-Ring 32 mm', '1'], ['MX-99', 'Fremd für 32', '1']]))]));",
                str(files)], check=True, cwd=repository)
# Spare parts naming their devices joined by hyphens or by an empty cell (decision 14): MX-30 fits MX-10 and MX-12, the
# empty cell of MX-12 fits all devices the list names, among them MX-12 itself, which is held.
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "file_put_contents($argv[1] . '/Teile Liste MX.pdf', PdfTableFixtures::pdf([array_merge([[20, 20, 'Teile Liste MX']], PdfTableFixtures::table([20, 60, 110], 40, [['Teilenummer', 'Beschreibung', 'Passend für'], ['MX-30', 'Dichtung', 'MX-10-MX-12'], ['MX-12', 'Halter', null]]))]));",
                str(files)], check=True, cwd=repository)
# Spare parts under numbered section titles naming their devices, without a column for them (decision 14, form C): MX-10
# under a title naming MX-12 among signs to escape, MX-30 under a title naming a range with a dash, which is held.
subprocess.run(["php", "-r", "require " + json.dumps(str(repository / "vendor/autoload.php")) + "; require " + json.dumps(str(repository / "tests/items/pdf-table-fixtures.php")) + ";"
                + "file_put_contents($argv[1] . '/Teile Abschnitte MX.pdf', PdfTableFixtures::pdf([array_merge([[20, 20, 'Teile Abschnitte MX']], PdfTableFixtures::table([20, 45, 80, 150], 40, [['Pos.', 'Teilenummer', 'Beschreibung', 'Menge'],"
                + " ['1.1', null, 'Halter & <Satz> (Mod. MX-12)'], ['1', 'MX-10', 'Kuehler', '1'], ['1.2', null, 'Dichtungen MX-10–MX-12'], ['2', 'MX-30', 'Dichtung', '1']]))]));",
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
    alerts: [...document.querySelectorAll('[role=alert]')].map(a => a.innerText), notes: [...document.querySelectorAll('[role=note]')].map(a => a.innerText), status: [...document.querySelectorAll('[role=status]')].map(a => a.innerText),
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


saved_rules = []
# The link of a take-over to the product checks of its items: text, check filter and the entries of the import log named.
checks_link = "return [...document.querySelectorAll('.dw-source-takeover a')].filter(a => a.innerText.startsWith('Produktprüfungen')).map(a => [a.innerText, new URL(a.href).searchParams.get('check'), new URL(a.href).searchParams.get('importlog')]);"
# The links to the next document of the case after a take-over: text, file and whether it stays in view.
next_link = "return [...document.querySelectorAll('.dw-source-takeover a')].filter(a => a.innerText.startsWith('Nächste Unterlage')).map(a => [a.innerText, new URL(a.href).searchParams.get('file'), a.getBoundingClientRect().right <= innerWidth + 1]);"
editor = """return {overflow: document.documentElement.scrollWidth - innerWidth, raw: /\\b(ITEMS|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText), errors: window.dwTestErrors,
    name: document.querySelector('#source-rule-name').value, heads: [...document.querySelectorAll('.dw-source-rule-heads > li strong')].map(i => i.innerText),
    meanings: [...document.querySelector('select[name^=meaning]').options].map(o => o.text), text: document.body.innerText,
    proposed: [...document.querySelectorAll('.dw-source-rule-heads > li[data-source-rule-proposed]')].map(li => li.querySelector('strong').innerText + '=' + li.querySelector('select[name^=meaning]').value + '=' + li.querySelector('label').innerText)};"""


# Room between the cards of the page and above buttons that follow a row of fields (DES V4): the gaps in px.
spacing = """var cards = [...document.querySelectorAll('.dw-source-takeover .dw-filter-card, .dw-source-takeover > details')].filter(c => c.offsetParent && !c.parentElement.closest('.dw-filter-card'));
    var gaps = []; for (var i = 1; i < cards.length; i++) gaps.push(Math.round(cards[i].getBoundingClientRect().top - cards[i - 1].getBoundingClientRect().bottom));
    return {cards: gaps, bars: [...document.querySelectorAll('.dw-source-takeover .dw-form-row + .dw-toolbar__main')].filter(b => b.offsetParent).map(b => Math.round(b.getBoundingClientRect().top - b.previousElementSibling.getBoundingClientRect().bottom))};"""


def rule(area, meanings, settings="", clash=False):
    """Builds the rule of an area on the page: the link of the area, a meaning per column head, saved and chosen. With
    clash first the same sign for decimals and thousands, refused with its own message and the choices kept."""
    submit(f"[data-source-rules] a[href*='area={area}']")
    loaded("!!document.querySelector('#source-rule-name')")
    opened = driver.execute(editor)
    verify(opened["heads"] == ["Codice", "Descrizione", "Listino", "Peso kg"] and opened["name"] == "Kaelte Nord – " + {"attribute": "Merkmale", "pricelist": "Listenpreise", "item": "Artikelfelder"}[area] and not opened["raw"] and not opened["errors"] and opened["overflow"] <= 1, f"The rule editor of {area}: {opened}")
    driver.execute("var m = " + json.dumps(meanings) + "; document.querySelectorAll('.dw-source-rule-heads > li').forEach(li => { var head = li.querySelector('strong').innerText; if (head in m) { var s = li.querySelector('select[name^=meaning]'); s.value = m[head]; s.dispatchEvent(new Event('change', {bubbles: true})); } });" + settings)
    driver.execute("document.querySelector('#source-rule-name').scrollIntoView();")
    shot(f"rule-{area}-{driver.execute('return innerWidth;')}")
    if clash:
        driver.execute("document.querySelector('#source-rule-decimal').value = ','; document.querySelector('#source-rule-thousands').value = ',';")
        submit("button[name=step][value=rule]")
        loaded("[...document.querySelectorAll('[role=alert]')].some(a => a.innerText.indexOf('verschieden') >= 0) && !!document.querySelector('#source-rule-name')")
        # The refusal stands out as an alert box above the editor (VM-188).
        shot(f"rule-refused-{area}-{driver.execute('return innerWidth;')}")
        kept = driver.execute("return [document.querySelector('#source-rule-decimal').value, document.querySelector('#source-rule-thousands').value, [...document.querySelectorAll('select[name^=meaning]')].map(s => s.value), document.querySelector('[role=alert]').className];")
        verify(kept[:2] == [",", ","] and [value for value in kept[2] if value] == list(meanings.values()) and kept[3] == "dw-alert dw-alert--danger" and sql("SELECT COUNT(*) FROM sourceformat") == str(len(saved_rules)), f"The clash refused as an alert with the choices kept: {kept}")
        driver.execute("document.querySelector('#source-rule-decimal').value = '';" + settings)
    submit("button[name=step][value=rule]")
    loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('gespeichert und gewählt') >= 0)")
    saved_rules.append(area)
    saved = driver.execute(page)
    # The prices need their date before their preview: the only hint once the price rule is chosen.
    verify(not saved["alerts"] and not saved["raw"] and not saved["errors"], f"The rule of {area} saved without an alert: {saved}")
    return opened, saved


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
        # The file read leads to its take-over; a manufacturer without rules is offered one per area, built from its columns.
        submit("[data-source-state=done] a")
        loaded("!!document.querySelector('[data-source-rules]')")
        empty = driver.execute(page)
        file_id = int(sql("SELECT MAX(id) FROM sourcejobfile"))
        verify(empty["rules"] == {} and all(f"Formatregel für {title} anlegen" in empty["text"] for title in ["Artikelfelder aus der Unterlage", "Listenpreise", "Technische Merkmale aus der Unterlage"])
               and "Listino 2028.pdf" in empty["text"] and not empty["raw"] and not empty["errors"] and empty["overflow"] <= 1, f"The take-over without rules: {empty}")
        checks += 1
        shot("takeover-empty-1280")
        opened, first = rule("item", {"Codice": "manufacturersku", "Descrizione": "title"})
        verify("MX-10 · MX-12 · MX-30" in opened["text"] and "Kuehler A" in opened["text"] and len(opened["meanings"]) > 3, f"Heads with examples and meanings: {opened}")
        item_rule = sql("SELECT MAX(id) FROM sourceformat")
        verify(first["rules"].get("rule[item]") == item_rule and sql(f"SELECT COUNT(*) FROM sourceformat WHERE id = {item_rule} AND reviewed IS NOT NULL") == "1", f"The item rule stored as reviewed and chosen: {first['rules']}")
        verify("Kuehler A" in first["text"] and "1 Zeilen ohne Vorschlag" in first["text"] and "neue Artikel vorgeschlagen" not in first["text"], f"Item fields and new items: {first['text'][:2000]}")
        checks += 3
        shot("takeover-open-1280")
        # Manufacturer numbers become item numbers only by choice: the page reads the proposals again with the rules chosen.
        driver.execute("var box = document.querySelector('[data-source-new-refresh]'); box.checked = true; box.dispatchEvent(new Event('change', {bubbles: true}));")
        loaded("location.search.indexOf('usemanufacturersku=1') > 0 && !!document.querySelector('#source-new-catid')")
        chosen = driver.execute(page)
        verify("1 neue Artikel vorgeschlagen" in chosen["text"] and chosen["rules"] == first["rules"] and not chosen["errors"], f"The proposals with manufacturer numbers: {chosen}")
        # At 390 px the number field keeps its width beside the details, and codes in the details are not broken inside (DAT, DES on P-C).
        driver.emulate_viewport(390)
        driver.execute("document.querySelector('section[aria-labelledby=source-new-items]').scrollIntoView();")
        # Each proposal is a block on a phone: the details below the number, all inside the page, without scrolling the table.
        fit = driver.execute("return [...document.querySelectorAll('.dw-source-new tbody tr')].map(row => { var input = row.querySelector('input[type=text]').getBoundingClientRect(), details = row.cells[2].getBoundingClientRect(), region = row.closest('[role=region]');"
                             " return [Math.round(input.width), input.bottom <= details.top + 1 && details.right <= innerWidth + 1 && region.scrollWidth <= region.clientWidth + 1, [...row.querySelectorAll('.dw-source-code')].map(code => [code.innerText, code.getClientRects().length])]; });")
        verify(fit == [[fit[0][0], True, [["MX-30", 1]]]] and fit[0][0] >= 100 and driver.execute(page)["overflow"] <= 1, f"The proposal at 390 px: {fit}")
        shot("takeover-new-rows-390")
        driver.emulate_viewport(1280)
        checks += 2
        # The price rule in euro and the rule of technical values from the same table; the prices need their date first.
        verify(not first["alerts"], f"No hint before a price rule: {first['alerts']}")
        # The price rule with the space as thousands sign: saved as chosen (DAT E-7 F1).
        priced = rule("pricelist", {"Codice": "manufacturersku", "Listino": "listprice"}, "document.querySelector('#source-rule-currency').value = 'EUR'; document.querySelector('#source-rule-decimal').value = '.'; document.querySelector('#source-rule-thousands').value = ' ';", clash=True)[1]
        # The price date is the one date the list names as its validity, marked as such and editable (B1).
        dated = driver.execute("var d = document.querySelector('#source-price-date'), h = document.querySelector('#source-price-date-hint'); return [d.value, !d.readOnly && !d.disabled, h && h.innerText, d.getAttribute('aria-describedby')];")
        verify(dated == ["2028-01-01", True, "So nennt die Unterlage ihre Gültigkeit; bitte prüfen.", "source-price-date-hint"] and not any("Preisstand" in note for note in priced["notes"]), f"The price date of the list: {dated} {priced['notes']}")
        checks += 1
        driver.execute("document.querySelector('#source-price-date').scrollIntoView({block: 'center'});")
        shot("price-date-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and driver.execute("var h = document.querySelector('#source-price-date-hint'); return h.getBoundingClientRect().right <= innerWidth + 1;"), f"The price date at 390 px: {narrow['overflow']}")
        driver.execute("document.querySelector('#source-price-date').scrollIntoView({block: 'center'});")
        shot("price-date-390")
        driver.emulate_viewport(1280)
        checks += 1
        # A price date sent empty is not proposed again, and the header is asked for quietly until it is sent (VM-143).
        driver.execute("var f = document.querySelector('[data-source-rules]'), d = new FormData(f); d.set('price[pricedate]', ''); d.delete('preview'); location.href = f.action + '?' + new URLSearchParams(d);")
        loaded("/pricedate%5D=(&|$)/.test(location.search) && !!document.querySelector('#source-price-date')")
        priced = driver.execute(page)
        verify(driver.execute("return document.querySelector('#source-price-date').value;") == "" and not driver.execute("return !!document.querySelector('#source-price-date-hint');"), "The date sent empty stays empty")
        verify(any("Preisstand" in note for note in priced["notes"]) and not priced["alerts"] and json.loads(sql("SELECT mapping_json FROM sourceformat ORDER BY id DESC LIMIT 1"))["number"] == {"decimal": ".", "thousands": " "}, f"The price rule with a space for thousands: {priced['alerts']}")
        # The unit is the one the document names (Peso kg); the template's unit is never assumed for a column.
        opened, valued = rule("attribute", {"Codice": "manufacturersku", "Peso kg": "attr:weight"}, "var unit = [...document.querySelectorAll('.dw-source-rule-heads > li')].find(li => li.querySelector('strong').innerText === 'Peso kg').querySelector('select[name^=unit]'); if (unit.closest('[hidden]')) throw new Error('unit hidden'); unit.value = 'kg';")
        verify("Gewicht (kg)" in opened["meanings"] and opened["proposed"] == [] and set(valued["rules"]) == {"rule[item]", "rule[pricelist]", "rule[attribute]"} and valued["rules"]["rule[item]"] == item_rule
               and sql("SELECT COUNT(*) FROM sourceformat WHERE reviewed IS NOT NULL") == "3", f"Three rules chosen: {valued['rules']}")
        held = driver.execute("return [...document.querySelectorAll('details')].map(d => { d.open = true; return d.innerText; }).join('\\n');")
        verify("Gewicht" in valued["text"] and "96" in valued["text"] and sql("SELECT COUNT(*) FROM itematr") == "0", f"The technical values in the preview: {valued['text'][-2500:]}\n{held}")
        checks += 2
        shot("takeover-rules-1280")
        # Sent without a price date, the header is refused as an alert.
        submit("[data-source-rules] button[type=submit]")
        loaded("[...document.querySelectorAll('[role=alert]')].some(a => a.innerText.indexOf('Preisstand') >= 0)")
        # Like the other refusals of the page it stands out as an alert box (VM-199).
        refusal = driver.execute("return [...document.querySelectorAll('[role=alert]')].filter(a => a.innerText.indexOf('Preisstand') >= 0).map(a => a.className);")
        verify(refusal == ["dw-alert dw-alert--danger"], f"The missing price date as an alert box: {refusal}")
        shot("takeover-pricedate-refused-1280")
        checks += 2
        driver.execute("document.querySelector('#source-price-date').value = '2028-01-01'; document.querySelector('#source-price-version').value = '2028';")
        submit("[data-source-rules] button[type=submit]")
        loaded("document.querySelector('#source-price-date').value === '2028-01-01' && !!document.querySelector('button[value=confirm]')")
        priced = driver.execute(page)
        verify(driver.execute("return !!document.querySelector('#source-price-date-hint');"), "The date entered as the list names it is marked again")
        verify("3 neue Listenpreise" in priced["text"] or "Neu: 2" in priced["text"] or "Listenpreise" in priced["text"], f"The prices: {priced['text'][:3000]}")
        checks += 1
        # A new item for the row without one: category, tax rate and technical group once; the number of the manufacturer stays
        # its own field, and with the group its data sheet value is offered in the same run (VM-146).
        driver.execute(f"document.querySelector('#source-new-catid').value = '{category}'; document.querySelector('#source-new-taxid').value = '{tax}';"
                       f"document.querySelector('#source-new-techgroupid').value = '{group}';"
                       "document.querySelectorAll('input[name=\"new[take][]\"]').forEach(box => box.checked = true);")
        submit("button[value=new]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('Neue Artikel angelegt: 1') >= 0)")
        created = driver.execute(page)
        verify(sql(f"SELECT COUNT(*) FROM item WHERE clientid = {client_id} AND manufacturersku = 'MX-30' AND techgroupid = {group} AND deleted = 0") == "1" and not created["raw"] and not created["errors"], f"The new item: {created}")
        verify(driver.execute("return document.querySelector('section[aria-labelledby=source-attributes]').innerText.indexOf('MX-30') >= 0;"), "The data sheet value of the new item is offered at once")
        room = driver.execute(spacing)
        verify(len(room["cards"]) >= 3 and min(room["cards"]) >= 12, f"Room between the cards: {room}")
        # B2: the new item links to its product checks through its entry of the product import log.
        new_log = sql(f"SELECT id FROM productimportlog WHERE clientid = {client_id} AND format = 'source' ORDER BY id DESC LIMIT 1")
        verify(driver.execute(checks_link) == [["Produktprüfungen der übernommenen Artikel", "any", new_log]]
               and sql(f"SELECT GROUP_CONCAT(i.manufacturersku) FROM productimportitem p JOIN item i ON i.id = p.itemid WHERE p.logid = {new_log}") == "MX-30", f"The link of the new item: {driver.execute(checks_link)}")
        checks += 4
        shot("takeover-created-1280")
        # One confirmation for item fields and prices.
        submit("button[value=confirm]")
        loaded("!!document.querySelector('ul[role=status]')")
        done = driver.execute(page)
        verify(any("übernommene Werte: 3" in s and "übernommene Felder" in s and "gespeicherte Listenpreise" in s for s in done["status"]) and not done["alerts"] and not done["raw"], f"The take-over: {done}")
        verify(sql(f"SELECT GROUP_CONCAT(CONCAT(i.sku, '=', a.value, a.unitcode) ORDER BY i.sku) FROM itematr a JOIN item i ON i.id = a.parentid WHERE a.deleted = 0 AND a.attrkey = 'weight' AND a.origin = 'document'") == "A-1=96kg,A-2=98kg,MX-30=40kg", "The technical values stored: " + sql("SELECT GROUP_CONCAT(CONCAT(parentid, '=', value, IFNULL(unitcode, ''), '/', origin)) FROM itematr"))
        # With only this document in the case there is no next one to offer (KO A3).
        verify(not driver.execute(next_link), "A next document offered with only one in the case")
        # Prices already taken over are not taken again by default (DES F1).
        verify(driver.execute("var box = document.querySelector('input[name=\"take[pricelist]\"]'); return !box || !box.checked;"), "The prices taken over are not chosen again")
        checks += 2
        verify(sql(f"SELECT title FROM item WHERE clientid = {client_id} AND sku = 'A-1'") == "Kuehler A" and sql("SELECT COUNT(*) FROM pricelist") == "1"
               and sql("SELECT COUNT(*) FROM itemprice WHERE deleted = 0") == "3", "Fields and prices stored: " + sql("SELECT COUNT(*) FROM itemprice"))
        verify(sql(f"SELECT GROUP_CONCAT(CONCAT(cost, '/', price) ORDER BY sku) FROM item WHERE clientid = {client_id} AND sku IN ('A-1', 'A-2')") == "50.0000/90.0000,60.0000/110.0000", "Purchase and sales prices unchanged (E-2)")
        checks += 2
        shot("takeover-done-1280")
        # B2: the result links to the product checks of exactly the items written; one entry per area taken over, in the order
        # the areas are saved.
        logs = sql(f"SELECT GROUP_CONCAT(id ORDER BY id) FROM productimportlog WHERE clientid = {client_id} AND format = 'source' AND id > {new_log}")
        verify(driver.execute(checks_link) == [["Produktprüfungen der übernommenen Artikel", "any", logs]] and len(logs.split(",")) == 3
               and sql(f"SELECT GROUP_CONCAT(areas ORDER BY id) FROM productimportlog WHERE id IN ({logs})") == "attribute,pricelist,item", f"The link of the take-over: {driver.execute(checks_link)} {logs}")
        # An item of the tenant with an open check that the take-over did not touch stays out of the list.
        sql(f"INSERT INTO item (catid, shopid, sku, title, type, uomid, taxid, lifecycle, clientid) VALUES ({category}, 0, 'B2-OTHER', 'Fremd geblieben', 'stockItem', 1, {tax}, 'active', {client_id})")
        listed_ids = r"""return [...document.querySelectorAll('a[href*="/items/item/edit/id/"]')].map(a => a.getAttribute('href').match(/id\/(\d+)/)[1]).filter((v, i, a) => a.indexOf(v) === i).sort((a, b) => a - b).join(',');"""
        written_ids = sql(f"SELECT GROUP_CONCAT(DISTINCT itemid ORDER BY itemid) FROM productimportitem WHERE clientid = {client_id} AND logid IN ({logs})").split(",")
        other = sql("SELECT id FROM item WHERE sku = 'B2-OTHER'")
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.execute("document.querySelector('.dw-source-takeover a[href*=\"importlog=\"]').click();") if width == 1280 else driver.navigate(f"http://127.0.0.1:{port}/items/item/index?check=any&importlog={logs}")
            loaded("location.pathname.indexOf('/items/item') === 0 && !!document.querySelector('[data-item-checks]')")
            shown = driver.execute("""var chip = [...document.querySelectorAll('.dw-filter-chip')].find(c => c.innerText.indexOf('Import:') >= 0), r = chip && chip.getBoundingClientRect();
                return {chip: chip ? chip.innerText.trim() : null, inview: !!r && r.right <= innerWidth + 1 && r.left >= 0, check: document.querySelector('[name=check]').value, importlog: document.querySelector('[name=importlog]').value,
                    overflow: document.documentElement.scrollWidth - innerWidth, raw: /\\b(ITEMS|MESSAGES|TOOLBAR)_[A-Z_]{3,}\\b/.test(document.body.innerText), errors: window.dwTestErrors, counts: document.querySelector('[data-item-checks] summary').innerText};""")
            rows = [row for row in driver.execute(listed_ids).split(",") if row]
            verify(shown["chip"] and shown["chip"].startswith("Import: ") and shown["inview"] and shown["check"] == "any" and shown["importlog"] == logs and shown["overflow"] <= 1 and not shown["raw"] and not shown["errors"]
                   and rows and set(rows) <= set(written_ids) and other not in rows, f"The product checks of the take-over at {width}px: {shown} {rows} {written_ids}")
            checks += 1
            shot(f"takeover-checks-{width}")
        # Without the check filter the link lists all items written, and the chip resets to the whole list; the next visit
        # of the list does not keep the import.
        driver.navigate(f"http://127.0.0.1:{port}/items/item/index?check=0&importlog={logs}")
        loaded("!!document.querySelector('.dw-filter-chip')")
        all_written = driver.execute(listed_ids)
        verify(all_written.split(",") == written_ids and other not in written_ids, f"All items written: {all_written} {written_ids}")
        driver.execute("[...document.querySelectorAll('.dw-filter-chip')].find(c => c.innerText.indexOf('Import:') >= 0).click();")
        loaded("document.querySelector('[name=importlog]').value === '' && document.body.innerText.indexOf('B2-OTHER') >= 0 && !document.querySelector('[data-list-loading]')")
        driver.navigate(f"http://127.0.0.1:{port}/items/item/index")
        loaded("!!document.querySelector('[data-item-checks]')")
        verify(driver.execute("return document.querySelector('[name=importlog]').value === '' && ![...document.querySelectorAll('.dw-filter-chip')].some(c => c.innerText.indexOf('Import:') >= 0);"), "The import is kept for the next visit of the list")
        checks += 2
        sql("UPDATE item SET deleted = 1 WHERE sku = 'B2-OTHER'")
        # The import log of the import page names each area taken over as from manufacturer documents, with the number of its
        # result and its items, newest first, in plain words.
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/items/item/import")
            loaded("!!document.querySelector('#import-log')")
            entries = driver.execute("""var log = document.querySelector('#import-log'); log.open = true;
                return {items: [...log.querySelectorAll('li')].map(li => li.innerText.replace(/\\s+/g, ' ').trim()), overflow: document.documentElement.scrollWidth - innerWidth,
                    raw: /\\b(ITEMS|MESSAGES)_[A-Z_a-z]{3,}\\b/.test(log.innerText)};""")
            verify(len(entries["items"]) == 4 and not entries["raw"] and entries["overflow"] <= 1
                   and re.search(r"· Artikel \(Herstellerunterlagen\) · \d+ Artikel \d+ Übernommene Felder$", entries["items"][0])
                   and re.search(r"· Listenpreise \(Herstellerunterlagen\) · \d+ Artikel \d+ Gespeicherte Listenpreise$", entries["items"][1])
                   and re.search(r"· Attribute \(Herstellerunterlagen\) · \d+ Artikel 3 Übernommene Werte$", entries["items"][2])
                   and re.search(r"· Artikel \(Herstellerunterlagen\) · 1 Artikel 1 Neue Artikel$", entries["items"][3]), f"The import log at {width}px: {entries}")
            checks += 1
            shot(f"import-log-{width}")
        # At 390 px the same page with nothing left to take over.
        driver.emulate_viewport(390)
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&file={file_id}")
        loaded("!!document.querySelector('[data-source-rules]')")
        narrow = driver.execute(page)
        # With the date the list names, its prices taken over are named as such and not chosen again (B1, DES F1).
        verify(narrow["overflow"] <= 1 and not narrow["raw"] and not narrow["errors"] and any("schon übernommen" in note for note in narrow["notes"]) and not narrow["alerts"]
               and driver.execute("var box = document.querySelector('input[name=\"take[pricelist]\"]'); return document.querySelector('#source-price-date').value === '2028-01-01' && !!box && !box.checked;"), f"The page with the named date at 390 px: {narrow}")
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&file={file_id}&price%5Bpricedate%5D=")
        loaded("!!document.querySelector('[data-source-rules]')")
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["raw"] and not narrow["errors"] and any("Die Unterlage ändert mit den gewählten Formatregeln nichts." in s for s in narrow["status"]), f"The page at 390 px: {narrow}")
        checks += 2
        shot("takeover-390")
        # A document that does not exist is refused as an alert box, without the page around it (VM-199).
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&file=999999999")
        loaded("!!document.querySelector('[role=alert]')")
        missing = driver.execute("return [[...document.querySelectorAll('[role=alert]')].map(a => [a.className, a.innerText]), document.documentElement.scrollWidth - innerWidth, !!document.querySelector('[data-source-rules]')];")
        verify(missing[0] == [["dw-alert dw-alert--danger", "Die Unterlage oder der Vorgang wurde nicht gefunden."]] and missing[1] <= 1 and not missing[2], f"The missing document at 390 px: {missing}")
        shot("takeover-missing-390")
        checks += 1
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&file={file_id}&price%5Bpricedate%5D=")
        loaded("!!document.querySelector('[data-source-rules]')")
        # The editor at 390 px starts from the stored rule: its meanings, unit and settings are chosen again.
        submit("[data-source-rules] a[href*='area=attribute']")
        loaded("!!document.querySelector('#source-rule-name')")
        small = driver.execute(editor)
        chosen_meanings = driver.execute("return [...document.querySelectorAll('select[name^=meaning]')].map(s => s.value);")
        # Every choice stays in view without scrolling sideways (DES R1).
        hidden = driver.execute("return [...document.querySelectorAll('.dw-source-rule-heads select')].filter(s => s.offsetParent && s.getBoundingClientRect().right > innerWidth + 1).map(s => s.name);")
        shown = driver.execute("return [...document.querySelectorAll('.dw-source-rule-heads select')].filter(s => s.offsetParent).map(s => s.name);")
        verify(small["overflow"] <= 1 and not small["raw"] and not small["errors"] and chosen_meanings == ["manufacturersku", "", "", "attr:weight"] and not hidden and shown == ["meaning[0]", "meaning[1]", "meaning[2]", "meaning[3]", "unit[3]", "condition[3]"], f"The editor at 390 px: {small} {chosen_meanings} {hidden} {shown}")
        room = driver.execute(spacing)
        verify(len(room["bars"]) == 2 and min(room["bars"]) >= 8, f"Room above the buttons of the editor: {room}")
        checks += 2
        driver.execute("document.querySelector('#source-rule-name').scrollIntoView();")
        shot("rule-attribute-390")
        # A document with 301 heads (VM-138): the editor lists 60 and finds the others by a search that keeps what was
        # chosen, its form stays far below the input limit of PHP (max_input_vars 1000 here too), and a form that did not
        # arrive in full is refused, not stored in part.
        driver.emulate_viewport(1280)
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&manufacturerid={manufacturer}")
        loaded("!!document.querySelector('#source-files')")
        driver.command("POST", f"/element/{driver.element('#source-files')}/value", {"text": str(files / "Dati tecnici.pdf")})
        wait("return document.querySelectorAll('.dw-source-progress li[data-state=sent]').length === 1", 60)
        worker()
        wait("return [...document.querySelectorAll('[data-source-state=done] a')].some(a => a.innerText.indexOf('Dati tecnici') >= 0)", 30)
        driver.execute("[...document.querySelectorAll('[data-source-state=done] a')].find(a => a.innerText.indexOf('Dati tecnici') >= 0).click();")
        loaded("!!document.querySelector('[data-source-rules]')")
        # The rules of the price list find no table in the data sheet: not chosen there, said quietly, no alert and no price
        # header (VM-142).
        sheet_page = driver.execute(page)
        verify(not sheet_page["alerts"] and sheet_page["rules"]["rule[item]"] == "" and sheet_page["rules"]["rule[pricelist]"] == "" and sheet_page["rules"]["rule[attribute]"] == ""
               and sum("findet in dieser Unterlage keine Tabelle" in note for note in sheet_page["notes"]) == 3 and not driver.execute("return !!document.querySelector('#source-price-date');")
               and not sheet_page["raw"], f"The rules of another document on the data sheet: {sheet_page['alerts']} {sheet_page['notes']} {sheet_page['rules']}")
        shot("takeover-other-rules-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"], f"The data sheet at 390 px: {narrow['overflow']}")
        shot("takeover-other-rules-390")
        driver.emulate_viewport(1280)
        checks += 2
        submit("[data-source-rules] a[href*='area=attribute']")
        loaded("!!document.querySelector('#source-rule-models')")
        # A model row with its label (KO, P-C c): the label, here 'Modello', may name model names such as sizes too, beside item and
        # manufacturer numbers; a row label of the attributes is offered the same, as it was offered the numbers.
        driver.execute("document.querySelector('#source-rule-models').value = '0'; document.querySelector('#source-rule-models').form.querySelector('button[type=submit]').click();")
        loaded("location.search.indexOf('models=0') > 0 && location.search.indexOf('models=0b') < 0 && !!document.querySelector('.dw-source-rule-heads > li')")
        label = driver.execute("var li = [...document.querySelectorAll('.dw-source-rule-heads > li')].find(l => l.querySelector('strong').innerText === 'Modello'); return li ? {choices: [...li.querySelectorAll('select[name^=meaning] option')].map(o => o.value),"
                               " model: (li.querySelector('select[name^=meaning] option[value=model]') || {}).innerText, errors: window.dwTestErrors} : null;")
        verify(label is not None and label["choices"][:4] == ["", "sku", "manufacturersku", "model"] and label["model"] == "Modellnamen/Baugrößen" and not label["errors"], f"The labelled model row in the editor: {label}")
        checks += 1
        # A model row without label (KO L2): its numbers are one entry, listed first, that offers only item and manufacturer
        # numbers and model names (P-C). Chosen for this sheet, whose heads have the label 'Modello', the label is one of the numbers and no column
        # is left for the row labels, so only that entry is listed.
        driver.execute("document.querySelector('#source-rule-models').value = '0b'; document.querySelector('#source-rule-models').form.querySelector('button[type=submit]').click();")
        loaded("location.search.indexOf('models=0b') > 0 && !!document.querySelector('.dw-source-rule-heads > li')")
        bare = driver.execute("var li = document.querySelector('.dw-source-rule-heads > li'); return {option: document.querySelector('#source-rule-models option[value=\"0b\"]').innerText, head: li.querySelector('strong').innerText, examples: li.querySelector('small').innerText,"
                              " choices: [...li.querySelectorAll('select[name^=meaning] option')].map(o => o.value), model: (li.querySelector('select[name^=meaning] option[value=model]') || {}).innerText, extra: li.querySelectorAll('[data-source-rule-attribute]').length, listed: document.querySelectorAll('.dw-source-rule-heads > li').length,"
                              " hidden: document.querySelector('form[method=post] input[name=models]').value, errors: window.dwTestErrors};")
        verify("ohne Beschriftung" in bare["option"] and bare["head"] == "Modellnummern der Zeile ohne Beschriftung" and "Modello · MX-10 · MX-12" in bare["examples"] and bare["choices"] == ["", "sku", "manufacturersku", "model"] and bare["model"] == "Modellnamen/Baugrößen"
               and bare["extra"] == 0 and bare["listed"] == 1 and bare["hidden"] == "0b" and not bare["errors"], f"The model row without label in the editor: {bare}")
        # Every way the models can stand fits its field at 1280 px, the longest included (VM-181).
        fit = driver.execute("var s = document.querySelector('#source-rule-models'), st = getComputedStyle(s), c = document.createElement('canvas').getContext('2d'); c.font = st.fontWeight + ' ' + st.fontSize + ' ' + st.fontFamily;"
                             " var room = s.clientWidth - parseFloat(st.paddingLeft) - parseFloat(st.paddingRight); return {room: Math.round(room), cut: [...s.options].map(o => [o.innerText, Math.round(c.measureText(o.innerText).width)]).filter(o => o[1] > room)};")
        verify(fit["room"] > 0 and not fit["cut"], f"Ways of the models cut in their field at 1280 px: {fit}")
        # The series of the model names (KO VM-160): all series of the manufacturer unless one is chosen, sent with the rule.
        driver.execute(f"document.querySelector('#source-rule-series').value = '{series}';")
        chosen = driver.execute("var s = document.querySelector('#source-rule-series'); return {label: document.querySelector('label[for=source-rule-series]').innerText, options: [...s.options].map(o => [o.value, o.innerText]),"
                                " sent: new FormData(s.form).get('series'), errors: window.dwTestErrors};")
        verify(chosen["label"] == "Baureihe der Modellnamen" and chosen["options"] == [["", "Alle Baureihen des Herstellers"], [str(series), "Serie Nord"]] and chosen["sent"] == str(series) and not chosen["errors"],
               f"The series of the model names in the editor: {chosen}")
        shot("rule-bare-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(editor)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and not driver.execute("return [...document.querySelectorAll('.dw-source-rule-heads select, #source-rule-models, #source-rule-series')].filter(s => s.offsetParent && s.getBoundingClientRect().right > innerWidth + 1).length;"), f"The model row without label at 390 px: {narrow['overflow']}")
        driver.execute("document.querySelector('.dw-source-rule-heads').scrollIntoView();")
        shot("rule-bare-390")
        driver.emulate_viewport(1280)
        checks += 4
        # Saved without saying what the numbers of the row are: the editor again with the reason and what was entered, not an
        # error page, and nothing saved (KO VM-186).
        driver.execute("var f = document.querySelector('#source-rule-name').form; f.querySelector('#source-rule-name').value = 'Ohne Nummernart'; f.querySelector('select[name^=meaning]').value = '';"
                       " f.querySelector('button[name=step][value=rule]').click();")
        loaded("location.search.indexOf('models=0b') < 0 && !!document.querySelector('[role=alert]') && !!document.querySelector('#source-rule-name')")
        refused = driver.execute("return {alert: document.querySelector('[role=alert]').innerText, name: document.querySelector('#source-rule-name').value, models: document.querySelector('form[method=post] input[name=models]').value,"
                                 " series: document.querySelector('#source-rule-series').value, bare: document.querySelector('.dw-source-rule-heads > li strong').innerText, errors: window.dwTestErrors};")
        verify(refused["alert"] == "Bitte bei den Modellnummern wählen, ob es Artikelnummern, Herstellernummern oder Modellnamen sind." and refused["name"] == "Ohne Nummernart" and refused["models"] == "0b"
               and refused["series"] == str(series) and refused["bare"] == "Modellnummern der Zeile ohne Beschriftung" and not refused["errors"], f"A bare row without its kind of numbers: {refused}")
        verify(sql("SELECT COUNT(*) FROM sourceformat WHERE name = 'Ohne Nummernart'") == "0", "The refused rule is not saved")
        driver.execute("document.querySelector('[role=alert]').scrollIntoView();")
        shot("rule-bare-refused-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(editor)
        verify(narrow["overflow"] <= 1 and not narrow["raw"] and not narrow["errors"], f"The refused rule at 390 px: {narrow['overflow']}")
        driver.execute("document.querySelector('[role=alert]').scrollIntoView();")
        shot("rule-bare-refused-390")
        driver.emulate_viewport(1280)
        checks += 3
        driver.execute("document.querySelector('#source-rule-models').value = '0'; document.querySelector('#source-rule-models').form.querySelector('button[type=submit]').click();")
        loaded("location.search.indexOf('models=0') > 0 && !!document.querySelector('#source-rule-search')")
        fields = "return {listed: document.querySelectorAll('.dw-source-rule-heads > li').length, fields: document.querySelectorAll('form[method=post] [name]').length, notes: [...document.querySelectorAll('[role=note]')].map(n => n.innerText), errors: window.dwTestErrors};"
        large = driver.execute(fields)
        verify(large["listed"] == 60 and large["fields"] < 300 and any("60 von 302" in note for note in large["notes"]) and not large["errors"], f"302 heads listed in part: {large}")
        driver.execute("var m = {'Modello': 'manufacturersku'}; document.querySelectorAll('.dw-source-rule-heads > li').forEach(li => { var head = li.querySelector('strong').innerText; if (head in m) li.querySelector('select[name^=meaning]').value = m[head]; });"
                       "document.querySelector('#source-rule-search').value = 'parametro 250'; document.querySelector('button[name=step][value=show]').click();")
        loaded("[...document.querySelectorAll('.dw-source-rule-heads > li strong')].map(s => s.innerText).join('|') === 'Parametro 250|Modello'")
        found = driver.execute(fields)
        verify(any("2 von 302" in note for note in found["notes"]) and driver.execute("return document.querySelectorAll('select[name^=meaning]')[1].value;") == "manufacturersku", f"The search keeps the choice: {found}")
        checks += 2
        shot("rule-large-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(editor)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and not driver.execute("return [...document.querySelectorAll('.dw-source-rule-heads select, #source-rule-search')].filter(s => s.offsetParent && s.getBoundingClientRect().right > innerWidth + 1).length;"), f"The search at 390 px: {narrow['overflow']}")
        driver.execute("document.querySelector('#source-rule-search').scrollIntoView();")
        shot("rule-large-390")
        # The head that is the search text leads the list, before the heads that contain it (DAT VM-139).
        driver.execute("document.querySelector('#source-rule-search').value = 'parametro'; document.querySelector('button[name=step][value=show]').click();")
        loaded("[...document.querySelectorAll('.dw-source-rule-heads > li strong')].map(s => s.innerText)[0] === 'Parametro'")
        heads = driver.execute("return [...document.querySelectorAll('.dw-source-rule-heads > li strong')].map(s => s.innerText);")
        narrow = driver.execute(editor)
        verify(heads[:3] == ["Parametro", "Modello", "Parametro 001"] and len(heads) == 61 and narrow["overflow"] <= 1 and not narrow["errors"], f"The exact head first at 390 px: {heads[:4]} {len(heads)} {narrow['overflow']}")
        driver.execute("document.querySelector('.dw-source-rule-heads').scrollIntoView();")
        shot("rule-exact-390")
        driver.execute("document.querySelector('#source-rule-search').value = 'parametro 250'; document.querySelector('button[name=step][value=show]').click();")
        loaded("[...document.querySelectorAll('.dw-source-rule-heads > li strong')].map(s => s.innerText).join('|') === 'Parametro 250|Modello'")
        driver.emulate_viewport(1280)
        checks += 2
        rules_before = sql("SELECT COUNT(*) FROM sourceformat")
        # A form cut off (here: one listed head missing) is refused with its message and stores nothing.
        driver.execute("document.querySelector('#source-rule-name').value = 'Kaelte Nord – Datenblatt';"
                       "var li = [...document.querySelectorAll('.dw-source-rule-heads > li')].find(li => li.querySelector('strong').innerText === 'Parametro 250'); var s = li.querySelector('select[name^=meaning]'); s.value = 'attr:weight'; s.dispatchEvent(new Event('change', {bubbles: true})); li.querySelector('select[name^=unit]').value = 'kg';"
                       "var cut = [...document.querySelectorAll('.dw-source-rule-heads > li')].find(li => li.querySelector('strong').innerText === 'Modello').querySelector('select[name^=meaning]'); cut.disabled = true;")
        submit("button[name=step][value=rule]")
        loaded("[...document.querySelectorAll('[role=alert]')].some(a => a.innerText.indexOf('nicht vollständig') >= 0)")
        verify(sql("SELECT COUNT(*) FROM sourceformat") == rules_before, "A cut-off form stored a rule")
        # What arrived stays chosen; the identifier is found again and the rule saved in full.
        verify(driver.execute("return [...document.querySelectorAll('.dw-source-rule-heads > li')].map(li => li.querySelector('strong').innerText + '=' + li.querySelector('select[name^=meaning]').value).join('|');") == "Parametro 250=attr:weight", "After the refusal")
        driver.execute("document.querySelector('#source-rule-search').value = 'modello'; document.querySelector('button[name=step][value=show]').click();")
        loaded("[...document.querySelectorAll('.dw-source-rule-heads > li strong')].map(s => s.innerText).join('|') === 'Modello|Parametro 250'")
        driver.execute("document.querySelector('select[name^=meaning]').value = 'manufacturersku';")
        verify(driver.execute("return [...document.querySelectorAll('.dw-source-rule-heads > li select[name^=unit]')].map(s => s.value);") == ["", "kg"], "The unit stays chosen")
        # A form that arrived without its button (cut off at the input limit) is refused the same way (SEC on VM-138).
        driver.execute("document.querySelector('#source-rule-name').form.submit();")
        loaded("[...document.querySelectorAll('[role=alert]')].some(a => a.innerText.indexOf('nicht vollständig') >= 0)")
        verify(sql("SELECT COUNT(*) FROM sourceformat") == rules_before and driver.execute("return [...document.querySelectorAll('.dw-source-rule-heads > li')].map(li => li.querySelector('strong').innerText + '=' + li.querySelector('select[name^=meaning]').value).join('|');") == "Modello=manufacturersku|Parametro 250=attr:weight",
               "A form without its button stored a rule or lost the choices")
        checks += 1
        driver.execute("document.querySelector('#source-rule-decimal').value = ','; document.querySelector('#source-rule-thousands').value = ' ';")
        submit("button[name=step][value=rule]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('gespeichert und gewählt') >= 0)")
        stored = json.loads(sql("SELECT mapping_json FROM sourceformat ORDER BY id DESC LIMIT 1"))
        verify(stored["models"] == {"row": 0} and stored["columns"] == {"manufacturersku": ["Modello"]} and [entry["headers"] for entry in stored["attributes"]] == [["Parametro 250"]]
               and stored["number"] == {"decimal": ",", "thousands": " "} and "1.250 kg" in driver.execute("return document.querySelector('.dw-source-takeover').innerText;")
               and sql("SELECT name FROM sourceformat ORDER BY id DESC LIMIT 1") == "Kaelte Nord – Datenblatt", f"The rule of the data sheet: {stored}")
        checks += 2
        # A value held back names its item by the number in the document (MX-12) and the item number A-2 (VM-132).
        held_rows = "return [...document.querySelectorAll('details')].filter(d => { d.open = true; return d.querySelector('tbody'); }).flatMap(d => [...d.querySelectorAll('tbody tr')].map(tr => [...tr.cells].map(c => c.innerText)));"
        rows = driver.execute(held_rows)
        heading = driver.execute("return [...document.querySelectorAll('details thead th')].map(th => th.innerText);")
        verify(any(row[1] == "MX-12 · Art.-Nr. A-2" for row in rows) and "Nummer in der Unterlage / Art.-Nr." in heading
               and any(row[1] == "MX-10 / MX-12" and row[2].startswith("Mehrere Nummern in einer Zelle") for row in rows), f"Held back by the number of the document and the item number: {rows} {heading}")
        driver.execute("document.querySelector('details[open] tbody').scrollIntoView();")
        shot("held-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and any(row[1] == "MX-12 · Art.-Nr. A-2" for row in driver.execute(held_rows))
               and driver.execute("return [...document.querySelectorAll('.dw-source-held-number')].every(n => n.getClientRects().length === 1 && n.getBoundingClientRect().right <= n.closest('td').getBoundingClientRect().right + 1);"), f"The held values at 390 px, each word of a number on one line inside its cell: {narrow['overflow']}")
        driver.execute("document.querySelector('details[open] tbody').scrollIntoView();")
        shot("held-390")
        driver.emulate_viewport(1280)
        checks += 2
        # A new revision keeps heads of other documents only from a reviewed rule (SEC on VM-138): an unreviewed revision with
        # the head 'Peso fuori' of another document is a start for the editor, not a source of heads the user does not see.
        sheet = sql("SELECT id FROM sourceformat ORDER BY id DESC LIMIT 1")
        sql("INSERT INTO sourceformat (clientid, manufacturerid, name, kind, revision, mapping_json, mapping_sha256, created, createdby, modified, modifiedby)"
            " SELECT clientid, manufacturerid, name, kind, revision + 1, JSON_ARRAY_APPEND(mapping_json, '$.attributes[0].headers', 'Peso fuori'), REPEAT('0', 64), NOW(), createdby, NOW(), modifiedby"
            f" FROM sourceformat WHERE id = {sheet}")
        draft = sql("SELECT MAX(id) FROM sourceformat")

        def from_rule(rule_id):
            driver.execute(f"var u = new URL(document.querySelector(\"[data-source-rules] a[href*='area=attribute']\").href); u.searchParams.set('from', '{rule_id}'); location.href = u;")
            loaded("!!document.querySelector('#source-rule-search') && document.querySelector('input[name=from]').value === '" + rule_id + "'")
            submit("button[name=step][value=rule]")
            loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('gespeichert und gewählt') >= 0)")
            return sql("SELECT id, mapping_json FROM sourceformat WHERE reviewed IS NOT NULL ORDER BY id DESC LIMIT 1").split("\t", 1)

        kept = from_rule(draft)
        verify(int(kept[0]) > int(draft) and [entry["headers"] for entry in json.loads(kept[1])["attributes"]] == [["Parametro 250"]], f"Heads of an unreviewed rule carried over: {kept}")
        sql(f"UPDATE sourceformat SET reviewed = NOW(), reviewedby = createdby WHERE id = {draft}")
        kept = from_rule(draft)
        verify(sorted(json.loads(kept[1])["attributes"][0]["headers"]) == ["Parametro 250", "Peso fuori"], f"Heads of a reviewed rule not carried over: {kept}")
        checks += 2
        # Several layouts (KO P-B): the editor of the data sheet rule (models in the column heads) with another model row lists
        # the rule's own row, which a save under the same name keeps unless it is removed; nothing is saved here.
        submit("[data-source-rules] a[href*='area=attribute']")
        loaded("!!document.querySelector('#source-rule-models')")
        driver.execute("document.querySelector('#source-rule-models').value = '1'; document.querySelector('#source-rule-models').form.querySelector('button[type=submit]').click();")
        loaded("location.search.indexOf('models=1') > 0 && !!document.querySelector('#source-rule-name')")
        layouts = ("var f = document.querySelector('.dw-source-rule-layouts'); return {legend: f && f.querySelector('legend').innerText, rows: f ? [...f.querySelectorAll('p')].map(p => p.innerText) : [],"
                   " drop: f ? [...f.querySelectorAll('input[name=\"drop[]\"]')].map(i => [i.value, i.checked, i.form === document.querySelector('#source-rule-name').form, i.closest('label').getBoundingClientRect().right <= innerWidth + 1]) : [], errors: window.dwTestErrors};")
        listed = driver.execute(layouts)
        verify(listed["legend"] == "Weitere Modellzeilen dieser Regel" and any("Spaltenk" in row and "Entfernen" in row for row in listed["rows"]) and listed["drop"] == [["0", False, True, True]] and not listed["errors"],
               f"The other rows of the rule in the editor: {listed}")
        driver.execute("document.querySelector('.dw-source-rule-layouts').scrollIntoView();")
        shot("rule-layouts-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(editor)
        listed = driver.execute(layouts)
        verify(narrow["overflow"] <= 1 and not narrow["raw"] and not narrow["errors"] and listed["drop"] == [["0", False, True, True]], f"The other rows at 390 px: {narrow['overflow']} {listed}")
        driver.execute("document.querySelector('.dw-source-rule-layouts').scrollIntoView();")
        shot("rule-layouts-390")
        driver.emulate_viewport(1280)
        driver.execute("var u = new URL(location.href); ['step', 'area', 'models', 'from'].forEach(k => u.searchParams.delete(k)); location.href = u;")
        loaded("!!document.querySelector('a[href*=\"format=pricelist\"][href*=\"manufacturerid\"]') && !document.querySelector('#source-rule-name')")
        checks += 2
        # On a first visit of a document the one rule of several names that finds a table in it is chosen (KO A1): of the item
        # values and the data sheet only the data sheet rule reads this sheet.
        sheet_file = driver.execute("return new URL(location.href).searchParams.get('file');")
        latest = sql("SELECT id FROM sourceformat WHERE name = 'Kaelte Nord – Datenblatt' AND reviewed IS NOT NULL AND deleted = 0 ORDER BY revision DESC LIMIT 1")
        values_before = sql("SELECT COUNT(*) FROM itematr")
        visit = ("return {rules: Object.fromEntries([...document.querySelectorAll('[data-source-rules] select[name^=rule]')].map(s => [s.name, s.value])),"
                 " values: !!document.querySelector('section[aria-labelledby=source-attributes]'), notes: [...document.querySelectorAll('[role=note]')].map(n => n.innerText)};")
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&file={sheet_file}")
        loaded("!!document.querySelector('[data-source-rules]')")
        fitted = driver.execute(page) | driver.execute(visit)
        verify(fitted["rules"]["rule[attribute]"] == latest and fitted["values"] and not fitted["alerts"] and not fitted["raw"] and not fitted["errors"]
               and not any("Datenblatt" in note or "Mehrere" in note for note in fitted["notes"]), f"The fitting rule chosen on a first visit: {fitted['rules']} {latest} {fitted['notes']}")
        checks += 1
        # Two rules of different names that both read the sheet: none is chosen and the page names both.
        sql("INSERT INTO sourceformat (clientid, manufacturerid, name, kind, revision, mapping_json, mapping_sha256, created, createdby, modified, modifiedby, reviewed, reviewedby)"
            " SELECT clientid, manufacturerid, 'Kaelte Nord – Datenblatt alt', kind, 1, mapping_json, mapping_sha256, NOW(), createdby, NOW(), modifiedby, NOW(), createdby"
            f" FROM sourceformat WHERE id = {latest}")
        copy = sql("SELECT MAX(id) FROM sourceformat")
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&file={sheet_file}")
        loaded("!!document.querySelector('[data-source-rules]')")
        several = driver.execute(page) | driver.execute(visit)
        verify(several["rules"]["rule[attribute]"] == "" and not several["values"] and not several["alerts"] and not several["raw"] and not several["errors"]
               and "Mehrere Formatregeln passen zu dieser Unterlage: Kaelte Nord – Datenblatt, Kaelte Nord – Datenblatt alt. Bitte oben die passende wählen." in several["notes"]
               and sql("SELECT COUNT(*) FROM itematr") == values_before, f"Two fitting rules: {several['rules']} {several['notes']}")
        driver.execute("[...document.querySelectorAll('[role=note]')].find(n => n.innerText.indexOf('Mehrere') >= 0).scrollIntoView({block: 'center'});")
        shot("takeover-several-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and not narrow["raw"], f"Two fitting rules at 390 px: {narrow['overflow']}")
        driver.execute("[...document.querySelectorAll('[role=note]')].find(n => n.innerText.indexOf('Mehrere') >= 0).scrollIntoView({block: 'center'});")
        shot("takeover-several-390")
        driver.emulate_viewport(1280)
        # The rule chosen by the user is read as before.
        driver.execute(f"document.querySelector('#source-rule-attribute').value = '{copy}'; document.querySelector('[data-source-rules] button[name=preview]').click();")
        loaded("!!document.querySelector('section[aria-labelledby=source-attributes]')")
        verify(driver.execute(visit)["rules"]["rule[attribute]"] == copy, "The rule chosen by the user")
        sql(f"UPDATE sourceformat SET deleted = 1 WHERE id = {copy}")
        checks += 3
        # A spare-part list (P-D): its rule built on the page, the device proposed from the file name, the parts added at once.
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&manufacturerid={manufacturer}")
        loaded("!!document.querySelector('#source-files')")
        driver.command("POST", f"/element/{driver.element('#source-files')}/value", {"text": str(files / "Ersatzteile MX-10.pdf")})
        wait("return document.querySelectorAll('.dw-source-progress li[data-state=sent]').length === 1", 60)
        worker()
        wait("return [...document.querySelectorAll('[data-source-state=done] a')].some(a => a.innerText.indexOf('Ersatzteile') >= 0)", 30)
        driver.execute("[...document.querySelectorAll('[data-source-state=done] a')].find(a => a.innerText.indexOf('Ersatzteile') >= 0).click();")
        loaded("!!document.querySelector('[data-source-rules]')")
        verify("Formatregel für Zubehör und Ersatzteile anlegen" in driver.execute(page)["text"] and not driver.execute("return !!document.querySelector('#source-relation-device');"), "The relation rule offered")
        submit("[data-source-rules] a[href*='area=relation']")
        loaded("!!document.querySelector('#source-rule-type')")
        opened = driver.execute(editor)
        verify(opened["heads"] == ["Teilenummer", "Beschreibung", "Menge", "Empfohlen"] and opened["name"] == "Kaelte Nord – Zubehör und Ersatzteile" and "Menge" in opened["meanings"] and "Empfohlen" in opened["meanings"]
               and not driver.execute("return !!document.querySelector('#source-rule-decimal');") and driver.execute("return document.querySelector('#source-rule-type').value;") == "sparepart"
               and not opened["raw"] and not opened["errors"] and opened["overflow"] <= 1, f"The rule editor of the parts: {opened}")
        # The heads that are exactly the label of a field start with that meaning, marked as proposed; the number of the part is
        # chosen by the user, and the rule is stored only with the button (KO A2).
        verify(opened["proposed"] == ["Menge=quantity=Bedeutung (vorgeschlagen)", "Empfohlen=recommended=Bedeutung (vorgeschlagen)"] and "haben eine vorgeschlagene Bedeutung" in opened["text"]
               and sql("SELECT COUNT(*) FROM sourceformat WHERE JSON_VALUE(mapping_json, '$.area') = 'relation'") == "0", f"The proposed meanings: {opened['proposed']}")
        checks += 1
        driver.execute("var m = {'Teilenummer': 'manufacturersku'}; document.querySelectorAll('.dw-source-rule-heads > li').forEach(li => { var head = li.querySelector('strong').innerText; if (head in m) li.querySelector('select[name^=meaning]').value = m[head]; });")
        driver.emulate_viewport(390)
        narrow = driver.execute(editor)
        verify(narrow["overflow"] <= 1 and not narrow["errors"], f"The rule editor of the parts at 390 px: {narrow['overflow']}")
        driver.execute("document.querySelector('li[data-source-rule-proposed]').scrollIntoView({block: 'center'});")
        shot("rule-relation-390")
        driver.emulate_viewport(1280)
        driver.execute("document.querySelector('li[data-source-rule-proposed]').scrollIntoView({block: 'center'});")
        shot("rule-relation-1280")
        submit("button[name=step][value=rule]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('gespeichert und gewählt') >= 0) && !!document.querySelector('section[aria-labelledby=source-relations]')")
        parts = driver.execute(page)
        section = driver.execute("return document.querySelector('section[aria-labelledby=source-relations]').innerText;")
        verify(json.loads(sql("SELECT mapping_json FROM sourceformat ORDER BY id DESC LIMIT 1")) == {"version": 1, "area": "relation", "type": "sparepart", "columns": {"manufacturersku": ["Teilenummer"], "quantity": ["Menge"], "recommended": ["Empfohlen"]}}
               and driver.execute("return document.querySelector('#source-relation-device').value;") == "MX-10" and "Ersatzteile für A-1" in section and "Neue Teile: 2" in section and "gelten nach der Übernahme sofort" in section
               and "Zurückgestellte Zeilen (1)" in section and driver.execute("return document.querySelector('input[name=\"take[relation]\"]').checked;") and not parts["alerts"] and not parts["raw"] and not parts["errors"] and parts["overflow"] <= 1, f"The parts of the device: {parts['alerts']} {section}")
        checks += 3
        driver.execute("document.querySelector('section[aria-labelledby=source-relations]').scrollIntoView();")
        shot("takeover-relations-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        # Each badge and note of a part stays inside its cell, so no column runs into the next.
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and driver.execute("return [...document.querySelectorAll('section[aria-labelledby=source-relations] tbody td > *')].every(n => n.getBoundingClientRect().right <= n.closest('td').getBoundingClientRect().right + 1);"),
               f"The parts at 390 px: {narrow['overflow']}")
        driver.execute("document.querySelector('#source-relation-device').scrollIntoView();")
        shot("takeover-relations-device-390")
        driver.execute("document.querySelector('section[aria-labelledby=source-relations] details').open = true; document.querySelector('section[aria-labelledby=source-relations]').scrollIntoView();")
        shot("takeover-relations-390")
        driver.emulate_viewport(1280)
        # Without a device the parts are asked for quietly; with it again they are taken over with one confirmation.
        driver.execute("document.querySelector('#source-relation-device').value = '';")
        submit("[data-source-rules] button[type=submit]")
        loaded("document.querySelector('#source-relation-device').value === '' && [...document.querySelectorAll('[role=note]')].some(n => n.innerText.indexOf('Gerät eintragen') >= 0)")
        driver.execute("[...document.querySelectorAll('[role=note]')].find(n => n.innerText.indexOf('Gerät eintragen') >= 0).scrollIntoView();")
        shot("takeover-relations-nodevice-1280")
        verify(not driver.execute(page)["alerts"] and not driver.execute("return !!document.querySelector('input[name=\"take[relation]\"]');"), "No device, no take-over")
        # The next document after a take-over (KO A3): a file of the case not read yet and a file of another tenant that comes
        # before it are not offered, the next readable file of the case in upload order is.
        job = sql(f"SELECT jobid FROM sourcejobfile WHERE id = {sheet_file}")
        copy_file = ("INSERT INTO sourcejobfile (clientid, jobid, sourceclientid, versionid, sha256, kind, pages, state, created, createdby, modified)"
                     " SELECT {client}, {job}, sourceclientid, versionid, REPEAT('{sign}', 64), kind, pages, '{state}', NOW(), createdby, NOW() FROM sourcejobfile WHERE id = " + sheet_file)
        sql(copy_file.format(client=client_id, job=job, sign="a", state="pending"))
        unread = sql("SELECT MAX(id) FROM sourcejobfile")
        sql("INSERT INTO client (parentid, company, deleted) VALUES (0, 'Fremder Mandant', 0)")
        other = sql("SELECT MAX(id) FROM client")
        sql(f"INSERT INTO sourcejob (clientid, title, state, created, createdby, modified, modifiedby) VALUES ({other}, 'Fremder Fall', 'done', NOW(), 1, NOW(), 1)")
        other_job = sql("SELECT MAX(id) FROM sourcejob")
        sql(copy_file.format(client=other, job=other_job, sign="b", state="done"))
        sql(copy_file.format(client=client_id, job=job, sign="c", state="done"))
        again = sql("SELECT MAX(id) FROM sourcejobfile")
        driver.execute("document.querySelector('#source-relation-device').value = 'A-1';")
        submit("[data-source-rules] button[type=submit]")
        loaded("!!document.querySelector('input[name=\"take[relation]\"]')")
        driver.execute("document.querySelectorAll('input[name^=take]').forEach(box => box.checked = box.name === 'take[relation]');")
        submit("button[value=confirm]")
        loaded("!!document.querySelector('ul[role=status]')")
        taken = driver.execute(page)
        # What was taken over in this step is not followed by the sentence that the document changes nothing (VM-184).
        verify(any("Zubehör und Ersatzteile: ergänzte Teile: 2" in s for s in taken["status"]) and not any("ändert mit den gewählten Formatregeln nichts" in s for s in taken["status"]) and not taken["alerts"] and not taken["raw"]
               and sql("SELECT GROUP_CONCAT(CONCAT(i.sku, '>', p.manufacturersku, ':', r.type, ':', r.approved, ':', r.note) ORDER BY p.manufacturersku SEPARATOR '|') FROM itemrelation r JOIN item i ON i.id = r.itemid JOIN item p ON p.id = r.relateditemid WHERE r.deleted = 0")
               == "A-1>MX-12:sparepart:0:Aus „Ersatzteile MX-10.pdf“, Seite 1 · Menge 2 · empfohlen|A-1>MX-30:sparepart:0:Aus „Ersatzteile MX-10.pdf“, Seite 1 · Menge 1", f"The parts taken over: {taken['status']} " + sql("SELECT GROUP_CONCAT(note) FROM itemrelation"))
        verify(driver.execute("return document.querySelector('section[aria-labelledby=source-relations]').innerText.indexOf('Schon eingetragen: 2') >= 0 && !document.querySelector('input[name=\"take[relation]\"]');"), "Nothing left to add")
        verify(driver.execute(next_link) == [["Nächste Unterlage: Dati tecnici.pdf", again, True]], f"The next document of the case: {driver.execute(next_link)} {again}")
        shot("takeover-relations-done-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and any("ergänzte Teile: 2" in s for s in narrow["status"]), f"The result of the step at 390 px: {narrow}")
        driver.execute("document.querySelector('ul[role=status]').scrollIntoView();")
        verify(driver.execute(next_link) == [["Nächste Unterlage: Dati tecnici.pdf", again, True]], f"The next document at 390 px: {driver.execute(next_link)}")
        shot("takeover-relations-done-390")
        driver.emulate_viewport(1280)
        sql(f"DELETE FROM sourcejobfile WHERE id IN ({unread}, {again}) OR clientid = {other}")
        sql(f"DELETE FROM sourcejob WHERE id = {other_job}")
        sql(f"DELETE FROM client WHERE id = {other}")
        checks += 5
        # Accessories naming their devices per part (P-D2): the rule gives a column the meaning "fits", the page asks for no
        # device and shows each part under its device.
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&manufacturerid={manufacturer}")
        loaded("!!document.querySelector('#source-files')")
        driver.command("POST", f"/element/{driver.element('#source-files')}/value", {"text": str(files / "Zubehoer Serie MX.pdf")})
        wait("return document.querySelectorAll('.dw-source-progress li[data-state=sent]').length === 1", 60)
        worker()
        wait("return [...document.querySelectorAll('[data-source-state=done] a')].some(a => a.innerText.indexOf('Zubehoer') >= 0)", 30)
        driver.execute("[...document.querySelectorAll('[data-source-state=done] a')].find(a => a.innerText.indexOf('Zubehoer') >= 0).click();")
        loaded("!!document.querySelector('[data-source-rules]')")
        submit("[data-source-rules] a[href*='area=relation']")
        loaded("!!document.querySelector('#source-rule-devices')")
        opened = driver.execute(editor)
        verify(opened["heads"] == ["Teilenummer", "Beschreibung", "Passend für"] and "Passend für (Geräte)" in opened["meanings"] and driver.execute("return document.querySelector('#source-rule-devices').value;") == ""
               and "Jedes Gerät eine Spalte" in opened["text"] and not opened["raw"] and not opened["errors"], f"The rule editor with the devices of the parts: {opened}")
        driver.execute("var m = {'Teilenummer': 'manufacturersku', 'Passend für': 'fits'}; document.querySelectorAll('.dw-source-rule-heads > li').forEach(li => { var head = li.querySelector('strong').innerText; if (head in m) li.querySelector('select[name^=meaning]').value = m[head]; });"
                       + "document.querySelector('#source-rule-type').value = 'accessory'; document.querySelector('#source-rule-name').value = 'Kaelte Nord – Zubehör je Gerät';")
        # The other ways of the column "fits" (decision 14) show with a head of that meaning, none ticked, and go with it.
        fitting = "var f = document.querySelector('[data-source-rule-fits]'); return [f.hidden, [...f.querySelectorAll('input[name^=fitting]')].map(i => [i.value, i.checked]), f.innerText, f.getBoundingClientRect().right <= innerWidth + 1];"
        fits_select = "[...document.querySelectorAll('.dw-source-rule-heads > li')].find(li => li.querySelector('strong').innerText === 'Passend für').querySelector('select[name^=meaning]')"
        shown_ways = []
        for value in ("fits", "", "fits"):
            driver.execute(f"var s = {fits_select}; s.value = '{value}'; s.dispatchEvent(new Event('change', {{bubbles: true}}));")
            shown_ways.append(driver.execute(fitting))
        verify([w[0] for w in shown_ways] == [False, True, False] and shown_ways[0][1] == [["list", False], ["all", False]] and "Bindestrich trennt Geräte" in shown_ways[0][2] and "Leere Zelle" in shown_ways[0][2]
               and "Bestätigung" in shown_ways[0][2] and shown_ways[0][3], f"The other ways of the column fits: {shown_ways}")
        # Where the document says what an empty cell means shows only while that way is ticked.
        evidence = "var e = document.querySelector('[data-source-rule-evidence]'); return [e.hidden, e.innerText, e.querySelector('input').maxLength];"
        said_shown = [driver.execute(evidence)]
        for ticked in ("true", "false"):
            driver.execute(f"var b = document.querySelector('[data-source-rule-fits] input[value=all]'); b.checked = {ticked}; b.dispatchEvent(new Event('change', {{bubbles: true}}));")
            said_shown.append(driver.execute(evidence))
        verify([w[0] for w in said_shown] == [True, False, True] and "Beleg in der Unterlage (freiwillig)" in said_shown[1][1] and "Legende Seite 2" in said_shown[1][1] and said_shown[1][2] == 160, f"The place the document says so: {said_shown}")
        checks += 2
        driver.emulate_viewport(390)
        narrow = driver.execute(editor)
        verify(driver.execute(fitting)[3] and driver.execute("return [...document.querySelectorAll('[data-source-rule-fits] > label')].every(l => l.getBoundingClientRect().right <= innerWidth + 1 && l.getBoundingClientRect().height >= 20);"), f"The other ways at 390 px: {driver.execute(fitting)}")
        driver.execute("document.querySelector('[data-source-rule-fits]').scrollIntoView();")
        shot("rule-relation-fitting-390")
        driver.emulate_viewport(1280)
        driver.execute("document.querySelector('[data-source-rule-fits]').scrollIntoView();")
        shot("rule-relation-fitting-1280")
        driver.emulate_viewport(390)
        # Every choice of the devices is readable in full in its field on a phone.
        cut = driver.execute("var s = document.querySelector('#source-rule-devices'), c = document.createElement('canvas').getContext('2d'); c.font = getComputedStyle(s).font;"
                             + " return [...s.options].filter(o => c.measureText(o.text).width > s.clientWidth - 40).map(o => o.text);")
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and not cut, f"The rule editor with the devices at 390 px: {narrow['overflow']} {cut}")
        driver.execute("document.querySelector('#source-rule-devices').scrollIntoView();")
        shot("rule-relation-devices-390")
        driver.emulate_viewport(1280)
        driver.execute("document.querySelector('#source-rule-devices').scrollIntoView();")
        shot("rule-relation-devices-1280")
        # A column "Passend für" together with "Jedes Gerät eine Spalte" is named, the editor stays open with what was entered.
        driver.execute("document.querySelector('#source-rule-devices').value = 'matrix';")
        submit("button[name=step][value=rule]")
        loaded("!!document.querySelector('#source-rule-devices') && document.querySelectorAll('[role=alert]').length > 0")
        refused = driver.execute(editor)
        verify(any("Jedes Gerät eine Spalte" in a and "Nicht lesen" in a for a in driver.execute(page)["alerts"]) and driver.execute("return document.querySelector('#source-rule-devices').value;") == "matrix"
               and driver.execute("return [...document.querySelectorAll('select[name^=meaning]')].some(s => s.value === 'fits');") and not refused["raw"] and not refused["errors"]
               and sql("SELECT COUNT(*) FROM sourceformat WHERE name = 'Kaelte Nord – Zubehör je Gerät'") == "0", f"Fits with devices as columns: {driver.execute(page)['alerts']}")
        checks += 1
        driver.execute("document.querySelector('#source-rule-devices').value = ''; document.querySelector('#source-rule-type').value = 'accessory'; document.querySelector('#source-rule-name').value = 'Kaelte Nord – Zubehör je Gerät';")
        submit("button[name=step][value=rule]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('gespeichert und gewählt') >= 0) && !!document.querySelector('section[aria-labelledby=source-relations]')")
        parts = driver.execute(page)
        section = driver.execute("return document.querySelector('section[aria-labelledby=source-relations]').innerText;")
        verify(json.loads(sql("SELECT mapping_json FROM sourceformat ORDER BY id DESC LIMIT 1")) == {"version": 1, "area": "relation", "type": "accessory", "columns": {"manufacturersku": ["Teilenummer"], "fits": ["Passend für"]}}
               and not driver.execute("return !!document.querySelector('#source-relation-device');") and "Empfohlenes Zubehör für die Geräte, die die Liste je Teil nennt." in section and "Geräte: 2" in section
               and "Neue Teile: 2" in section and "für A-1" in section and "für A-2" in section and "Zurückgestellte Zeilen (2)" in section and not parts["alerts"] and not parts["raw"] and not parts["errors"] and parts["overflow"] <= 1,
               f"The accessories per device: {parts['alerts']} {section}")
        driver.execute("document.querySelector('section[aria-labelledby=source-relations] details').open = true;")
        held = driver.execute("return document.querySelector('section[aria-labelledby=source-relations] details').innerText;")
        verify("für MX-77" in held and "Zu diesem Gerät gibt es keinen Artikel" in held, f"The device that names no item: {held}")
        checks += 3
        driver.execute("document.querySelector('section[aria-labelledby=source-relations]').scrollIntoView();")
        shot("takeover-relations-devices-1280")
        checks += 2
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and driver.execute("return [...document.querySelectorAll('section[aria-labelledby=source-relations] tbody td > *, section[aria-labelledby=source-relations] tbody th > *')].every(n => n.getBoundingClientRect().right <= n.closest('td, th').getBoundingClientRect().right + 1);"),
               f"The accessories per device at 390 px: {narrow['overflow']}")
        # The reasons of held rows keep whole words in their column.
        broken = driver.execute("var c = document.createElement('canvas').getContext('2d'); return [...document.querySelectorAll('section[aria-labelledby=source-relations] details tbody td:nth-child(2)')].flatMap(td => {"
                                + " var style = getComputedStyle(td); c.font = style.font; var room = td.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);"
                                + " return td.innerText.split(/\\s+/).filter(w => c.measureText(w).width > room + 1); });")
        verify(not broken, f"Words of the held reasons broken at 390 px: {broken}")
        driver.execute("document.querySelector('section[aria-labelledby=source-relations]').scrollIntoView();")
        shot("takeover-relations-devices-390")
        driver.emulate_viewport(1280)
        driver.execute("document.querySelectorAll('input[name^=take]').forEach(box => box.checked = box.name === 'take[relation]');")
        submit("button[value=confirm]")
        loaded("!!document.querySelector('ul[role=status]')")
        taken = driver.execute(page)
        verify(any("Zubehör und Ersatzteile: ergänzte Teile: 2" in s for s in taken["status"]) and not taken["alerts"] and not taken["raw"]
               and sql("SELECT GROUP_CONCAT(CONCAT(i.sku, '>', p.manufacturersku, ':', r.approved, ':', r.note) ORDER BY i.sku SEPARATOR '|') FROM itemrelation r JOIN item i ON i.id = r.itemid JOIN item p ON p.id = r.relateditemid WHERE r.deleted = 0 AND r.type = 'accessory'")
               == "A-1>MX-30:0:Aus „Zubehoer Serie MX.pdf“, Seite 1|A-2>MX-30:0:Aus „Zubehoer Serie MX.pdf“, Seite 1", f"The accessories taken over: {taken['status']} " + sql("SELECT GROUP_CONCAT(note) FROM itemrelation"))
        # After the last document of the case the next is the first: the link opens it.
        verify(driver.execute(next_link) == [["Nächste Unterlage: Listino 2028.pdf", str(file_id), True]], f"The next document after the last: {driver.execute(next_link)}")
        driver.execute("[...document.querySelectorAll('.dw-source-takeover a')].find(a => a.innerText.startsWith('Nächste Unterlage')).click();")
        loaded(f"location.search.indexOf('file={file_id}') > 0 && !!document.querySelector('[data-source-rules]')")
        opened_next = driver.execute(page)
        verify(driver.execute("return document.querySelector('.dw-source-takeover h3').innerText;") == "Listino 2028.pdf" and not opened_next["alerts"] and not opened_next["raw"] and not opened_next["errors"], f"The next document opened: {opened_next['alerts']}")
        checks += 4
        # The link to the Excel price list of the manufacturer chooses it on the price list page; a manufacturer that is not
        # the tenant's is not chosen (VM-145).
        driver.execute("document.querySelector('a[href*=\"format=pricelist\"][href*=\"manufacturerid\"]').click();")
        loaded("!!document.querySelector('select[name=manufacturerid]')")
        verify(driver.execute("return document.querySelector('select[name=manufacturerid]').value;") == str(manufacturer), "The manufacturer of the link chosen")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and not narrow["raw"], f"The price list page at 390 px: {narrow['overflow']}")
        shot("pricelist-manufacturer-390")
        driver.emulate_viewport(1280)
        shot("pricelist-manufacturer-1280")
        driver.execute("location.href = location.href.replace(/manufacturerid=\\d+/, 'manufacturerid=999999');")
        loaded("location.search.indexOf('999999') > 0 && !!document.querySelector('select[name=manufacturerid]')")
        verify(driver.execute("return document.querySelector('select[name=manufacturerid]').value;") == "", "A manufacturer of no tenant chosen")
        checks += 2
        # A model of a data sheet without an item is proposed as a new item (P-C): by its manufacturer number once chosen as
        # item number, with its place in the document, and created with one confirmation.
        sql(f"UPDATE sourceformat SET deleted = 1 WHERE id = {copy}")
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&manufacturerid={manufacturer}")
        loaded("!!document.querySelector('#source-files')")
        driver.command("POST", f"/element/{driver.element('#source-files')}/value", {"text": str(files / "Dati MX-40.pdf")})
        wait("return document.querySelectorAll('.dw-source-progress li[data-state=sent]').length === 1", 60)
        worker()
        wait("return [...document.querySelectorAll('[data-source-state=done] a')].some(a => a.innerText.indexOf('Dati MX-40') >= 0)", 30)
        driver.execute("[...document.querySelectorAll('[data-source-state=done] a')].find(a => a.innerText.indexOf('Dati MX-40') >= 0).click();")
        loaded("!!document.querySelector('section[aria-labelledby=source-new-items]')")
        models = ("var s = document.querySelector('section[aria-labelledby=source-new-items]'); s.querySelectorAll('details').forEach(d => d.open = true);"
                  " return {text: s.innerText, boxes: [...s.querySelectorAll('input[name^=\"new[\"][type=checkbox]')].map(b => [b.name, b.value, b.checked]),"
                  " held: [...s.querySelectorAll('details tbody tr')].map(tr => [...tr.cells].map(c => c.innerText)), rule: (s.querySelector('input[name=\"new[modelrule]\"]') || {}).value || null};")
        held = driver.execute(models)
        verify(held["held"] == [["Seite 1, Tabelle 1, Kopfzeile, Spalte 3", "MX-40", "Ohne Artikelnummer"]] and held["boxes"] == [["new[usemanufacturersku]", "1", False]] and "neue Artikel vorgeschlagen" not in held["text"], f"The model without item number: {held}")
        driver.execute("document.querySelector('input[name=\"new[usemanufacturersku]\"]').click();")
        loaded("!!document.querySelector('input[name=\"new[models][]\"]')")
        proposed = driver.execute(page) | {"models": driver.execute(models)}
        verify(proposed["models"]["boxes"] == [["new[usemanufacturersku]", "1", True], ["new[models][]", "1", True]] and "Seite 1, Tabelle 1, Kopfzeile, Spalte 3" in proposed["models"]["text"] and "1 neue Artikel vorgeschlagen" in proposed["models"]["text"]
               and proposed["models"]["rule"] == fitted["rules"]["rule[attribute]"] and not proposed["alerts"] and not proposed["raw"] and not proposed["errors"] and proposed["overflow"] <= 1, f"The model proposed: {proposed['models']} {proposed['alerts']}")
        driver.execute("document.querySelector('section[aria-labelledby=source-new-items]').scrollIntoView();")
        shot("takeover-new-models-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and not driver.execute("return [...document.querySelectorAll('section[aria-labelledby=source-new-items] select, section[aria-labelledby=source-new-items] th')].filter(n => n.getBoundingClientRect().right > innerWidth + 1).length;"),
               f"The model proposal at 390 px: {narrow['overflow']}")
        driver.execute("document.querySelector('section[aria-labelledby=source-new-items]').scrollIntoView();")
        shot("takeover-new-models-390")
        driver.emulate_viewport(1280)
        # A number entered that another item carries refuses the confirmation: the row is marked and keeps the number.
        number = "document.querySelector('input[name=\\x22new[sku][m1]\\x22]')"
        driver.execute(f"document.querySelector('#source-new-catid').value = '{category}'; document.querySelector('#source-new-taxid').value = '{tax}'; {number}.value = 'A-1';")
        submit("button[value=new]")
        loaded("[...document.querySelectorAll('[role=alert]')].some(a => a.innerText.indexOf('Nichts angelegt') >= 0)")
        marked = driver.execute(page) | driver.execute(f"var i = {number}; return {{value: i.value, invalid: i.getAttribute('aria-invalid'), reason: document.getElementById(i.getAttribute('aria-describedby')).innerText, taken: i.closest('tr').querySelector('input[type=checkbox]').checked}};")
        verify(marked["value"] == "A-1" and marked["invalid"] == "true" and marked["reason"] == "Artikelnummer schon vergeben" and marked["taken"] and not marked["raw"] and not marked["errors"] and marked["overflow"] <= 1
               and sql(f"SELECT COUNT(*) FROM item WHERE clientid = {client_id} AND sku = 'MX-40'") == "0", f"A taken number entered: {marked}")
        # The row names its model once, with its place in the document; the details do not repeat it as the manufacturer number
        # (VM-219). The number field keeps a usual width, so that the details get the room of the row at 1280 px.
        row = driver.execute(f"var r = {number}.closest('tr'), box = e => e.getBoundingClientRect(); return {{head: r.cells[1].innerText, details: r.cells[2].innerText, field: box({number}).width, cells: [...r.cells].map(c => Math.round(box(c).width))}};")
        verify("In der Unterlage: MX-40 · Seite 1, Tabelle 1, Kopfzeile, Spalte 3" in row["head"] and "MX-40" not in row["details"] and row["field"] <= 321,
               f"The row of the model at 1280 px: {row}")
        driver.execute(f"{number}.scrollIntoView({{block: 'center'}});")
        shot("takeover-new-number-taken-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and driver.execute(f"return {number}.getBoundingClientRect().right <= innerWidth + 1;"), f"The marked number at 390 px: {narrow['overflow']}")
        driver.execute(f"{number}.scrollIntoView({{block: 'center'}});")
        shot("takeover-new-number-taken-390")
        driver.emulate_viewport(1280)
        driver.execute(f"document.querySelector('#source-new-catid').value = '{category}'; document.querySelector('#source-new-taxid').value = '{tax}'; {number}.value = 'MX-40';")
        submit("button[value=new]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('Neue Artikel angelegt: 1') >= 0)")
        made = driver.execute(page)
        verify(sql(f"SELECT CONCAT(sku, '|', title, '|', manufacturersku, '|', lifecycle, '|', shopenabled) FROM item WHERE clientid = {client_id} AND sku = 'MX-40' AND deleted = 0") == "MX-40|MX-40|MX-40|in_development|0"
               and not made["alerts"] and not made["raw"] and not made["errors"], f"The new model item: {made['status']} {made['alerts']}")
        checks += 4
        # Devices named only by size under a rule of the series: held without a number until "Artikelnummer aus Serie und
        # Modell vorschlagen" is chosen, then proposed as series-size and editable; a number used twice refuses the whole
        # confirmation with both rows marked and the entries kept; size 40, whose number an item carries, stays held (P-C).
        # The sheet has no head label, so its sizes are the first body row (1), named by the rule as a model row without label.
        sql(f"INSERT INTO item (clientid, catid, shopid, sku, title, manufacturerid, currency, deleted) VALUES ({client_id}, 0, 0, 'Serie Nord-40', 'Vorhanden 40', {manufacturer}, 'EUR', 0)")
        sql("INSERT INTO sourceformat (clientid, manufacturerid, name, kind, revision, mapping_json, mapping_sha256, created, createdby, modified, modifiedby, reviewed, reviewedby)"
            f" SELECT clientid, manufacturerid, 'Kaelte Nord – Baugrößen', kind, 1, JSON_SET(mapping_json, '$.models', JSON_OBJECT('row', 1, 'field', 'model'), '$.columns', JSON_OBJECT(), '$.series', {series}), REPEAT('0', 64), NOW(), createdby, NOW(), modifiedby, NOW(), createdby"
            f" FROM sourceformat WHERE id = {latest}")
        sql("UPDATE sourceformat SET mapping_sha256 = SHA2(mapping_json, 256) WHERE name = 'Kaelte Nord – Baugrößen'")
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&manufacturerid={manufacturer}")
        loaded("!!document.querySelector('#source-files')")
        driver.command("POST", f"/element/{driver.element('#source-files')}/value", {"text": str(files / "Dati Serie.pdf")})
        wait("return document.querySelectorAll('.dw-source-progress li[data-state=sent]').length === 1", 60)
        worker()
        wait("return [...document.querySelectorAll('[data-source-state=done] a')].some(a => a.innerText.indexOf('Dati Serie') >= 0)", 30)
        driver.execute("[...document.querySelectorAll('[data-source-state=done] a')].find(a => a.innerText.indexOf('Dati Serie') >= 0).click();")
        # More than one rule fits this sheet, so none is chosen on the first visit; the user chooses the rule of the series.
        loaded("!!document.querySelector('#source-rule-attribute')")
        sizes_rule = sql("SELECT id FROM sourceformat WHERE name = 'Kaelte Nord – Baugrößen'")
        driver.execute(f"document.querySelector('#source-rule-attribute').value = '{sizes_rule}'; document.querySelector('[data-source-rules] button[name=preview]').click();")
        loaded("!!document.querySelector('section[aria-labelledby=source-new-items]')")
        build = "input[name=\\x22new[buildsku]\\x22]"
        sizes = driver.execute(models) | {"build": driver.execute(f"var b = document.querySelector('{build}'); return b && [b.checked, b.closest('p').innerText];")}
        verify(sizes["build"] and sizes["build"][0] is False and "Serie Nord-25" in sizes["build"][1] and "neue Artikel vorgeschlagen" not in sizes["text"]
               and [row[1:] for row in sizes["held"]] == [["25", "Ohne Artikelnummer"], ["32", "Ohne Artikelnummer"], ["40", "Ohne Artikelnummer"]], f"Sizes without the choice: {sizes}")
        driver.execute(f"document.querySelector('{build}').click();")
        loaded(f"!!document.querySelector('{build}') && document.querySelector('{build}').checked && !!document.querySelector('input[name=\\x22new[sku][m1]\\x22]')")
        built = driver.execute(page) | {"models": driver.execute(models), "numbers": driver.execute("return [...document.querySelectorAll('input[name^=\\x22new[sku]\\x22]')].map(i => [i.name, i.value]);")}
        # Size 40 is held with the item that already carries its number, linked below the reason.
        verify(built["numbers"] == [["new[sku][m1]", "Serie Nord-25"], ["new[sku][m2]", "Serie Nord-32"]] and "2 neue Artikel vorgeschlagen" in built["models"]["text"]
               and [row[1:] for row in built["models"]["held"]] == [["Serie Nord-40", "Artikelnummer schon vergeben\nSerie Nord-40"]] and not built["alerts"] and not built["raw"] and not built["errors"] and built["overflow"] <= 1, f"Numbers from series and size: {built}")
        driver.execute("document.querySelector('section[aria-labelledby=source-new-items]').scrollIntoView();")
        shot("takeover-new-sizes-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and not driver.execute("return [...document.querySelectorAll('section[aria-labelledby=source-new-items] input, section[aria-labelledby=source-new-items] label')].filter(n => n.getBoundingClientRect().right > innerWidth + 1).length;"),
               f"Numbers from series and size at 390 px: {narrow['overflow']}")
        shot("takeover-new-sizes-390")
        driver.emulate_viewport(1280)
        fill = lambda first, second: driver.execute(f"document.querySelector('input[name=\\x22new[sku][m1]\\x22]').value = '{first}'; document.querySelector('input[name=\\x22new[sku][m2]\\x22]').value = '{second}';")
        driver.execute(f"document.querySelector('#source-new-catid').value = '{category}'; document.querySelector('#source-new-taxid').value = '{tax}'; document.querySelector('#source-new-techgroupid').value = '{group}';")
        fill("SN-1", "sn-1")
        submit("button[value=new]")
        loaded("[...document.querySelectorAll('[role=alert]')].some(a => a.innerText.indexOf('Nichts angelegt') >= 0)")
        twice = driver.execute(page) | {"rows": driver.execute("return [...document.querySelectorAll('input[name^=\\x22new[sku]\\x22]')].map(i => [i.value, i.getAttribute('aria-invalid'), i.getAttribute('aria-describedby') && document.getElementById(i.getAttribute('aria-describedby')).innerText]);")}
        # Category, tax rate and technical group stay chosen for the second try, like the numbers entered (DAT on P-C).
        twice["kept"] = driver.execute("return ['catid', 'taxid', 'techgroupid'].map(name => document.querySelector('#source-new-' + name).value);")
        verify(twice["rows"] == [["SN-1", "true", "Diese Artikelnummer kommt hier mehrfach vor"], ["sn-1", "true", "Diese Artikelnummer kommt hier mehrfach vor"]] and driver.execute(f"return document.querySelector('{build}').checked;")
               and twice["kept"] == [str(category), str(tax), str(group)]
               and sql(f"SELECT COUNT(*) FROM item WHERE clientid = {client_id} AND sku IN ('SN-1', 'Serie Nord-25', 'Serie Nord-32')") == "0" and not twice["raw"] and not twice["errors"] and twice["overflow"] <= 1, f"A number used twice: {twice}")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        # A number stays readable on a phone: its field is at least about twelve characters wide (9rem) (DAT on P-C).
        narrow["widths"] = driver.execute("return [...document.querySelectorAll('input[name^=\\x22new[sku]\\x22]')].map(i => Math.round(i.getBoundingClientRect().width));")
        narrow["scroll"] = driver.execute("var r = document.querySelector('.dw-source-new').closest('[role=region]'); return r.scrollWidth - r.clientWidth;")
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and min(narrow["widths"]) >= 100 and narrow["scroll"] <= 1, f"The marked rows at 390 px: {narrow['overflow']} {narrow['widths']} {narrow['scroll']}")
        driver.execute("document.querySelector('input[aria-invalid=true]').scrollIntoView({block: 'center'});")
        shot("takeover-new-sizes-twice-390")
        driver.emulate_viewport(1280)
        fill("SN-1", "SN-2")
        submit("button[value=new]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('Neue Artikel angelegt: 2') >= 0)")
        done = driver.execute(page)
        made = sql(f"SELECT GROUP_CONCAT(CONCAT(i.sku, '|', i.title, '|', i.seriesid = {series}, '|', i.catid = {category} AND i.techgroupid = {group}, '|', a.value) ORDER BY i.sku SEPARATOR ';') FROM item i JOIN itemalias a ON a.clientid = i.clientid AND a.itemid = i.id AND a.type = 'model' AND a.deleted = 0"
                   f" WHERE i.clientid = {client_id} AND i.sku IN ('SN-1', 'SN-2') AND i.deleted = 0")
        verify(made == "SN-1|Serie Nord 25|1|1|25;SN-2|Serie Nord 32|1|1|32" and sql(f"SELECT COUNT(*) FROM item WHERE clientid = {client_id} AND sku = 'Serie Nord-40'") == "1" and not done["alerts"] and not done["raw"] and not done["errors"],
               f"The new devices of the series: {made} {done['status']} {done['alerts']}")
        checks += 6
        # Under a rule without series (P-C c) a size is proposed with an empty item number to enter: 25 and 32, now items with
        # that model name, are found and not proposed; 40 gets an empty field, its box usable only once a number is entered;
        # a taken number refuses with the choices kept; the item is created titled and aliased by the model name.
        sql("INSERT INTO sourceformat (clientid, manufacturerid, name, kind, revision, mapping_json, mapping_sha256, created, createdby, modified, modifiedby, reviewed, reviewedby)"
            " SELECT clientid, manufacturerid, 'Kaelte Nord – Größen ohne Serie', kind, 1, JSON_REMOVE(mapping_json, '$.series'), REPEAT('0', 64), NOW(), createdby, NOW(), modifiedby, NOW(), createdby FROM sourceformat WHERE id = " + sizes_rule)
        sql("UPDATE sourceformat SET mapping_sha256 = SHA2(mapping_json, 256) WHERE name = 'Kaelte Nord – Größen ohne Serie'")
        plain_rule = sql("SELECT id FROM sourceformat WHERE name = 'Kaelte Nord – Größen ohne Serie'")
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&manufacturerid={manufacturer}")
        loaded("[...document.querySelectorAll('[data-source-state=done] a')].some(a => a.innerText.indexOf('Dati Serie') >= 0)")
        driver.execute("[...document.querySelectorAll('[data-source-state=done] a')].find(a => a.innerText.indexOf('Dati Serie') >= 0).click();")
        loaded(f"!!document.querySelector('#source-rule-attribute option[value=\\x22{plain_rule}\\x22]')")
        driver.execute(f"document.querySelector('#source-rule-attribute').value = '{plain_rule}'; document.querySelector('[data-source-rules] button[name=preview]').click();")
        loaded(f"!!document.querySelector('input[name=\\x22new[modelrule]\\x22][value=\\x22{plain_rule}\\x22]')")
        entry = "input[data-source-new-enter]"
        open_rows = driver.execute(page) | driver.execute(models) | {"fields": driver.execute(f"return [...document.querySelectorAll('{entry}')].map(i => {{ var b = document.getElementById(i.dataset.sourceNewEnter); return [i.name, i.value, b.disabled, b.checked, document.getElementById(i.getAttribute('aria-describedby')).innerText, i.closest('th').innerText.trim().split('\\n')[0]]; }});")}
        verify(open_rows["fields"] == [["new[sku][m1]", "", True, False, "Die Unterlage nennt nur den Modellnamen: Artikelnummer eintragen, um den Artikel anzulegen.", "In der Unterlage: 40 · Seite 1, Tabelle 1, Zeile 1, Spalte 4"]] and not open_rows["held"] and not driver.execute(f"return !!document.querySelector('{build}');")
               and "1 neue Artikel vorgeschlagen" in open_rows["text"] and "(ohne Serie mit dem Modellnamen)" in open_rows["text"] and not open_rows["alerts"] and not open_rows["raw"] and not open_rows["errors"], f"A size without series to enter: {open_rows}")
        # The model name stands first below the field, so model-only rows are told apart before the hint (DAT, P-C c).
        # Typing a number makes the row selectable and ticks it; emptied it is not taken.
        typed = driver.execute(f"var i = document.querySelector('{entry}'), b = document.getElementById(i.dataset.sourceNewEnter), states = [];"
                               " for (var v of ['SN-1', '', 'SN-1']) { i.value = v; i.dispatchEvent(new Event('input', {bubbles: true})); states.push([b.disabled, b.checked]); } return states;")
        verify(typed == [[False, True], [True, False], [False, True]], f"The box follows the number entered: {typed}")
        driver.execute(f"document.querySelector('#source-new-catid').value = '{category}'; document.querySelector('#source-new-taxid').value = '{tax}';")
        submit("button[value=new]")
        loaded("[...document.querySelectorAll('[role=alert]')].some(a => a.innerText.indexOf('Nichts angelegt') >= 0)")
        taken = driver.execute(f"var i = document.querySelector('{entry}'), b = document.getElementById(i.dataset.sourceNewEnter); return [i.value, i.getAttribute('aria-invalid'), document.getElementById('source-new-take-m1-error').innerText, b.disabled, b.checked,"
                               " document.querySelector('#source-new-catid').value, document.querySelector('#source-new-taxid').value];")
        verify(taken == ["SN-1", "true", "Artikelnummer schon vergeben", False, True, str(category), str(tax)] and sql(f"SELECT COUNT(*) FROM item WHERE clientid = {client_id} AND title = '40'") == "0", f"A taken number for the size: {taken}")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        narrow["scroll"] = driver.execute("var r = document.querySelector('.dw-source-new').closest('[role=region]'); return r.scrollWidth - r.clientWidth;")
        verify(narrow["overflow"] <= 1 and narrow["scroll"] <= 1 and not narrow["errors"] and driver.execute(f"return document.querySelector('{entry}').getBoundingClientRect().width;") >= 100, f"The size to enter at 390 px: {narrow['overflow']} {narrow['scroll']}")
        driver.execute(f"document.querySelector('{entry}').scrollIntoView({{block: 'center'}});")
        shot("takeover-new-enter-390")
        driver.emulate_viewport(1280)
        driver.execute(f"var i = document.querySelector('{entry}'); i.value = 'KN-40'; i.dispatchEvent(new Event('input', {{bubbles: true}}));")
        submit("button[value=new]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('Neue Artikel angelegt: 1') >= 0)")
        made = sql(f"SELECT CONCAT(i.sku, '|', i.title, '|', IFNULL(i.seriesid, '-'), '|', i.manufacturerid = {manufacturer}, '|', a.value) FROM item i JOIN itemalias a ON a.clientid = i.clientid AND a.itemid = i.id AND a.type = 'model' AND a.deleted = 0"
                   f" WHERE i.clientid = {client_id} AND i.sku = 'KN-40' AND i.deleted = 0")
        verify(made == "KN-40|40|-|1|40" and sql(f"SELECT COUNT(*) FROM item WHERE clientid = {client_id} AND sku = 'Serie Nord-40'") == "1", f"The size created with the number entered: {made}")
        shot("takeover-new-enter-1280")
        checks += 5
        # Spare parts naming their device only in the description (P-D3): the rule gives the description that meaning and the
        # series of the sizes; a range and a part without an item are held, a relation that exists is counted.
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&manufacturerid={manufacturer}")
        loaded("!!document.querySelector('#source-files')")
        driver.command("POST", f"/element/{driver.element('#source-files')}/value", {"text": str(files / "Ersatzteile Serie Nord.pdf")})
        wait("return document.querySelectorAll('.dw-source-progress li[data-state=sent]').length === 1", 60)
        worker()
        wait("return [...document.querySelectorAll('[data-source-state=done] a')].some(a => a.innerText.indexOf('Serie Nord') >= 0)", 30)
        driver.execute("[...document.querySelectorAll('[data-source-state=done] a')].find(a => a.innerText.indexOf('Serie Nord') >= 0).click();")
        loaded("!!document.querySelector('[data-source-rules]')")
        submit("[data-source-rules] a[href*='area=relation']")
        loaded("!!document.querySelector('#source-rule-devices') && !!document.querySelector('#source-rule-series')")
        opened = driver.execute(editor)
        # The series is shown only once a head names the device in its description (VM-215), and hidden again without one.
        meaning = "var s = [...document.querySelectorAll('.dw-source-rule-heads > li')].find(li => li.querySelector('strong').innerText === 'Beschreibung').querySelector('select[name^=meaning]'); s.value = '%s'; s.dispatchEvent(new Event('change', {bubbles: true}));"
        shown = "return !document.querySelector('[data-source-rule-described]').hidden && document.querySelector('#source-rule-series').getBoundingClientRect().height > 0;"
        toggled = [driver.execute(shown)]
        for value in ("devicetext", "", "devicetext"):
            driver.execute(meaning % value)
            toggled.append(driver.execute(shown))
        verify(toggled == [False, True, False, True], f"The series follows the meaning of the description: {toggled}")
        series_field = driver.execute("var s = document.querySelector('#source-rule-series'); return {label: document.querySelector('label[for=source-rule-series]').innerText, hint: document.getElementById(s.getAttribute('aria-describedby')).innerText,"
                                      " options: [...s.options].map(o => [o.value, o.innerText])};")
        verify(opened["heads"] == ["Teilenummer", "Beschreibung", "Menge"] and "Beschreibung, die das Gerät nennt" in opened["meanings"] and series_field["label"] == "Baureihe der Geräte in der Beschreibung"
               and "Modellnamen aus Ziffern" in series_field["hint"] and series_field["options"] == [["", "Alle Baureihen des Herstellers"], [str(series), "Serie Nord"]] and not opened["raw"] and not opened["errors"],
               f"The rule editor with a description naming the device: {opened} {series_field}")
        driver.execute("var m = {'Teilenummer': 'manufacturersku', 'Beschreibung': 'devicetext', 'Menge': 'quantity'}; document.querySelectorAll('.dw-source-rule-heads > li').forEach(li => { var head = li.querySelector('strong').innerText; li.querySelector('select[name^=meaning]').value = m[head] || ''; });"
                       + f"document.querySelector('#source-rule-series').value = '{series}'; document.querySelector('#source-rule-type').value = 'sparepart'; document.querySelector('#source-rule-name').value = 'Kaelte Nord – Teile nach Beschreibung';")
        driver.emulate_viewport(390)
        narrow = driver.execute(editor)
        cut = driver.execute("var c = document.createElement('canvas').getContext('2d'); return ['#source-rule-devices', '#source-rule-series'].flatMap(id => { var s = document.querySelector(id); c.font = getComputedStyle(s).font;"
                             + " return [...s.options].filter(o => c.measureText(o.text).width > s.clientWidth - 40).map(o => o.text); });")
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and not cut and not driver.execute("return [...document.querySelectorAll('#source-rule-devices, #source-rule-series, #source-rule-series-hint')].filter(n => n.getBoundingClientRect().right > innerWidth + 1).length;"),
               f"The series of the devices at 390 px: {narrow['overflow']} {cut}")
        driver.execute("document.querySelector('#source-rule-series').scrollIntoView({block: 'center'});")
        shot("rule-relation-text-390")
        driver.emulate_viewport(1280)
        driver.execute("document.querySelector('#source-rule-series').scrollIntoView({block: 'center'});")
        shot("rule-relation-text-1280")
        # The description together with "Jedes Gerät eine Spalte" is named, the editor keeps what was entered.
        driver.execute("document.querySelector('#source-rule-devices').value = 'matrix';")
        submit("button[name=step][value=rule]")
        loaded("!!document.querySelector('#source-rule-devices') && document.querySelectorAll('[role=alert]').length > 0")
        refused = driver.execute(editor)
        verify(any("nur auf eine Art" in a and "Beschreibung, die das Gerät nennt" in a for a in driver.execute(page)["alerts"]) and driver.execute("return document.querySelector('#source-rule-series').value;") == str(series)
               and driver.execute("return [...document.querySelectorAll('select[name^=meaning]')].some(s => s.value === 'devicetext');") and driver.execute(shown) and not refused["raw"] and not refused["errors"]
               and sql("SELECT COUNT(*) FROM sourceformat WHERE name = 'Kaelte Nord – Teile nach Beschreibung'") == "0", f"The description with devices as columns: {driver.execute(page)['alerts']}")
        driver.execute("document.querySelector('#source-rule-devices').value = ''; document.querySelector('#source-rule-type').value = 'sparepart'; document.querySelector('#source-rule-name').value = 'Kaelte Nord – Teile nach Beschreibung';")
        submit("button[name=step][value=rule]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('gespeichert und gewählt') >= 0) && !!document.querySelector('section[aria-labelledby=source-relations]')")
        parts = driver.execute(page)
        driver.execute("document.querySelector('section[aria-labelledby=source-relations] details').open = true;")
        section = driver.execute("return document.querySelector('section[aria-labelledby=source-relations]').innerText;")
        verify(json.loads(sql("SELECT mapping_json FROM sourceformat ORDER BY id DESC LIMIT 1")) == {"version": 1, "area": "relation", "type": "sparepart", "columns": {"manufacturersku": ["Teilenummer"], "quantity": ["Menge"], "devicetext": ["Beschreibung"]}, "series": series}
               and not driver.execute("return !!document.querySelector('#source-relation-device');") and "Ersatzteile für die Geräte, die die Liste je Teil nennt." in section and "für SN-2" in section and "Neue Teile: 1" in section
               and "Schon eingetragen: 1" in section and "Zurückgestellte Zeilen (3)" in section and not parts["alerts"] and not parts["raw"] and not parts["errors"] and parts["overflow"] <= 1, f"The parts per described device: {parts['alerts']} {section}")
        held = driver.execute("return document.querySelector('section[aria-labelledby=source-relations] details').innerText;")
        verify("Beschreibung: „Ventil für Baugrößen 25–32“" in held and "nur als Teil einer Angabe" in held and "Beschreibung: „O-Ring 32 mm“" in held and "nennt keinen Artikel des Herstellers" in held and "MX-99" in held, f"The held parts: {held}")
        driver.execute("document.querySelector('section[aria-labelledby=source-relations]').scrollIntoView();")
        shot("takeover-relations-text-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        broken = driver.execute("var c = document.createElement('canvas').getContext('2d'); return [...document.querySelectorAll('section[aria-labelledby=source-relations] details tbody td')].flatMap(td => {"
                                + " var style = getComputedStyle(td); c.font = style.font; var room = td.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);"
                                + " return td.innerText.split(/\\s+/).filter(w => c.measureText(w).width > room + 1); });")
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and not broken and driver.execute("return [...document.querySelectorAll('section[aria-labelledby=source-relations] tbody td > *, section[aria-labelledby=source-relations] tbody th > *')].every(n => n.getBoundingClientRect().right <= n.closest('td, th').getBoundingClientRect().right + 1);"),
               f"The parts per described device at 390 px: {narrow['overflow']} {broken}")
        driver.execute("document.querySelector('section[aria-labelledby=source-relations] details').scrollIntoView();")
        shot("takeover-relations-text-390")
        driver.emulate_viewport(1280)
        driver.execute("document.querySelectorAll('input[name^=take]').forEach(box => box.checked = box.name === 'take[relation]');")
        submit("button[value=confirm]")
        loaded("!!document.querySelector('ul[role=status]')")
        taken = driver.execute(page)
        verify(any("Zubehör und Ersatzteile: ergänzte Teile: 1" in s for s in taken["status"]) and not taken["alerts"] and not taken["raw"]
               and sql("SELECT GROUP_CONCAT(CONCAT(i.sku, '>', p.manufacturersku, ':', r.note) ORDER BY i.sku SEPARATOR '|') FROM itemrelation r JOIN item i ON i.id = r.itemid JOIN item p ON p.id = r.relateditemid WHERE r.deleted = 0 AND r.type = 'sparepart' AND r.note LIKE '%Serie Nord%'")
               == "SN-2>MX-30:Aus „Ersatzteile Serie Nord.pdf“, Seite 1 · Menge 1", f"The part taken over: {taken['status']} " + sql("SELECT GROUP_CONCAT(note) FROM itemrelation"))
        checks += 7
        # Devices joined by hyphens and an empty cell as all devices of the list (decision 14): ticked in the rule, each
        # relation names how its device was read, and nothing is added before the confirmation.
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&manufacturerid={manufacturer}")
        loaded("!!document.querySelector('#source-files')")
        driver.command("POST", f"/element/{driver.element('#source-files')}/value", {"text": str(files / "Teile Liste MX.pdf")})
        wait("return document.querySelectorAll('.dw-source-progress li[data-state=sent]').length === 1", 60)
        worker()
        wait("return [...document.querySelectorAll('[data-source-state=done] a')].some(a => a.innerText.indexOf('Teile Liste') >= 0)", 30)
        driver.execute("[...document.querySelectorAll('[data-source-state=done] a')].find(a => a.innerText.indexOf('Teile Liste') >= 0).click();")
        loaded("!!document.querySelector('[data-source-rules]')")
        submit("[data-source-rules] a[href*='area=relation']")
        loaded("!!document.querySelector('#source-rule-devices')")
        driver.execute("var m = {'Teilenummer': 'manufacturersku', 'Passend für': 'fits'}; document.querySelectorAll('.dw-source-rule-heads > li').forEach(li => { var head = li.querySelector('strong').innerText; var s = li.querySelector('select[name^=meaning]'); s.value = m[head] || ''; s.dispatchEvent(new Event('change', {bubbles: true})); });"
                       + "document.querySelectorAll('[data-source-rule-fits] input[name^=fitting]').forEach(i => { i.checked = true; i.dispatchEvent(new Event('change', {bubbles: true})); }); document.querySelector('#source-rule-type').value = 'sparepart'; document.querySelector('#source-rule-name').value = 'Kaelte Nord – Teile mit Listen';"
                       + "document.querySelector('#source-rule-evidence').value = '  Legende S. 1:  leer = <alle> ';")
        relations_before = sql("SELECT COUNT(*) FROM itemrelation")
        submit("button[name=step][value=rule]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('gespeichert und gewählt') >= 0) && !!document.querySelector('section[aria-labelledby=source-relations]')")
        parts = driver.execute(page)
        driver.execute("document.querySelector('section[aria-labelledby=source-relations] details').open = true;")
        section = driver.execute("return document.querySelector('section[aria-labelledby=source-relations]').innerText;")
        verify(json.loads(sql("SELECT mapping_json FROM sourceformat ORDER BY id DESC LIMIT 1")) == {"version": 1, "area": "relation", "type": "sparepart", "columns": {"manufacturersku": ["Teilenummer"], "fits": ["Passend für"]}, "fitting": ["list", "all"], "evidence": "Legende S. 1: leer = <alle>"}
               and "für A-1 · aus der Liste „MX-10-MX-12“" in section and "für A-2 · aus der Liste „MX-10-MX-12“" in section and "für A-1 · leere Zelle bedeutet: gilt für alle Geräte der Liste" in section and "Die Zeile nennt das Gerät selbst." in section
               and "Leere Zelle bedeutet laut dieser Regel: gilt für alle Geräte der Liste. Beleg in der Unterlage: „Legende S. 1: leer = <alle>“" in section and driver.execute("return document.getElementsByTagName('alle').length;") == 0
               and sql("SELECT COUNT(*) FROM itemrelation") == relations_before and not parts["alerts"] and not parts["raw"] and not parts["errors"] and parts["overflow"] <= 1, f"The parts read the other ways: {parts['alerts']} {section}")
        driver.execute("document.querySelector('section[aria-labelledby=source-relations]').scrollIntoView();")
        shot("takeover-relations-fitting-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and driver.execute("return [...document.querySelectorAll('section[aria-labelledby=source-relations] tbody td > *, section[aria-labelledby=source-relations] tbody th > *')].every(n => n.getBoundingClientRect().right <= n.closest('td, th').getBoundingClientRect().right + 1);"),
               f"The parts read the other ways at 390 px: {narrow['overflow']}")
        driver.execute("document.querySelector('section[aria-labelledby=source-relations]').scrollIntoView();")
        shot("takeover-relations-fitting-390")
        driver.emulate_viewport(1280)
        driver.execute("document.querySelectorAll('input[name^=take]').forEach(box => box.checked = box.name === 'take[relation]');")
        submit("button[value=confirm]")
        loaded("!!document.querySelector('ul[role=status]')")
        taken = driver.execute(page)
        notes = sql("SELECT GROUP_CONCAT(CONCAT(i.sku, '>', p.manufacturersku, ':', r.note) ORDER BY i.sku, p.manufacturersku SEPARATOR '|') FROM itemrelation r JOIN item i ON i.id = r.itemid JOIN item p ON p.id = r.relateditemid WHERE r.deleted = 0 AND r.type = 'sparepart' AND r.note LIKE '%Teile Liste MX%'")
        verify(not taken["alerts"] and not taken["raw"] and notes and all(" · aus der Liste „MX-10-MX-12“" in note or note.endswith(" · leere Zelle bedeutet: gilt für alle Geräte der Liste · Beleg in der Unterlage: „Legende S. 1: leer = <alle>“") for note in notes.split("|")), f"The parts taken over with how they were read: {taken['status']} {notes}")
        checks += 4
        # Decision 14, form C: the section titles name the devices; the choice is the third way of "Geräte der Teile", the page
        # asks for no device, the preview names the title each device comes from, and a title naming a range holds its part.
        driver.emulate_viewport(390)
        driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=source&manufacturerid={manufacturer}")
        loaded("!!document.querySelector('#source-files')")
        driver.command("POST", f"/element/{driver.element('#source-files')}/value", {"text": str(files / "Teile Abschnitte MX.pdf")})
        wait("return document.querySelectorAll('.dw-source-progress li[data-state=sent]').length === 1", 60)
        worker()
        wait("return [...document.querySelectorAll('[data-source-state=done] a')].some(a => a.innerText.indexOf('Teile Abschnitte') >= 0)", 30)
        driver.execute("[...document.querySelectorAll('[data-source-state=done] a')].find(a => a.innerText.indexOf('Teile Abschnitte') >= 0).click();")
        loaded("!!document.querySelector('[data-source-rules]')")
        submit("[data-source-rules] a[href*='area=relation']")
        loaded("!!document.querySelector('#source-rule-devices')")
        ways = driver.execute("return [[...document.querySelectorAll('#source-rule-devices option')].map(o => [o.value, o.text]), document.querySelector('#source-rule-devices-hint').innerText];")
        verify(ways[0] == [["", "Ein Gerät je Datei oder Zeile"], ["matrix", "Jedes Gerät eine Spalte"], ["heading", "Überschrift nennt die Geräte"]] and "nummerierte Abschnittsüberschrift über den Teilen" in ways[1], f"The ways of the devices: {ways}")
        driver.execute("var m = {'Teilenummer': 'manufacturersku', 'Menge': 'quantity'}; document.querySelectorAll('.dw-source-rule-heads > li').forEach(li => { var head = li.querySelector('strong').innerText; var s = li.querySelector('select[name^=meaning]'); s.value = m[head] || ''; s.dispatchEvent(new Event('change', {bubbles: true})); });"
                       + "document.querySelector('#source-rule-devices').value = 'heading'; document.querySelector('#source-rule-type').value = 'sparepart'; document.querySelector('#source-rule-name').value = 'Kaelte Nord – Teile nach Abschnitten';")
        chosen = driver.execute(editor)
        verify(not chosen["errors"] and not chosen["raw"] and driver.execute("var s = document.querySelector('#source-rule-devices'); return s.getBoundingClientRect().right <= innerWidth + 1 && s.options[s.selectedIndex].text === 'Überschrift nennt die Geräte';"), f"The choice at 390 px: {chosen}")
        driver.execute("document.querySelector('#source-rule-devices').scrollIntoView();")
        shot("rule-relation-heading-390")
        driver.emulate_viewport(1280)
        driver.execute("document.querySelector('#source-rule-devices').scrollIntoView();")
        shot("rule-relation-heading-1280")
        relations_before = sql("SELECT COUNT(*) FROM itemrelation")
        submit("button[name=step][value=rule]")
        loaded("[...document.querySelectorAll('[role=status]')].some(s => s.innerText.indexOf('gespeichert und gewählt') >= 0) && !!document.querySelector('section[aria-labelledby=source-relations]')")
        parts = driver.execute(page)
        driver.execute("document.querySelector('section[aria-labelledby=source-relations] details').open = true;")
        section = driver.execute("return document.querySelector('section[aria-labelledby=source-relations]').innerText;")
        verify(json.loads(sql("SELECT mapping_json FROM sourceformat ORDER BY id DESC LIMIT 1")) == {"version": 1, "area": "relation", "type": "sparepart", "devices": "heading", "columns": {"manufacturersku": ["Teilenummer"], "quantity": ["Menge"]}}
               and "für A-2 · aus Abschnittsüberschrift „1.1 Halter & <Satz> (Mod. MX-12)“" in section and "Abschnitt „1.2 Dichtungen MX-10–MX-12“" in section and "nennt ihre Geräte nicht eindeutig" in section
               and driver.execute("return document.getElementsByTagName('satz').length === 0 && !document.querySelector('#source-relation-device');")
               and sql("SELECT COUNT(*) FROM itemrelation") == relations_before and not parts["alerts"] and not parts["raw"] and not parts["errors"] and parts["overflow"] <= 1, f"The parts under section titles: {parts['alerts']} {section}")
        driver.execute("document.querySelector('section[aria-labelledby=source-relations]').scrollIntoView();")
        shot("takeover-relations-heading-1280")
        driver.emulate_viewport(390)
        narrow = driver.execute(page)
        verify(narrow["overflow"] <= 1 and not narrow["errors"] and driver.execute("return [...document.querySelectorAll('section[aria-labelledby=source-relations] tbody td > *, section[aria-labelledby=source-relations] tbody th > *')].every(n => n.getBoundingClientRect().right <= n.closest('td, th').getBoundingClientRect().right + 1);"),
               f"The parts under section titles at 390 px: {narrow['overflow']}")
        driver.execute("document.querySelector('section[aria-labelledby=source-relations]').scrollIntoView();")
        shot("takeover-relations-heading-390")
        driver.emulate_viewport(1280)
        driver.execute("document.querySelectorAll('input[name^=take]').forEach(box => box.checked = box.name === 'take[relation]');")
        submit("button[value=confirm]")
        loaded("!!document.querySelector('ul[role=status]')")
        taken = driver.execute(page)
        notes = sql("SELECT GROUP_CONCAT(CONCAT(i.sku, '>', p.manufacturersku, ':', r.note) ORDER BY i.sku SEPARATOR '|') FROM itemrelation r JOIN item i ON i.id = r.itemid JOIN item p ON p.id = r.relateditemid WHERE r.deleted = 0 AND r.note LIKE '%Teile Abschnitte MX%'")
        verify(not taken["alerts"] and not taken["raw"] and notes == "A-2>MX-10:Aus „Teile Abschnitte MX.pdf“, Seite 1 · Menge 1 · aus Abschnittsüberschrift „1.1 Halter & <Satz> (Mod. MX-12)“", f"The part taken over from its section title: {taken['status']} {notes}")
        checks += 6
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

print(f"PASS: {checks} real HTTP and Chromium checks of the take-over of a manufacturer document (link, rules built on the page, prices, technical values, new item, confirmation, E-2, 1280/390px)")
