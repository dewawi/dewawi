#!/usr/bin/env python3
"""Exercise list footers through the real front controller with an isolated MariaDB and site copy."""

from pathlib import Path
import atexit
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
DATABASE = "dewawi_list_footer_test"

# A fresh installation (structure.sql, data.sql with its administrator) in a MariaDB server of this run, served from a
# site copy whose configs/database.ini names that server; the configuration of the checkout is never read.
work = Path(tempfile.mkdtemp(prefix="dewawi-list-footer-"))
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
    [*php, "-d", "opcache.enable_cli=0", "-S", f"127.0.0.1:{port}", "index.php"],
    cwd=root,
    stdout=subprocess.PIPE,
    stderr=subprocess.PIPE,
    text=True,
    start_new_session=True,
)


# The session token of the pages, which global.js sends with every POST, as the browser does.
csrf_token = ""


def request(path, data=None, ajax=False, expected=200):
    global csrf_token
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
    connection.close()
    error = re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", content)).strip()
    verify(status == expected, f"{path} returned HTTP {status}: {error[:2000]}")
    if token := re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', content):
        csrf_token = token.group(1)
    return content


def verify_footer(content, route, monetary):
    verify(content.count('class="dw-list-footer"') == 1, f"{route} does not contain exactly one list footer")
    verify('class="dw-list-footer__metric"' in content, f"{route} has no record-count metric")
    amount_count = content.count('class="dw-list-footer__amount"')
    verify((amount_count > 0) == monetary, f"{route} has an unexpected monetary summary state")
    for key in ["LIST_RECORDS", "LIST_TOTAL_VALUE", "LIST_FILTERED_VALUE", "LIST_PAGE_VALUE"]:
        verify(f">{key}<" not in content, f"{route} exposes the raw translation key {key}")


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

    monetary_routes = {
        "/items/stock",
        "/processes/process",
        "/purchases/quoterequest",
        "/purchases/purchaseorder",
        "/sales/quote",
        "/sales/salesorder",
        "/sales/deliveryorder",
        "/sales/invoice",
        "/sales/creditnote",
        "/sales/reminder",
    }
    regular_routes = [
        "/admin/category",
        "/admin/client",
        "/admin/country",
        "/admin/currency",
        "/admin/deliverytime",
        "/admin/export",
        "/admin/footer",
        "/admin/manufacturer",
        "/admin/menu",
        "/admin/module",
        "/admin/page",
        "/admin/paymentmethod",
        "/admin/shippingmethod",
        "/admin/shop",
        "/admin/slide",
        "/admin/tag",
        "/admin/taxrate",
        "/admin/template",
        "/admin/uom",
        "/admin/user",
        "/admin/warehouse",
        "/campaigns/campaign",
        "/contacts/contact",
        "/items/item",
        "/items/itemlist",
        "/items/ledger",
        "/items/pricerule",
        "/items/stock",
        "/processes/process",
        "/purchases/quoterequest",
        "/purchases/purchaseorder",
        "/sales/quote",
        "/sales/salesorder",
        "/sales/deliveryorder",
        "/sales/invoice",
        "/sales/creditnote",
        "/sales/reminder",
        "/tasks/task",
    ]
    for route in regular_routes:
        verify_footer(request(route), route, route in monetary_routes)
        checks += 1

    # Stock taking moved to the ledger in 1.1.3 and its table is gone; the old pages were removed with VM-04 and stay closed:
    # no page answers, and the former creation form is refused as a GET like any other add action.
    for route, status in [("/items/inventory", 404), ("/items/inventory/add", 405), ("/items/inventory/edit/id/1", 404)]:
        request(route, expected=status)
        checks += 1

    for route in [
        "/items/stock",
        "/processes/process",
        "/purchases/quoterequest",
        "/purchases/purchaseorder",
    ]:
        response = json.loads(request(
            route + "/search",
            {
                "keyword": "dewawi-footer-no-match",
                "page": 1,
                "limit": 1,
                "context_action": "index",
            },
            True,
        ))
        verify(isinstance(response.get("toolbar"), str), f"{route} AJAX response has no toolbar")
        ajax_content = response.get("content", "")
        verify_footer(ajax_content, route + "/search", True)
        verify("0,00" in ajax_content, f"{route} no-match search has no zero-value summary")
        checks += 1

    verify_footer(
        request("/items/stock?stockdate=2026-02-31"),
        "/items/stock invalid stock date",
        True,
    )
    checks += 1

    historical = request("/items/stock?stockdate=2026-10-01")
    verify('class="dw-list-footer__amount"' not in historical, "Historical stock exposes a current stock value")
    checks += 1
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

print(f"PASS: {checks} real HTTP list footer, AJAX, empty-result and stock-date cases")
