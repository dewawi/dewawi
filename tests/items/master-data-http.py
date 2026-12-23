#!/usr/bin/env python3
"""Product status, brand and product series through the real front controller with an isolated MariaDB and site copy."""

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
DATABASE = "dewawi_item_master_data_test"

# A fresh installation (structure.sql, data.sql with its administrator) in a MariaDB server of this run, served from a
# site copy whose configs/database.ini names that server; the configuration of the checkout is never read.
work = Path(tempfile.mkdtemp(prefix="dewawi-item-master-data-"))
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

server = subprocess.Popen(
    [*php, "-d", "opcache.enable_cli=0", "-S", f"127.0.0.1:{port}", "router.php"],
    cwd=root,
    stdout=subprocess.PIPE,
    stderr=subprocess.PIPE,
    text=True,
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


checks = 0
try:
    for _ in range(100):
        if server.poll() is not None:
            _, error = server.communicate()
            raise RuntimeError(error or "The local PHP server stopped during startup")
        try:
            with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                break
        except OSError:
            time.sleep(0.05)
    else:
        raise RuntimeError("The local PHP server did not start")

    client_id = int(sql("SELECT clientid FROM user WHERE admin = 1 ORDER BY id LIMIT 1"))
    # Brands and series are kept next to manufacturers and item categories in the master data of the administration.
    overview = request("/admin")
    verify('href="/admin/brand"' in overview and 'href="/admin/category/index/type/series"' in overview and "Marken" in overview and "Baureihen" in overview, "Brand or series management is missing from the administration")
    brand = created("/admin/brand/add")
    request(f"/admin/brand/edit/id/{brand}")
    verify(save(f"/admin/brand/edit/id/{brand}", {"name": "Nordwind"})["ok"], "Brand name was not saved")
    unused = created("/admin/brand/add")
    series = created("/admin/category/add/type/series")
    request(f"/admin/category/edit/id/{series}")
    verify(save(f"/admin/category/edit/id/{series}", {"title": "Serie K", "activated": "1"})["ok"], "Series was not saved")
    verify(sql(f"SELECT type FROM category WHERE id = {series}") == "series", "Series was stored with another category type")
    sql(f"INSERT INTO brand (name, clientid) VALUES ('Foreign', {client_id + 100})")
    foreign = int(sql("SELECT MAX(id) FROM brand"))
    brands = request("/admin/brand")
    verify("Nordwind" in brands and "ADMIN_" not in brands, "Brand list is incomplete or shows raw keys")
    checks += 1

    # The item form offers the tenant's brands and series; status and end date are part of the overview.
    item = created("/items/item/add")
    edit = request(f"/items/item/edit/id/{item}")
    for field in ["lifecycle", "discontinuedate", "brandid", "seriesid"]:
        verify(f'name="{field}"' in edit, f"Item form lacks {field}")
    verify(re.search(r'<option value="' + str(brand) + r'"[^>]*>Nordwind</option>', edit) and "Serie K" in edit and ">Foreign<" not in edit, "Brand or series options are wrong")
    verify(re.search(r'<option value="active" selected[^>]*>Aktiv</option>', edit) or re.search(r'<option value="active"[^>]*selected[^>]*>Aktiv</option>', edit), "New item does not start as active")
    verify(all(key not in edit for key in ["ITEMS_LIFECYCLE", "ITEMS_BRAND", "ITEMS_SERIES", "ITEMS_DISCONTINUE"]), "Item form shows raw translation keys")
    checks += 1
    verify(save(f"/items/item/edit/id/{item}", {"brandid": str(brand), "seriesid": str(series)})["ok"], "Brand and series were not saved")
    verify(sql(f"SELECT brandid, seriesid FROM item WHERE id = {item}") == f"{brand}\t{series}", "Brand or series not stored")
    for values in [{"brandid": str(foreign)}, {"seriesid": "999999"}, {"lifecycle": "retired"}, {"lifecycle": ""}]:
        verify(not save(f"/items/item/edit/id/{item}", values)["ok"], f"Invalid value accepted: {values}")
    verify(sql(f"SELECT brandid, seriesid, lifecycle FROM item WHERE id = {item}") == f"{brand}\t{series}\tactive", "A rejected value changed the item")
    verify(save(f"/items/item/edit/id/{item}", {"lifecycle": "phasing_out", "discontinuedate": "30.06.2027"})["ok"], "Status and end date were not saved")
    verify(sql(f"SELECT lifecycle, discontinuedate FROM item WHERE id = {item}") == "phasing_out\t2027-06-30", "Status or end date not stored")
    verify(save(f"/items/item/edit/id/{item}", {"title": "Unrelated"})["ok"], "Unrelated edit failed")
    verify(save(f"/items/item/edit/id/{item}", {"lifecycle": "archived"})["ok"], "Archiving failed")
    log = sql(f"SELECT clientid, previous, lifecycle, source FROM itemlifecyclelog WHERE itemid = {item} ORDER BY id")
    verify(log == f"{client_id}\tactive\tphasing_out\tui\n{client_id}\tphasing_out\tarchived\tui", "Status history is wrong: " + log)
    verify(save(f"/items/item/edit/id/{item}", {"brandid": "0", "seriesid": "0"})["ok"] and sql(f"SELECT brandid, seriesid FROM item WHERE id = {item}") == "NULL\tNULL", "Removing brand and series does not store NULL")
    verify(save(f"/items/item/edit/id/{item}", {"brandid": str(brand), "seriesid": str(series)})["ok"], "Brand and series were not saved again")
    checks += 1

    # The list leaves archived items out of the current range, but a search or the status filter finds them.
    current = request("/items/item/index")
    verify('name="lifecycle"' in current and 'name="brandid"' in current and 'name="seriesid"' in current, "Item list lacks the product filters")
    verify(f'/items/item/edit/id/{item}"' not in current, "Archived item is in the current range")
    verify(f'/items/item/edit/id/{item}"' in request("/items/item/index?lifecycle=all"), "Archived item is missing with all statuses")
    verify(f'/items/item/edit/id/{item}"' in request(f"/items/item/index?lifecycle=archived&brandid={brand}&seriesid={series}"), "Status, brand and series filters do not find the item")
    verify(f'/items/item/edit/id/{item}"' not in request(f"/items/item/index?lifecycle=all&brandid={unused}"), "Brand filter shows another brand's item")
    archived_list = request("/items/item/index?lifecycle=all")
    verify(">Archiviert<" in archived_list, "The item list does not mark the archived item next to its title")
    export = request("/items/item/export?lifecycle=all")
    verify("Artikelbezeichnung" in export and "Unrelated" in export and "<" not in export, "The CSV export of the item list lost the plain title")
    checks += 1

    # The read-only stock field shows the item's physical stock over the warehouses of its own tenant; it is never saved.
    sql(f"INSERT INTO itemstock (itemid, warehouseid, quantity, clientid, deleted) VALUES ({item}, 1, 12.5, {client_id}, 0), ({item}, 2, 3, {client_id}, 0), ({item}, 3, 50, {client_id}, 1), ({item}, 1, 1000, {client_id + 100}, 0)")
    stock_field = r'<input[^>]*name="quantity"[^>]*value="15,50"'
    verify(re.search(stock_field, request(f"/items/item/edit/id/{item}")), "The item form does not show the stock of the item's own tenant")
    verify(re.search(stock_field, request(f"/items/item/view/id/{item}")), "The item view does not show the stock of the item's own tenant")
    verify(save(f"/items/item/edit/id/{item}", {"quantity": "5"})["ok"], "Saving an item with a stock value failed")
    verify(sql(f"SELECT SUM(quantity) FROM itemstock WHERE itemid = {item} AND clientid = {client_id} AND deleted = 0") == "15.5000", "Saving the item changed its stock")
    verify(f'/items/item/edit/id/{item}"' in request("/items/item/index?lifecycle=all&quantity=1"), "A stock parameter changes the item list")
    checks += 1

    # A brand or series still used by an item stays; an unused brand can be deleted.
    request("/admin/brand")
    blocked = json.loads(request("/admin/brand/delete", {"ids": str(brand), "_delete_json": "1"}, ajax=True, expected=None))
    verify(not blocked["ok"] and sql(f"SELECT deleted FROM brand WHERE id = {brand}") == "0", "A brand in use was deleted")
    verify("Die Marke ist noch Artikeln zugeordnet" in request("/admin/brand"), "The reason for keeping the brand is not shown")
    removed = json.loads(request("/admin/brand/delete", {"ids": str(unused), "_delete_json": "1"}, ajax=True))
    verify(removed["ok"] and sql(f"SELECT deleted FROM brand WHERE id = {unused}") == "1", "An unused brand was not deleted")
    request("/admin/category/index/type/series")
    blocked = json.loads(request("/admin/category/delete", {"ids": str(series), "_delete_json": "1"}, ajax=True, expected=None))
    verify(not blocked["ok"] and sql(f"SELECT deleted FROM category WHERE id = {series}") == "0", "A series in use was deleted")
    verify("Die Kategorie ist noch Artikeln oder Kontakten zugeordnet" in request("/admin/category/index/type/series"), "The reason for keeping the series is not shown")
    checks += 1

    # Real browser: layout of the item form, list filters and brand list on desktop and phone width.
    driver = browser.WebDriver()
    try:
        driver.navigate(f"http://127.0.0.1:{port}/admin")
        driver.add_cookie("PHPSESSID", session_id)
        driver.command("POST", "/goog/cdp/execute", {"cmd": "Page.addScriptToEvaluateOnNewDocument", "params": {"source":
            "window.dwTestErrors = []; addEventListener('error', e => dwTestErrors.push(String(e.message))); addEventListener('unhandledrejection', e => dwTestErrors.push(String(e.reason)));"}})
        shots = Path(os.environ.get("DEWAWI_MASTER_DATA_SHOTS", "")) if os.environ.get("DEWAWI_MASTER_DATA_SHOTS") else None
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            for path in [f"/items/item/edit/id/{item}", "/items/item/index?lifecycle=all", "/admin/brand", f"/admin/brand/edit/id/{brand}"]:
                driver.navigate(f"http://127.0.0.1:{port}{path}")
                driver.wait("return document.readyState === 'complete'", 10)
                state = driver.execute("""var fields = ['lifecycle', 'discontinuedate', 'brandid', 'seriesid'].map(n => document.querySelector('[name=' + n + ']'));
                    return {overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors,
                        labelled: fields.filter(f => f).every(f => f.labels && f.labels.length > 0 || f.getAttribute('aria-label')),
                        raw: /\\b(ITEMS|ADMIN|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText)};""")
                verify(state["overflow"] <= 1 and not state["raw"] and state["labelled"] and not state["errors"], f"{path} at {width}px: {state}")
                driver.execute("var field = document.querySelector('[name=lifecycle]'); if (field) field.scrollIntoView({block: 'center'});")
                if shots:
                    shots.mkdir(parents=True, exist_ok=True)
                    (shots / (re.sub(r"\W+", "-", path).strip("-") + f"-{width}.png")).write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
                checks += 1
    finally:
        driver.close()
finally:
    if server.poll() is None:
        os.killpg(server.pid, signal.SIGTERM)
    try:
        server.communicate(timeout=10)
    except subprocess.TimeoutExpired:
        os.killpg(server.pid, signal.SIGKILL)
        server.communicate()
    session_file = root / "session" / ("sess_" + session_id)
    session_file.unlink(missing_ok=True)

print(f"PASS: {checks} real HTTP brand, series, product status, history, filter, deletion and DE desktop/mobile layout checks")
