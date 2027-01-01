#!/usr/bin/env python3
"""Product status, brand and product series through the real front controller with an isolated MariaDB and site copy."""

from datetime import date
from pathlib import Path
import atexit
import base64
import csv
import importlib.util
import http.client
import io
import json
import os
import re
import shutil
import signal
import socket
import subprocess
import tempfile
import time
from urllib.parse import quote as url_quote, urlencode

# Stopping the run (SIGTERM) ends the script like Ctrl+C, so the cleanup below still runs.
signal.signal(signal.SIGTERM, signal.default_int_handler)

repository = Path(__file__).resolve().parents[2]
DATABASE = "dewawi_item_master_data_test"
# Dates of planned and dated values lie in the next year, so the checks do not expire with the calendar (VM-157).
NEXT = date.today().year + 1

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


CSRF_TOKEN = re.compile(r'((?:name="dewawi-csrf-token" content|name="_csrf" value)=")[0-9a-f]{64}"')


def shown(page):
    # The random session token may contain any number; checks for an absent number read the page without it.
    return CSRF_TOKEN.sub(r'\1"', page)


verify("4711" not in shown('<meta name="dewawi-csrf-token" content="' + "4711" * 16 + '"><input type="hidden" name="_csrf" value="' + "4711" * 16 + '">')
    and "4711" in shown('<input type="hidden" name="_csrf" value="' + "0" * 64 + '"><td>4711</td>'), "The token filter hides a shown number or keeps the token")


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
    # The generation is free text of at most 64 characters; an empty one is unknown, never an empty text.
    verify(save(f"/items/item/edit/id/{item}", {"generation": " MK II "})["ok"] and sql(f"SELECT generation FROM item WHERE id = {item}") == "MK II", "The generation was not saved")
    verify(not save(f"/items/item/edit/id/{item}", {"generation": "x" * 65})["ok"] and sql(f"SELECT generation FROM item WHERE id = {item}") == "MK II", "A generation over 64 characters was accepted")
    verify(save(f"/items/item/edit/id/{item}", {"generation": ""})["ok"] and sql(f"SELECT generation FROM item WHERE id = {item}") == "NULL", "An empty generation is not stored as unknown")
    # The special price period: days of the date picker, stored as dates; an empty date leaves that side open, an impossible one is refused.
    verify(save(f"/items/item/edit/id/{item}", {"specialprice": "80", "specialpricefrom": f"01.03.{NEXT}", "specialpriceuntil": f"31.03.{NEXT}"})["ok"]
           and sql(f"SELECT specialpricefrom, specialpriceuntil FROM item WHERE id = {item}") == f"{NEXT}-03-01\t{NEXT}-03-31", "The special price period was not saved")
    verify(not save(f"/items/item/edit/id/{item}", {"specialpriceuntil": f"31.02.{NEXT}"})["ok"] and sql(f"SELECT specialpriceuntil FROM item WHERE id = {item}") == f"{NEXT}-03-31", "An impossible special price date was accepted")
    verify(save(f"/items/item/edit/id/{item}", {"specialpriceuntil": ""})["ok"] and sql(f"SELECT specialpricefrom, specialpriceuntil FROM item WHERE id = {item}") == f"{NEXT}-03-01\tNULL", "An empty end of the special price is not stored as open")
    # Purchase and sales approval: not set (NULL) for every item until someone blocks a direction explicitly (0); the
    # picker names a block; the status and stock stay as they are.
    approval = lambda: sql(f"SELECT CONCAT_WS(',', IFNULL(purchaseenabled, '-'), IFNULL(salesenabled, '-'), lifecycle) FROM item WHERE id = {item}")
    before = approval()
    verify(before.startswith("-,-,"), "A new item has a purchase or sales approval set: " + before)
    verify(save(f"/items/item/edit/id/{item}", {"salesenabled": "0"})["ok"] and approval() == "-,0," + before.split(",")[2], "The sales block was not saved: " + approval())
    verify(not save(f"/items/item/edit/id/{item}", {"purchaseenabled": "2"})["ok"] and approval() == "-,0," + before.split(",")[2], "An invalid approval was accepted")
    sku = sql(f"SELECT sku FROM item WHERE id = {item}")
    sql(f"UPDATE item SET sku = 'APPROVAL-{item}' WHERE id = {item}")
    suggested = json.loads(request(f"/items/item/suggest?q=APPROVAL-{item}", ajax=True))["items"]
    verify(suggested and suggested[0]["subtitle"].startswith("Verkauf gesperrt") and "Einkauf gesperrt" not in suggested[0]["subtitle"], f"The picker does not name the sales block: {suggested}")
    verify(save(f"/items/item/edit/id/{item}", {"salesenabled": ""})["ok"] and approval() == before, "Clearing the sales block does not return to not set: " + approval())
    sql(f"UPDATE item SET sku = {json.dumps(sku) if sku != 'NULL' else 'NULL'} WHERE id = {item}")
    # Production partner: a contact of the tenant, named by its search field and never stored as text; a contact of another
    # tenant, a removed one or a stray number is refused; emptying the search removes the partner. It is internal only.
    # Internal remarks: saved from the overview tab, shown escaped on the item page only.
    verify(save(f"/items/item/edit/id/{item}", {"notes": "<b>Nur intern</b> Rückruf"})["ok"] and sql(f"SELECT notes FROM item WHERE id = {item}") == "<b>Nur intern</b> Rückruf", "The internal remarks were not saved")
    page = request(f"/items/item/edit/id/{item}")
    verify('name="notes"' in page and "Interne Bemerkungen" in page and "&lt;b&gt;Nur intern&lt;/b&gt;" in page and "<b>Nur intern</b>" not in page, "The internal remarks are missing or not escaped")
    verify(save(f"/items/item/edit/id/{item}", {"notes": ""})["ok"] and sql(f"SELECT IFNULL(notes, '-') FROM item WHERE id = {item}") == "-", "Emptying the internal remarks does not clear them")
    producer = lambda: sql(f"SELECT IFNULL(producerid, '-') FROM item WHERE id = {item}")
    sql(f"INSERT INTO contact (contactid, catid, name1, clientid, deleted) VALUES (9201, 0, 'Werk Nord', {client_id}, 0), (9202, 0, 'Fremdwerk', {client_id + 100}, 0), (9203, 0, 'Altwerk', {client_id}, 1)")
    plant, foreign_plant, removed_plant = map(int, sql("SELECT id FROM contact WHERE contactid IN (9201, 9202, 9203) ORDER BY contactid").split())
    verify(producer() == "-", "A new item has a production partner")
    verify(save(f"/items/item/edit/id/{item}", {"producername": "9201 · Werk Nord", "producerid": str(plant)})["ok"] and producer() == str(plant), "The production partner was not saved: " + producer())
    verify("9201 · Werk Nord" in request(f"/items/item/edit/id/{item}"), "The item page does not name its production partner")
    for value in [foreign_plant, removed_plant, 999999, -1]:
        verify(not save(f"/items/item/edit/id/{item}", {"producerid": str(value)})["ok"] and producer() == str(plant), f"A foreign, removed or unknown production partner was accepted: {value}")
    verify(save(f"/items/item/edit/id/{item}", {"producername": "irgendwas"})["ok"] and producer() == str(plant), "A typed name without a chosen contact changed the partner")
    verify(save(f"/items/item/edit/id/{item}", {"producername": ""})["ok"] and producer() == "-", "Emptying the search does not remove the partner")
    verify(save(f"/items/item/edit/id/{item}", {"producerid": str(plant)})["ok"] and save(f"/items/item/edit/id/{item}", {"producerid": "0"})["ok"] and producer() == "-", "Partner 0 is not stored as none")
    # A removed partner is no longer named, and no other tenant's contact is either.
    sql(f"UPDATE item SET producerid = {foreign_plant} WHERE id = {item}")
    verify("Fremdwerk" not in request(f"/items/item/edit/id/{item}"), "The item page names a contact of another tenant")
    sql(f"UPDATE item SET producerid = {plant} WHERE id = {item}")
    sql(f"UPDATE contact SET deleted = 1 WHERE id = {plant}")
    verify("Werk Nord" not in request(f"/items/item/edit/id/{item}"), "The item page names a removed partner")
    sql(f"UPDATE contact SET deleted = 0 WHERE id = {plant}")
    # Without the right to view contacts nobody is named or chosen, and a stored partner stays.
    sql("CREATE TABLE permission_backup AS SELECT id, contacts FROM permission")
    sql("UPDATE permission SET contacts = '{}'")
    try:
        sql(f"UPDATE item SET producerid = NULL WHERE id = {item}")
        blind_new = save(f"/items/item/edit/id/{item}", {"producerid": str(plant)})["ok"]
        blind_new_value = producer()
        sql(f"UPDATE item SET producerid = {plant} WHERE id = {item}")
        blind_clear = save(f"/items/item/edit/id/{item}", {"producerid": "0", "producername": ""})["ok"]
        blind_keep = save(f"/items/item/edit/id/{item}", {"producerid": str(plant), "generation": "G7"})["ok"]
        blind_page = request(f"/items/item/edit/id/{item}")
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.contacts = b.contacts")
        sql("DROP TABLE permission_backup")
    verify(not blind_new and blind_new_value == "-" and not blind_clear and blind_keep and producer() == str(plant), f"Without the contacts right the partner changed: {blind_new}, {blind_new_value}, {blind_clear}, {blind_keep}, {producer()}")
    verify("Werk Nord" not in blind_page and "9201" not in shown(blind_page) and 'name="producername"' not in blind_page, "Without the contacts right the item page names or offers the partner")
    sql(f"UPDATE item SET producerid = NULL, generation = NULL WHERE id = {item}")
    # A child tenant edits an item of its owner with the owner's contacts; a contact kept under the child's own number is refused.
    maker = client_id + 400
    sql(f"INSERT INTO client (id, parentid) VALUES ({maker}, 0)")
    sql(f"INSERT INTO item (catid, shopid, title, sku, price, currency, lifecycle, clientid) VALUES (0, 0, 'Geteilt Werk', 'PW-1', 10, 'EUR', 'active', {maker})")
    shared_item = int(sql("SELECT MAX(id) FROM item"))
    sql(f"INSERT INTO contact (contactid, catid, name1, clientid, deleted) VALUES (9301, 0, 'Mutterwerk', {maker}, 0)")
    maker_plant = int(sql("SELECT MAX(id) FROM contact"))
    sql(f"UPDATE client SET parentid = {maker} WHERE id = {client_id}")
    try:
        child_own = save(f"/items/item/edit/id/{shared_item}", {"producerid": str(plant)})["ok"]
        child_maker = save(f"/items/item/edit/id/{shared_item}", {"producerid": str(maker_plant)})["ok"]
        child_page = request(f"/items/item/edit/id/{shared_item}")
    finally:
        sql(f"UPDATE client SET parentid = 0 WHERE id = {client_id}")
    verify(not child_own and child_maker and sql(f"SELECT producerid FROM item WHERE id = {shared_item}") == str(maker_plant) and "9301 · Mutterwerk" in child_page,
           f"A child tenant does not use the owner's contacts for the production partner: {child_own}, {child_maker}")
    verify(sql(f"SELECT brandid, seriesid FROM item WHERE id = {item}") == f"{brand}\t{series}", "Brand or series not stored")
    for values in [{"brandid": str(foreign)}, {"seriesid": "999999"}, {"lifecycle": "retired"}, {"lifecycle": ""}]:
        verify(not save(f"/items/item/edit/id/{item}", values)["ok"], f"Invalid value accepted: {values}")
    verify(sql(f"SELECT brandid, seriesid, lifecycle FROM item WHERE id = {item}") == f"{brand}\t{series}\tactive", "A rejected value changed the item")
    verify(save(f"/items/item/edit/id/{item}", {"lifecycle": "phasing_out", "discontinuedate": f"30.06.{NEXT}"})["ok"], "Status and end date were not saved")
    verify(sql(f"SELECT lifecycle, discontinuedate FROM item WHERE id = {item}") == f"phasing_out\t{NEXT}-06-30", "Status or end date not stored")
    # Shop title and search engine texts are in the Shop tab; they fit their 255 character columns, longer input is refused.
    for field in ["shoptitle", "metatitle", "metadescription"]:
        verify(f'name="{field}"' in edit, f"Item form lacks {field}")
    verify("ITEMS_SHOP_TITLE" not in edit and "ITEMS_META_" not in edit, "Item form shows raw shop text keys")
    verify(save(f"/items/item/edit/id/{item}", {"shoptitle": "Kälte & Co", "metatitle": "Ä" * 255, "metadescription": "Leise Kälte"})["ok"], "Shop title or meta texts were not saved")
    for field in ["shoptitle", "metatitle", "metadescription"]:
        verify(not save(f"/items/item/edit/id/{item}", {field: "x" * 256})["ok"], f"Too long {field} accepted")
    verify(sql(f"SELECT shoptitle, CHAR_LENGTH(metatitle), metadescription FROM item WHERE id = {item}") == "Kälte & Co\t255\tLeise Kälte", "Shop title or meta texts not stored as given")
    checks += 1
    verify(save(f"/items/item/edit/id/{item}", {"title": "Unrelated"})["ok"], "Unrelated edit failed")
    verify(save(f"/items/item/edit/id/{item}", {"lifecycle": "archived"})["ok"], "Archiving failed")
    log = sql(f"SELECT clientid, previous, lifecycle, source FROM itemlifecyclelog WHERE itemid = {item} ORDER BY id")
    verify(log == f"{client_id}\tactive\tphasing_out\tui\n{client_id}\tphasing_out\tarchived\tui", "Status history is wrong: " + log)
    verify(save(f"/items/item/edit/id/{item}", {"brandid": "0", "seriesid": "0"})["ok"] and sql(f"SELECT brandid, seriesid FROM item WHERE id = {item}") == "NULL\tNULL", "Removing brand and series does not store NULL")
    verify(save(f"/items/item/edit/id/{item}", {"brandid": str(brand), "seriesid": str(series)})["ok"], "Brand and series were not saved again")
    checks += 1
    # A changed item category is saved like the other references; a foreign tenant's, a non-item or a missing category is
    # refused and leaves it as it is (VM-170: the category was posted as text and every change was refused).
    category = created("/admin/category/add/type/item")
    verify(save(f"/admin/category/edit/id/{category}", {"title": "Verdichter", "activated": "1"})["ok"], "Item category was not saved")
    foreign_category = created("/admin/category/add/type/item")
    other_type = created("/admin/category/add/type/item")
    sql(f"UPDATE category SET clientid = {client_id + 100} WHERE id = {foreign_category}")
    sql(f"UPDATE category SET type = 'contact' WHERE id = {other_type}")
    verify(re.search(r'<option value="' + str(category) + r'"[^>]*>Verdichter</option>', request(f"/items/item/edit/id/{item}")), "The item form does not offer the item category")
    verify(save(f"/items/item/edit/id/{item}", {"catid": str(category)})["ok"] and sql(f"SELECT catid FROM item WHERE id = {item}") == str(category), "The item category was not saved")
    for value in [foreign_category, other_type, 999999]:
        verify(not save(f"/items/item/edit/id/{item}", {"catid": str(value)})["ok"], f"Category {value} was accepted")
    verify(sql(f"SELECT catid FROM item WHERE id = {item}") == str(category), "A refused category changed the item")
    verify(save(f"/items/item/edit/id/{item}", {"catid": "0"})["ok"] and sql(f"SELECT catid FROM item WHERE id = {item}") == "0", "The main category could not be chosen again")
    checks += 1

    # The list leaves archived items out of the current range, but a search or the status filter finds them.
    current = request("/items/item/index")
    verify('name="lifecycle"' in current and 'name="brandid"' in current and 'name="seriesid"' in current, "Item list lacks the product filters")
    verify(f'/items/item/edit/id/{item}"' not in current, "Archived item is in the current range")
    verify(f'/items/item/edit/id/{item}"' in request("/items/item/index?lifecycle=all"), "Archived item is missing with all statuses")
    verify(f'/items/item/edit/id/{item}"' in request(f"/items/item/index?lifecycle=archived&brandid={brand}&seriesid={series}"), "Status, brand and series filters do not find the item")
    verify(f'/items/item/edit/id/{item}"' not in request(f"/items/item/index?lifecycle=all&brandid={unused}"), "Brand filter shows another brand's item")
    # The manufacturer filters the list like brand and series; the selection of other pages uses the same filter.
    sql(f"INSERT INTO manufacturer (name, clientid) VALUES ('Hersteller Nord', {client_id}), ('Hersteller Süd', {client_id})")
    maker, other_maker = [int(value) for value in sql(f"SELECT id FROM manufacturer WHERE clientid = {client_id} AND name LIKE 'Hersteller %' ORDER BY id").split()]
    sql(f"UPDATE item SET manufacturerid = {maker} WHERE id = {item}")
    verify('name="manufacturerid"' in current and ">Alle Hersteller<" in request("/items/item/index") and ">Hersteller Nord<" in request("/items/item/index"), "Item list lacks the manufacturer filter")
    verify(f'/items/item/edit/id/{item}"' in request(f"/items/item/index?lifecycle=all&manufacturerid={maker}"), "Manufacturer filter does not find the item")
    verify(f'/items/item/edit/id/{item}"' not in request(f"/items/item/index?lifecycle=all&manufacturerid={other_maker}"), "Manufacturer filter shows another manufacturer's item")
    # The export of the import page by manufacturer (PIM-132 K6): its items with their variants, nothing of another manufacturer.
    verify(re.search(r'<select class="dw-select" id="export-manufacturer" name="manufacturer"><option value="">Alle Hersteller</option>.*?>Hersteller Nord</option>', request("/items/item/import?format=excel"), re.S), "The export of the import page lacks the manufacturer")
    exported = request("/items/item/productexport", {"profile": "ai", "format": "jsonl", "manufacturer": str(maker)})
    expected = set(sql(f"SELECT id FROM item WHERE clientid = {client_id} AND deleted = 0 AND ((IFNULL(parentid, 0) = 0 AND manufacturerid = {maker}) OR parentid IN (SELECT id FROM item WHERE clientid = {client_id} AND deleted = 0 AND manufacturerid = {maker}))").split("\n"))
    verify({json.loads(line)["id"] for line in exported.splitlines() if line.strip()} == expected and expected, f"The export by manufacturer does not hold exactly its items: {exported[:300]}")
    archived_list = request("/items/item/index?lifecycle=all")
    verify(">Archiviert<" in archived_list, "The item list does not mark the archived item next to its title")
    export = request("/items/item/export?lifecycle=all")
    verify("Artikelbezeichnung" in export and "Unrelated" in export and "<" not in export, "The CSV export of the item list lost the plain title")
    # The list names the maker (PIM-7): the manufacturer with brand and series muted below it, and the manufacturer's number
    # below the item number; a brand named like its manufacturer is not repeated. The price cell names the currency, so the
    # list has no currency column, while the CSV keeps its columns: the currency after the bare price, no maker column.
    sql(f"UPDATE item SET manufacturersku = 'HN-LIST-7' WHERE id = {item}")
    row = lambda: next((r for r in re.findall(r"<tr\b.*?</tr>", request("/items/item/index?lifecycle=all"), re.S) if f'/items/item/edit/id/{item}"' in r), "")
    cells = row()
    verify('Hersteller Nord<span class="dw-item-list__sub">Nordwind · Serie K</span>' in cells and '<span class="dw-item-list__sub">HN-LIST-7</span>' in cells, "The item list does not name the maker: " + cells[:1500])
    verify("dw-col-currency" not in archived_list and ">Währung<" not in archived_list and ">Hersteller<" in archived_list, "The item list still shows a currency column or lacks the manufacturer")
    sql(f"UPDATE brand SET name = 'hersteller nord' WHERE id = {brand}")
    verify('Hersteller Nord<span class="dw-item-list__sub">Serie K</span>' in row(), "The item list repeats a brand named like its manufacturer")
    sql(f"UPDATE brand SET name = 'Nordwind' WHERE id = {brand}")
    # A series no longer active still names the series of its items in the list (VM-220), while the series filter offers only
    # active ones; a removed series is not named.
    sql(f"UPDATE category SET activated = 0 WHERE id = {series}")
    listed = request("/items/item/index?lifecycle=all")
    choices = re.search(r'<select[^>]*name="seriesid"[^>]*>(.*?)</select>', listed, re.S)
    verify('<span class="dw-item-list__sub">Nordwind · Serie K</span>' in row() and choices and "Serie K" not in choices.group(1), "An inactive series is not named in the list or is offered in the filter")
    sql(f"UPDATE category SET activated = 1, deleted = 1 WHERE id = {series}")
    verify('Hersteller Nord<span class="dw-item-list__sub">Nordwind</span>' in row(), "A removed series is named in the list")
    sql(f"UPDATE category SET deleted = 0 WHERE id = {series}")
    # Without a manufacturer, brand and series are the line itself, not a muted second line under nothing.
    sql(f"UPDATE item SET manufacturerid = 0 WHERE id = {item}")
    cells = row()
    verify(re.search(r'data-label="Hersteller">\s*Nordwind · Serie K\s*</td>', cells) and "dw-item-list__sub\">Nordwind" not in cells, "The item list shows brand and series without a manufacturer as a second line: " + cells[:1500])
    sql(f"UPDATE item SET manufacturerid = {maker} WHERE id = {item}")
    # A currency without a symbol in the locale (CHF in de_DE) is named by its code; the CSV keeps the bare price and the code.
    sql(f"UPDATE item SET price = 768, currency = 'CHF' WHERE id = {item}")
    verify(re.search(r'768,00\s+CHF', row()), "The item list shows a price in CHF without its currency: " + row()[:1500])
    franc = [line for line in request("/items/item/export?lifecycle=all").splitlines() if ";CHF" in line]
    verify(len(franc) == 1 and re.search(r";768(\.0+)?;CHF$", franc[0]), f"The CSV export of a price in CHF changed: {franc}")
    header = export.lstrip("\ufeff").splitlines()[0].split(";")
    verify("Verkaufspreis" in header and header[header.index("Verkaufspreis") + 1] == "Währung" and "Hersteller" not in header and "HN-LIST-7" not in export, f"The CSV export of the item list changed its columns: {header}")
    checks += 1

    # The read-only stock field shows the item's physical stock over the warehouses of its own tenant; it is never saved.
    sql(f"INSERT INTO itemstock (itemid, warehouseid, quantity, clientid, deleted) VALUES ({item}, 1, 12.5, {client_id}, 0), ({item}, 2, 3, {client_id}, 0), ({item}, 3, 50, {client_id}, 1), ({item}, 1, 1000, {client_id + 100}, 0)")
    stock_field = r'<input[^>]*name="quantity"[^>]*value="15,50"'
    verify(re.search(stock_field, request(f"/items/item/edit/id/{item}")), "The item form does not show the stock of the item's own tenant")
    verify(re.search(stock_field, request(f"/items/item/view/id/{item}")), "The item view does not show the stock of the item's own tenant")
    verify(save(f"/items/item/edit/id/{item}", {"quantity": "5"})["ok"], "Saving an item with a stock value failed")
    verify(sql(f"SELECT SUM(quantity) FROM itemstock WHERE itemid = {item} AND clientid = {client_id} AND deleted = 0") == "15.5000", "Saving the item changed its stock")
    verify(f'/items/item/edit/id/{item}"' in request("/items/item/index?lifecycle=all&quantity=1"), "A stock parameter changes the item list")
    # The stock filter lists items with stock of the item's own tenant (removed stock rows do not count), for example the
    # remaining stock of items being phased out together with the status filter.
    empty = created("/items/item/add")
    sql(f"UPDATE item SET lifecycle = (SELECT lifecycle FROM (SELECT lifecycle FROM item WHERE id = {item}) AS i) WHERE id = {empty}")
    sql(f"INSERT INTO itemstock (itemid, warehouseid, quantity, clientid, deleted) VALUES ({empty}, 1, 4, {client_id}, 1), ({empty}, 2, 6, {client_id + 100}, 0)")
    stocked = request("/items/item/index?lifecycle=all&stock=available")
    verify(f'/items/item/edit/id/{item}"' in stocked and f'/items/item/edit/id/{empty}"' not in stocked, "The stock filter does not list exactly the items with stock")
    lifecycle = sql(f"SELECT lifecycle FROM item WHERE id = {item}")
    both = request(f"/items/item/index?lifecycle={lifecycle}&stock=available")
    verify(f'/items/item/edit/id/{item}"' in both and f'/items/item/edit/id/{empty}"' not in both and f'/items/item/edit/id/{empty}"' in request(f"/items/item/index?lifecycle={lifecycle}&stock=0"), "The stock filter does not combine with the status filter")
    verify(f'/items/item/edit/id/{item}"' not in request("/items/item/index?lifecycle=all&stock=bogus"), "An unknown stock filter value lists items")
    verify(re.search(r'name="stock".*?<option value="available"[^>]*>Mit Bestand</option>', request("/items/item/index"), re.S), "The item list lacks the stock filter")
    # Below minimum stock: items with a minimum stock above their stock of the own tenant, whether or not their stock is
    # reported; an item without, with a zero or with an exactly reached minimum stock is not listed.
    low, reported, even, zero = (created("/items/item/add") for _ in range(4))
    sql(f"UPDATE item SET lifecycle = '{lifecycle}', sku = CONCAT('MIN-', id), minquantity = CASE id WHEN {low} THEN 5 WHEN {reported} THEN 3 WHEN {even} THEN 8 ELSE 0 END, quantityreminder = IF(id = {reported}, 1, 0) WHERE id IN ({low}, {reported}, {even}, {zero})")
    sql(f"INSERT INTO itemstock (itemid, warehouseid, quantity, clientid, deleted) VALUES ({low}, 1, 1.5, {client_id}, 0), ({low}, 2, 0.5, {client_id}, 0), ({low}, 3, 10, {client_id}, 1), ({low}, 1, 10, {client_id + 100}, 0), ({even}, 1, 8, {client_id}, 0), ({zero}, 1, -1, {client_id}, 0)")
    below = lambda query: {found for found in (item, empty, low, reported, even, zero) if f'/items/item/edit/id/{found}"' in request(f"/items/item/index?{query}")}
    verify(below("lifecycle=all&stock=belowminimum") == {low, reported}, "The minimum stock filter does not list exactly the items below their minimum stock")
    verify(below(f"lifecycle={lifecycle}&stock=belowminimum") == {low, reported} and not below("lifecycle=" + ("archived" if lifecycle != "archived" else "active") + "&stock=belowminimum"), "The minimum stock filter does not combine with the status filter")
    exported = request("/items/item/productexport", {"profile": "status", "format": "jsonl", "scope": "filter", "filter[lifecycle]": "all", "filter[stock]": "belowminimum"})
    skus = {json.loads(line)["sku"] for line in exported.splitlines() if line.strip()}
    verify(skus == set(sql(f"SELECT sku FROM item WHERE id IN ({low}, {reported})").split("\n")), f"The export of the filtered list does not hold the items below their minimum stock: {skus}")
    verify(re.search(r'name="stock".*?<option value="belowminimum"[^>]*>Unter Mindestbestand</option>', request("/items/item/index"), re.S), "The stock filter lacks the minimum stock option")
    checks += 1

    # Code hints: a doubtful GTIN, country or tariff number is saved unchanged and only named on the item page.
    verify("data-code-hints" not in request(f"/items/item/edit/id/{item}"), "Code hints shown without codes")
    verify(save(f"/items/item/edit/id/{item}", {"gtin": "4006381333932", "origincountry": "Deutschland", "ctn": "8418 6100"})["ok"], "A doubtful code blocked saving")
    verify(sql(f"SELECT gtin, origincountry, ctn FROM item WHERE id = {item}") == "4006381333932\tDeutschland\t8418 6100", "Doubtful codes were changed")
    hints = re.search(r'<div[^>]*data-code-hints[^>]*>(.*?)</div>', request(f"/items/item/edit/id/{item}"), re.S)
    verify(hints and "4006381333932" in hints.group(1) and "Deutschland" in hints.group(1) and "8418" not in hints.group(1), "Code hints do not name exactly the doubtful codes")
    verify(save(f"/items/item/edit/id/{item}", {"gtin": "4006381333931", "origincountry": "DE"})["ok"] and "data-code-hints" not in request(f"/items/item/edit/id/{item}"), "Code hints remain for valid codes")
    verify(save(f"/items/item/edit/id/{item}", {"gtin": "123"})["ok"], "A short GTIN blocked saving")
    checks += 1

    # Stock tabs: warehouse names, translated booking types and reasons, local dates and quantities, and order numbers
    # only from the tenant that owns sales.
    sql(f"INSERT INTO warehouse (code, title, clientid, activated) VALUES ('HN', 'Hauptlager Nord', {client_id}, 1)")
    warehouse = int(sql("SELECT MAX(id) FROM warehouse"))
    sql(f"INSERT INTO ledger (itemid, warehouseid, type, reason, quantity, ledgerdate, clientid) VALUES ({item}, {warehouse}, 'inflow', 'receipt', 10, '2026-12-19 21:29:46', {client_id}), ({item}, {warehouse}, 'outflow', 'delivery', 2.5, '2026-12-20 08:00:00', {client_id})")
    sql(f"INSERT INTO salesorder (salesorderid, state, templateid, language, clientid) VALUES (4711, 105, 0, 'de_DE', {client_id}), (9999, 105, 0, 'de_DE', {client_id + 100})")
    own_order, foreign_order = map(int, sql("SELECT id FROM salesorder WHERE salesorderid IN (4711, 9999) ORDER BY salesorderid").split())
    sql(f"""INSERT INTO stockplanning (type, itemid, warehouseid, quantity, fulfilled, planningdate, status, referencemodule, referencetype, referenceid, externalnumber, clientid) VALUES
        ('reservation', {item}, {warehouse}, 3, 1, '{NEXT}-01-15', 'planned', 'sales', 'salesorder', {own_order}, '', {client_id}),
        ('reservation', {item}, {warehouse}, 1, 0, '{NEXT}-01-16', 'planned', 'sales', 'salesorder', {foreign_order}, '', {client_id}),
        ('incoming', {item}, {warehouse}, 4, 0, NULL, 'planned', '', '', 0, 'EXT-1', {client_id})""")
    edit = request(f"/items/item/edit/id/{item}")
    for text in ["Hauptlager Nord", "Zugang", "Abgang", "Wareneingang", "Warenausgang", "19.12.2026", ">2,5<", ">10<", f"15.01.{NEXT}", "ohne Termin", "EXT-1", "Kundenauftrag 4711"]:
        verify(text in edit, f"The stock tabs lack {text}")
    for text in ["2026-12-19", "10.0000", "salesorder #", ">inflow<", ">receipt<", "9999", f"/sales/salesorder/view/id/{foreign_order}"]:
        verify(text not in edit, f"The stock tabs show {text}")
    verify(f'href="/sales/salesorder/view/id/{own_order}"' in edit, "The order of the reservation is not linked")
    # A deleted order and a reference of another kind show no number or link.
    sql(f"INSERT INTO salesorder (salesorderid, state, templateid, language, clientid, deleted) VALUES (4712, 105, 0, 'de_DE', {client_id}, 1)")
    deleted_order = int(sql("SELECT id FROM salesorder WHERE salesorderid = 4712"))
    contact = int(sql(f"SELECT COALESCE(MAX(id), 1) FROM contact WHERE clientid = {client_id}"))
    sql(f"""INSERT INTO stockplanning (type, itemid, warehouseid, quantity, fulfilled, planningdate, status, referencemodule, referencetype, referenceid, externalnumber, clientid) VALUES
        ('reservation', {item}, {warehouse}, 1, 0, '{NEXT}-01-17', 'planned', 'sales', 'salesorder', {deleted_order}, '', {client_id}),
        ('reservation', {item}, {warehouse}, 1, 0, '{NEXT}-01-18', 'planned', 'contacts', 'contact', {contact}, '', {client_id})""")
    edit = request(f"/items/item/edit/id/{item}")
    verify("4712" not in shown(edit) and f"/sales/salesorder/view/id/{deleted_order}" not in edit and f"/contacts/contact/view/id/{contact}" not in edit, "A deleted order or another kind of reference is shown")
    # A user who may not view sales orders sees the kind of document, but neither its number nor a link.
    sql("CREATE TABLE permission_backup AS SELECT id, sales FROM permission")
    sql("UPDATE permission SET sales = '{}'")
    try:
        edit = request(f"/items/item/edit/id/{item}")
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.sales = b.sales")
        sql("DROP TABLE permission_backup")
    verify("Kundenauftrag" in edit and "4711" not in shown(edit) and f"/sales/salesorder/view/id/{own_order}" not in edit, "An order is shown to a user who may not view orders")
    checks += 1

    # An assigned but deactivated series or category stays visible in the item form instead of "none".
    sql(f"UPDATE category SET activated = 0 WHERE id = {series}")
    verify(re.search(r'<option value="' + str(series) + r'"[^>]*selected[^>]*>Serie K \(inaktiv\)</option>', request(f"/items/item/edit/id/{item}")), "A deactivated series is not shown as inactive")
    verify("Serie K" not in request(f"/items/item/edit/id/{created('/items/item/add')}"), "A deactivated series is offered for new assignments")
    sql(f"UPDATE category SET activated = 1 WHERE id = {series}")
    checks += 1

    # The series list has its own heading and no shop columns; the item categories keep them.
    series_list = request("/admin/category/index/type/series")
    headers = lambda page: re.findall(r"<th[^>]*>\s*([^<]*?)\s*</th>", page)
    verify("<title>Baureihen" in series_list and not {"Hauptkategorie", "Adresse", "Shop"} & set(headers(series_list)), "The series list shows category headings or columns: " + str(headers(series_list)))
    category_list = request("/admin/category/index/type/item")
    verify("<title>Kategorien" in category_list and "Hauptkategorie" in headers(category_list), "The item category list lost its heading or columns")

    # Technical product groups (P4): their own flat list in the master data without shop columns. The item form offers only
    # them, stores NULL for none and refuses a series or foreign group; a group never changes the item's status, a
    # deactivated one stays visible as inactive, and one still used by an item cannot be deleted.
    verify('href="/admin/category/index/type/technical"' in request("/admin") and "Technische Produktgruppen" in request("/admin"), "Technical product groups are missing from the administration")
    techgroup = created("/admin/category/add/type/technical")
    request(f"/admin/category/edit/id/{techgroup}")
    verify(save(f"/admin/category/edit/id/{techgroup}", {"title": "Kolbenverdichter", "activated": "1"})["ok"] and sql(f"SELECT type FROM category WHERE id = {techgroup}") == "technical", "The technical group was not stored as such")
    sql(f"INSERT INTO category (title, type, parentid, shopid, activated, clientid) VALUES ('Fremdgruppe', 'technical', 0, 0, 1, {client_id + 100})")
    foreign_group = sql("SELECT MAX(id) FROM category WHERE title = 'Fremdgruppe'")
    group_list = request("/admin/category/index/type/technical")
    verify("<title>Technische Produktgruppen" in group_list and "Kolbenverdichter" in group_list and "Serie K" not in group_list and not {"Hauptkategorie", "Adresse", "Shop"} & set(headers(group_list)), "The technical group list: " + str(headers(group_list)))
    select = lambda page: next(iter(re.findall(r'<select[^>]*name="techgroupid".*?</select>', page, re.S)), "")
    offered = select(request(f"/items/item/edit/id/{item}"))
    verify("Technische Produktgruppe" in request(f"/items/item/edit/id/{item}") and re.search(r'<option value="' + str(techgroup) + r'"[^>]*>Kolbenverdichter</option>', offered) and "Serie K" not in offered and "Fremdgruppe" not in offered, "The item form does not offer only the tenant's technical groups: " + offered)
    status_before = sql(f"SELECT lifecycle, IFNULL(discontinuedate, '-') FROM item WHERE id = {item}")
    verify(save(f"/items/item/edit/id/{item}", {"techgroupid": str(techgroup)})["ok"] and sql(f"SELECT techgroupid FROM item WHERE id = {item}") == str(techgroup), "The technical group was not stored")
    for values in [{"techgroupid": str(series)}, {"techgroupid": foreign_group}, {"techgroupid": "999999"}]:
        verify(not save(f"/items/item/edit/id/{item}", values)["ok"], f"Invalid technical group accepted: {values}")
    sql(f"UPDATE category SET activated = 0 WHERE id = {techgroup}")
    verify(re.search(r'<option value="' + str(techgroup) + r'"[^>]*selected[^>]*>Kolbenverdichter \(inaktiv\)</option>', select(request(f"/items/item/edit/id/{item}"))), "A deactivated technical group is not shown as inactive")
    sql(f"UPDATE category SET activated = 1 WHERE id = {techgroup}")
    verify(sql(f"SELECT techgroupid FROM item WHERE id = {item}") == str(techgroup) and sql(f"SELECT lifecycle, IFNULL(discontinuedate, '-') FROM item WHERE id = {item}") == status_before, "A technical group changed the item or its status")
    blocked = json.loads(request("/admin/category/delete", {"ids": str(techgroup), "_delete_json": "1"}, ajax=True, expected=None))
    verify(not blocked["ok"] and sql(f"SELECT deleted FROM category WHERE id = {techgroup}") == "0", "A technical group in use was deleted")
    verify(save(f"/items/item/edit/id/{item}", {"techgroupid": "0"})["ok"] and sql(f"SELECT techgroupid FROM item WHERE id = {item}") == "NULL", "Removing the technical group does not store NULL")
    removed = json.loads(request("/admin/category/delete", {"ids": str(techgroup), "_delete_json": "1"}, ajax=True))
    verify(removed["ok"] and sql(f"SELECT deleted FROM category WHERE id = {techgroup}") == "1", "An unused technical group was not deleted")
    kept_group = created("/admin/category/add/type/technical")
    verify(save(f"/admin/category/edit/id/{kept_group}", {"title": "Schraubenverdichter", "activated": "1"})["ok"], "A second technical group was not saved")
    checks += 1
    checks += 1

    # A variant opened in the browser leads to its item page; scripts keep the JSON answer.
    request(f"/items/variant/edit/id/{item}", expected=302)
    verify(location.endswith(f"/items/item/edit/id/{item}"), "Opening a variant does not lead to its item page: " + location)
    verify(json.loads(request(f"/items/variant/edit/id/{item}", ajax=True))["message"] == "MESSAGES_INVALID_REQUEST", "Scripts lost the JSON answer of the variant endpoint")
    checks += 1

    # The item picker of documents names a status other than active, with the end date when one is set; it only informs.
    sql(f"INSERT INTO item (catid, shopid, title, sku, price, currency, lifecycle, discontinuedate, clientid) VALUES "
        f"(0, 0, 'Picker aktiv', 'PK-1', 10, 'EUR', 'active', '{NEXT}-03-31', {client_id}), (0, 0, 'Picker auslaufend', 'PK-2', 20, 'EUR', 'phasing_out', NULL, {client_id}), "
        f"(0, 0, 'Picker neu', 'PK-3', 30, 'EUR', 'in_development', NULL, {client_id}), (0, 0, 'Picker fremd', 'PK-4', 40, 'EUR', 'archived', NULL, {client_id + 100})")
    picked = {entry["sku"]: entry for entry in json.loads(request("/items/item/suggest?q=Picker", ajax=True))["items"]}
    verify(set(picked) == {"PK-1", "PK-2", "PK-3"}, "The picker shows another tenant's item or misses one: " + str(sorted(picked)))
    verify("status" not in picked["PK-1"] and "statusVariant" not in picked["PK-1"], "An active item is marked in the picker: " + str(picked["PK-1"]))
    verify(picked["PK-2"]["status"] == "Auslaufend" and picked["PK-2"]["statusVariant"] == "warning" and "Auslaufdatum" not in picked["PK-2"]["subtitle"], "Phasing out item is not marked: " + str(picked["PK-2"]))
    verify(picked["PK-3"]["status"] == "In Entwicklung" and picked["PK-3"]["statusVariant"] == "warning", "Item in development is not marked: " + str(picked["PK-3"]))
    archived_pick = json.loads(request("/items/item/suggest?q=Unrelated", ajax=True))["items"]
    verify(len(archived_pick) == 1 and archived_pick[0]["status"] == "Archiviert" and archived_pick[0]["statusVariant"] == "default"
           and archived_pick[0]["subtitle"].startswith(f"Auslaufdatum 30.06.{NEXT} · "), "Archived item with end date is not marked: " + str(archived_pick))
    verify(all({"id", "sku", "title", "subtitle"} <= set(entry) for entry in picked.values()), "The picker answer lost its fields")
    verify(picked["PK-1"]["subtitle"] == "10.0000 · Bestand: 0.0000", "The German picker subtitle is wrong: " + picked["PK-1"]["subtitle"])
    # A confirmed successor or replacement that applies today is named for the item, as a hint; an unconfirmed one is not.
    sql(f"INSERT INTO itemrelation (clientid, itemid, relateditemid, type, approved, created) SELECT {client_id}, a.id, b.id, 'successor', 1, NOW() FROM item a, item b WHERE a.sku = 'PK-2' AND b.sku = 'PK-1' AND a.clientid = {client_id} AND b.clientid = {client_id}")
    sql(f"INSERT INTO itemrelation (clientid, itemid, relateditemid, type, approved, created) SELECT {client_id}, a.id, b.id, 'replacement', 0, NOW() FROM item a, item b WHERE a.sku = 'PK-3' AND b.sku = 'PK-1' AND a.clientid = {client_id} AND b.clientid = {client_id}")
    picked = {entry["sku"]: entry for entry in json.loads(request("/items/item/suggest?q=Picker", ajax=True))["items"]}
    verify(picked["PK-2"]["subtitle"].startswith("Nachfolger: PK-1 · ") and "Nachfolger" not in picked["PK-1"]["subtitle"] and "Ersatz" not in picked["PK-3"]["subtitle"]
           and picked["PK-2"]["status"] == "Auslaufend", "The picker does not name the confirmed successor only: " + str(picked))
    # The labels of the subtitle follow the user's language.
    english = subprocess.run([*php, "-r", session_script.replace("'language' => 'de_DE'", "'language' => 'en_US'").removeprefix("<?php\n")], cwd=root, text=True, capture_output=True, timeout=60)
    verify(english.returncode == 0, english.stderr or "Unable to create the English session")
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=60)
    connection.request("GET", "/items/item/suggest?q=Picker", headers={"Cookie": "PHPSESSID=" + json.loads(english.stdout)["session_id"], "X-Requested-With": "XMLHttpRequest"})
    english_pick = {entry["sku"]: entry for entry in json.loads(connection.getresponse().read().decode())["items"]}
    connection.close()
    verify(english_pick["PK-1"]["subtitle"] == "10.0000 · Quantity: 0.0000" and english_pick["PK-2"]["status"] == "Phasing out" and english_pick["PK-2"]["subtitle"].startswith("Successor: PK-1 · "), "The English picker shows German labels: " + str(english_pick))
    # A child tenant chooses from the items of the tenant that owns them, as its item list shows them; the items of
    # other tenants, also its own former ones, stay out, and without the view permission nothing is found.
    owner = client_id + 200
    sql(f"INSERT INTO client (id, parentid) VALUES ({owner}, 0)")
    sql(f"INSERT INTO item (catid, shopid, title, sku, price, currency, lifecycle, clientid) VALUES (0, 0, 'Picker geteilt', 'PK-5', 50, 'EUR', 'active', {owner})")
    sql(f"UPDATE client SET parentid = {owner} WHERE id = {client_id}")
    try:
        shared = {entry["sku"]: entry for entry in json.loads(request("/items/item/suggest?q=Picker", ajax=True))["items"]}
        listed = request("/items/item/search", {"keyword": "Picker", "lifecycle": "all", "context_action": "index"}, ajax=True)
    finally:
        sql(f"UPDATE client SET parentid = 0 WHERE id = {client_id}")
    verify(set(shared) == {"PK-5"} and "PK-5" in listed and "PK-1" not in listed, "A child tenant does not choose from the owner's items: " + str(sorted(shared)))
    verify(set(entry["sku"] for entry in json.loads(request("/items/item/suggest?q=Picker", ajax=True))["items"]) == {"PK-1", "PK-2", "PK-3"}, "A tenant without parent finds shared items of another tenant")
    sql("CREATE TABLE permission_backup AS SELECT id, items FROM permission")
    sql("UPDATE permission SET items = '{}'")
    try:
        hidden = request("/items/item/suggest?q=Picker", ajax=True, expected=None)
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
        sql("DROP TABLE permission_backup")
    verify("PK-" not in hidden, "The picker finds items without the view permission: " + hidden[:300])
    sql(f"INSERT INTO contact (contactid, catid, name1, clientid, deleted) VALUES (9101, 0, 'Picker Kunde', {client_id}, 0)")
    customer = int(sql("SELECT MAX(id) FROM contact"))
    sql(f"INSERT INTO quote (quoteid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (0, 'Picker Angebot', 9101, 100, 0, 'de_DE', 'EUR', {client_id}, 0)")
    quote = int(sql("SELECT MAX(id) FROM quote"))
    checks += 1

    # The gallery of an item uploads, renames and deletes its media under /media/, the prefix of the stored files that the
    # application delivers itself: these changes reach the gallery, and the delivery still only reads, as authorized.
    def short(number):
        return f"{str(number)[0]}/{str(number)[1] if len(str(number)) > 1 else '0'}/{number}"
    folder = short(client_id)
    def media_form(kind, record=None, page=None):
        for form in re.findall(r'<form class="media-upload-form".*?</form>', request(page or f"/items/item/edit/id/{record or item}"), re.S):
            fields = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form))
            if fields.get("type") == kind:
                return re.search(r'action="([^"]+)"', form).group(1), fields
        raise RuntimeError(f"The item page has no {kind} upload")
    def fetch(path, method="GET", body=None, cookie=True, headers=None):
        headers = dict(headers or {}, **({"Cookie": "PHPSESSID=" + session_id} if cookie else {}))
        connection = http.client.HTTPConnection("127.0.0.1", port, timeout=60)
        connection.request(method, path, body=body, headers=headers)
        response = connection.getresponse()
        result = response.status, response.read(), response.getheader("Location", "")
        connection.close()
        return result
    def upload(url, fields, name, content, token=True):
        boundary = "dewawi" + os.urandom(8).hex()
        body = b"".join(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode() for key, value in fields.items())
        body += f'--{boundary}\r\nContent-Disposition: form-data; name="media[]"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + content + f"\r\n--{boundary}--\r\n".encode()
        status, _, target = fetch(url, "POST", body, headers={"Content-Type": "multipart/form-data; boundary=" + boundary, **({"X-DEWAWI-CSRF": csrf_token} if token else {})})
        return status, target
    pictures = lambda: sql(f"SELECT url, title FROM media WHERE parentid = {item} AND module = 'items' AND controller = 'item' AND type = 'image' AND deleted = 0 ORDER BY id")
    png = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==")
    upload_url, fields = media_form("image")
    verify(upload_url.startswith("/media/upload") and "admin" not in fields, f"The picture upload of the item is not its own: {upload_url} {fields}")
    status, target = upload(upload_url, fields, "Pumpe K.png", png)
    verify(status == 302 and target.endswith(f"/items/item/edit/id/{item}"), f"The picture upload did not return to the item: HTTP {status} {target}")
    verify(pictures() == "Pumpe-K.png\tPumpe K.png" and (root / "media" / folder / "images" / "Pumpe-K.png").read_bytes() == png, "The picture is not in the gallery: " + pictures())
    picture = int(sql(f"SELECT id FROM media WHERE parentid = {item} AND type = 'image' AND deleted = 0"))
    verify(save("/media/edit", {"id": str(picture), "title": "Pumpe K 90", "description": "", "target": "", "ordering": "1"})["ok"] and pictures() == "Pumpe-K.png\tPumpe K 90", "The picture title was not saved")
    stored = f"/media/{folder}/images/Pumpe-K.png"
    reads = [fetch(stored)[:2], fetch(stored, "HEAD")[:2], fetch(stored, "POST", b"", headers={"X-DEWAWI-CSRF": csrf_token})[0]]
    verify(reads == [(200, png), (200, b""), 405], f"The stored picture is no longer delivered for reading only: {reads}")
    # Refused: no token, the view permission only, another tenant's item; protected files stay out of reach.
    verify(upload(upload_url, {k: v for k, v in fields.items() if k != "_csrf"}, "Ohne Token.png", png, token=False)[0] == 403, "An upload without the token was accepted")
    sql(f"INSERT INTO item (catid, shopid, title, sku, clientid) VALUES (0, 0, 'Fremd', 'FREMD-1', {client_id + 100})")
    foreign_item = int(sql("SELECT MAX(id) FROM item"))
    upload(upload_url, dict(fields, parentid=str(foreign_item)), "Fremd.png", png)
    sql("CREATE TABLE permission_backup AS SELECT id, items FROM permission")
    sql("""UPDATE permission SET items = '{"item":["view"]}'""")
    try:
        upload(upload_url, fields, "Nur lesen.png", png)
        renamed = json.loads(request("/media/edit", {"id": str(picture), "title": "Nur lesen", "description": "", "target": "", "ordering": "1"}, ajax=True, expected=None))
        refused = request(f"/media/delete/id/{picture}/path/images", {}, ajax=True, expected=403)
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
        sql("DROP TABLE permission_backup")
    verify(not renamed["ok"] and pictures() == "Pumpe-K.png\tPumpe K 90" and sql(f"SELECT COUNT(*) FROM media WHERE parentid = {foreign_item}") == "0"
           and sorted(path.name for path in (root / "media" / folder / "images").iterdir()) == ["Pumpe-K.png"], "A refused change reached the gallery")
    own_file = root / "files/items" / f"{folder}/{str(item)[0]}/{str(item)[1] if len(str(item)) > 1 else '0'}/{item}" / "notiz.pdf"
    foreign_file = root / "files/items" / f"{short(client_id + 100)}/{str(foreign_item)[0]}/{str(foreign_item)[1] if len(str(foreign_item)) > 1 else '0'}/{foreign_item}" / "fremd.pdf"
    private_file = root / "files/library" / folder / "geheim.pdf"
    for path in [own_file, foreign_file, private_file]:
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(b"%PDF-1.4\n%%EOF\n")
    relative = lambda path: "/" + str(path.relative_to(root))
    verify(fetch(relative(own_file))[0] == 200 and fetch(relative(own_file), cookie=False)[0] == 404 and fetch(relative(foreign_file))[0] == 404
           and fetch(relative(private_file))[0] == 404 and fetch(f"/media/{folder}/../../files/library/{folder}/geheim.pdf")[0] != 200, "A protected file is delivered without the right")
    deleted = json.loads(request(f"/media/delete/id/{picture}/path/images", {}, ajax=True))
    verify(deleted["ok"] and pictures() == "" and not (root / "media" / folder / "images" / "Pumpe-K.png").exists(), "The picture was not deleted")
    checks += 1

    # Public downloads of an item, such as data sheets for the shop item page, are kept on its page like its pictures.
    downloads = lambda parent: sql(f"SELECT type, url, title FROM media WHERE parentid = {parent} AND module = 'items' AND controller = 'item' AND type = 'download' AND deleted = 0 ORDER BY id")
    pdf = b"%PDF-1.4\n%%EOF\n"
    download_url, download_fields = media_form("download")
    verify(download_fields.get("path") == "downloads" and "admin" not in download_fields, f"The item page offers no download upload of its own: {download_fields}")
    status, target = upload(download_url, download_fields, "Datenblatt KW.pdf", pdf)
    verify(status == 302 and target.endswith(f"/items/item/edit/id/{item}"), f"The data sheet upload did not return to the item: HTTP {status} {target}")
    verify(downloads(item) == "download\tDatenblatt-KW.pdf\tDatenblatt KW.pdf" and (root / "media" / folder / "downloads" / "Datenblatt-KW.pdf").read_bytes() == pdf, "The data sheet is no download of the item: " + downloads(item))
    edit = request(f"/items/item/edit/id/{item}")
    verify(f'href="/media/{folder}/downloads/Datenblatt-KW.pdf" target="_blank" rel="noopener">Datenblatt KW.pdf</a>' in edit and f'src="/media/{folder}/downloads/' not in edit, "The downloads tab does not link the file without a picture")
    verify(re.search(r'dw-alert--success[^>]*>\s*<ul>\s*<li>Die Dateien wurden hochgeladen\.</li>', edit), "The upload is not confirmed in the user's language")
    verify('<p class="dw-alert dw-alert--info">Downloads sind öffentlich: Wer ihre Adresse kennt, kann sie abrufen' in edit, "The downloads tab does not say that its files are public")
    download_id = int(sql(f"SELECT id FROM media WHERE parentid = {item} AND type = 'download' AND deleted = 0"))
    verify(save("/media/edit", {"id": str(download_id), "title": "Datenblatt KW 90", "description": "", "target": "", "ordering": "1"})["ok"] and downloads(item) == "download\tDatenblatt-KW.pdf\tDatenblatt KW 90", "The download title was not saved")
    # A download states its kind, language, revision and validity: only known kinds and the tenant's languages are kept,
    # "valid until" never lies before "valid from", and empty fields mean not stated.
    facts = lambda: sql(f"SELECT CONCAT_WS('|', IFNULL(doctype, '-'), IFNULL(language, '-'), IFNULL(revision, '-'), IFNULL(validfrom, '-'), IFNULL(validuntil, '-')) FROM media WHERE id = {download_id}")
    stated = {"id": str(download_id), "title": "Datenblatt KW 90", "description": "", "target": "", "ordering": "1", "doctype": "datasheet", "language": "de_DE", "revision": "B", "validfrom": "2026-01-01", "validuntil": "2027-12-31"}
    verify(save("/media/edit", stated)["ok"] and facts() == "datasheet|de_DE|B|2026-01-01|2027-12-31", "The facts of the download were not saved: " + facts())
    page = request(f"/items/item/edit/id/{item}")
    verify('<option value="datasheet" selected>Datenblatt</option>' in page and '<option value="de_DE" selected>Deutsch</option>' in page and 'name="validuntil" value="2027-12-31"' in page, "The downloads tab does not show the facts")
    refused = [save("/media/edit", dict(stated, **change)) for change in [{"doctype": "geheim"}, {"language": "fr_FR"}, {"validfrom": "2026-02-30"}, {"validuntil": "2025-12-31"}, {"revision": "R" * 65}]]
    verify([answer["ok"] for answer in refused] == [False] * 5 and refused[3]["message"] == "„Gültig bis“ darf nicht vor „Gültig ab“ liegen." and refused[2]["message"] == "Bitte geben Sie ein gültiges Datum ein."
           and facts() == "datasheet|de_DE|B|2026-01-01|2027-12-31", f"Invalid facts of a download were accepted: {refused} {facts()}")
    verify(save("/media/edit", dict(stated, doctype="", language="", revision=" ", validfrom="", validuntil=""))["ok"] and facts() == "-|-|-|-|-", "Emptied facts are not cleared: " + facts())
    # A script, another tenant's item and an unknown kind are refused.
    script_upload = upload(download_url, download_fields, "skript.php", b"<?php echo 1;")
    refused = request(f"/items/item/edit/id/{item}")
    verify(re.search(r'dw-alert--danger[^>]*>\s*<ul>\s*<li>skript\.php wurde nicht übernommen: Diese Dateiart ist hier nicht erlaubt\.</li>\s*<li>Es wurde keine Datei hochgeladen\.</li>', refused),
           f"A refused file is not named in the user's language: {script_upload}")
    upload(download_url, dict(download_fields, parentid=str(foreign_item)), "fremd.pdf", pdf)
    upload(download_url, dict(download_fields, type="manual"), "anders.pdf", pdf)
    verify(downloads(item).count("\n") == 0 and downloads(foreign_item) == "" and sql(f"SELECT COUNT(*) FROM media WHERE parentid IN ({item}, {foreign_item}) AND type NOT IN ('download', 'image')") == "0"
           and sorted(path.name for path in (root / "media" / folder / "downloads").iterdir()) == ["Datenblatt-KW.pdf"], "A refused download was stored")
    # Deleting a download keeps its file while a legacy file entry of the item in the same folder still uses it.
    upload(download_url, download_fields, "Altblatt.pdf", pdf)
    old_download = int(sql(f"SELECT id FROM media WHERE parentid = {item} AND type = 'download' AND url = 'Altblatt.pdf' AND deleted = 0"))
    sql(f"INSERT INTO media (parentid, module, controller, type, title, url, clientid) VALUES ({item}, 'items', 'item', 'file', 'Altblatt', 'Altblatt.pdf', {client_id})")
    deleted = json.loads(request(f"/media/delete/id/{old_download}/path/downloads", {}, ajax=True))
    verify(deleted["ok"] and sql(f"SELECT deleted FROM media WHERE id = {old_download}") == "1" and (root / "media" / folder / "downloads" / "Altblatt.pdf").read_bytes() == pdf,
           "Deleting a download removed the file of a legacy entry")
    sql(f"UPDATE media SET deleted = 1 WHERE parentid = {item} AND type = 'file'")
    # The arrows of the gallery move a download among the downloads of the item, as the owner's rows only.
    upload(download_url, download_fields, "Zweitblatt.pdf", pdf)
    order = lambda: sql(f"SELECT url FROM media WHERE parentid = {item} AND type = 'download' AND deleted = 0 ORDER BY ordering, id").replace("\n", ",")
    second = int(sql(f"SELECT id FROM media WHERE parentid = {item} AND url = 'Zweitblatt.pdf' AND deleted = 0"))
    verify(order() == "Datenblatt-KW.pdf,Zweitblatt.pdf", "Unexpected download order: " + order())
    verify(save(f"/default/media/sort/id/{second}", {"direction": "up"})["ok"] and order() == "Zweitblatt.pdf,Datenblatt-KW.pdf", "The download was not moved up: " + order())
    verify(save(f"/default/media/sort/id/{second}", {"direction": "up"})["ok"] and order() == "Zweitblatt.pdf,Datenblatt-KW.pdf", "The first download moved further up: " + order())
    unsigned = fetch(f"/default/media/sort/id/{second}", "POST", "direction=down", headers={"Content-Type": "application/x-www-form-urlencoded", "X-Requested-With": "XMLHttpRequest"})[0]
    sql(f"INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES ({foreign_item}, 'items', 'item', 'download', 'Fremd', 'fremd.pdf', 1, {client_id + 100}), "
        f"({foreign_item}, 'items', 'item', 'download', 'Fremd 2', 'fremd2.pdf', 2, {client_id + 100})")
    foreign_media = int(sql("SELECT MAX(id) FROM media"))
    foreign_sorted = save(f"/default/media/sort/id/{foreign_media}", {"direction": "up"})
    foreign_renamed = save("/media/edit", {"id": str(foreign_media), "title": "Gekapert", "description": "", "target": "", "ordering": "1"})
    sql("CREATE TABLE permission_backup AS SELECT id, items FROM permission")
    sql("""UPDATE permission SET items = '{"item":["view"]}'""")
    try:
        read_only = save(f"/default/media/sort/id/{second}", {"direction": "down"})
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
        sql("DROP TABLE permission_backup")
    verify(unsigned == 403 and not foreign_sorted["ok"] and not foreign_renamed["ok"] and not read_only["ok"] and order() == "Zweitblatt.pdf,Datenblatt-KW.pdf"
           and sql(f"SELECT CONCAT(ordering, title) FROM media WHERE id = {foreign_media}") == "2Fremd 2", f"Refused sorting changed an order: {unsigned} {foreign_sorted} {foreign_renamed} {read_only}")
    checks += 1

    # A child tenant keeps the gallery of an item its parent shares with it: the media are stored for the owner and both
    # see them; with the view permission only nothing changes, and another tenant reaches neither the media nor files.
    parent = client_id + 300
    parent_folder = short(parent)
    sql(f"INSERT INTO client (id, parentid) VALUES ({parent}, 0)")
    sql(f"INSERT INTO item (catid, shopid, title, sku, clientid) VALUES (0, 0, 'Geteilt', 'SHARED-1', {parent})")
    shared_item = int(sql("SELECT MAX(id) FROM item"))
    user_id = sql("SELECT id FROM user WHERE admin = 1 ORDER BY id LIMIT 1")
    shared = lambda: sql(f"SELECT clientid, type, url, title, createdby FROM media WHERE parentid = {shared_item} AND deleted = 0 ORDER BY type, ordering, id").replace("\n", ",").replace("\t", " ")
    thumb = root / "cache/thumbs/media" / parent_folder / "images/Geteilt.png"
    sql(f"UPDATE client SET parentid = {parent} WHERE id = {client_id}")
    try:
        shared_upload, shared_fields = media_form("download", shared_item)
        verify(upload(shared_upload, shared_fields, "Geteilt A.pdf", pdf)[1].endswith(f"/items/item/edit/id/{shared_item}"), "The child's upload did not return to the shared item")
        upload(shared_upload, shared_fields, "Geteilt B.pdf", pdf)
        upload(*media_form("image", shared_item), "Geteilt.png", png)
        verify(shared() == f"{parent} download Geteilt-A.pdf Geteilt A.pdf {user_id},{parent} download Geteilt-B.pdf Geteilt B.pdf {user_id},{parent} image Geteilt.png Geteilt.png {user_id}"
               and (root / "media" / parent_folder / "downloads/Geteilt-A.pdf").read_bytes() == pdf and not (root / "media" / folder / "downloads/Geteilt-A.pdf").exists(),
               "The child's uploads are not the owner's media: " + shared())
        page = request(f"/items/item/edit/id/{shared_item}")
        verify(f'href="/media/{parent_folder}/downloads/Geteilt-A.pdf"' in page and f'src="/media/{parent_folder}/images/Geteilt.png"' in page, "The child does not see the owner's media")
        thumb.parent.mkdir(parents=True, exist_ok=True)
        thumb.write_bytes(png)
        verify(fetch(f"/media/{parent_folder}/images/Geteilt.png")[:2] == (200, png) and fetch(f"/cache/thumbs/media/{parent_folder}/images/Geteilt.png")[:2] == (200, png), "The child cannot read the shared picture")
        first_shared, second_shared = (int(value) for value in sql(f"SELECT id FROM media WHERE parentid = {shared_item} AND type = 'download' ORDER BY id").split())
        # A shared download takes the owner's languages, offered and kept alike; a language only the child has is refused.
        sql(f"INSERT INTO language (code, name, ordering, clientid) VALUES ('it_IT', 'Italiano', 1, {parent}), ('nl_NL', 'Nederlands', 9, {client_id})")
        page = request(f"/items/item/edit/id/{shared_item}")
        stated_shared = {"id": str(first_shared), "title": "Geteilt A", "description": "", "target": "", "ordering": "1", "doctype": "", "revision": "", "validfrom": "", "validuntil": ""}
        verify('<option value="it_IT">Italiano</option>' in page and 'value="nl_NL"' not in page and save("/media/edit", dict(stated_shared, language="it_IT"))["ok"]
               and not save("/media/edit", dict(stated_shared, language="nl_NL"))["ok"] and sql(f"SELECT language FROM media WHERE id = {first_shared}") == "it_IT",
               "A shared download does not take the owner's languages: " + sql(f"SELECT IFNULL(language, '-') FROM media WHERE id = {first_shared}"))
        # Other readers of the languages keep the tenant of their module: a new quote of the child takes the child's first language.
        request("/sales/quote/add", {}, expected=302)
        verify(sql(f"SELECT language FROM quote WHERE clientid = {client_id} ORDER BY id DESC LIMIT 1") == sql(f"SELECT code FROM language WHERE clientid = {client_id} AND deleted = 0 ORDER BY ordering LIMIT 1") != "it_IT",
               "A new quote does not take its own tenant's first language: " + sql(f"SELECT IFNULL(language, '-') FROM quote WHERE clientid = {client_id} ORDER BY id DESC LIMIT 1"))
        sql(f"DELETE FROM language WHERE code IN ('it_IT', 'nl_NL') AND clientid IN ({parent}, {client_id})")
        verify(save("/media/edit", {"id": str(first_shared), "title": "Geteilt A1", "description": "", "target": "", "ordering": "1"})["ok"]
               and save(f"/default/media/sort/id/{second_shared}", {"direction": "up"})["ok"] and shared().startswith(f"{parent} download Geteilt-B.pdf Geteilt B.pdf {user_id},{parent} download Geteilt-A.pdf Geteilt A1"),
               "The child cannot change the shared media: " + shared())
        # The owner's users see the child's uploads among the item's media.
        owner_session = subprocess.run([*php, "-r", session_script.replace("'clientid' => (int)$user['clientid']", f"'clientid' => {parent}").removeprefix("<?php\n")], cwd=root, text=True, capture_output=True, timeout=60)
        verify(owner_session.returncode == 0, owner_session.stderr or "Unable to create the owner's session")
        as_owner = {"Cookie": "PHPSESSID=" + json.loads(owner_session.stdout)["session_id"]}
        status, body, _ = fetch(f"/items/item/edit/id/{shared_item}", cookie=False, headers=as_owner)
        verify(status == 200 and f'href="/media/{parent_folder}/downloads/Geteilt-A.pdf"' in body.decode() and fetch(f"/media/{parent_folder}/downloads/Geteilt-B.pdf", cookie=False, headers=as_owner)[:2] == (200, pdf),
               f"The owner does not see the child's uploads: HTTP {status}")
        before = shared()
        sql("CREATE TABLE permission_backup AS SELECT id, items FROM permission")
        sql("""UPDATE permission SET items = '{"item":["view"]}'""")
        try:
            upload(shared_upload, shared_fields, "Nur lesen.pdf", pdf)
            viewer = [save("/media/edit", {"id": str(first_shared), "title": "Nur lesen", "description": "", "target": "", "ordering": "1"})["ok"],
                      save(f"/default/media/sort/id/{first_shared}", {"direction": "up"})["ok"],
                      fetch(f"/media/delete/id/{first_shared}/path/downloads", "POST", b"", headers={"X-DEWAWI-CSRF": csrf_token, "X-Requested-With": "XMLHttpRequest"})[0]]
        finally:
            sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
            sql("DROP TABLE permission_backup")
        verify(viewer == [False, False, 403] and shared() == before and not (root / "media" / parent_folder / "downloads/Nur-lesen.pdf").exists(), f"A child with the view permission changed the shared media: {viewer} {shared()}")
        deleted = json.loads(request(f"/media/delete/id/{second_shared}/path/downloads", {}, ajax=True))
        verify(deleted["ok"] and not (root / "media" / parent_folder / "downloads/Geteilt-B.pdf").exists() and "Geteilt-B.pdf" not in shared(), "The child cannot delete a shared download")
    finally:
        sql(f"UPDATE client SET parentid = 0 WHERE id = {client_id}")
    # Without the parent the same tenant is a foreign one: the shared item's media, files and thumbnail stay out of reach.
    before = shared()
    upload(shared_upload, shared_fields, "Fremd.pdf", pdf)
    foreign = [save("/media/edit", {"id": str(first_shared), "title": "Fremd", "description": "", "target": "", "ordering": "1"})["ok"],
               save(f"/default/media/sort/id/{first_shared}", {"direction": "down"})["ok"],
               fetch(f"/media/delete/id/{first_shared}/path/downloads", "POST", b"", headers={"X-DEWAWI-CSRF": csrf_token, "X-Requested-With": "XMLHttpRequest"})[0],
               fetch(f"/media/{parent_folder}/downloads/Geteilt-A.pdf")[0], fetch(f"/media/{parent_folder}/images/Geteilt.png")[0], fetch(f"/cache/thumbs/media/{parent_folder}/images/Geteilt.png")[0]]
    verify(foreign == [False, False, 403, 404, 404, 404] and shared() == before and not (root / "media" / folder / "downloads/Fremd.pdf").exists(), f"Another tenant reached the shared media: {foreign} {shared()}")
    checks += 1

    # Downloads of a shop category are kept in the folder the shop publishes them from, which item downloads share: a new
    # name never replaces an item's file, and a file stays while an item or a category uses it. A category download in
    # the old folder download/ is still linked from there unless downloads/ has a file of the name; deleting removes it.
    sql(f"INSERT INTO category (parentid, shopid, title, type, clientid, activated) VALUES (0, 0, 'Kategorie K', 'shop', {client_id}, 1)")
    category = int(sql("SELECT MAX(id) FROM category"))
    category_page = f"/admin/category/edit/id/{category}"
    category_upload, category_fields = media_form("download", page=category_page)
    verify(category_fields.get("path") == "downloads" and category_fields.get("admin") == "1", f"The category offers no download upload to downloads/: {category_fields}")
    status, target = upload(category_upload, category_fields, "Leitfaden K.pdf", pdf)
    upload(category_upload, category_fields, "Zweitblatt.pdf", b"%PDF-1.4\n% Kategorie\n%%EOF\n")
    category_files = lambda: sql(f"SELECT url FROM media WHERE module = 'shops' AND controller = 'category' AND parentid = {category} AND deleted = 0 ORDER BY id").replace("\n", ",")
    verify(status == 302 and target.endswith(category_page) and category_files() == "Leitfaden-K.pdf,Zweitblatt-1.pdf" and (root / "media" / folder / "downloads/Leitfaden-K.pdf").read_bytes() == pdf
           and (root / "media" / folder / "downloads/Zweitblatt.pdf").read_bytes() == pdf and not (root / "media" / folder / "download").exists(), f"The category download is not in downloads/: HTTP {status} {target} {category_files()}")
    legacy = root / "media" / folder / "download"
    legacy.mkdir()
    (legacy / "Alt-K.pdf").write_bytes(b"%PDF-1.4\n% alt\n%%EOF\n")
    (legacy / "Beide.pdf").write_bytes(b"%PDF-1.4\n% alt\n%%EOF\n")
    (root / "media" / folder / "downloads/Beide.pdf").write_bytes(pdf)
    # A name an old file in download/ still uses stays taken, so the old download keeps showing its own file.
    upload(category_upload, category_fields, "Alt K.pdf", pdf)
    newer = sql(f"SELECT CONCAT(id, ' ', url) FROM media WHERE module = 'shops' AND controller = 'category' AND parentid = {category} AND title = 'Alt K.pdf' AND deleted = 0").split()
    verify(newer[1:] == ["Alt-K-1.pdf"] and (root / "media" / folder / "downloads/Alt-K-1.pdf").read_bytes() == pdf and not (root / "media" / folder / "downloads/Alt-K.pdf").exists(),
           f"A new download took the name of an old file in download/: {newer}")
    verify(json.loads(request(f"/media/delete/id/{newer[0]}/path/downloads", {}, ajax=True))["ok"] and not (root / "media" / folder / "downloads/Alt-K-1.pdf").exists(), "The renamed download was not deleted")
    sql(f"INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES ({category}, 'shops', 'category', 'download', 'Alt K', 'Alt-K.pdf', 3, {client_id}), "
        f"({category}, 'shops', 'category', 'download', 'Beide', 'Beide.pdf', 4, {client_id}), ({category}, 'shops', 'category', 'download', 'Blatt des Artikels', 'Zweitblatt.pdf', 5, {client_id})")
    page = request(category_page)
    links = re.findall(r'href="(/media/[^"]+)" target="_blank" rel="noopener">', page)
    verify(links == [f"/media/{folder}/downloads/Leitfaden-K.pdf", f"/media/{folder}/downloads/Zweitblatt-1.pdf", f"/media/{folder}/download/Alt-K.pdf", f"/media/{folder}/downloads/Beide.pdf", f"/media/{folder}/downloads/Zweitblatt.pdf"],
           f"The category downloads are not linked from their folders: {links}")
    verify(fetch(f"/media/{folder}/download/Alt-K.pdf")[:2] == (200, b"%PDF-1.4\n% alt\n%%EOF\n"), "The old category download cannot be opened")
    category_id = lambda url: sql(f"SELECT id FROM media WHERE module = 'shops' AND controller = 'category' AND parentid = {category} AND url = '{url}' AND deleted = 0")
    removed = [json.loads(request(f"/media/delete/id/{category_id(url)}/path/downloads", {}, ajax=True))["ok"] for url in ["Alt-K.pdf", "Beide.pdf", "Zweitblatt.pdf"]]
    verify(removed == [True, True, True] and not (legacy / "Alt-K.pdf").exists() and not (root / "media" / folder / "downloads/Beide.pdf").exists() and (legacy / "Beide.pdf").exists()
           and (root / "media" / folder / "downloads/Zweitblatt.pdf").read_bytes() == pdf and category_files() == "Leitfaden-K.pdf,Zweitblatt-1.pdf", f"Deleting category downloads removed the wrong files: {removed}")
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

    # Bulk change from the item list: the dialog offers the tenant's brands and series, the preview writes nothing, the
    # apply writes exactly the preview, a later change refuses it, and only POST with the session token reaches it.
    first, second, variant = created("/items/item/add"), created("/items/item/add"), created("/items/item/add")
    sql(f"UPDATE item SET lifecycle = 'active', brandid = NULL, seriesid = NULL, title = CONCAT('Bulk ', id), sku = CONCAT('BULK-', id) WHERE id IN ({first}, {second}, {variant})")
    sql(f"UPDATE item SET parentid = {first} WHERE id = {variant}")
    bulk_state = lambda: sql(f"SELECT id, lifecycle, IFNULL(discontinuedate, '-'), IFNULL(brandid, '-'), IFNULL(seriesid, '-') FROM item WHERE id IN ({first}, {second}, {variant}) ORDER BY id")
    listing = request("/items/item/index?lifecycle=all")
    dialog = listing[listing.find('id="itemBulkEdit"'):]
    verify('data-action="bulkedit"' in listing and 'id="itemBulkEdit"' in listing and "/js/item-bulk.js?v=" in listing, "The item list lacks the bulk edit button, dialog or script")
    verify(re.search(r'name="bulk-brandid".*?<option value="' + str(brand) + r'"[^>]*>Nordwind</option>', dialog, re.S) and "Serie K" in dialog and ">Foreign<" not in dialog and ">unverändert<" in dialog, "The bulk edit fields lack the tenant's brands, series or the unchanged choice")
    # The refreshed list keeps the bulk edit; the item selection of other pages does not offer it.
    # The list refresh answers JSON: the list with the dialog in content, the toolbar with the button in toolbar.
    refreshed = json.loads(request("/items/item/search", {"lifecycle": "all", "context_action": "index"}, ajax=True))
    verify('data-action="bulkedit"' in refreshed["toolbar"] and 'id="itemBulkEdit"' in refreshed["content"] and 'name="bulk-brandid"' in refreshed["content"], "The refreshed item list loses the bulk edit")
    selection = json.loads(request("/items/item/search", {"lifecycle": "all", "context_action": "select", "parent": "x"}, ajax=True))
    verify(selection["content"] and 'data-action="bulkedit"' not in selection["toolbar"] + selection["content"] and 'id="itemBulkEdit"' not in selection["content"], "The refreshed item selection offers the bulk edit")
    page = request("/items/item/select")
    verify('data-action="apply"' in page or "dw-toolbar" in page, "The item selection page did not render")
    verify('data-action="bulkedit"' not in page and 'id="itemBulkEdit"' not in page, "The item selection offers the bulk edit")
    request("/items/item/bulkedit", expected=405)
    token, csrf_token = csrf_token, ""
    request("/items/item/bulkedit", {"step": "preview", "scope": "ids", "ids[]": str(first), "changes[lifecycle]": "archived"}, ajax=True, expected=403)
    csrf_token = token
    before = bulk_state()
    bulk = lambda values, expected=200: json.loads(request("/items/item/bulkedit", values, ajax=True, expected=expected))
    for values in [{"changes[lifecycle]": "retired"}, {"changes[brandid]": str(foreign)}, {"changes[discontinuedate]": f"31.02.{NEXT}"}, {}]:
        answer = bulk({"step": "preview", "scope": "ids", "ids[]": str(first), **values})
        verify(answer["ok"] is False and answer["message"] and "ITEMS_" not in answer["message"], f"Invalid bulk input accepted or untranslated: {values} {answer}")
    preview = bulk({"step": "preview", "scope": "ids", "ids[0]": str(first), "ids[1]": str(second), "ids[2]": str(variant),
        "changes[lifecycle]": "phasing_out", "changes[discontinuedate]": f"30.06.{NEXT}", "changes[brandid]": str(brand)})
    verify(preview["ok"] and preview["changed"] == 3 and preview["variants"] == 1 and preview["skipped"] == 0 and len(preview["token"]) == 64, f"Bulk preview counts: {preview}")
    first_row = next(row for row in preview["rows"] if row["sku"] == f"BULK-{first}")
    verify({"field": "Produktstatus", "old": "Aktiv", "new": "Auslaufend"} in first_row["changes"] and {"field": "Marke", "old": "- keine -", "new": "Nordwind"} in first_row["changes"]
        and {"field": "Auslaufdatum", "old": "- keine -", "new": f"30.06.{NEXT}"} in first_row["changes"] and first_row["variants"] == 1, f"Bulk preview row: {first_row}")
    verify(not any(change["field"] == "Marke" for row in preview["rows"] if row["sku"] == f"BULK-{variant}" for change in row["changes"]), "The variant gets a brand of its own")
    verify("3 Artikel werden geändert" in preview["summary"] and bulk_state() == before, "The bulk preview wrote data or lacks its summary: " + preview["summary"])
    applied = bulk({"step": "apply", "token": preview["token"]})
    verify(applied["ok"] and applied["changed"] == 3 and "3 Artikel geändert" in applied["message"], f"Bulk apply: {applied}")
    verify(bulk_state() == "\n".join(f"{i}\tphasing_out\t{NEXT}-06-30\t{brand}\t-" for i in [first, second, variant]), "Bulk apply stored: " + bulk_state())
    verify(sql(f"SELECT COUNT(*) FROM itemlifecyclelog WHERE itemid IN ({first}, {second}, {variant}) AND source = 'bulk' AND previous = 'active' AND lifecycle = 'phasing_out'") == "3", "Bulk status changes are not logged")
    verify(bulk({"step": "apply", "token": preview["token"]})["ok"] is False, "A bulk preview applies twice")
    # Purchase and sales approval in bulk: allowed or blocked per item, shown in words; nothing else changes.
    verify(re.search(r'name="bulk-salesenabled".*?<option value="allow"[^>]*>Erlaubt</option>.*?<option value="0"[^>]*>Gesperrt</option>', dialog, re.S) and 'name="bulk-purchaseenabled"' in dialog, "The bulk edit lacks the approvals")
    preview = bulk({"step": "preview", "scope": "ids", "ids[0]": str(first), "ids[1]": str(variant), "changes[salesenabled]": "0"})
    verify(preview["ok"] and preview["changed"] == 2 and preview["variants"] == 0 and all({"field": "Verkaufsfreigabe", "old": "Erlaubt", "new": "Gesperrt"} in row["changes"] for row in preview["rows"]), f"Bulk approval preview: {preview}")
    state_before = bulk_state()
    verify(bulk({"step": "apply", "token": preview["token"]})["ok"] and sql(f"SELECT IFNULL(salesenabled, '-') FROM item WHERE id IN ({first}, {second}, {variant}) ORDER BY id") == "0\n-\n0" and bulk_state() == state_before, "Bulk approval stored: " + sql(f"SELECT id, salesenabled FROM item WHERE id IN ({first}, {second}, {variant})"))
    preview = bulk({"step": "preview", "scope": "ids", "ids[0]": str(first), "ids[1]": str(variant), "changes[salesenabled]": "allow"})
    verify(bulk({"step": "apply", "token": preview["token"]})["ok"] and sql(f"SELECT COUNT(*) FROM item WHERE id IN ({first}, {variant}) AND salesenabled IS NULL") == "2", "Allowing again in bulk")
    # The technical product group in bulk and as list filter: only the tenant's active technical groups are offered and
    # accepted, each variant gets the group of its own, and the filter finds items of a group or without one.
    sql(f"INSERT INTO category (title, type, parentid, shopid, activated, clientid) VALUES ('Schraubenverdichter', 'technical', 0, 0, 1, {client_id})")
    bulk_group = sql(f"SELECT MAX(id) FROM category WHERE title = 'Schraubenverdichter' AND clientid = {client_id}")
    listing = request("/items/item/index?lifecycle=all")
    dialog = listing[listing.find('id="itemBulkEdit"'):]
    groups_offered = next(iter(re.findall(r'<select[^>]*name="bulk-techgroupid".*?</select>', dialog, re.S)), "")
    verify(re.search(r'<option value="' + bulk_group + r'"[^>]*>Schraubenverdichter</option>', groups_offered) and "Fremdgruppe" not in groups_offered and "Serie K" not in groups_offered and ">unverändert<" in groups_offered, "The bulk edit does not offer only the tenant's technical groups: " + groups_offered)
    group_filter = next(iter(re.findall(r'<select[^>]*name="techgroupid".*?</select>', listing, re.S)), "")
    verify(">Alle technischen Produktgruppen<" in group_filter and ">Ohne technische Produktgruppe<" in group_filter and ">Schraubenverdichter<" in group_filter and "Fremdgruppe" not in group_filter, "The item list lacks the technical group filter: " + group_filter)
    group_state = lambda: sql(f"SELECT IFNULL(techgroupid, '-') FROM item WHERE id IN ({first}, {second}, {variant}) ORDER BY id")
    for value in [foreign_group, str(series), "999999"]:
        answer = bulk({"step": "preview", "scope": "ids", "ids[]": str(first), "changes[techgroupid]": value})
        verify(answer["ok"] is False and "ITEMS_" not in answer["message"] and group_state() == "-\n-\n-", f"An invalid technical group was accepted in bulk: {value} {answer}")
    preview = bulk({"step": "preview", "scope": "filter", "filter[keyword]": "BULK-", "filter[lifecycle]": "all", "filter[techgroupid]": "none", "changes[techgroupid]": bulk_group})
    verify(preview["ok"] and preview["changed"] == 3 and preview["variants"] == 0 and all({"field": "Technische Produktgruppe", "old": "- keine -", "new": "Schraubenverdichter"} in row["changes"] for row in preview["rows"]) and group_state() == "-\n-\n-", "Bulk group preview: " + json.dumps(preview, ensure_ascii=False))
    state_before = bulk_state()
    verify(bulk({"step": "apply", "token": preview["token"]})["ok"] and group_state() == "\n".join([bulk_group] * 3) and bulk_state() == state_before, "Bulk group stored: " + group_state())
    in_group = request(f"/items/item/index?lifecycle=all&techgroupid={bulk_group}")
    verify(all(f'/items/item/edit/id/{i}"' in in_group for i in [first, second, variant]) and f'/items/item/edit/id/{first}"' not in request("/items/item/index?lifecycle=all&techgroupid=none"), "The technical group filter does not find the items")
    verify(f'/items/item/edit/id/{first}"' not in request(f"/items/item/index?lifecycle=all&techgroupid={foreign_group}"), "The filter by a foreign group finds items")
    preview = bulk({"step": "preview", "scope": "ids", "ids[0]": str(first), "ids[1]": str(second), "ids[2]": str(variant), "changes[techgroupid]": "0"})
    verify(bulk({"step": "apply", "token": preview["token"]})["ok"] and group_state() == "-\n-\n-", "Removing the technical group in bulk: " + group_state())
    # The usual supplier in bulk: a contact of the tenant, found by the contact search; items without it as supplier get a
    # row without price, a foreign contact is refused, and the items themselves stay unchanged.
    verify(re.search(r'<form class="dw-field dw-field--col-12" data-autosave="false" data-item-bulk-supplier>.*?name="bulk-supplier".*?data-autocomplete-source="/contacts/contact/suggest"', dialog, re.S), "The bulk edit lacks the usual supplier")
    own, foreign = sql(f"SELECT id FROM contact WHERE contactid = 9201 AND clientid = {client_id}"), sql("SELECT id FROM contact WHERE contactid = 9202")
    verify(bulk({"step": "preview", "scope": "ids", "ids[]": str(first), "changes[supplier]": foreign})["ok"] is False and sql(f"SELECT COUNT(*) FROM itemsupplier WHERE itemid = {first}") == "0", "A foreign contact became a supplier in bulk")
    state_before = sql(f"SELECT * FROM item WHERE id IN ({first}, {second}) ORDER BY id")
    preview = bulk({"step": "preview", "scope": "ids", "ids[0]": str(first), "ids[1]": str(second), "changes[supplier]": own})
    verify(preview["ok"] and "2 Artikel erhalten den Lieferanten neu" in preview["summary"] and all({"field": "Standardlieferant", "old": "- keine -", "new": "9201 · Werk Nord"} in row["changes"] for row in preview["rows"]), "Bulk supplier preview: " + json.dumps(preview, ensure_ascii=False))
    applied = bulk({"step": "apply", "token": preview["token"]})
    verify(applied["ok"] and "2 Artikel haben den Lieferanten neu erhalten" in applied["message"]
        and sql(f"SELECT CONCAT(itemid, ':', isdefault, ':', IFNULL(cost, '-'), ':', IFNULL(suppliersku, '-')) FROM itemsupplier WHERE contactid = {own} AND deleted = 0 ORDER BY itemid") == f"{first}:1:-:-\n{second}:1:-:-"
        and sql(f"SELECT * FROM item WHERE id IN ({first}, {second}) ORDER BY id") == state_before, "Bulk supplier stored: " + applied["message"])
    # A change after the preview refuses the plan with 409; nothing is written.
    preview = bulk({"step": "preview", "scope": "filter", "filter[keyword]": "BULK-", "filter[lifecycle]": "all", "changes[seriesid]": str(series)})
    verify(preview["ok"] and preview["changed"] == 2 and preview["skipped"] == 1, f"Bulk preview of all filter matches: {preview}")
    sql(f"UPDATE item SET seriesid = {series} WHERE id = {second}")
    refused = bulk({"step": "apply", "token": preview["token"]}, expected=409)
    verify(refused["ok"] is False and "seit der Vorschau" in refused["message"] and sql(f"SELECT IFNULL(seriesid, '-') FROM item WHERE id = {first}") == "-", f"A changed item did not refuse the bulk plan: {refused}")
    sql(f"UPDATE item SET seriesid = NULL WHERE id = {second}")
    # Without the permission to edit items there is no button, no dialog and no bulk change.
    sql("CREATE TABLE permission_backup AS SELECT id, items FROM permission")
    sql("""UPDATE permission SET items = '{"item":["view"]}'""")
    try:
        listing = request("/items/item/index?lifecycle=all")
        denied = request("/items/item/bulkedit", {"step": "preview", "scope": "ids", "ids[]": str(first), "changes[lifecycle]": "archived"}, ajax=True, expected=None)
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
        sql("DROP TABLE permission_backup")
    verify('data-action="bulkedit"' not in listing and 'id="itemBulkEdit"' not in listing and '"ok":true' not in denied, "Bulk edit is offered or works without the edit permission")
    checks += 1

    # Item relations on the edit page: only POST with the session token adds, confirms and removes; refused entries
    # write nothing and say why; the successor names the item it follows on; the view permission changes nothing.
    old_item, new_item, part_item = created("/items/item/add"), created("/items/item/add"), created("/items/item/add")
    sql(f"UPDATE item SET sku = CONCAT('REL-', id), title = CONCAT('Relation ', id) WHERE id IN ({old_item}, {new_item}, {part_item})")
    relation_state = lambda: sql(f"SELECT CONCAT_WS(',', itemid, relateditemid, type, approved, IF(approvedby IS NULL, '-', 'u'), deleted) FROM itemrelation WHERE clientid = (SELECT clientid FROM item WHERE id = {old_item}) AND ({old_item} IN (itemid, relateditemid) OR {new_item} IN (itemid, relateditemid) OR {part_item} IN (itemid, relateditemid)) ORDER BY id")
    page = request(f"/items/item/edit/id/{old_item}")
    verify('href="#tabrelations"' in page and "Noch keine Beziehungen." in page and 'data-autocomplete-source="/items/item/suggest"' in page and 'data-autosave="false"' in page, "The relations tab is missing")
    relation_url = f"/items/item/relation/id/{old_item}"
    request(relation_url, expected=405)
    token, csrf_token = csrf_token, ""
    request(relation_url, {"step": "add", "type": "successor", "relateditemid": str(new_item)}, expected=403)
    csrf_token = token
    verify(relation_state() == "", "A relation was written without POST and token: " + relation_state())
    request(relation_url, {"step": "add", "type": "successor", "relateditemid": str(new_item), "note": "<b>gleich</b>"}, expected=302)
    relation = sql(f"SELECT id FROM itemrelation WHERE itemid = {old_item} AND relateditemid = {new_item}")
    verify(relation_state() == f"{old_item},{new_item},successor,0,-,0", "The added relation: " + relation_state())
    page = request(f"/items/item/edit/id/{old_item}")
    verify(f"REL-{new_item}" in page and "nicht bestätigt" in page and "&lt;b&gt;gleich&lt;/b&gt;" in page and "<b>gleich</b>" not in page, "The relations tab does not show the new relation escaped")
    request(relation_url, {"step": "confirm", "relation": relation}, expected=302)
    verify(relation_state() == f"{old_item},{new_item},successor,1,u,0", "The confirmed relation: " + relation_state())
    successor_page = request(f"/items/item/edit/id/{new_item}")
    verify("Nachfolger von:" in successor_page and f"REL-{old_item}" in successor_page, "The successor does not name the item it follows on")
    # Refused entries: no item chosen, a circle, a relation of another item through this item's address.
    for path, values, message in [
        (relation_url, {"step": "add", "type": "successor", "relateditemid": ""}, "Bitte den Artikel aus den Vorschlägen auswählen."),
        (f"/items/item/relation/id/{new_item}", {"step": "add", "type": "successor", "relateditemid": str(old_item)}, "das ergäbe einen Kreis"),
        (f"/items/item/relation/id/{new_item}", {"step": "remove", "relation": relation}, "Die Beziehung gibt es nicht mehr."),
        (relation_url, {"step": "bogus"}, "Die Beziehung konnte nicht gespeichert werden."),
        (relation_url, {"step": "add", "type": "successor", "relateditemid[]": str(new_item)}, "Bitte den Artikel aus den Vorschlägen auswählen."),
    ]:
        request(path, values, expected=302)
        verify(location.endswith(path.replace("/relation/", "/edit/")) and message in request(path.replace("/relation/", "/edit/")), f"Refused relation {values} lacks its message or returns elsewhere: {location}")
        verify(relation_state() == f"{old_item},{new_item},successor,1,u,0", f"A refused relation changed data: {values}: " + relation_state())
    request(relation_url, {"step": "remove", "relation": relation}, expected=302)
    verify(relation_state() == f"{old_item},{new_item},successor,0,-,1", "The removed relation: " + relation_state())
    sql("CREATE TABLE permission_backup AS SELECT id, items FROM permission")
    sql("""UPDATE permission SET items = '{"item":["view"]}'""")
    try:
        viewed = request(f"/items/item/edit/id/{old_item}", expected=None)
        request(relation_url, {"step": "add", "type": "accessory", "relateditemid": str(part_item)}, expected=None)
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
        sql("DROP TABLE permission_backup")
    verify(relation_state() == f"{old_item},{new_item},successor,0,-,1" and "Beziehung hinzufügen" not in viewed, "Relations change or offer changes with the view permission only")
    checks += 1

    # Former and other numbers on the relations tab: POST with the token adds and removes them, refused entries write
    # nothing and say why; the item list and the picker find the item by an exact number, the picker with a hint.
    alias_state = lambda: sql(f"SELECT CONCAT_WS(',', itemid, type, value, deleted) FROM itemalias WHERE itemid IN ({old_item}, {new_item}) ORDER BY id")
    page = request(f"/items/item/edit/id/{old_item}")
    verify("Frühere und weitere Nummern" in page and "Keine weiteren Nummern." in page and 'name="aliastype"' in page, "The alias section is missing")
    request(relation_url, {"step": "aliasadd", "aliastype": "sku", "value": " AB-77/1 ", "source": "<i>Liste</i>"}, expected=302)
    verify(alias_state() == f"{old_item},sku,AB-77/1,0", "The added alias: " + alias_state())
    page = request(f"/items/item/edit/id/{old_item}")
    verify("AB-77/1" in page and "Frühere Artikelnummer" in page and "&lt;i&gt;Liste&lt;/i&gt;" in page and "<i>Liste</i>" not in page, "The alias section does not show the alias escaped")
    alias = sql("SELECT id FROM itemalias WHERE value = 'AB-77/1'")
    for values, message in [
        ({"step": "aliasadd", "aliastype": "gtin", "value": "4006381333932"}, "ihre Prüfziffer stimmt nicht"),
        ({"step": "aliasadd", "aliastype": "sku", "value": "AB-77/1"}, "schon eingetragen"),
        ({"step": "aliasadd", "aliastype": "sku", "value": f"REL-{old_item}"}, "aktuelle Nummer des Artikels"),
        ({"step": "aliasadd", "aliastype": "bogus", "value": "X"}, "Die Nummer konnte nicht gespeichert werden."),
        ({"step": "aliasadd", "aliastype": "sku", "value": "  "}, "Bitte eine Nummer oder Bezeichnung eingeben."),
    ]:
        request(relation_url, values, expected=302)
        verify(message in request(f"/items/item/edit/id/{old_item}") and alias_state() == f"{old_item},sku,AB-77/1,0", f"Refused alias {values}: " + alias_state())
    request(f"/items/item/relation/id/{new_item}", {"step": "aliasremove", "alias": alias}, expected=302)
    verify("Diese Nummer gibt es nicht mehr." in request(f"/items/item/edit/id/{new_item}") and alias_state() == f"{old_item},sku,AB-77/1,0", "An alias was removed through another item")
    verify(f'/items/item/edit/id/{old_item}"' in request("/items/item/index?lifecycle=all&keyword=" + url_quote("AB-77/1")), "The item list does not find the item by its former number")
    verify(f'/items/item/edit/id/{old_item}"' not in request("/items/item/index?lifecycle=all&keyword=" + url_quote("AB-77/2")), "The item list finds a former number that differs")
    suggested = json.loads(request("/items/item/suggest?q=" + url_quote("AB-77/1"), ajax=True))["items"]
    verify(suggested and suggested[0]["id"] == old_item and suggested[0]["subtitle"].startswith("frühere Nummer AB-77/1"), f"The picker does not offer the item by its former number first: {suggested}")
    verify(sql(f"SELECT sku FROM item WHERE id = {old_item}") == f"REL-{old_item}", "An alias changed the item number")
    request(relation_url, {"step": "aliasremove", "alias": alias}, expected=302)
    verify(alias_state() == f"{old_item},sku,AB-77/1,1", "The removed alias: " + alias_state())
    verify(f'/items/item/edit/id/{old_item}"' not in request("/items/item/index?lifecycle=all&keyword=" + url_quote("AB-77/1")), "A removed alias still finds the item")
    checks += 1

    # Suppliers on their own tab: POST with the token adds them, marks the usual one and removes them; refused entries
    # write nothing and say why; values are shown escaped. Without the purchase price right the tab and its actions are
    # missing, without the right to view contacts the supplier is not named.
    supplier_state = lambda: sql(f"SELECT IFNULL(GROUP_CONCAT(CONCAT_WS(',', contactid, IFNULL(suppliersku, '-'), isdefault, IFNULL(cost, '-'), IFNULL(currency, '-'), deleted) ORDER BY id SEPARATOR ';'), '') FROM itemsupplier WHERE itemid = {old_item}")
    page = request(f"/items/item/edit/id/{old_item}")
    verify('data-section="suppliers"' in page and "Noch kein Lieferant hinterlegt." in page and 'name="suppliersearch"' in page, "The suppliers tab is missing")
    request(relation_url, {"step": "supplieradd", "contactid": str(plant), "suppliersku": "<b>L-1</b>", "cost": "12,50", "currency": "EUR", "notes": "<i>Rahmen</i>", "isdefault": "1"}, expected=302)
    verify(supplier_state() == f"{plant},<b>L-1</b>,1,12.5000,EUR,0", "The added supplier: " + supplier_state())
    page = request(f"/items/item/edit/id/{old_item}")
    verify("9201 · Werk Nord" in page and "&lt;b&gt;L-1&lt;/b&gt;" in page and "<b>L-1</b>" not in page and "&lt;i&gt;Rahmen&lt;/i&gt;" in page and "12,50 EUR" in page and "Standardlieferant" in page, "The supplier is not shown escaped")
    for values, message in [
        ({"contactid": str(foreign_plant)}, "kann für diesen Artikel nicht verwendet werden"), ({"contactid": str(removed_plant)}, "kann für diesen Artikel nicht verwendet werden"),
        ({"contactid": "", "suppliersearch": "Werk Nord"}, "aus der Vorschlagsliste"), ({"contactid": str(plant), "cost": "5", "currency": ""}, "braucht eine Währung"),
        ({"contactid": str(plant), "cost": "-1", "currency": "EUR"}, "als Zahl ab 0"),
    ]:
        request(relation_url, {"step": "supplieradd", **values}, expected=302)
        verify(message in request(f"/items/item/edit/id/{old_item}") and supplier_state() == f"{plant},<b>L-1</b>,1,12.5000,EUR,0", f"Refused supplier {values}: " + supplier_state())
    supplier = sql(f"SELECT id FROM itemsupplier WHERE itemid = {old_item}")
    request(f"/items/item/relation/id/{new_item}", {"step": "supplierremove", "supplier": supplier}, expected=302)
    verify("Der Lieferanteneintrag wurde nicht gefunden." in request(f"/items/item/edit/id/{new_item}") and supplier_state() == f"{plant},<b>L-1</b>,1,12.5000,EUR,0", "A supplier was removed through another item")
    request(relation_url, {"step": "supplieradd", "contactid": str(plant), "isdefault": "1"}, expected=302)
    second_supplier = sql(f"SELECT MAX(id) FROM itemsupplier WHERE itemid = {old_item}")
    request(relation_url, {"step": "supplierdefault", "supplier": supplier}, expected=302)
    verify(supplier_state() == f"{plant},<b>L-1</b>,1,12.5000,EUR,0;{plant},-,0,-,-,0", "The usual supplier did not move: " + supplier_state())
    sql("CREATE TABLE permission_backup AS SELECT id, items, contacts FROM permission")
    try:
        sql("UPDATE permission SET contacts = '{}'")
        unnamed = request(f"/items/item/edit/id/{old_item}")
        sql("""UPDATE permission SET contacts = '{"contact":["view"]}', items = '{"item":["view","edit"],"purchaseprice":[]}'""")
        hidden = request(f"/items/item/edit/id/{old_item}")
        refused_add = request(relation_url, {"step": "supplieradd", "contactid": str(plant)}, expected=None)
        refused_remove = request(relation_url, {"step": "supplierremove", "supplier": supplier}, expected=None)
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items, p.contacts = b.contacts")
        sql("DROP TABLE permission_backup")
    verify("Werk Nord" not in unnamed and "Lieferant nur mit dem Recht sichtbar" in unnamed and 'name="suppliersearch"' not in unnamed and "&lt;b&gt;L-1&lt;/b&gt;" in unnamed, "Without the contacts right the supplier is named or offered")
    verify('data-section="suppliers"' not in hidden and "&lt;b&gt;L-1" not in hidden and "Rahmen" not in hidden and supplier_state().count(";") == 1 and ",1," in supplier_state(), "Without the purchase price right suppliers are shown or changed: " + supplier_state())
    request(relation_url, {"step": "supplierremove", "supplier": second_supplier}, expected=302)
    verify(supplier_state() == f"{plant},<b>L-1</b>,1,12.5000,EUR,0;{plant},-,0,-,-,1", "The removed supplier: " + supplier_state())
    # A supplier row is changed in place through its filled form, by the same rules as when it is added; a row of another
    # item or tenant, invalid values and a change without the right to edit purchase prices write nothing.
    page = request(f"/items/item/edit/id/{old_item}")
    verify(f'aria-controls="item-supplier-edit-{supplier}"' in page and re.search(rf'<form[^>]*id="item-supplier-edit-{supplier}"[^>]*hidden>', page) and 'value="&lt;b&gt;L-1&lt;/b&gt;"' in page
        and 'value="12,50"' in page and f'aria-controls="item-supplier-edit-{second_supplier}"' not in page, "The supplier row lacks its filled change form")
    changed = lambda: sql(f"SELECT CONCAT_WS(',', contactid, suppliersku, isdefault, cost, currency, minorderqty, deliverydays, validfrom, validuntil, notes, deleted) FROM itemsupplier WHERE id = {supplier}")
    request(relation_url, {"step": "supplierupdate", "supplier": supplier, "contactid": str(plant), "suppliersku": "L-2", "cost": "14,75", "currency": "EUR", "minorderqty": "10", "deliverydays": "5",
        "validfrom": "01.01.2027", "validuntil": "31.12.2027", "notes": "Neu", "isdefault": "1"}, expected=302)
    verify(changed() == f"{plant},L-2,1,14.7500,EUR,10.0000,5,2027-01-01,2027-12-31,Neu,0", "The changed supplier: " + changed())
    page = request(f"/items/item/edit/id/{old_item}")
    verify("14,75 EUR" in page and 'value="01.01.2027"' in page and 'value="14,75"' in page, "The changed supplier is not shown")
    sql(f"INSERT INTO itemsupplier (clientid, itemid, contactid, isdefault, created, createdby, modifiedby, deleted) VALUES ({client_id + 100}, {foreign_item}, {plant}, 0, NOW(), 0, 0, 0)")
    foreign_supplier = sql("SELECT MAX(id) FROM itemsupplier")
    for target, row, values, message in [
        (new_item, supplier, {}, "Der Lieferanteneintrag wurde nicht gefunden."), (old_item, foreign_supplier, {}, "Der Lieferanteneintrag wurde nicht gefunden."),
        (old_item, supplier, {"cost": "-1"}, "als Zahl ab 0"), (old_item, supplier, {"contactid": str(foreign_plant)}, "kann für diesen Artikel nicht verwendet werden"),
        (old_item, supplier, {"validfrom": "31.12.2027", "validuntil": "01.01.2027"}, "Das Ende der Gültigkeit liegt vor ihrem Beginn."),
    ]:
        request(f"/items/item/relation/id/{target}", {"step": "supplierupdate", "supplier": row, "contactid": str(plant), "cost": "1", "currency": "EUR", **values}, expected=302)
        verify(message in request(f"/items/item/edit/id/{target}") and changed().startswith(f"{plant},L-2,1,14.7500") and sql(f"SELECT IFNULL(cost, '-') FROM itemsupplier WHERE id = {foreign_supplier}") == "-",
            f"Refused supplier change {values}: " + changed())
    sql(f"DELETE FROM itemsupplier WHERE id = {foreign_supplier}")
    sql("CREATE TABLE permission_backup AS SELECT id, items FROM permission")
    try:
        sql("""UPDATE permission SET items = '{"item":["view","edit"],"purchaseprice":["view"]}'""")
        readonly = request(f"/items/item/edit/id/{old_item}")
        request(relation_url, {"step": "supplierupdate", "supplier": supplier, "contactid": str(plant), "cost": "1", "currency": "EUR"}, expected=None)
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
        sql("DROP TABLE permission_backup")
    verify("data-item-supplier-edit" not in readonly and "14,75 EUR" in readonly and changed().startswith(f"{plant},L-2,1,14.7500"), "Without the right to edit purchase prices a supplier is offered for change or changed: " + changed())

    # Supplier terms below the suppliers: for all items of a supplier or for the item's brand, the brand taken from the item;
    # shown escaped, refused entries say why, and a term is removed only through an item it applies to.
    sql(f"UPDATE item SET brandid = {brand} WHERE id = {old_item}")
    brand_name = sql(f"SELECT name FROM brand WHERE id = {brand}")
    terms_state = lambda: sql(f"SELECT IFNULL(GROUP_CONCAT(CONCAT_WS(',', contactid, IFNULL(brandid, '-'), IFNULL(manufacturerid, '-'), IFNULL(catid, '-'), type, value, IFNULL(currency, '-'), deleted) ORDER BY id SEPARATOR ';'), '') FROM supplierterms WHERE contactid = {plant}")
    page = request(f"/items/item/edit/id/{old_item}")
    verify("Konditionen der Lieferanten" in page and "Für diesen Artikel gilt noch keine Kondition." in page and f'<option value="brand">Marke {brand_name}</option>' in page and '<option value="manufacturer">' not in page, "The terms block is missing")
    request(relation_url, {"step": "termsadd", "contactid": str(plant), "scope": "brand", "type": "discount", "value": "12,5", "currency": "EUR", "notes": "<i>Jahr</i>"}, expected=302)
    request(relation_url, {"step": "termsadd", "contactid": str(plant), "scope": "all", "type": "net", "value": "99", "currency": "EUR"}, expected=302)
    verify(terms_state() == f"{plant},{brand},-,-,discount,12.5000,-,0;{plant},-,-,-,net,99.0000,EUR,0", "Stored terms: " + terms_state())
    page = request(f"/items/item/edit/id/{old_item}")
    verify(f"Marke {brand_name}" in page and "12,50 % Rabatt auf den Listenpreis" in page and "Nettopreis 99,00 EUR" in page and "Alle Artikel des Lieferanten" in page and "&lt;i&gt;Jahr&lt;/i&gt;" in page and "<i>Jahr</i>" not in page, "The terms are not shown escaped")
    for values, message in [
        ({"contactid": str(foreign_plant)}, "einen Lieferanten dieses Artikels"), ({"scope": "manufacturer"}, "wofür die Kondition gilt"), ({"value": "150"}, "über 0 bis 100"),
        ({"type": "net", "currency": "XYZ"}, "für den Nettopreis eine Währung"),
    ]:
        request(relation_url, {"step": "termsadd", "contactid": str(plant), "scope": "all", "type": "discount", "value": "5", "currency": "EUR", **values}, expected=302)
        verify(message in request(f"/items/item/edit/id/{old_item}") and terms_state().count(";") == 1, f"Refused terms {values}: " + terms_state())
    # A term is changed in place through its filled form by the rules of adding it, for every item it applies to; the scope
    # target again comes from the item. A term of another item or tenant and invalid values write nothing.
    brand_terms = sql(f"SELECT MIN(id) FROM supplierterms WHERE contactid = {plant} AND deleted = 0")
    page = request(f"/items/item/edit/id/{old_item}")
    verify(f'aria-controls="item-terms-edit-{brand_terms}"' in page and re.search(rf'<form[^>]*id="item-terms-edit-{brand_terms}"[^>]*hidden>', page) and '<option value="brand" selected>' in page
        and 'value="12,50"' in page and 'value="&lt;i&gt;Jahr&lt;/i&gt;"' in page and "Die Änderung gilt für alle Artikel, für die diese Kondition gilt." in page, "The term lacks its filled change form")
    request(relation_url, {"step": "termsupdate", "terms": brand_terms, "contactid": str(plant), "scope": "all", "type": "discount", "value": "15", "currency": "EUR", "validfrom": "01.01.2027", "notes": "Neu"}, expected=302)
    verify(terms_state() == f"{plant},-,-,-,discount,15.0000,-,0;{plant},-,-,-,net,99.0000,EUR,0" and sql(f"SELECT CONCAT_WS(',', validfrom, notes) FROM supplierterms WHERE id = {brand_terms}") == "2027-01-01,Neu", "The changed term: " + terms_state())
    request(relation_url, {"step": "termsupdate", "terms": brand_terms, "contactid": str(plant), "scope": "brand", "type": "discount", "value": "12,5", "currency": "EUR", "notes": "<i>Jahr</i>"}, expected=302)
    verify(terms_state() == f"{plant},{brand},-,-,discount,12.5000,-,0;{plant},-,-,-,net,99.0000,EUR,0", "The term did not take the item's brand again: " + terms_state())
    sql(f"INSERT INTO supplierterms (clientid, contactid, type, value, created, createdby, modifiedby, deleted) VALUES ({client_id + 100}, {plant}, 'discount', 3, NOW(), 0, 0, 0)")
    foreign_terms = sql("SELECT MAX(id) FROM supplierterms")
    before = terms_state()
    for target, row, values, message in [
        (new_item, brand_terms, {}, "Die Kondition wurde nicht gefunden."), (old_item, foreign_terms, {}, "Die Kondition wurde nicht gefunden."),
        (old_item, brand_terms, {"value": "150"}, "über 0 bis 100"), (old_item, brand_terms, {"scope": "manufacturer"}, "wofür die Kondition gilt"),
        (old_item, brand_terms, {"contactid": str(foreign_plant)}, "einen Lieferanten dieses Artikels"),
    ]:
        request(f"/items/item/relation/id/{target}", {"step": "termsupdate", "terms": row, "contactid": str(plant), "scope": "all", "type": "discount", "value": "5", "currency": "EUR", **values}, expected=302)
        verify(message in request(f"/items/item/edit/id/{target}") and terms_state() == before and sql(f"SELECT value FROM supplierterms WHERE id = {foreign_terms}") == "3.0000", f"Refused term change {values}: " + terms_state())
    sql(f"DELETE FROM supplierterms WHERE id = {foreign_terms}")
    first_terms = sql(f"SELECT MIN(id) FROM supplierterms WHERE contactid = {plant}")
    request(f"/items/item/relation/id/{new_item}", {"step": "termsremove", "terms": first_terms}, expected=302)
    verify("Die Kondition wurde nicht gefunden." in request(f"/items/item/edit/id/{new_item}") and sql(f"SELECT COUNT(*) FROM supplierterms WHERE contactid = {plant} AND deleted = 1") == "0", "A term was removed through an item without that supplier")
    sql("UPDATE supplierterms SET deleted = 1 WHERE contactid = %d AND deleted = 0" % plant)
    checks += 1

    # Purchase prices: the entry "purchaseprice" of the item permissions. Without it the item rights apply as before; the
    # first change on the user's permission tab stores it, and an empty entry grants nothing. Without viewing, cost and
    # margin are missing from the form, the row data, the check filter and the export; without editing they are read-only,
    # and neither a save nor a bulk change writes them. A new user gets no purchase prices; another tenant's item stays out.
    priced = created("/items/item/add")
    request(f"/items/item/edit/id/{priced}")
    verify(save(f"/items/item/edit/id/{priced}", {"cost": "40,00", "price": "30,00"})["ok"], "Saving the purchase price failed")
    cost = lambda: sql(f"SELECT CONCAT_WS(',', cost, price) FROM item WHERE id = {priced}")
    verify(cost() == "40.0000,30.0000", "The purchase price was not stored: " + cost())
    admin_id = sql("SELECT id FROM user WHERE admin = 1 AND activated = 1 AND deleted = 0 ORDER BY id LIMIT 1")
    permission_id = sql(f"SELECT id FROM permission WHERE userid = {admin_id} AND deleted = 0")
    rights = lambda user=admin_id: json.loads(sql(f"SELECT items FROM permission WHERE userid = {user} AND deleted = 0"))
    toggle = lambda name, value: save(f"/admin/permission/edit/id/{permission_id}", {f"items__purchaseprice__{name}": value})
    export = lambda: request("/items/item/productexport", {"profile": "prices", "format": "jsonl", "scope": "ids", "ids[]": str(priced)})
    def legacy_routes(state):
        # The older edit pages of attributes, options and inventory neither change nor show purchase prices, whatever the
        # right: they are removed (VM-04, VM-44) and answer as missing, also to a saving request with the page token. The
        # attribute and option controllers keep only their import page and the refused deletion; their former creation and
        # copy actions answer as missing too and create no item.
        before = sql(f"SELECT CONCAT_WS(',', cost, price, margin, modified) FROM item WHERE id = {priced}")
        items = sql("SELECT COUNT(*) FROM item")
        for path in ("attribute", "option", "inventory"):
            replies = [request(f"/items/{path}/edit/id/{priced}", values, ajax=True, expected=404) for values in ({"cost": "50,00"}, {"margin": "1"}, {"price": "31,00"})]
            replies.append(request(f"/items/{path}/edit/id/{priced}", expected=404))
            after = sql(f"SELECT CONCAT_WS(',', cost, price, margin, modified) FROM item WHERE id = {priced}")
            verify(after == before and not any(re.search(r'"(cost|margin)"|name="(cost|margin)"|40[.,]00', reply) for reply in replies), f"The older {path} page with {state} changed or showed purchase prices: {before} -> {after}")
        for path in ("attribute", "option"):
            request(f"/items/{path}/add", {}, expected=404)
            request(f"/items/{path}/copy/id/{priced}", {}, ajax=True, expected=404)
            request(f"/items/{path}/view/id/{priced}", expected=404)
            verify('"ok":false' in request(f"/items/{path}/delete/id/{priced}", {}, ajax=True, expected=403), f"The {path} deletion is no longer refused")
            verify("import_csrf" in request(f"/items/{path}/import"), f"The {path} import page is gone")
        verify(sql("SELECT COUNT(*) FROM item") == items and sql(f"SELECT CONCAT_WS(',', cost, price, margin, modified) FROM item WHERE id = {priced}") == before, f"A removed attribute or option action with {state} created or changed an item")
    def purchase_row(page):
        row = re.search(r'<td class="dw-permission-controller">\s*Einkaufspreise \(EK und Marge\)\s*</td>(.*?)</tr>', page, re.S)
        verify(row, "The permission tab lacks the purchase prices")
        boxes = {name: 'checked="checked"' in tag for tag in re.findall(r'<input[^>]*>', row.group(1), re.S) for name in re.findall(r'name="items__purchaseprice__(\w+)"', tag)}
        return boxes
    sql(f"INSERT INTO item (catid, shopid, sku, title, cost, price, clientid, deleted) VALUES (0, 0, 'EK-FREMD', 'Fremd', 99, 120, {client_id + 100}, 0)")
    foreign_item = int(sql("SELECT MAX(id) FROM item"))
    sql("CREATE TABLE permission_backup AS SELECT id, items FROM permission")
    try:
        all_rights = '["add","edit","view","delete"]'
        sql(f"""UPDATE permission SET items = '{{"item":{all_rights},"attribute":{all_rights},"option":{all_rights},"inventory":{all_rights},"stock":{all_rights}}}' WHERE id = {permission_id}""")
        # Without an entry: the item rights, checked on the tab; only view and edit can be set.
        verify(purchase_row(request(f"/admin/user/edit/id/{admin_id}")) == {"edit": True, "view": True}, "The purchase price row does not start from the item rights")
        verify(re.search(r'<input[^>]*name="cost"', request(f"/items/item/edit/id/{priced}")) and "\"cost\":\"40.0000\"" in request(f"/items/item/get/id/{priced}", ajax=True), "Purchase prices are hidden without an entry")
        verify(not toggle("add", "1")["ok"] and "purchaseprice" not in rights(), "Adding purchase prices was accepted")
        # Viewing only: read-only fields, no write by a save or a bulk change.
        verify(toggle("edit", "0")["ok"] and rights()["purchaseprice"] == ["view"], f"Taking the edit right stored {rights()}")
        page = request(f"/items/item/edit/id/{priced}")
        fields = {name: tag for tag in re.findall(r'<input[^>]*>', page) for name in re.findall(r'\bname="(cost|margin)"', tag)}
        verify(set(fields) == {"cost", "margin"} and all("readonly" in tag for tag in fields.values()), f"Purchase prices are editable without the edit right: {fields}")
        save(f"/items/item/edit/id/{priced}", {"cost": "50,00"})
        request("/items/item/bulkedit", {"step": "preview", "scope": "ids", "ids[]": str(priced), "changes[cost]": "50"}, ajax=True, expected=None)
        verify(cost() == "40.0000,30.0000" and '"cost":' in export(), "A purchase price changed without the edit right: " + cost())
        legacy_routes("only the view right")
        # No right: the entry stays as an empty list and the item rights no longer apply.
        verify(toggle("view", "0")["ok"] and rights()["purchaseprice"] == [], f"Taking the view right stored {rights()}")
        verify(purchase_row(request(f"/admin/user/edit/id/{admin_id}")) == {"edit": False, "view": False}, "The permission tab shows purchase prices granted")
        page = request(f"/items/item/edit/id/{priced}")
        row = json.loads(request(f"/items/item/get/id/{priced}", ajax=True))["item"]
        listing = request("/items/item/index?lifecycle=all&check=R2")
        verify('name="cost"' not in page and 'name="margin"' not in page and "cost" not in row and "margin" not in row and row["price"] == "30.0000", "Purchase prices are shown without the view right")
        verify('value="R2"' not in listing and f'/items/item/edit/id/{priced}"' not in listing, "The check filter compares purchase prices without the view right")
        data = export()
        verify('"cost":' not in data and '"margin":' not in data and '"price":' in data, "The export holds purchase prices without the view right: " + data[:300])
        save(f"/items/item/edit/id/{priced}", {"cost": "50,00", "margin": "1"})
        verify(cost() == "40.0000,30.0000", "A purchase price changed without the right: " + cost())
        legacy_routes("no purchase price right")
        stock = request("/items/stock/index?order=stockvalue")
        verify("Verfügbar" in stock and "Einkaufspreis" not in stock and "Lagerwert" not in stock and 'value="stockvalue"' not in stock, "The stock list shows purchase values without the right")
        # Granting again stores what is checked; another tenant's item stays out with any right.
        verify(toggle("view", "1")["ok"] and toggle("edit", "1")["ok"] and sorted(rights()["purchaseprice"]) == ["edit", "view"], f"Granting stored {rights()}")
        verify(save(f"/items/item/edit/id/{priced}", {"cost": "45,00"})["ok"] and cost() == "45.0000,30.0000", "The purchase price is not editable with the right: " + cost())
        legacy_routes("the purchase price right")
        stock = request("/items/stock/index")
        verify("Lagerwert" in stock and 'value="stockvalue"' in stock, "The stock list lacks the stock value with the right")
        verify('value="R2"' in request("/items/item/index?lifecycle=all") and f'/items/item/edit/id/{priced}"' in request("/items/item/index?lifecycle=all&check=R2"), "The check filter lacks the purchase price rule with the right")
        verify('"ok":false' in request(f"/items/item/get/id/{foreign_item}", ajax=True) and not save(f"/items/item/edit/id/{foreign_item}", {"cost": "1"})["ok"]
               and sql(f"SELECT cost FROM item WHERE id = {foreign_item}") == "99.0000", "Another tenant's purchase price is reachable")
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
        sql("DROP TABLE permission_backup")
    new_user = created("/admin/user/add")
    verify(rights(new_user).get("purchaseprice") == [] and "view" in rights(new_user)["item"], f"A new user's item rights: {rights(new_user)}")
    checks += 1

    # Manufacturer price lists: upload with header, preview, confirmation and withdrawal through the real import page. List
    # prices never change cost, price or status; a gross list, a changed state and a missing right are refused unwritten.
    sql(f"INSERT INTO manufacturer (name, clientid) VALUES ('Preis Hersteller', {client_id})")
    maker = sql("SELECT MAX(id) FROM manufacturer")
    for n in (1, 2):
        sql(f"INSERT INTO item (catid, shopid, sku, title, manufacturerid, manufacturersku, cost, price, currency, clientid, deleted) VALUES (0, 0, 'PL-{n}', 'Preisartikel {n}', {maker}, 'HN-{n}', 10, 20, 'EUR', {client_id}, 0)")
    pricelist_url = "/items/item/import?format=pricelist"
    item_state = lambda: sql("SELECT GROUP_CONCAT(CONCAT_WS(',', id, cost, price, lifecycle, COALESCE(modified, '-')) ORDER BY id) FROM item WHERE sku LIKE 'PL-%'")
    list_state = lambda: sql("SELECT CONCAT_WS('|', COALESCE((SELECT GROUP_CONCAT(CONCAT_WS(',', title, manufacturerid, pricedate, currency, priceunit, filename, state) ORDER BY id) FROM pricelist), ''),"
                             " COALESCE((SELECT GROUP_CONCAT(CONCAT_WS(',', i.sku, p.amount, p.currency, p.validfrom) ORDER BY p.id) FROM itemprice p JOIN item i ON i.id = p.itemid), ''))")
    before = item_state()
    pricelist_csv = "manufacturersku;listprice;title\r\nHN-1;105,50;Eins\r\nHN-2;200;Zwei\r\nHN-9;5;Fehlt\r\n".encode()
    def pricelist_post(fields, content=None):
        boundary = "dewawi" + os.urandom(8).hex()
        body = b"".join(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode() for key, value in fields.items())
        if content is not None:
            body += f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="liste.csv"\r\nContent-Type: text/csv\r\n\r\n'.encode() + content + b"\r\n"
        status, page, _ = fetch(pricelist_url, "POST", body + f"--{boundary}--\r\n".encode(), headers={"Content-Type": "multipart/form-data; boundary=" + boundary, "X-DEWAWI-CSRF": csrf_token})
        verify(status == 200, f"The price list page answered HTTP {status}")
        return page.decode("utf-8", "replace")
    page = request(pricelist_url)
    token = re.search(r'name="import_csrf" value="([a-f0-9]{64})"', page).group(1)
    header = {"step": "upload", "import_csrf": token, "title": "Liste 2027", "manufacturerid": maker, "version": "1", "pricedate": "2027-01-01", "currency": "EUR", "priceunit": "1", "basis": "net", "separator": "semicolon", "delimiter": "double"}
    verify(f'<option value="{maker}" label="Preis Hersteller">' in page or f'value="{maker}"' in page, "The price list page does not offer the manufacturer")
    verify("?format=pricelist" in request("/items/item/import?format=excel"), "The import page does not link the price list")
    refused = pricelist_post(dict(header, basis="gross"), pricelist_csv)
    verify("Bruttopreislisten werden nicht übernommen" in refused and list_state() == "|", "A gross list was taken over: " + re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", refused))[-1500:])
    preview = pricelist_post(header, pricelist_csv)
    nonce = re.search(r'name="confirmation" value="([a-f0-9]{64})"', preview)
    verify(nonce and "2 erster Listenpreis" in preview and "1 ohne Artikel" in preview and "ungeklärt" not in preview and "Zeilen ohne passenden Artikel" in preview and "PL-1" in preview and "105,50 EUR" in preview and list_state() == "|", "Price list preview: " + re.sub(r"<[^>]+>", " ", preview)[-1500:])
    # The rows the list leaves open come as a file in the columns of the product import, with line and reason; reading it
    # writes nothing and the preview stays for its confirmation.
    verify('name="step" value="open"' in preview and 'Artikelimport (CSV)</a>' in preview, "The preview offers no file of its open rows: " + re.sub(r"<[^>]+>", " ", preview)[-800:])
    opened = request(pricelist_url, {"step": "open", "import_csrf": token, "confirmation": nonce.group(1)})
    open_columns = ["sku", "title", "manufacturer", "manufacturersku", "gtin", "listprice", "listpricecurrency", "listpriceunit", "listpricedate", "pricelistline", "pricelistreason"]
    verify(opened.startswith("\ufeff") and list(csv.reader(io.StringIO(opened[1:]), delimiter=";")) == [open_columns, ["", "Fehlt", "Preis Hersteller", "HN-9", "", "5", "EUR", "1", "2027-01-01", "4", "Kein passender Artikel."]]
           and list_state() == "|" and item_state() == before, "Open rows file: " + opened[:800])
    # A change between preview and confirmation refuses the list; the confirmed list stores the prices only.
    sql("UPDATE item SET manufacturersku = 'HN-1X' WHERE sku = 'PL-1'")
    verify("Die geprüften Daten haben sich geändert" in request(pricelist_url, {"step": "confirm", "import_csrf": token, "confirmation": nonce.group(1)}) and list_state() == "|", "A changed price list state was taken over")
    sql("UPDATE item SET manufacturersku = 'HN-1' WHERE sku = 'PL-1'")
    # So does it refuse the open rows of a preview that no longer matches, and without the preview's confirmation token.
    pricelist_post(header, pricelist_csv)
    refused_open = request(pricelist_url, {"step": "open", "import_csrf": token, "confirmation": "0" * 64})
    verify("Die Vorschau fehlt" in refused_open and "pricelistline" not in refused_open, "Open rows were given without the preview's confirmation token")
    nonce = re.search(r'name="confirmation" value="([a-f0-9]{64})"', pricelist_post(header, pricelist_csv)).group(1)
    sql("UPDATE item SET manufacturersku = 'HN-1X' WHERE sku = 'PL-1'")
    stale = request(pricelist_url, {"step": "open", "import_csrf": token, "confirmation": nonce})
    verify("Die geprüften Daten haben sich geändert" in stale and "pricelistline" not in stale, "The open rows of a changed state were given: " + stale[:500])
    sql("UPDATE item SET manufacturersku = 'HN-1' WHERE sku = 'PL-1'")
    nonce = re.search(r'name="confirmation" value="([a-f0-9]{64})"', pricelist_post(header, pricelist_csv)).group(1)
    verify("2 Listenpreise gespeichert" in request(pricelist_url, {"step": "confirm", "import_csrf": token, "confirmation": nonce}), "The price list was not taken over")
    verify(list_state() == f"Liste 2027,{maker},2027-01-01,EUR,1,liste.csv,active|PL-1,105.5000,EUR,2027-01-01,PL-2,200.0000,EUR,2027-01-01" and item_state() == before, "Stored price list: " + list_state() + " " + item_state())
    verify("Die Vorschau fehlt" in request(pricelist_url, {"step": "confirm", "import_csrf": token, "confirmation": nonce}) and sql("SELECT COUNT(*) FROM pricelist") == "1", "A confirmation was used twice")
    # The file of open rows, with the own item number filled in, creates the missing item through the item import (CSV),
    # which reads line, reason and list price without effect; the list then names no open row. Open rows still without a
    # number stay out with one notice, so the whole file can come back; a row without a number from elsewhere still fails.
    import_url = "/items/item/import"
    import_token = re.search(r'name="import_csrf" value="([a-f0-9]{64})"', request(import_url)).group(1)

    def import_rows(rows):
        filled = io.StringIO()
        csv.writer(filled, delimiter=";", lineterminator="\r\n").writerows([open_columns, *rows])
        boundary = "dewawi" + os.urandom(8).hex()
        body = b"".join(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode() for key, value in {"step": "upload", "import_csrf": import_token, "separator": "semicolon", "delimiter": "double"}.items())
        body += f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="pricelist-open-rows.csv"\r\nContent-Type: text/csv\r\n\r\n'.encode() + ("\ufeff" + filled.getvalue()).encode() + f"\r\n--{boundary}--\r\n".encode()
        status, page, _ = fetch(import_url, "POST", body, headers={"Content-Type": "multipart/form-data; boundary=" + boundary, "X-DEWAWI-CSRF": csrf_token})
        return status, page.decode("utf-8", "replace")

    status, rejected = import_rows([["", "Ohne Nummer", "Preis Hersteller", "HN-11", "", "7", "EUR", "1", "2027-01-01", "", ""]])
    verify(status == 200 and "Der gesamte Import wurde abgelehnt" in rejected and 'name="confirmation"' not in rejected, "A row without item number and without list line was accepted: " + re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", rejected))[-1200:])
    status, imported = import_rows([["PL-9", "Fehlt", "Preis Hersteller", "HN-9", "", "5", "EUR", "1", "2027-01-01", "4", "Kein passender Artikel."],
                                    ["", "Offen", "Preis Hersteller", "HN-10", "", "7", "EUR", "1", "2027-01-01", "5", "Kein passender Artikel."]])
    confirmation = re.search(r'name="confirmation" value="([a-f0-9]{64})"', imported)
    verify(status == 200 and confirmation and "Unbekannte Spalte" not in imported and "Zeile(n) 3: 1 offene Zeile(n) der Herstellerpreisliste ohne Artikelnummer werden nicht importiert." in imported,
           "Item import of the open rows file: " + re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", imported))[-1500:])
    done = request(import_url, {"step": "confirm", "import_csrf": import_token, "confirmation": confirmation.group(1)})
    verify(sql("SELECT CONCAT_WS(',', title, manufacturerid, manufacturersku) FROM item WHERE sku = 'PL-9' AND deleted = 0") == f"Fehlt,{maker},HN-9" and sql("SELECT COUNT(*) FROM itemprice") == "2"
           and sql("SELECT COUNT(*) FROM item WHERE manufacturersku IN ('HN-10', 'HN-11') OR title IN ('Offen', 'Ohne Nummer')") == "0",
           "The open row did not become an item: " + re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", done))[-1200:])
    again = pricelist_post(header, pricelist_csv)
    verify("1 erster Listenpreis" in again and "ohne Artikel" not in again and 'value="open"' not in again, "The list read again still leaves the created item open: " + re.sub(r"<[^>]+>", " ", again)[-1200:])
    request(pricelist_url, {"step": "cancel", "import_csrf": token})
    # The prices tab of the item shows the current list price with its list, also on the read-only page.
    priced = sql("SELECT id FROM item WHERE sku = 'PL-1'")
    listprices = lambda path: (re.search(r'<section class="dw-section dw-item-listprices".*?</section>', request(path), re.S) or [""])[0]
    for path in [f"/items/item/edit/id/{priced}", f"/items/item/view/id/{priced}"]:
        section = listprices(path)
        verify("Listenpreise des Herstellers" in section and "<strong>105,50 EUR</strong>" in section and "Liste 2027 · 1" in section and "aktuell" in section, f"List price on {path}: {section}")
    # A later preview (its own price date: another file of the same version and date would be a conflict) compares with the
    # stored price; discarding it writes nothing. The usual column names of a manufacturer list are read and named.
    changed = pricelist_post(dict(header, pricedate="2027-02-01"), "Bestellnummer;Listenpreis\r\nHN-1;110\r\n".encode())
    verify("1 geändert" in changed and "+4,3 %" in changed and "105,50 EUR" in changed and "Gelesene Spalten: „Bestellnummer“ = Herstellernummer, „Listenpreis“ = Listenpreis" in changed,
           "Price list change: " + re.sub(r"<[^>]+>", " ", changed)[-1500:])
    request(pricelist_url, {"step": "cancel", "import_csrf": token})
    verify(sql("SELECT COUNT(*) FROM pricelist") == "1", "A discarded preview was stored")
    listed = request(pricelist_url)
    list_id = sql("SELECT id FROM pricelist")
    verify("Liste 2027" in listed and f'name="pricelist" value="{list_id}"' in listed, "The price list is not listed with its withdrawal")
    # The next version of the list starts from its header; version and price date are left for the new list.
    verify(f"format=pricelist&amp;from={list_id}" in listed and "Neue Fassung" in listed, "The price list offers no next version")
    following = request(pricelist_url + f"&from={list_id}")
    verify("Die Angaben sind aus der Liste „Liste 2027“ übernommen" in following and re.search(r'<input[^>]*name="title"[^>]*value="Liste 2027"', following)
           and re.search(rf'<option value="{maker}"[^>]*selected', following) and re.search(r'<input(?![^>]*value="[^"])[^>]*name="version"', following), "Next version: " + re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", following))[-1200:])
    verify("nicht gefunden" in request(pricelist_url + "&from=999999") and sql("SELECT COUNT(*) FROM pricelist") == "1", "A missing list was offered as next version")
    verify("zurückgezogen; für ihre Artikel gelten wieder" in request(pricelist_url, {"step": "withdraw", "import_csrf": token, "pricelist": list_id}) and sql("SELECT state FROM pricelist") == "withdrawn"
           and sql("SELECT COUNT(*) FROM itemprice") == "2", "The price list was not withdrawn")
    verify(request(pricelist_url, {"step": "withdraw", "import_csrf": "0" * 64, "pricelist": list_id}).count("Die Vorschau fehlt") == 1, "A withdrawal without the page token was accepted")
    section = listprices(f"/items/item/edit/id/{priced}")
    verify("zurückgezogen" in section and "aktuell" not in section and "<strong>" not in section, "A withdrawn list price is shown as current: " + section)
    # Without the edit right for purchase prices the page refuses and the import page does not link it.
    sql("CREATE TABLE permission_backup AS SELECT id, items FROM permission")
    try:
        sql(f"""UPDATE permission SET items = JSON_SET(COALESCE(items, '{{}}'), '$.purchaseprice', JSON_ARRAY('view')) WHERE id = {permission_id}""")
        verify("?format=pricelist" not in request("/items/item/import?format=excel") and "role=\"alert\"" in request(pricelist_url), "The price list page is open without the edit right")
        verify('name="confirmation"' not in pricelist_post(header, pricelist_csv) and sql("SELECT COUNT(*) FROM pricelist") == "1", "A price list was read without the edit right")
        verify("Listenpreise des Herstellers" in listprices(f"/items/item/edit/id/{priced}"), "List prices hidden from the view right for purchase prices")
        sql(f"""UPDATE permission SET items = JSON_SET(COALESCE(items, '{{}}'), '$.purchaseprice', JSON_ARRAY()) WHERE id = {permission_id}""")
        for path in [f"/items/item/edit/id/{priced}", f"/items/item/view/id/{priced}"]:
            verify("dw-item-listprices" not in request(path) and "105,50" not in request(path), f"List prices shown without the right for purchase prices on {path}")
    finally:
        sql("UPDATE permission p JOIN permission_backup b ON b.id = p.id SET p.items = b.items")
        sql("DROP TABLE permission_backup")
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
            for path in [f"/items/item/edit/id/{item}", "/items/item/index?lifecycle=all", "/admin/brand", f"/admin/brand/edit/id/{brand}", "/admin/category/index/type/technical"]:
                driver.navigate(f"http://127.0.0.1:{port}{path}")
                driver.wait("return document.readyState === 'complete'", 10)
                state = driver.execute("""var fields = ['lifecycle', 'discontinuedate', 'brandid', 'seriesid', 'techgroupid', 'generation', 'purchaseenabled', 'salesenabled', 'producername'].map(n => document.querySelector('[name=' + n + ']'));
                    return {overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors,
                        labelled: fields.filter(f => f).every(f => f.labels && f.labels.length > 0 || f.getAttribute('aria-label')),
                        raw: /\\b(ITEMS|ADMIN|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText)};""")
                verify(state["overflow"] <= 1 and not state["raw"] and state["labelled"] and not state["errors"], f"{path} at {width}px: {state}")
                if path.startswith("/items/item/index"):
                    # The maker and the manufacturer's number stand muted on their own line below the manufacturer and the item number.
                    maker_cells = driver.execute("""var row = [...document.querySelectorAll('tr')].find(r => r.querySelector('a[href$="/items/item/edit/id/' + arguments[0] + '"]'));
                        if (!row) return null; row.scrollIntoView({block: 'center'});
                        return [...row.querySelectorAll('.dw-item-list__sub')].map(s => { var cell = s.closest('td'), first = cell.firstChild, r = document.createRange(); r.selectNodeContents(first);
                            return {text: s.textContent, below: s.getBoundingClientRect().top >= r.getBoundingClientRect().bottom - 1, muted: getComputedStyle(s).color !== getComputedStyle(cell).color}; });""", [item])
                    verify(maker_cells and [c["text"] for c in maker_cells] == ["HN-LIST-7", "Nordwind · Serie K"] and all(c["below"] and c["muted"] for c in maker_cells), f"Maker in the item list at {width}px: {maker_cells}")
                    if shots:
                        shots.mkdir(parents=True, exist_ok=True)
                        (shots / f"item-list-maker-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
                if path.startswith("/items/item/edit/"):
                    # The code hint for the short GTIN stays above the form, readable and inside the page.
                    hint = driver.execute("""var box = document.querySelector('[data-code-hints]'); if (!box) return null; box.scrollIntoView({block: 'start'});
                        var r = box.getBoundingClientRect(); return {visible: !!box.offsetParent, left: r.left, right: r.right, text: box.innerText};""")
                    verify(hint and hint["visible"] and hint["left"] >= 0 and hint["right"] <= width and "„123“" in hint["text"], f"Code hint at {width}px: {hint}")
                    if shots:
                        shots.mkdir(parents=True, exist_ok=True)
                        (shots / f"code-hints-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
                    # The purchase and sales approval on the details tab: readable choices inside the page.
                    driver.execute("var tab = document.querySelector('a.dw-tabs__link[href=\"#tabdetails\"]'); if (tab) tab.click();")
                    trade = driver.execute("""var f = document.querySelector('[name=purchaseenabled]'); if (!f) return null; f.scrollIntoView({block: 'center'});
                        var r = f.getBoundingClientRect(), s = document.querySelector('[name=salesenabled]').getBoundingClientRect();
                        return {visible: !!f.offsetParent, right: Math.max(r.right, s.right), options: [...f.options].map(o => o.textContent.trim()), overflow: document.documentElement.scrollWidth - innerWidth};""")
                    if shots:
                        (shots / f"trade-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
                    verify(trade and trade["visible"] and trade["right"] <= width and trade["overflow"] <= 1 and trade["options"] == ["Erlaubt", "Gesperrt"], f"Purchase and sales approval at {width}px: {trade}")
                    if width == 1280:
                        # A real upload from the downloads tab returns to the item page with the new file.
                        driver.execute("""var form = [...document.querySelectorAll('form.media-upload-form')].find(f => f.querySelector('[name=type]').value === 'download');
                            var files = new DataTransfer(); files.items.add(new File(['%PDF-1.4\\n%%EOF\\n'], 'Anleitung KW.pdf', {type: 'application/pdf'}));
                            form.querySelector('input[type=file]').files = files.files; form.requestSubmit();""")
                        driver.wait("return document.readyState === 'complete' && location.pathname === '/items/item/edit/id/" + str(item) + "' && !!document.querySelector('.dw-tabs__link')", 15)
                        verify("Anleitung-KW.pdf" in downloads(item), "The upload from the downloads tab was not stored: " + downloads(item))
                        # The arrow of the new download moves it one place up, and the page shows the new order.
                        verify(driver.execute("var tab = [...document.querySelectorAll('a.dw-tabs__link')].find(e => e.textContent.trim() === 'Downloads'); if (tab) tab.click(); return !!tab;"), "Downloads tab is missing")
                        driver.execute("window.dwBeforeSort = true; var last = [...document.querySelectorAll('.media-gallery .image')].filter(e => e.offsetParent).pop(); last.querySelector('.image-actions button.up').click();")
                        driver.wait("return !window.dwBeforeSort && document.readyState === 'complete' && !!document.querySelector('.dw-tabs__link')", 15)
                        verify(order() == "Zweitblatt.pdf,Anleitung-KW.pdf,Datenblatt-KW.pdf", "The arrow did not move the download: " + order())
                    verify(driver.execute("var tab = [...document.querySelectorAll('a.dw-tabs__link')].find(e => e.textContent.trim() === 'Downloads'); if (tab) tab.click(); return !!tab;"), f"Downloads tab is missing at {width}px")
                    driver.wait("return [...document.querySelectorAll('.image-caption a')].some(a => a.offsetParent && a.textContent === 'Datenblatt KW 90')", 5)
                    shown = driver.execute("return {broken: [...document.querySelectorAll('.media-gallery img')].filter(i => i.offsetParent && !i.naturalWidth).length, overflow: document.documentElement.scrollWidth - innerWidth};")
                    if shots:
                        shots.mkdir(parents=True, exist_ok=True)
                        (shots / f"downloads-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
                    verify(not shown["broken"] and shown["overflow"] <= 1, f"Downloads tab at {width}px: {shown}")
                    # The stock tabs keep numbers and words whole; a wide table scrolls inside its card.
                    for tab in ["Buchungsverlauf", "Bestand & Verfügbarkeit"]:
                        verify(driver.execute("var tab = [...document.querySelectorAll('a.dw-tabs__link')].find(e => e.textContent.trim() === arguments[0]); if (tab) tab.click(); return !!tab;", [tab]), f"Stock tab {tab} is missing")
                        driver.wait("return [...document.querySelectorAll('[data-section=ledger] td, [data-section=availability] td')].some(c => c.offsetParent)", 5)
                        stock = driver.execute("""var tab = true;
                            var cells = [...document.querySelectorAll('[data-section=ledger] td, [data-section=availability] td')].filter(c => c.offsetParent);
                            var broken = cells.filter(c => /^[-+]?[0-9.,]+$/.test(c.innerText.trim()) && new Set([...(r => (r.selectNodeContents(c), r))(document.createRange()).getClientRects()].map(x => Math.round(x.top))).size > 1);
                            return {tab: !!tab, cells: cells.length, broken: broken.map(c => c.innerText), overflow: document.documentElement.scrollWidth - innerWidth};""", [tab])
                        driver.execute("var cell = [...document.querySelectorAll('[data-section=ledger] table, [data-section=availability] table')].find(c => c.offsetParent); if (cell) cell.scrollIntoView({block: 'start'});")
                        if shots:
                            shots.mkdir(parents=True, exist_ok=True)
                            (shots / (re.sub(r"\W+", "-", tab).strip("-") + f"-{width}.png")).write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
                        verify(stock["tab"] and stock["cells"] and not stock["broken"] and stock["overflow"] <= 1, f"Stock tab {tab} at {width}px: {stock}")
                if path.startswith("/items/item/edit/"):
                    # The special price period sits beside the special price on the prices tab, with labels and the date picker.
                    verify(driver.execute("var tab = [...document.querySelectorAll('a.dw-tabs__link')].find(e => e.textContent.trim() === 'Preise'); if (tab) tab.click(); return !!tab;"), f"Prices tab is missing at {width}px")
                    driver.wait("var u = document.querySelector('[name=specialpriceuntil]'); return !!u && u.offsetParent !== null", 5)
                    period = driver.execute("""var f = document.querySelector('[name=specialpricefrom]'), u = document.querySelector('[name=specialpriceuntil]'), box = e => e.getBoundingClientRect();
                        return {labels: [f, u].map(e => e.labels.length ? e.labels[0].textContent.trim() : ''), picker: [f, u].every(e => e.classList.contains('datePicker')), values: [f.value, u.value],
                            inside: [f, u].every(e => box(e).left >= 0 && box(e).right <= innerWidth + 1 && box(e).width >= 100),
                            hint: (u.closest('.dw-field') || u.parentElement).textContent.includes('Leer: ohne Ende'), overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors};""")
                    driver.execute("document.querySelector('[name=specialprice]').scrollIntoView({block: 'center'});")
                    time.sleep(0.25)  # the tab fades in for 0.15 s
                    if shots:
                        shots.mkdir(parents=True, exist_ok=True)
                        (shots / f"special-price-period-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
                    verify(period["labels"] == ["Sonderpreis ab", "Sonderpreis bis"] and period["picker"] and period["values"] == [f"01.03.{NEXT}", ""] and period["inside"] and period["hint"]
                           and period["overflow"] <= 1 and not period["errors"], f"Special price period at {width}px: {period}")
                driver.execute("var field = document.querySelector('[name=lifecycle]'); if (field) field.scrollIntoView({block: 'center'});")
                if shots:
                    shots.mkdir(parents=True, exist_ok=True)
                    (shots / (re.sub(r"\W+", "-", path).strip("-") + f"-{width}.png")).write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
                checks += 1
        # The export of the import page with the manufacturer on desktop and phone: labelled, inside the page.
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/items/item/import?format=excel")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('#export-manufacturer')", 10)
            driver.execute("document.querySelector('#export-manufacturer').scrollIntoView({block: 'center'});")
            shown = driver.execute("""var form = document.querySelector('[aria-labelledby=product-export] form'), fields = [...form.querySelectorAll('select')];
                var boxes = fields.map(f => f.getBoundingClientRect()), button = form.querySelector('button[type=submit]').getBoundingClientRect();
                return {overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors, raw: /\\b(ITEMS|ADMIN|MESSAGES)_[A-Z_]{3,}\\b/.test(form.innerText),
                    names: fields.map(f => f.name), labelled: fields.every(f => f.labels && f.labels.length > 0), inside: boxes.every(b => b.left >= 0 && b.right <= innerWidth + 1) && button.left >= 0 && button.right <= innerWidth + 1,
                    rows: new Set(boxes.map(b => Math.round(b.top))).size};""")
            verify(shown["overflow"] <= 1 and not shown["errors"] and not shown["raw"] and shown["labelled"] and shown["inside"] and shown["names"] == ["profile", "category", "manufacturer", "format"]
                   and (shown["rows"] == 1) == (width == 1280), f"Export of the import page at {width}px: {shown}")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"export-manufacturer-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            checks += 1
        # The price list page: header fields, upload and preview on desktop and phone, inside the page and labelled. Rows the
        # list leaves open stand apart from the prices: unclear (here two items with one number) and without item.
        for n in (1, 2):
            sql(f"INSERT INTO item (catid, shopid, sku, title, manufacturerid, manufacturersku, cost, price, currency, clientid, deleted) VALUES (0, 0, 'PL-D{n}', 'Doppelt {n}', {maker}, 'HN-D', 10, 20, 'EUR', {client_id}, 0)")
        ids = sql(f"SELECT id FROM item WHERE sku IN ('PL-D1', 'PL-D2') AND clientid = {client_id} ORDER BY sku").split()
        # The number of the row without item belongs to an item of another manufacturer: the preview asks to check the manufacturer.
        sql(f"INSERT INTO manufacturer (name, clientid) VALUES ('Hersteller Ost', {client_id})")
        east = sql(f"SELECT id FROM manufacturer WHERE name = 'Hersteller Ost' AND clientid = {client_id}")
        sql(f"INSERT INTO item (catid, shopid, sku, title, manufacturerid, manufacturersku, clientid, deleted) VALUES (0, 0, 'OST-7', 'Ostartikel', {east}, 'HN-7', {client_id}, 0)")
        # Another file of the same version (B1, same date) that priced HN-1 otherwise, active only for the check of the hints.
        sql(f"INSERT INTO pricelist (clientid, title, manufacturerid, version, pricedate, currency, priceunit, sha256, state, created) VALUES ({client_id}, 'Tabelle 2027', {maker}, 'B1', '2027-02-01', 'EUR', 1, REPEAT('c', 64), 'withdrawn', NOW())")
        sql(f"INSERT INTO itemprice (clientid, itemid, type, amount, currency, priceunit, validfrom, pricelistid, created) SELECT {client_id}, i.id, 'listprice', 100, 'EUR', 1, '2027-02-01', l.id, NOW() FROM item i JOIN pricelist l ON l.clientid = i.clientid AND l.title = 'Tabelle 2027'"
            f" WHERE i.clientid = {client_id} AND i.manufacturersku = 'HN-1' AND i.deleted = 0")
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}{pricelist_url}")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('#upload')", 10)
            driver.execute("""var form = document.querySelector('#upload'); form.querySelector('[name=title]').value = 'Browserliste';
                form.querySelector('[name=manufacturerid]').value = arguments[0]; form.querySelector('[name=pricedate]').value = '2027-02-01';
                var files = new DataTransfer(); files.items.add(new File([arguments[1]], 'browser.csv', {type: 'text/csv'}));
                form.querySelector('[name=separator]').value = 'semicolon'; form.querySelector('input[type=file]').files = files.files; form.requestSubmit();""", [maker, "Bestellnummer;Listenpreis\nHN-1;110\nHN-2;250\nHN-7;1\nHN-D;3\n"])
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('button[value=confirm]')", 15)
            shown = driver.execute("""document.querySelectorAll('details').forEach(d => { if (!d.querySelector('#upload')) d.open = true; });
                var fields = [...document.querySelectorAll('#upload input:not([type=hidden]), #upload select')];
                var table = document.querySelector('[aria-labelledby=pricelist-changes] table'), button = document.querySelector('button[value=confirm]').getBoundingClientRect();
                return {overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors, raw: /\\b(ITEMS|ADMIN|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText),
                    labelled: fields.every(f => f.labels && f.labels.length > 0), rows: table ? table.tBodies[0].rows.length : 0, button: button.left >= 0 && button.right <= innerWidth + 1,
                    columns: table ? [...table.tHead.rows[0].cells].map(c => c.innerText.trim()).join('|') : '',
                    candidates: [...document.querySelectorAll('details td a')].map(a => a.innerText + '=' + a.getAttribute('href').split('/id/')[1]).join(','),
                    badges: [...document.querySelectorAll('.dw-badge')].map(b => b.innerText.trim()).join('|'), text: document.body.innerText,
                    open: (o => !!o && o.left >= 0 && o.right <= innerWidth + 1 && o.height >= 32)(document.querySelector('button[value=open]')?.getBoundingClientRect()),
                    imports: [...document.querySelectorAll('form a[href]')].map(a => a.innerText + '=' + a.getAttribute('href')).join(',')};""")
            verify(shown["open"] and "Artikelimport (CSV)=/items/item/import" in shown["imports"] and "Die offenen Zeilen gibt es als Datei" in shown["text"], f"Open rows at {width}px: {shown['open']} {shown['imports']}")
            verify(shown["overflow"] <= 1 and not shown["errors"] and not shown["raw"] and shown["labelled"] and shown["rows"] == 2 and shown["button"] and all(text in shown["text"] for text in ["2 erster Listenpreis", "1 ungeklärt", "1 ohne Artikel",
                   "Zeilen, zu denen mehrere Artikel passen (werden nicht übernommen): 1", "PL-D1, PL-D2", "Zeilen ohne passenden Artikel (werden nicht übernommen): 1", "Abhilfe: In der Liste die eigene Artikelnummer",
                   "Gelesene Spalten: „Bestellnummer“ = Herstellernummer, „Listenpreis“ = Listenpreis",
                   "Hersteller prüfen: Nummern aus Zeilen ohne Artikel gehören zu Artikeln von Hersteller Ost. Ist der gewählte Hersteller der richtige?"])
                   and shown["badges"] == "2 erster Listenpreis|1 ungeklärt|1 ohne Artikel" and shown["columns"] == "Artikel|Neu|Bisher|Zeile" and "Arbeitsblatt" not in shown["text"]
                   and shown["candidates"] == ",".join(f"PL-D{n}={ids[n - 1]}" for n in (1, 2)),
                   f"Price list preview at {width}px: { {k: v for k, v in shown.items() if k != 'text'} } {shown['text'][-800:]}")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"pricelist-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            driver.execute("document.querySelector('button[value=cancel]').click();")
            driver.wait("return document.readyState === 'complete' && !document.querySelector('button[value=confirm]')", 10)
            # Most rows without an item asks to check the manufacturer; the row priced otherwise by the same version is held back.
            sql(f"UPDATE pricelist SET state = 'active' WHERE clientid = {client_id} AND title = 'Tabelle 2027'")
            driver.navigate(f"http://127.0.0.1:{port}{pricelist_url}")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('#upload')", 10)
            driver.execute("""var form = document.querySelector('#upload'); form.querySelector('[name=title]').value = 'Browserliste B1'; form.querySelector('[name=version]').value = 'B1';
                form.querySelector('[name=manufacturerid]').value = arguments[0]; form.querySelector('[name=pricedate]').value = '2027-02-01';
                var files = new DataTransfer(); files.items.add(new File([arguments[1]], 'browser-b1.csv', {type: 'text/csv'}));
                form.querySelector('[name=separator]').value = 'semicolon'; form.querySelector('input[type=file]').files = files.files; form.requestSubmit();""", [maker, "Bestellnummer;Listenpreis\nHN-1;110\nHN-2;250\nNONE-1;1\nNONE-2;2\nNONE-3;3\n"])
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('button[value=confirm]')", 15)
            shown = driver.execute("""document.querySelectorAll('details').forEach(d => { if (!d.querySelector('#upload')) d.open = true; });
                return {overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors, raw: /\\b(ITEMS|ADMIN|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText), text: document.body.innerText};""")
            verify(shown["overflow"] <= 1 and not shown["errors"] and not shown["raw"] and all(text in shown["text"] for text in ["Hersteller prüfen: Die meisten Zeilen finden keinen Artikel dieses Herstellers. Ist der gewählte Hersteller der richtige?",
                   "Eine andere Liste derselben Fassung („Tabelle 2027 B1“) nennt für den Artikel einen anderen Preis; keine wird gewählt.", "Zeilen mit Widerspruch (werden nicht übernommen): 1"]),
                   f"Price list hints at {width}px: { {k: v for k, v in shown.items() if k != 'text'} } {shown['text'][-800:]}")
            if shots:
                (shots / f"pricelist-hints-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            driver.execute("document.querySelector('button[value=cancel]').click();")
            driver.wait("return document.readyState === 'complete' && !document.querySelector('button[value=confirm]')", 10)
            sql(f"UPDATE pricelist SET state = 'withdrawn' WHERE clientid = {client_id} AND title = 'Tabelle 2027'")
            # A number written otherwise than the item's is matched and named with both writings (P-E); a number that differs only
            # by a last part is a hint of its row without item, with the link to the item, readable on the phone as well.
            driver.navigate(f"http://127.0.0.1:{port}{pricelist_url}")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('#upload')", 10)
            driver.execute("""var form = document.querySelector('#upload'); form.querySelector('[name=title]').value = 'Browserliste PE'; form.querySelector('[name=version]').value = 'PE';
                form.querySelector('[name=manufacturerid]').value = arguments[0]; form.querySelector('[name=pricedate]').value = '2027-02-01';
                var files = new DataTransfer(); files.items.add(new File([arguments[1]], 'browser-pe.csv', {type: 'text/csv'}));
                form.querySelector('[name=separator]').value = 'semicolon'; form.querySelector('input[type=file]').files = files.files; form.requestSubmit();""", [maker, "Bestellnummer;Listenpreis\nhn 2;250\nHN-1-X;5\n"])
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('button[value=confirm]')", 15)
            shown = driver.execute("""document.querySelectorAll('details').forEach(d => { if (!d.querySelector('#upload')) d.open = true; });
                var cell = [...document.querySelectorAll('details td')].find(c => c.innerText.includes('Ähnliche Nummer')), link = cell ? cell.querySelector('a') : null;
                if (cell) cell.scrollIntoView({block: 'center'});
                var box = cell ? cell.getBoundingClientRect() : null;
                return {overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors, raw: /\\b(ITEMS|ADMIN|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText),
                    badge: (b => !!b && b.getBoundingClientRect().right <= b.closest('td').getBoundingClientRect().right + 1)([...document.querySelectorAll('td .dw-badge')].find(b => b.innerText.trim() === 'anders geschrieben')),
                    whole: [...document.querySelectorAll('td small span')].map(s => s.innerText + ':' + s.getClientRects().length).join(','),
                    inside: !!box && box.left >= 0 && box.right <= innerWidth + 1, link: link ? link.innerText + '=' + link.getAttribute('href').split('/id/')[1] : '', text: document.body.innerText};""")
            verify(shown["overflow"] <= 1 and not shown["errors"] and not shown["raw"] and shown["inside"] and shown["badge"] and shown["whole"] == "hn 2:1,HN-2:1" and shown["link"] == "PL-1=" + str(priced) and all(text in shown["text"] for text in ["1 erster Listenpreis",
                   "Nummern anders geschrieben als am Artikel (zugeordnet): 1", "anders geschrieben", "Liste „hn 2“, Artikel „HN-2“", "Ähnliche Nummer bei PL-1. Derselbe Artikel? Dann dort die Nummer der Liste unter „Frühere und weitere Nummern“ eintragen."]),
                   f"Numbers written otherwise at {width}px: { {k: v for k, v in shown.items() if k != 'text'} } {shown['text'][-800:]}")
            if shots:
                (shots / f"pricelist-spelled-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
                driver.execute("var b = [...document.querySelectorAll('td .dw-badge')].find(b => b.innerText.trim() === 'anders geschrieben'); if (b) b.scrollIntoView({block: 'center', inline: 'center'});")
                (shots / f"pricelist-spelled-badge-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            driver.execute("document.querySelector('button[value=cancel]').click();")
            driver.wait("return document.readyState === 'complete' && !document.querySelector('button[value=confirm]')", 10)
            # The next version of the stored list: its link in the list of price lists and the prefilled form.
            driver.navigate(f"http://127.0.0.1:{port}{pricelist_url}&from={list_id}")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('#upload')", 10)
            shown = driver.execute("""var form = document.querySelector('#upload'), link = document.querySelector('#pricelist-lists ~ div a[href*="from="]'), box = link ? link.getBoundingClientRect() : null;
                return {overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors, raw: /\\b(ITEMS|ADMIN|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText),
                    title: form.querySelector('[name=title]').value, maker: form.querySelector('[name=manufacturerid]').value, version: form.querySelector('[name=version]').value,
                    status: [...document.querySelectorAll('[role=status]')].map(p => p.innerText).join(' | '), link: link ? link.innerText.trim() : ''};""")
            verify(shown["overflow"] <= 1 and not shown["errors"] and not shown["raw"] and shown["title"] == "Liste 2027" and shown["maker"] == str(maker) and shown["version"] == ""
                   and "Die Angaben sind aus der Liste „Liste 2027“ übernommen" in shown["status"] and shown["link"] == "Neue Fassung", f"Next version of a price list at {width}px: {shown}")
            if shots:
                driver.execute("document.querySelector('#pricelist-lists').scrollIntoView({block: 'start'});")
                (shots / f"pricelist-next-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            # The list prices on the prices tab of the item.
            driver.navigate(f"http://127.0.0.1:{port}/items/item/edit/id/{priced}")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('.dw-item-listprices')", 10)
            driver.execute("var tab = document.querySelector('a.dw-tabs__link[href=\"#tabprices\"]'); if (tab) tab.click();")
            shown = driver.execute("""var box = document.querySelector('.dw-item-listprices'); box.scrollIntoView({block: 'start'}); var r = box.getBoundingClientRect();
                return {visible: !!box.offsetParent, left: r.left, right: r.right, overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors,
                    raw: /\\b(ITEMS|ADMIN|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText), text: box.innerText};""")
            verify(shown["visible"] and shown["left"] >= 0 and shown["right"] <= width + 1 and shown["overflow"] <= 1 and not shown["errors"] and not shown["raw"] and "105,50 EUR" in shown["text"], f"List prices at {width}px: {shown}")
            if shots:
                (shots / f"listprices-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            # An Italian list with its version in the price column and a recycling fee: the fee stands beside the price, the
            # cut number, the doubled row and the row in another currency are named; nothing is stored.
            driver.navigate(f"http://127.0.0.1:{port}{pricelist_url}")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('#upload')", 10)
            driver.execute("""var form = document.querySelector('#upload'); form.querySelector('[name=title]').value = 'Listino';
                form.querySelector('[name=manufacturerid]').value = arguments[0]; form.querySelector('[name=pricedate]').value = '2027-03-01';
                var files = new DataTransfer(); files.items.add(new File([arguments[1]], 'listino.csv', {type: 'text/csv'}));
                form.querySelector('[name=separator]').value = 'semicolon'; form.querySelector('input[type=file]').files = files.files; form.requestSubmit();""", [maker, "Codice articolo;Listino 2027;Contributo RAEE;Valuta\nHN-1;110;2,5;EUR\n HN-2 ;250;;\nHN-2;250;;\nHN-7;1;;USD\n"])
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('button[value=confirm]')", 15)
            shown = driver.execute("""document.querySelectorAll('details').forEach(d => { if (!d.querySelector('#upload')) d.open = true; });
                var table = document.querySelector('[aria-labelledby=pricelist-changes] table'), fee = [...table.querySelectorAll('td small')].map(s => s.getBoundingClientRect());
                return {overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors, raw: /\\b(ITEMS|ADMIN|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText),
                    rows: table.tBodies[0].rows.length, columns: [...table.tHead.rows[0].cells].map(c => c.innerText.trim()).join('|'), fee: fee.length > 0 && fee.every(r => r.left >= 0 && r.right <= innerWidth + 1),
                    cells: [...table.tBodies[0].rows].map(r => [...r.cells].slice(0, 3).map(c => c.innerText.replace(/\\s+/g, ' ').trim()).join(' / ')),
                    badges: [...table.querySelectorAll('.dw-badge')].map(b => b.innerText.trim()).join('|'), text: document.body.innerText};""")
            verify(shown["overflow"] <= 1 and not shown["errors"] and not shown["raw"] and shown["rows"] == 2 and shown["fee"] and shown["columns"] == "Artikel|Neu|Bisher|Hinweise|Zeile"
                   and shown["cells"][0].startswith("PL-1 ") and shown["cells"][0].endswith(" / 110,00 EUR Entsorgungsbeitrag 2,50 EUR / –") and shown["badges"] == "doppelt (Zeile 4)|Code gekürzt"
                   and all(text in shown["text"] for text in ["Die Liste nennt einen Entsorgungsbeitrag (etwa RAEE oder WEEE), Artikel mit Beitrag: 1.", "Ob der Listenpreis ihn schon enthält, sagt die Datei nicht",
                   "Doppelte Zeilen mit gleichem Preis (einmal übernommen): 1", "Nummern mit Leerzeichen am Rand (ohne sie gelesen): 1", "2 erster Listenpreis",
                   "Die Zeile nennt eine andere Währung als die Liste.", "„Codice articolo“ = Herstellernummer, „Listino 2027“ = Listenpreis, „Contributo RAEE“ = Entsorgungsbeitrag, „Valuta“ = Währung"]),
                   f"Price list with a recycling fee at {width}px: { {k: v for k, v in shown.items() if k != 'text'} } {shown['text'][-1200:]}")
            if shots:
                driver.execute("document.querySelector('#pricelist-changes').scrollIntoView({block: 'start'});")
                (shots / f"pricelist-levy-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            driver.execute("document.querySelector('button[value=cancel]').click();")
            driver.wait("return document.readyState === 'complete' && !document.querySelector('button[value=confirm]')", 10)
        verify(sql("SELECT COUNT(*) FROM pricelist WHERE title <> 'Tabelle 2027'") == "1", "A price list was stored from the browser preview")
        checks += 1
        # The bulk edit dialog on desktop and phone: selection, fields, preview table and apply in the real page.
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/items/item/index?lifecycle=all&keyword=BULK-")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('[data-select-id]')", 10)
            driver.execute("document.querySelectorAll('[data-select-id]').forEach(box => { if (box.value === arguments[0]) box.click(); });", [str(first)])
            driver.execute("document.querySelector('[data-action=bulkedit]').click();")
            driver.wait("return getComputedStyle(document.querySelector('#itemBulkEdit')).display !== 'none'", 5)
            opened = driver.execute("""var d = document.querySelector('#itemBulkEdit');
                return {selected: d.querySelector('[name=bulk-scope][value=ids]').checked, label: d.querySelector('[data-item-bulk-selected]').textContent,
                    date: d.querySelector('[name=bulk-discontinuedate]').closest('.dw-field').offsetParent === null};""")
            verify(opened["selected"] and opened["label"] == "Ausgewählte Artikel (1)" and opened["date"], f"Bulk dialog at {width}px: {opened}")
            # The usual supplier comes from the contact search; the list shows above the dialog and fills the hidden field.
            driver.execute("var f = document.querySelector('#bulk-suppliersearch'); f.focus(); f.value = 'Werk N'; f.dispatchEvent(new Event('input', {bubbles: true}));")
            driver.wait("return !!document.querySelector('.autocomplete__item')", 10)
            listed = driver.execute("""var item = document.querySelector('.autocomplete__item'), r = item.getBoundingClientRect(), top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                return {text: item.innerText, top: !!top && item.contains(top), inside: r.left >= 0 && r.right <= innerWidth + 1};""")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"bulk-supplier-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            driver.execute("document.querySelector('.autocomplete__item').click();")
            picked = driver.execute("return [document.querySelector('[name=bulk-supplier]').value, document.querySelector('#bulk-suppliersearch').value];")
            verify("Werk Nord" in listed["text"] and listed["top"] and listed["inside"] and picked[0] == own and "Werk Nord" in picked[1], f"Bulk supplier search at {width}px: {listed} {picked}")
            driver.execute("var d = document.querySelector('#itemBulkEdit'); var f = d.querySelector('[name=bulk-lifecycle]'); f.value = arguments[0]; f.dispatchEvent(new Event('change', {bubbles: true})); d.querySelector('[name=bulk-archivepublic]').value = arguments[1]; d.querySelector('[name=bulk-purchaseenabled]').value = arguments[2]; d.querySelector('[data-item-bulk-preview-button]').click();", ["active" if width == 1280 else "archived", "1" if width == 1280 else "", "" if width == 1280 else "0"])
            driver.wait("return document.querySelector('[data-item-bulk-changes]').offsetParent !== null", 10)
            shown = driver.execute("""var d = document.querySelector('#itemBulkEdit'), r = d.getBoundingClientRect();
                return {rows: d.querySelectorAll('[data-item-bulk-changes] tbody tr').length, text: d.querySelector('[data-item-bulk-changes]').innerText, apply: d.querySelector('[data-item-bulk-apply]').offsetParent !== null,
                    inside: r.left >= 0 && r.right <= innerWidth + 1, overflow: d.scrollWidth - d.clientWidth, page: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors,
                    labelled: [...d.querySelectorAll('select, input:not([type=radio])')].filter(f => f.offsetParent).every(f => f.labels && f.labels.length > 0),
                    raw: /\b(ITEMS|MESSAGES)_[A-Z_]{3,}\b/.test(d.innerText)};""")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"bulk-edit-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify(shown["rows"] == 1 and ("Produktstatus: Auslaufend → Aktiv" if width == 1280 else "Produktstatus: Aktiv → Archiviert") in shown["text"]
                and (("Archivseite im Shop veröffentlichen: nicht veröffentlichen → veröffentlichen" in shown["text"]) == (width == 1280)) and (("Einkaufsfreigabe: Erlaubt → Gesperrt" in shown["text"]) == (width == 390)) and shown["apply"] and shown["inside"] and shown["overflow"] <= 1 and shown["page"] <= 1
                and not shown["errors"] and shown["labelled"] and not shown["raw"], f"Bulk preview at {width}px: {shown}")
            if width == 1280:
                driver.execute("document.querySelector('[data-item-bulk-apply]').click();")
                driver.wait("var d = document.querySelector('#itemBulkEdit'); return (!d || getComputedStyle(d).display === 'none') && /1 Artikel geändert/.test(document.body.innerText)", 10)
                verify(sql(f"SELECT CONCAT(lifecycle, archivepublic) FROM item WHERE id = {first}") == "active1" and sql(f"SELECT CONCAT(lifecycle, archivepublic) FROM item WHERE id = {second}") == "phasing_out0", "The dialog did not apply exactly its preview")
                # The refreshed list offers the next bulk edit right away.
                driver.wait("return !!document.querySelector('#itemBulkEdit') && !!document.querySelector('[data-action=bulkedit]')", 10)
                driver.execute("document.querySelector('[data-action=bulkedit]').click();")
                driver.wait("return getComputedStyle(document.querySelector('#itemBulkEdit')).display !== 'none' && document.querySelector('[name=bulk-scope][value=filter]').checked", 5)
                verify(not driver.execute("return window.dwTestErrors"), "The second bulk edit raised errors")
                driver.execute("modalWindowClose(true);")
            checks += 1
        # The stock filter in the filter panel on desktop and phone: labelled, inside the page, the refreshed list shows only
        # items with stock and names the filter as a chip.
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/items/item/index?lifecycle=all")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('[data-select-id]')", 10)
            driver.execute("document.querySelector('button[data-action=filter]').click();")
            driver.wait("var f = document.querySelector('[name=stock]'); return !!f && f.offsetParent !== null", 5)
            driver.execute("var f = document.querySelector('[name=stock]'); f.value = 'available'; f.dispatchEvent(new Event('change', {bubbles: true}));")
            driver.wait("return !document.querySelector('[data-list-loading]') && !!document.querySelector('.dw-filter-chip[data-filter=stock]')", 15)
            filtered = driver.execute("""var f = document.querySelector('[name=stock]'), r = f.getBoundingClientRect();
                return {ids: [...document.querySelectorAll('[data-select-id]')].map(b => b.value), label: f.labels && f.labels.length ? f.labels[0].textContent.trim() : f.getAttribute('aria-label'),
                    inside: r.left >= 0 && r.right <= innerWidth + 1, overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors,
                    raw: /\\b(ITEMS|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText)};""")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"stock-filter-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify(str(item) in filtered["ids"] and str(empty) not in filtered["ids"] and filtered["label"] == "Bestand" and filtered["inside"] and filtered["overflow"] <= 1
                and not filtered["errors"] and not filtered["raw"], f"Stock filter at {width}px: {filtered}")
            driver.execute("var f = document.querySelector('[name=stock]'); f.value = 'belowminimum'; f.dispatchEvent(new Event('change', {bubbles: true}));")
            driver.wait(f"return !document.querySelector('[data-list-loading]') && !document.querySelector('[data-select-id][value=\"{item}\"]') && !!document.querySelector('[data-select-id][value=\"{low}\"]')", 15)
            minimum = driver.execute("""return {ids: [...document.querySelectorAll('[data-select-id]')].map(b => b.value), chip: (document.querySelector('.dw-filter-chip[data-filter=stock]') || {}).textContent,
                overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors};""")
            if shots:
                (shots / f"stock-minimum-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify(set(minimum["ids"]) == {str(low), str(reported)} and "Unter Mindestbestand" in (minimum["chip"] or "") and minimum["overflow"] <= 1 and not minimum["errors"],
                f"Minimum stock filter at {width}px: {minimum}")
            checks += 1
        # The technical product group on desktop and phone: the filter panel finds items without a group, and the bulk dialog
        # previews the group for the selection in words; the preview writes nothing. The list keeps its last filters, so the
        # stock filter of the step before is reset first.
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/items/item/index?lifecycle=all&stock=0&techgroupid=all&keyword=BULK-")
            driver.wait("return document.readyState === 'complete' && !!document.querySelector('[data-select-id]')", 10)
            driver.execute("document.querySelector('button[data-action=filter]').click();")
            driver.wait("var f = document.querySelector('[name=techgroupid]'); return !!f && f.offsetParent !== null", 5)
            driver.execute("var f = document.querySelector('[name=techgroupid]'); f.value = 'none'; f.dispatchEvent(new Event('change', {bubbles: true}));")
            driver.wait("return !document.querySelector('[data-list-loading]') && !!document.querySelector('.dw-filter-chip[data-filter=techgroupid]')", 15)
            grouped = driver.execute("""var f = document.querySelector('[name=techgroupid]'), r = f.getBoundingClientRect();
                return {ids: [...document.querySelectorAll('[data-select-id]')].map(b => b.value), label: f.labels && f.labels.length ? f.labels[0].textContent.trim() : f.getAttribute('aria-label'),
                    chip: document.querySelector('.dw-filter-chip[data-filter=techgroupid]').textContent, inside: r.left >= 0 && r.right <= innerWidth + 1,
                    overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors, raw: /\\b(ITEMS|MESSAGES)_[A-Z_]{3,}\\b/.test(document.body.innerText)};""")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"techgroup-filter-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify({str(first), str(second)} <= set(grouped["ids"]) and grouped["label"] == "Technische Produktgruppe" and "Ohne technische Produktgruppe" in grouped["chip"] and grouped["inside"]
                and grouped["overflow"] <= 1 and not grouped["errors"] and not grouped["raw"], f"Technical group filter at {width}px: {grouped}")
            driver.execute("document.querySelectorAll('[data-select-id]').forEach(box => { if (box.value === arguments[0]) box.click(); });", [str(first)])
            driver.execute("document.querySelector('[data-action=bulkedit]').click();")
            driver.wait("return getComputedStyle(document.querySelector('#itemBulkEdit')).display !== 'none'", 5)
            driver.execute("var d = document.querySelector('#itemBulkEdit'); d.querySelector('[name=bulk-scope][value=ids]').click(); d.querySelector('[name=bulk-techgroupid]').value = arguments[0]; d.querySelector('[data-item-bulk-preview-button]').click();", [bulk_group])
            driver.wait("return document.querySelector('[data-item-bulk-changes]').offsetParent !== null", 10)
            shown = driver.execute("""var d = document.querySelector('#itemBulkEdit'), r = d.getBoundingClientRect(), f = d.querySelector('[name=bulk-techgroupid]');
                return {text: d.querySelector('[data-item-bulk-changes]').innerText, label: f.labels && f.labels.length ? f.labels[0].textContent.trim() : '', inside: r.left >= 0 && r.right <= innerWidth + 1,
                    overflow: d.scrollWidth - d.clientWidth, page: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors};""")
            if shots:
                (shots / f"techgroup-bulk-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify("Technische Produktgruppe: - keine - → Schraubenverdichter" in shown["text"] and shown["label"] == "Technische Produktgruppe" and shown["inside"] and shown["overflow"] <= 1 and shown["page"] <= 1
                and not shown["errors"] and sql(f"SELECT IFNULL(techgroupid, '-') FROM item WHERE id = {first}") == "-", f"Technical group bulk preview at {width}px: {shown}")
            driver.execute("modalWindowClose(true);")
            checks += 1
        driver.navigate(f"http://127.0.0.1:{port}/items/item/index?lifecycle=all&techgroupid=all")
        # Choosing an item in a quote: the status shows as a badge in the list, and a marked item is still taken over.
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/sales/quote/edit/id/{quote}")
            driver.wait("return document.readyState === 'complete'", 10)
            verify(driver.execute("var tab = [...document.querySelectorAll('a.dw-tabs__link')].find(e => e.textContent.trim() === 'Positionen'); if (tab) tab.click(); return !!tab;"), "The quote has no positions tab")
            # The positions load after the tab opens and replace the toolbar; the search starts once nothing is pending.
            driver.wait("var input = document.querySelector('input.autocomplete--position'); return !!input && !!input.offsetParent && jQuery.active === 0", 15)
            before = int(sql(f"SELECT COUNT(*) FROM quotepos WHERE parentid = {quote} AND deleted = 0"))
            driver.execute("var input = document.querySelector('input.autocomplete--position'); input.scrollIntoView({block: 'center'}); input.focus(); input.value = 'Picker'; input.dispatchEvent(new Event('input', {bubbles: true}));")
            driver.wait("return document.querySelectorAll('.autocomplete__item').length === 3", 10)
            picker = driver.execute("""var list = document.querySelector('.autocomplete__list'), box = list.getBoundingClientRect();
                return {items: [...list.querySelectorAll('.autocomplete__item')].map(i => ({label: i.querySelector('.autocomplete__label').innerText.trim(),
                    badge: (i.querySelector('.autocomplete__label .dw-badge') || {}).className || '', subtitle: (i.querySelector('.autocomplete__subtitle') || {}).innerText || ''})),
                    left: box.left, right: box.right, width: innerWidth, overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors};""")
            labels = {entry["label"].split(" · ")[0]: entry for entry in picker["items"]}
            verify(labels.get("PK-1", {}).get("badge") == "" and labels["PK-1"]["subtitle"].strip() and "Auslaufdatum" not in labels["PK-1"]["subtitle"]
                   and labels.get("PK-2", {}).get("badge") == "dw-badge dw-badge--warning" and labels["PK-2"]["label"].endswith("Auslaufend")
                   and labels.get("PK-3", {}).get("badge") == "dw-badge dw-badge--warning" and labels["PK-3"]["label"].endswith("In Entwicklung")
                   and labels["PK-2"]["subtitle"].startswith("Nachfolger: PK-1"), f"Picker at {width}px: {picker}")
            verify(picker["left"] >= 0 and picker["right"] <= picker["width"] + 1 and picker["overflow"] <= 1 and not picker["errors"], f"Picker layout at {width}px: {picker}")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"picker-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            driver.execute("[...document.querySelectorAll('.autocomplete__item')].find(i => i.innerText.includes('PK-2')).click();")
            for _ in range(100):
                if int(sql(f"SELECT COUNT(*) FROM quotepos WHERE parentid = {quote} AND deleted = 0")) > before:
                    break
                time.sleep(0.1)
            verify(int(sql(f"SELECT COUNT(*) FROM quotepos WHERE parentid = {quote} AND deleted = 0")) == before + 1
                   and sql(f"SELECT sku FROM quotepos WHERE parentid = {quote} AND deleted = 0 ORDER BY id DESC LIMIT 1") == "PK-2", f"The phasing out item was not taken over at {width}px")
            verify(not driver.execute("return window.dwTestErrors;"), f"Script errors after choosing at {width}px")
            checks += 1
        # The relations tab on desktop and phone: the item search fills the item without saving the item itself, and
        # adding returns to the open tab with the new row.
        sku_before = sql(f"SELECT CONCAT_WS(',', sku, title) FROM item WHERE id = {new_item}")
        sql(f"INSERT INTO itemstock (itemid, warehouseid, quantity, clientid, deleted) VALUES ({part_item}, 1, 2.5, {client_id}, 0)")
        for count, (width, kind) in enumerate([(1280, "accessory"), (390, "sparepart")], 1):
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/items/item/edit/id/{new_item}")
            driver.wait("return document.readyState === 'complete'", 10)
            verify(driver.execute("var tab = [...document.querySelectorAll('a.dw-tabs__link')].find(e => e.textContent.trim() === 'Beziehungen'); if (tab) tab.click(); return !!tab;"), "The relations tab link is missing")
            driver.wait("return document.querySelector('[data-section=relations]').offsetParent !== null", 5)
            driver.execute("var f = document.querySelector('[name=relatedsearch]'); f.value = 'REL-' + arguments[0]; f.dispatchEvent(new Event('input', {bubbles: true}));", [str(part_item)])
            driver.wait("return !!document.querySelector('.autocomplete__item')", 10)
            driver.execute("document.querySelector('.autocomplete__item').click();")
            layout = driver.execute("""var s = document.querySelector('[data-section=relations]');
                return {picked: s.querySelector('[name=relateditemid]').value, overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors,
                    labelled: [...s.querySelectorAll('select, input:not([type=hidden])')].every(f => f.labels && f.labels.length > 0),
                    types: [...s.querySelectorAll('.dw-item-relations__add [name=type] option')].map(o => o.textContent.trim()),
                    raw: /\\b(ITEMS|MESSAGES)_[A-Z_]{3,}\\b/.test(s.innerText)};""")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"relations-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify({"Kompatibel", "Ähnlich", "Empfohlenes Zubehör"} <= set(layout["types"]) and "Zubehör" not in layout["types"], f"The relations tab at {width}px lacks compatible, similar or recommended accessory: {layout['types']}")
            verify(layout["picked"] == str(part_item) and layout["overflow"] <= 1 and not layout["errors"] and layout["labelled"] and not layout["raw"], f"Relations tab at {width}px: {layout}")
            # The former numbers below the relations: labelled fields inside the page, no raw text keys.
            aliases = driver.execute("""var s = document.querySelector('[data-section=aliases]'); if (!s) return null; s.scrollIntoView({block: 'start'});
                var r = s.getBoundingClientRect(); return {visible: !!s.offsetParent, right: r.right, overflow: document.documentElement.scrollWidth - innerWidth,
                    labelled: [...s.querySelectorAll('select, input:not([type=hidden])')].every(f => f.labels && f.labels.length > 0),
                    types: [...s.querySelectorAll('[name=aliastype] option')].map(o => o.textContent.trim()), raw: /\\b(ITEMS|MESSAGES)_[A-Z_]{3,}\\b/.test(s.innerText)};""")
            if shots:
                (shots / f"aliases-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify(aliases and aliases["visible"] and aliases["right"] <= width and aliases["overflow"] <= 1 and aliases["labelled"] and not aliases["raw"] and "Frühere Artikelnummer" in aliases["types"], f"Former numbers at {width}px: {aliases}")
            driver.execute("var form = document.querySelector('.dw-item-relations__add'); form.querySelector('[name=type]').value = arguments[0]; form.submit();", [kind])
            driver.wait(f"return document.readyState === 'complete' && document.querySelectorAll('[data-section=relations] tbody tr').length === {count}", 10)
            verify(driver.execute("return document.querySelector('#tabrelations').classList.contains('is-active')"), f"Adding a relation at {width}px does not return to the relations tab")
            verify(sql(f"SELECT COUNT(*) FROM itemrelation WHERE itemid = {new_item} AND relateditemid = {part_item} AND type = '{kind}' AND deleted = 0") == "1", f"The {kind} relation was not stored")
            # A spare part names its stock in the row, other relations do not.
            stock = driver.execute("""return [...document.querySelectorAll('[data-section=relations] tbody tr')].map(r => {var s = r.querySelector('.dw-item-relations__stock'), b = s && s.getBoundingClientRect();
                return {type: r.cells[0].textContent.trim(), stock: s ? s.textContent.trim() : null, inside: !s || (b.left >= 0 && b.right <= innerWidth + 1)};});""")
            if shots:
                driver.execute("document.querySelector('[data-section=relations] table').scrollIntoView({block: 'center'});")
                (shots / f"relations-stock-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify(all((row["stock"] == "Bestand: 2,5") == (row["type"] == "Ersatzteil") and row["inside"] for row in stock), f"Spare part stock at {width}px: {stock}")
            checks += 1
        verify(sql(f"SELECT CONCAT_WS(',', sku, title) FROM item WHERE id = {new_item}") == sku_before, "Picking the related item saved the item itself")
        # The suppliers tab on desktop and phone: the contact search fills the supplier, adding returns to the open tab.
        for count, width in enumerate([1280, 390], 1):
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/items/item/edit/id/{new_item}")
            driver.wait("return document.readyState === 'complete'", 10)
            # The internal remarks on the overview tab: labelled, with their hint, inside the page.
            remarks = driver.execute("""var o = [...document.querySelectorAll('a.dw-tabs__link')].find(e => e.textContent.trim() === 'Übersicht'); if (o) o.click(); var f = document.querySelector('textarea[name=notes]'); if (!f) return null; f.scrollIntoView({block: 'center'}); var r = f.getBoundingClientRect();
                return {visible: !!f.offsetParent, labelled: !!(f.labels && f.labels.length), right: r.right, overflow: document.documentElement.scrollWidth - innerWidth, hint: (f.closest('.dw-field') || document.body).innerText.includes('KI-Export')};""")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"notes-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify(remarks and remarks["visible"] and remarks["labelled"] and remarks["hint"] and remarks["right"] <= width and remarks["overflow"] <= 1, f"Internal remarks at {width}px: {remarks}")
            verify(driver.execute("var tab = [...document.querySelectorAll('a.dw-tabs__link')].find(e => e.textContent.trim() === 'Lieferanten'); if (tab) tab.click(); return !!tab;"), "The suppliers tab link is missing")
            driver.wait("return document.querySelector('[data-section=suppliers]').offsetParent !== null", 5)
            driver.execute("var f = document.querySelector('[name=suppliersearch]'); f.value = 'Werk Nord'; f.dispatchEvent(new Event('input', {bubbles: true}));")
            driver.wait("return !!document.querySelector('.autocomplete__item')", 10)
            driver.execute("document.querySelector('.autocomplete__item').click();")
            layout = driver.execute("""var s = document.querySelector('[data-section=suppliers]'), r = s.getBoundingClientRect();
                return {picked: s.querySelector('.dw-item-relations__add:not([data-item-supplier-form]) [name=contactid]').value, right: r.right, overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors,
                    labelled: [...s.querySelectorAll('select, input:not([type=hidden])')].every(f => f.labels && f.labels.length > 0), raw: /\\b(ITEMS|MESSAGES)_[A-Z_]{3,}\\b/.test(s.innerText)};""")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"suppliers-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify(layout["picked"] == str(plant) and layout["right"] <= width and layout["overflow"] <= 1 and not layout["errors"] and layout["labelled"] and not layout["raw"], f"Suppliers tab at {width}px: {layout}")
            driver.execute("var form = document.querySelector('[data-section=suppliers] .dw-item-relations__add:not([data-item-supplier-form])'); form.querySelector('[name=suppliersku]').value = 'W-' + arguments[0]; form.submit();", [str(width)])
            driver.wait(f"return document.readyState === 'complete' && document.querySelectorAll('[data-section=suppliers] > .dw-table-wrap tbody tr').length === {count}", 10)
            verify(driver.execute("return document.querySelector('#tabsuppliers').classList.contains('is-active')"), f"Adding a supplier at {width}px does not return to the suppliers tab")
            verify(sql(f"SELECT COUNT(*) FROM itemsupplier WHERE itemid = {new_item} AND contactid = {plant} AND suppliersku = 'W-{width}' AND deleted = 0") == "1", f"The supplier at {width}px was not stored")
            # The terms of the suppliers below them: the form picks a supplier of the item, adding returns to the tab.
            driver.execute("var form = document.querySelector('.dw-item-supplier-terms .dw-item-relations__add:not([data-item-supplier-form])'); form.querySelector('[name=value]').value = arguments[0]; form.submit();", [str(width // 100)])
            driver.wait(f"return document.readyState === 'complete' && document.querySelectorAll('.dw-item-supplier-terms tbody tr').length === {count}", 10)
            terms = driver.execute("""var s = document.querySelector('.dw-item-supplier-terms'); s.scrollIntoView(); var r = s.getBoundingClientRect();
                return {tab: document.querySelector('#tabsuppliers').classList.contains('is-active'), right: r.right, overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors,
                    labelled: [...s.querySelectorAll('select, input:not([type=hidden])')].every(f => f.labels && f.labels.length > 0), raw: /\\b(ITEMS|MESSAGES)_[A-Z_]{3,}\\b/.test(s.innerText), text: s.innerText};""")
            if shots:
                (shots / f"terms-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify(terms["tab"] and terms["right"] <= width and terms["overflow"] <= 1 and not terms["errors"] and terms["labelled"] and not terms["raw"] and f"{width // 100},00 % Rabatt" in terms["text"], f"Supplier terms at {width}px: {terms}")
            # Changing a supplier row: its button opens the filled form below the table, one form at a time, inside the page;
            # saving returns to the tab. A term's form opens the same way and closes again with Cancel.
            row = sql(f"SELECT id FROM itemsupplier WHERE itemid = {new_item} AND suppliersku = 'W-{width}' AND deleted = 0")
            driver.execute("document.querySelector('[aria-controls=item-supplier-edit-' + arguments[0] + ']').click();", [row])
            opened = driver.execute("""var f = document.getElementById('item-supplier-edit-' + arguments[0]), r = f.getBoundingClientRect();
                return {visible: !f.hidden && !!f.offsetParent, open: [...document.querySelectorAll('[data-item-supplier-form]')].filter(e => !e.hidden).length, sku: f.querySelector('[name=suppliersku]').value,
                    focus: f.contains(document.activeElement), expanded: document.querySelector('[aria-controls=item-supplier-edit-' + arguments[0] + ']').getAttribute('aria-expanded'),
                    right: r.right, overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors};""", [row])
            if shots:
                (shots / f"supplier-edit-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify(opened["visible"] and opened["open"] == 1 and opened["sku"] == f"W-{width}" and opened["focus"] and opened["expanded"] == "true" and opened["right"] <= width and opened["overflow"] <= 1 and not opened["errors"],
                f"Supplier change form at {width}px: {opened}")
            driver.execute("var f = document.getElementById('item-supplier-edit-' + arguments[0]); f.querySelector('[name=suppliersku]').value = 'E-' + arguments[1]; f.querySelector('[type=submit]').click();", [row, str(width)])
            driver.wait(f"return document.readyState === 'complete' && !!document.querySelector('[aria-controls=item-supplier-edit-{row}]') && document.body.innerText.includes('E-{width}')", 10)
            verify(driver.execute("return document.querySelector('#tabsuppliers').classList.contains('is-active')") and sql(f"SELECT suppliersku FROM itemsupplier WHERE id = {row}") == f"E-{width}", f"Changing a supplier at {width}px")
            term = driver.execute("var b = document.querySelector('[aria-controls^=item-terms-edit-]'); b.click(); var f = document.getElementById(b.getAttribute('aria-controls')); return {visible: !f.hidden && !!f.offsetParent, value: f.querySelector('[name=value]').value, right: f.getBoundingClientRect().right};")
            driver.execute("document.querySelector('[data-item-supplier-form]:not([hidden]) [data-item-supplier-cancel]').click();")
            closed = driver.execute("return {open: [...document.querySelectorAll('[data-item-supplier-form]')].filter(e => !e.hidden).length, focus: document.activeElement.getAttribute('aria-controls') || '', errors: window.dwTestErrors};")
            verify(term["visible"] and term["value"] and term["right"] <= width and closed["open"] == 0 and closed["focus"].startswith("item-terms-edit-") and not closed["errors"], f"Term change form at {width}px: {term} {closed}")
            checks += 1
        # The purchase price row on the permission tab: readable label, two boxes, inside the page.
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            driver.navigate(f"http://127.0.0.1:{port}/admin/user/edit/id/{admin_id}")
            driver.wait("return document.readyState === 'complete'", 10)
            verify(driver.execute("var tab = [...document.querySelectorAll('a.dw-tabs__link')].find(e => e.textContent.trim() === 'Benutzerrechte'); if (tab) tab.click(); return !!tab;"), "The permission tab is missing")
            driver.wait("var b = document.querySelector('[name=items__purchaseprice__view]'); return !!b && b.offsetParent !== null", 5)
            time.sleep(0.25)  # the tab fades in for 0.15 s
            row = driver.execute("""var box = document.querySelector('[name=items__purchaseprice__view]'), row = box.closest('tr'); row.scrollIntoView({block: 'center'});
                var r = row.getBoundingClientRect(); return {label: row.querySelector('.dw-permission-controller').innerText.trim(), boxes: row.querySelectorAll('input[type=checkbox]').length,
                    checked: [...row.querySelectorAll('input[type=checkbox]')].map(b => b.checked), left: r.left, overflow: document.documentElement.scrollWidth - innerWidth, errors: window.dwTestErrors,
                    raw: /\\b(ADMIN|ITEMS)_[A-Z_]{3,}\\b/.test(document.body.innerText)};""")
            if shots:
                shots.mkdir(parents=True, exist_ok=True)
                (shots / f"purchase-price-permission-{width}.png").write_bytes(base64.b64decode(driver.command("GET", "/screenshot")))
            verify(row["label"] == "Einkaufspreise (EK und Marge)" and row["boxes"] == 2 and row["checked"] == [True, True] and row["left"] >= 0
                   and row["overflow"] <= 1 and not row["errors"] and not row["raw"], f"The purchase price row at {width}px: {row}")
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

print(f"PASS: {checks} real HTTP brand, series, product status, item picker, history, filter, bulk edit, deletion and DE desktop/mobile layout checks")
