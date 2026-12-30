#!/usr/bin/env python3
"""Data quality hints of the item list (PD-04 stage 1) through the real front controller with an isolated MariaDB and site copy:
the check filter, the counts above the list, the reasons of the rows, purchase prices only with the edit permission, the
list refresh and the layout in Chromium at 1280/390 px. Synthetic data only."""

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
DATABASE = "dewawi_product_checks_test"

# A fresh installation (structure.sql, data.sql with its administrator) in a MariaDB server of this run, served from a
# site copy whose configs/database.ini names that server; the configuration of the checkout is never read.
work = Path(tempfile.mkdtemp(prefix="dewawi-product-checks-http-"))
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



spec = importlib.util.spec_from_file_location("product_checks_browser", repository / "tests/site/accessibility-http.py")
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)


def sql(query):
    return subprocess.run(client + [DATABASE, "-N", "-B", "-e", query], check=True, capture_output=True, text=True).stdout.strip()


def listed(page):
    return sorted(int(found) for found in set(re.findall(r'/items/item/edit/id/(\d+)"', page)))


def reasons(page):
    return [html.unescape(re.sub(r"<[^>]+>", "", found)).replace("\xa0", " ").strip() for found in re.findall(r'<span class="dw-item-check">(.*?)</span>(?:</span>)?\s*</', page, re.S)]


checks = 0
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
    sql(f"INSERT INTO category (parentid, shopid, type, title, activated, clientid) VALUES (0, 0, 'item', 'Prüfung', 1, {client_id})")
    category = int(sql("SELECT MAX(id) FROM category"))
    # Complete items unless their title names the hint; two items share a GTIN with markup.
    rows = [("CHK-1", "Vollständig", {}), ("CHK-2", "Ohne Gewicht", {"weight": "NULL"}), ("CHK-3", "Preis unter Einkauf", {"price": "10", "cost": "12"}),
            ("CHK-4", "Sonderpreis ohne Kategorie", {"price": "100", "specialprice": "120", "catid": "0"}),
            ("CHK-5", "GTIN A", {"gtin": "'<b>4</b>'"}), ("CHK-6", "GTIN B", {"gtin": "'<b>4</b>'"}),
            ("CHK-7", "Sonderpreis vertauscht", {"specialprice": "15", "specialpricefrom": "'2027-03-01'", "specialpriceuntil": "'2027-02-28'"})]
    ids = {}
    for sku, title, values in rows:
        fields = {"catid": str(category), "shopid": "0", "sku": f"'{sku}'", "title": f"'{title}'", "type": "'stockItem'", "price": "20", "cost": "5", "currency": "'EUR'",
                  "uomid": "1", "taxid": "1", "weight": "1", "length": "1", "width": "1", "height": "1", "lifecycle": "'active'", "clientid": str(client_id)} | values
        sql(f"INSERT INTO item ({', '.join(fields)}) VALUES ({', '.join(fields.values())})")
        ids[sku] = int(sql(f"SELECT id FROM item WHERE sku = '{sku}'"))
    total = int(sql(f"SELECT COUNT(*) FROM item WHERE clientid = {client_id} AND deleted = 0"))

    # Without the check filter: the filter in the toolbar and the closed counts above the list, no reasons in the rows.
    page = request("/items/item/index?check=0")
    verify('name="check"' in page and ">Alle Artikel<" in page and ">Alle Hinweise<" in page and ">Gewicht fehlt<" in page, "The item list lacks the check filter")
    verify(f"Prüfhinweise: 6 von {total} Artikeln" in page and '<details class="dw-item-checks" data-item-checks>' in page and 'data-item-check="P1"' in page
           and "/css/item-checks.css?v=" in page and "/js/item-checks.js?v=" in page and not reasons(page), "The closed counts or their assets are wrong")
    verify(not re.search(r"\bITEMS_[A-Z_0-9]{3,}\b", re.sub(r'name="[^"]*"|data-[a-z-]+="[^"]*"', "", page)), "The item list shows raw translation keys")
    checks += 1

    # One rule: its items with their reason, the open counts mark the rule; the reset entry leads back to all items.
    page = request("/items/item/index?check=P1")
    verify(listed(page) == [ids["CHK-2"]] and reasons(page) == ["Gewicht fehlt"], f"The weight check lists {listed(page)} with {reasons(page)}")
    verify('<details class="dw-item-checks" data-item-checks open>' in page and re.search(r'data-item-check="P1" aria-current="true"', page) and 'data-item-check="0"' in page, "The open counts do not mark the rule")
    page = request("/items/item/index?check=S3")
    verify(listed(page) == [ids["CHK-5"], ids["CHK-6"]] and reasons(page) == ["Mehrfach vergeben: GTIN <b>4</b> +1: Ungültig: GTIN <b>4</b>"] * 2 and "<b>4</b>" not in page and "&lt;b&gt;4&lt;/b&gt;" in page, f"The duplicate reason is not escaped: {reasons(page)}")
    page = request("/items/item/index?check=S2")
    verify(listed(page) == [ids["CHK-5"], ids["CHK-6"]] and "</span> Ungültige GTIN <strong>2</strong></button>" in page and "<b>4</b>" not in page, f"The GTIN check lists {listed(page)} with {reasons(page)}")
    # Several hints: the first by severity, the others counted and named for the tooltip and screen readers.
    page = request(f"/items/item/index?check=any&keyword=CHK-4")
    verify(reasons(page) == ["Keine Kategorie +1: Sonderpreis 120,00 € ≥ Preis 100,00 €"] and 'title="Sonderpreis 120,00 € ≥ Preis 100,00 €"' in page.replace("\xa0", " "), f"Several reasons: {reasons(page)}")
    page = request("/items/item/index?check=R5")
    verify(listed(page) == [ids["CHK-7"]] and reasons(page) == ["Sonderpreis vom 01.03.2027 bis 28.02.2027 gilt nie"] and ">Sonderpreis endet vor seinem Beginn<" in page, f"The special price period check lists {listed(page)} with {reasons(page)}")
    page = request("/items/item/index?check=R2")
    verify(listed(page) == [ids["CHK-3"]] and reasons(page) == ["Verkaufspreis 10,00 € unter Einkaufspreis 12,00 €"], f"Purchase price reason with the edit permission: {reasons(page)}")
    checks += 1

    # Attribute values (PIM-132 K2): an unchecked imported value; the chosen rule names its reason first, and a reason on
    # attribute values leads to the part of the attributes tab that shows it. A checked value is no hint.
    for sku, origin, reviewed in [("CHK-1", "import", "NULL"), ("CHK-2", "document", "NULL"), ("CHK-3", "import", "NOW()")]:
        sql(f"INSERT INTO itematr (parentid, itemid, atrsetid, title, value, attrkey, origin, reviewed, ordering, clientid) VALUES ({ids[sku]}, {ids[sku]}, 0, 'Leistung', '5', 'power', '{origin}', {reviewed}, 1, {client_id})")
    page = request("/items/item/index?check=K5")
    links = re.findall(r'<span class="dw-item-check"><a href="([^"]+)">Merkmalswert ungeprüft</a>', page)
    verify(listed(page) == [ids["CHK-1"], ids["CHK-2"]] and reasons(page) == ["Merkmalswert ungeprüft", "Merkmalswert ungeprüft +1: Gewicht fehlt"]
           and sorted(links) == sorted(f"/items/item/edit/id/{ids[sku]}?attributes=review#tabattributes" for sku in ["CHK-1", "CHK-2"]), f"The attribute check lists {listed(page)} with {reasons(page)} and {links}")
    page = request("/items/item/index?check=P1")
    verify(reasons(page) == ["Gewicht fehlt +1: Merkmalswert ungeprüft"] and "?attributes=" not in page, f"The weight reason with an attribute hint: {reasons(page)}")
    sql(f"UPDATE itematr SET deleted = 1 WHERE clientid = {client_id} AND attrkey = 'power'")
    verify(listed(request("/items/item/index?check=K5")) == [], "A removed value remains a hint")
    checks += 1

    # The refresh of the list (AJAX search) renders counts and reasons for the posted filter.
    refreshed = json.loads(request("/items/item/search", {"check": "P1", "keyword": "", "lifecycle": "current"}, ajax=True))
    verify(listed(refreshed["content"]) == [ids["CHK-2"]] and reasons(refreshed["content"]) == ["Gewicht fehlt"] and "dw-item-checks" in refreshed["content"]
           and 'name="check"' in refreshed["toolbar"], "The refreshed list lacks the check")
    # The CSV export of the list exports the same matches.
    exported = request("/items/item/export", {"check": "P1", "keyword": "CHK", "lifecycle": "current"})
    verify("CHK-2" in exported and "CHK-3" not in exported, "The CSV export of the list ignores the check filter")
    # The item picker has no check filter and no counts.
    picker = request("/items/item/select")
    verify('name="check"' not in picker and "dw-item-checks" not in picker, "The item picker shows the check")
    checks += 1

    # With the view permission only, the purchase price stays out of the reason; the hint itself remains.
    sql("CREATE TABLE permission_backup AS SELECT id, items FROM permission")
    sql("""UPDATE permission SET items = '{"item":["view"]}'""")
    try:
        viewed = request("/items/item/index?check=R2")
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
        sql("DROP TABLE permission_backup")
    verify(listed(viewed) == [ids["CHK-3"]] and reasons(viewed) == ["Verkaufspreis unter Einkaufspreis"] and "12,00" not in viewed, f"Purchase price without the edit permission: {reasons(viewed)}")
    verify(sql(f"SELECT COUNT(*) FROM item WHERE clientid = {client_id} AND modified IS NOT NULL") == "0", "Viewing the checks changed items")
    checks += 1

    # B2: the items of one import or take-over, only from a link (importlog): exactly the items of the named entries of the
    # tenant, together with the check filter; an entry of another tenant, a malformed value or more than four entries name none.
    sql("INSERT INTO client (id, parentid, company, deleted) VALUES (9902, 0, 'Fremder Mandant', 0)")
    sql(f"""INSERT INTO productimportlog (clientid, created, createdby, sha256, format, areas, modes, counts) VALUES ({client_id}, '2027-01-05 14:05:00', 1, '{"a" * 64}', 'source', 'item', '[]', '{{}}'),
        ({client_id}, '2027-01-05 14:05:00', 1, '{"a" * 64}', 'source', 'pricelist', '[]', '{{}}'), (9902, '2027-01-06 09:00:00', 1, '{"b" * 64}', 'source', 'item', '[]', '{{}}')""")
    own, second, foreign = map(int, sql("SELECT GROUP_CONCAT(id ORDER BY id) FROM productimportlog").split(","))
    sql(f"""INSERT INTO productimportitem (clientid, logid, itemid) VALUES ({client_id}, {own}, {ids['CHK-1']}), ({client_id}, {own}, {ids['CHK-2']}), ({client_id}, {second}, {ids['CHK-3']}),
        (9902, {foreign}, {ids['CHK-4']}), (9902, {foreign}, {ids['CHK-5']})""")
    page = request(f"/items/item/index?check=0&importlog={own}")
    verify(listed(page) == [ids["CHK-1"], ids["CHK-2"]] and "Import: 05.01.2027 14:05" in page and 'name="importlog"' in page and "Prüfhinweise: 1 von 2 Artikeln" in page, f"The items of an import: {listed(page)}")
    page = request(f"/items/item/index?check=any&importlog={own}")
    verify(listed(page) == [ids["CHK-2"]] and reasons(page) == ["Gewicht fehlt"], f"The items of an import with open checks: {listed(page)}")
    verify(listed(request(f"/items/item/index?check=any&importlog={own},{second}")) == [ids["CHK-2"], ids["CHK-3"]], "The items of two entries with open checks")
    page = request(f"/items/item/index?check=0&importlog={foreign}")
    verify(listed(page) == [] and "Import: nicht verfügbar" in page and "06.01.2027" not in page, f"The entry of another tenant: {listed(page)}")
    verify(listed(request(f"/items/item/index?check=0&importlog={own},{foreign}")) == [ids["CHK-1"], ids["CHK-2"]], "An entry of another tenant beside an own one names more items")
    for value in ["abc", "-1", f"{own};1", f"{own},", ",".join([str(own)] * 5), "99999999999", f"{own}.0", f"0{own}"]:
        page = request("/items/item/index?check=0&" + urlencode({"importlog": value}))
        verify(listed(page) == [] and "Import: nicht verfügbar" in page, f"The malformed value {value!r} names items: {listed(page)}")
    # Without the link, or with the empty value of the reset, the list is not limited.
    for path in ["/items/item/index?check=0", "/items/item/index?check=0&importlog=", "/items/item/index?check=0&importlog=0"]:
        page = request(path)
        verify({ids["CHK-3"], ids["CHK-4"], ids["CHK-5"]} <= set(listed(page)) and "Import:" not in page, f"{path} limits the list")
    refreshed = json.loads(request("/items/item/search", {"check": "any", "importlog": str(own), "keyword": "", "lifecycle": "current"}, ajax=True))
    verify(listed(refreshed["content"]) == [ids["CHK-2"]] and re.search(rf'<input[^>]*name="importlog"[^>]*value="{own}"', refreshed["toolbar"]), f"The refresh of the list loses the import: {listed(refreshed['content'])}")
    exported = request("/items/item/export", {"check": "0", "importlog": str(own), "keyword": "CHK", "lifecycle": "current"})
    verify("CHK-1" in exported and "CHK-2" in exported and "CHK-3" not in exported and "CHK-4" not in exported, "The CSV export of the list ignores the import")
    verify('name="importlog"' not in request("/items/item/select"), "The item picker offers the import filter")
    checks += 1

    # Real browser: the counts set the filter, the list refreshes, and nothing overflows on desktop and phone width.
    driver = browser.WebDriver()
    try:
        driver.navigate(f"http://127.0.0.1:{port}/admin")
        driver.add_cookie("PHPSESSID", session_id)
        driver.command("POST", "/goog/cdp/execute", {"cmd": "Page.addScriptToEvaluateOnNewDocument", "params": {"source":
            "window.dwTestErrors = []; addEventListener('error', e => dwTestErrors.push(String(e.message))); addEventListener('unhandledrejection', e => dwTestErrors.push(String(e.reason)));"}})
        shots = Path(os.environ["DEWAWI_CHECKS_SHOTS"]) if os.environ.get("DEWAWI_CHECKS_SHOTS") else None
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/items/item/index?check=0&keyword=CHK")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('[data-item-checks]')", 10)
            driver.execute("document.querySelector('[data-item-checks]').open = true;")
            opened = driver.execute("""var rules = [...document.querySelectorAll('.dw-item-checks__rule')];
                return {rules: rules.length, low: Math.min(...rules.map(r => r.getBoundingClientRect().height)), overflow: document.documentElement.scrollWidth - innerWidth,
                    raw: /\\b(ITEMS|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText), errors: window.dwTestErrors,
                    label: !!document.querySelector('[name=check]').labels.length || !!document.querySelector('[name=check]').getAttribute('aria-label')};""")
            verify(opened["rules"] == 8 and opened["low"] >= (44 if width == 390 else 30) and opened["overflow"] <= 1 and not opened["raw"] and not opened["errors"] and opened["label"], f"The counts at {width}px: {opened}")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                driver.execute("document.querySelector('[data-item-checks]').scrollIntoView({block: 'start'});")
                (shots / f"checks-counts-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            driver.execute("document.querySelector('.dw-item-checks__rule[data-item-check=\"any\"]').click();")
            driver.wait("return document.querySelector('[name=check]').value === 'any' && document.querySelectorAll('.dw-item-check').length === 6 && !document.querySelector('[data-list-loading]')", 15)
            shown = driver.execute("""var reason = [...document.querySelectorAll('.dw-item-check')].map(r => r.getBoundingClientRect());
                return {overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors, open: document.querySelector('[data-item-checks]').open,
                    current: document.querySelector('[aria-current=true][data-item-check]').getAttribute('data-item-check'), chip: !!document.querySelector('.dw-filter-chip[data-filter=check]'),
                    inside: reason.every(r => r.right <= innerWidth + 1), reset: document.querySelector('.dw-item-checks__reset').getBoundingClientRect().height};""")
            verify(shown["overflow"] <= 1 and not shown["errors"] and shown["open"] and shown["current"] == "any" and shown["chip"] and shown["inside"] and shown["reset"] >= (44 if width == 390 else 30), f"The list with all hints at {width}px: {shown}")
            if shots:
                driver.execute("document.querySelector('[data-item-checks]').scrollIntoView({block: 'start'});")
                (shots / f"checks-list-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            # The reset below the counts shows all items again.
            driver.execute("document.querySelector('.dw-item-checks__reset[data-item-check=\"0\"]').click();")
            driver.wait("return document.querySelector('[name=check]').value === '0' && !document.querySelector('.dw-item-check') && !document.querySelector('[data-list-loading]')", 15)
            checks += 1
        # PIM-132 K2: the reason of each attribute rule leads by its link to its place in the attributes tab: the gaps of the
        # template, the value without its unit, the value to check and a value of the contradiction.
        sql(f"INSERT INTO category (parentid, shopid, type, title, activated, clientid) VALUES (0, 0, 'technical', 'Verdichter', 1, {client_id})")
        group = int(sql("SELECT MAX(id) FROM category WHERE type = 'technical'"))
        sql(f"INSERT INTO itematrtemplate (clientid, categoryid, title, created, createdby) VALUES ({client_id}, {group}, 'Verdichter', NOW(), 1)")
        template = int(sql("SELECT MAX(id) FROM itematrtemplate"))
        sql(f"""INSERT INTO itematrtemplateline (clientid, templateid, attrkey, settitle, title, datatype, unitcode, created, createdby) VALUES
            ({client_id}, {template}, 'power', 'Technik', 'Leistung', 'number', 'kW', NOW(), 1), ({client_id}, {template}, 'refrigerant', 'Technik', 'Kältemittel', 'text', NULL, NOW(), 1)""")
        sql(f"""INSERT INTO itematrcondition (clientid, conditionkey, revision, kind, title, basis, parameters_json, created, createdby) VALUES
            ({client_id}, 'k2_a35', 1, 'rating_point_air_water', 'Kühlen A35/W7', NULL, '{{"mode":"cooling","air_in":"35","water_out":"7"}}', NOW(), 1),
            ({client_id}, 'k2_a35', 2, 'rating_point_air_water', 'Kühlen A35/W8', NULL, '{{"mode":"cooling","air_in":"35","water_out":"8"}}', NOW(), 1)""")
        first, second = sql("SELECT GROUP_CONCAT(id ORDER BY revision) FROM itematrcondition WHERE conditionkey = 'k2_a35'").split(",")
        sql(f"UPDATE item SET techgroupid = {group} WHERE id IN ({ids['CHK-1']}, {ids['CHK-3']})")
        for sku, key, title, value, unit, condition, origin in [("CHK-1", "power", "Leistung", "5", "'kW'", "NULL", "NULL"), ("CHK-3", "power", "Leistung", "5", "NULL", "NULL", "NULL"),
                                                                ("CHK-3", "refrigerant", "Kältemittel", "R290", "NULL", "NULL", "NULL"), ("CHK-2", "noise", "Schall", "50", "NULL", "NULL", "'import'"),
                                                                ("CHK-5", "cooling", "Kälteleistung", "5", "'kW'", first, "NULL"), ("CHK-5", "cooling", "Kälteleistung", "6", "'kW'", second, "NULL")]:
            sql(f"""INSERT INTO itematr (parentid, itemid, atrsetid, title, value, attrkey, datatype, unitcode, conditionid, origin, ordering, clientid)
                VALUES ({ids[sku]}, {ids[sku]}, 0, '{title}', '{value}', '{key}', {"'number'" if value.isdigit() else 'NULL'}, {unit}, {condition}, {origin}, 1, {client_id})""")
        landed = """var f = document.activeElement, li = f.closest('[data-attribute]'), r = f.getBoundingClientRect(), tab = document.querySelector('.dw-tabs__item.is-active > .dw-tabs__link');
            return {tab: tab && tab.getAttribute('href'), address: location.search + location.hash, template: f.matches('[data-attribute-template] [data-template-line] [data-template-value]'),
                check: li ? li.getAttribute('data-attribute-check') : null, field: f.getAttribute('data-attribute-field'), review: f.getAttribute('data-review'), tag: f.tagName,
                visible: r.top >= 0 && r.bottom <= innerHeight && r.height > 0, errors: window.dwTestErrors};"""
        expected = {"template": lambda x: x["template"], "unit": lambda x: "unit" in (x["check"] or "").split() and x["field"] == "unitcode",
                    "review": lambda x: x["review"] == "mark", "conflict": lambda x: "conflict" in (x["check"] or "").split() and x["tag"] == "SUMMARY"}
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            for rule, sku, target in [("K4", "CHK-1", "template"), ("K1", "CHK-3", "unit"), ("K5", "CHK-2", "review"), ("K6", "CHK-5", "conflict")]:
                driver.navigate(f"http://127.0.0.1:{port}/items/item/index?check={rule}&keyword={sku}")
                driver.wait("return document.readyState === 'complete' && !!document.querySelector('.dw-item-check > a')", 10)
                href = driver.execute("return document.querySelector('.dw-item-check > a').getAttribute('href');")
                verify(href == f"/items/item/edit/id/{ids[sku]}?attributes={target}#tabattributes", f"The {rule} reason links to {href}")
                driver.execute("document.querySelector('.dw-item-check > a').click();")
                driver.wait("return location.pathname.indexOf('/edit/') > 0 && document.readyState === 'complete' && (!window.jQuery || jQuery.active === 0) && !location.hash", 15)
                time.sleep(0.3)
                state = driver.execute(landed)
                verify(state["tab"] == "#tabattributes" and state["address"] == "" and expected[target](state) and state["visible"] and not state["errors"], f"The {rule} link at {width}px lands at {state}")
                if shots and width == 390:
                    (shots / f"checks-link-{target}-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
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
    session_file = root / "session" / ("sess_" + session_id)
    session_file.unlink(missing_ok=True)

print(f"PASS: {checks} real HTTP and Chromium data quality hint checks (check filter, counts, reasons, escaping, purchase price right, refresh, picker, import filter, attribute links, 1280/390px)")
