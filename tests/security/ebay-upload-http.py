#!/usr/bin/env python3
"""eBay article file and SFTP upload end to end through isolated Apache, PHP and MariaDB with the real phpseclib of
vendor/ (no simulated library) and the loopback SFTP server of tests/security/sftp_server.py (synthetic credentials, no
external network): the administrator saves the password, fetches and confirms the server key as ssh-keygen shows it, the
sync creates the article file, the upload sends exactly that archive after the key check on the same connection, and a
changed server key stops the upload before the login. Run in a fresh installation from the source code archive of a tag
after `composer install --no-dev`, it checks the vendor/ that command installed from composer.lock."""
import base64
import grp
import http.client
import importlib.util
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import time
from urllib.parse import urlencode
import zipfile

root = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(Path(__file__).resolve().parent))
from sftp_server import HostKey, SftpServer  # noqa: E402

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

apache = shutil.which('apache2')
if not apache:
    raise SystemExit('Apache is required for this HTTP regression test')
if not (root / 'vendor/phpseclib/phpseclib').is_dir():
    raise SystemExit('vendor/ without phpseclib: run composer install --no-dev (the source archive has no vendor/)')
PASSWORD = 'isolated-ebay-upload-test-only'
DATABASE = 'dewawi_ebay_upload_test'
SFTP_PASSWORD = 'Synthetisches Upload-Pässwort ' + os.urandom(4).hex()
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-ebay-upload-'))
database = server = sftp = None
try:
    init = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if init.returncode:
        raise SystemExit(init.stdout)
    sock = str(work / 'mysql.sock')
    database = subprocess.Popen(['mariadbd', '--no-defaults', '--user=root', '--datadir=' + str(work / 'data'), '--socket=' + sock, '--skip-networking',
                                 '--tmpdir=' + str(work),
                                 '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'],
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(100):
        if database.poll() is not None:
            raise SystemExit((work / 'server.log').read_text())
        if Path(sock).exists() and subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + sock, '--user=root', 'ping'], capture_output=True).returncode == 0:
            break
        time.sleep(0.1)
    client = ['mariadb', '--no-defaults', '--socket=' + sock, '--user=root', '--batch', '--skip-column-names']
    subprocess.run(client + ['-e', f'CREATE DATABASE {DATABASE} CHARACTER SET utf8mb4'], check=True)
    for name in ['structure.sql', 'data.sql']:
        with open(root / 'install/config' / name, 'rb') as sql_file:
            subprocess.run(client + [DATABASE], stdin=sql_file, check=True)

    def sql(statement):
        return subprocess.run(client + [DATABASE, '-e', statement], check=True, capture_output=True, text=True).stdout.strip()

    def account(column):
        return sql(f'SELECT IFNULL({column}, "NULL") FROM ebayaccount WHERE id = 1')

    # Isolated SFTP server on loopback with an ssh-keygen host key; a second key stands for a changed server.
    keys = {name: HostKey.create(work / f'host-{name}', 'ed25519') for name in ['a', 'b']}
    sftp = SftpServer(keys['a'], SFTP_PASSWORD, work / 'sftp-root')

    # Tenant 1: administrator; an eBay account on that server with one listed item (image of 600 px).
    modern = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    sql("DELETE FROM user; "
        f"INSERT INTO user (id, username, password, name, email, admin, clientid, activated, deleted) VALUES (1, 'ebay-admin', '{modern}', 'Ebay Admin', 'admin@example.invalid', 1, 1, 1, 0);")
    sql("INSERT INTO ebayaccount (id, clientid, userid, locale, ftphost, ftpport, ftpusername) VALUES "
        f"(1, 1, 'shop-seller', 'de_DE', '{sftp.host}', '{sftp.port}', 'seller'); "
        "INSERT INTO ebaytemplate (accountid, clientid, logo, html) VALUES (1, 1, '', '<h1>%TITLE%</h1>'); "
        "INSERT INTO taxrate (id, clientid, name, rate) VALUES (901, 1, 'VAT', 19); "
        "INSERT INTO manufacturer (id, clientid, name, description) VALUES (901, 1, 'Upload brand', 'Upload brand'); "
        "INSERT INTO item (id, clientid, catid, shopid, sku, title, description, price, taxid, manufacturerid, type) "
        "VALUES (901, 1, 0, 0, 'UPLOAD-901', 'Upload item', 'Upload description', 10, 901, 901, 'stockItem'); "
        "INSERT INTO itematr (parentid, itemid, atrsetid, title, description, clientid) VALUES (0, 901, 0, 'Detail', 'Upload colour', 1); "
        "INSERT INTO media (parentid, module, controller, type, url, clientid) VALUES (901, 'items', 'item', 'image', 'product.png', 1); "
        "INSERT INTO ebaylisting (accountid, itemid, clientid) VALUES (1, 901, 1);")

    site = work / 'site'
    for folder in ['cache', 'session', 'logs', 'files/ebay/1/0/1', 'media/1/0/1/images', 'configs']:
        (site / folder).mkdir(parents=True)
    # The runtime libraries (vendor/, added below) are those composer install put into this source tree; nothing is simulated.
    for name in ['application', 'library', 'languages', 'templates', 'js', 'css', 'images']:
        (site / name).symlink_to(root / name, target_is_directory=True)
    for name in ['application.ini', 'version.php']:
        (site / 'configs' / name).symlink_to(root / 'configs' / name)
    shutil.copy(root / 'index.php', site / 'index.php')
    shutil.copy(root / '.htaccess', site / '.htaccess')
    (site / 'configs/database.ini').write_text('[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.username = root\n'
                                               f'resources.db.params.password = ""\nresources.db.params.dbname = {DATABASE}\nresources.db.params.charset = utf8mb4\n')
    # Loopback is refused unless the installation allows it; this one allows only the test server's address.
    (site / 'configs/mail.ini').write_text(f'[network]\nallow[] = {sftp.host}/32\n')
    subprocess.run(['php', '-r', '$i = imagecreatetruecolor(600, 600); imagepng($i, $argv[1]);', '--', str(site / 'media/1/0/1/images/product.png')], check=True)

    with socket.socket() as port_socket:
        port_socket.bind(('127.0.0.1', 0))
        port = port_socket.getsockname()[1]
    modules = Path('/usr/lib/apache2/modules')
    php_log = work / 'php.log'
    (work / 'apache.conf').write_text(f'''
ServerRoot "{work}"
DefaultRuntimeDir "{work}"
PidFile "{work}/apache.pid"
Listen 127.0.0.1:{port}
ServerName localhost
User {pwd.getpwuid(os.getuid()).pw_name}
Group {grp.getgrgid(os.getgid()).gr_name}
ErrorLog "{work}/error.log"
LogLevel warn
LoadModule mpm_prefork_module "{modules}/mod_mpm_prefork.so"
LoadModule authz_core_module "{modules}/mod_authz_core.so"
LoadModule rewrite_module "{modules}/mod_rewrite.so"
LoadModule php_module "{modules}/libphp8.3.so"
StartServers 2
MinSpareServers 2
DocumentRoot "{site}"
php_admin_value pdo_mysql.default_socket "{sock}"
php_admin_value mysqli.default_socket "{sock}"
php_admin_value error_log "{php_log}"
php_admin_flag log_errors on
<Directory "{site}">
    AllowOverride All
    Options FollowSymLinks
    Require all granted
</Directory>
<FilesMatch "\\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
''')
    server = subprocess.Popen([apache, '-f', str(work / 'apache.conf'), '-DFOREGROUND'], stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, start_new_session=True)
    for _ in range(100):
        if server.poll() is not None:
            raise SystemExit(server.communicate()[1].decode())
        try:
            with socket.create_connection(('127.0.0.1', port), timeout=0.1):
                break
        except OSError:
            time.sleep(0.05)

    pages = []
    cookies = {}
    csrf = None

    def request(method, path, fields=None):
        global csrf
        sent = {'Host': 'localhost', 'User-Agent': 'DEWAWI isolated eBay upload test'}
        if cookies:
            sent['Cookie'] = '; '.join(f'{name}={value}' for name, value in cookies.items())
        body = None
        if method == 'POST':
            body = urlencode(fields or {})
            sent['Content-Type'] = 'application/x-www-form-urlencoded'
            if csrf:
                sent['X-DEWAWI-CSRF'] = csrf
        connection = http.client.HTTPConnection('127.0.0.1', port, timeout=120)
        connection.request(method, path, body, sent)
        response = connection.getresponse()
        payload = response.read().decode('utf-8', 'replace')
        connection.close()
        for name, value in response.getheaders():
            if name.lower() == 'set-cookie':
                key, _, content = value.partition(';')[0].partition('=')
                if content in ('', 'deleted'):
                    cookies.pop(key, None)
                else:
                    cookies[key] = content
        token = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', payload)
        if token:
            csrf = token.group(1)
        check(response.status != 500, f'Application error for {method} {path}: {payload[:300]} {php_log.read_text()[-2000:] if php_log.exists() else ""}')
        pages.append(payload)
        location = re.sub(r'^https?://[^/]+', '', response.getheader('Location') or '')
        if location:
            return request('GET', location)
        return response.status, payload

    def messages(page):
        return re.sub(r'\s+', ' ', ' '.join(re.findall(r'<div class="dw-alert[^"]*"[^>]*>\s*<ul>(.*?)</ul>', page, re.S)))

    def events():
        time.sleep(0.2)
        found = sftp.take()
        return found, {e['connection'] for e in found}

    status, page = request('GET', '/users/user/login')
    token = re.search(r'name="_csrf" value="([a-f0-9]{64})"', page)
    request('POST', '/users/user/login', {'username': 'ebay-admin', 'password': PASSWORD, 'stayLoggedIn': '0', '_csrf': token.group(1) if token else ''})
    request('GET', '/ebay/account')
    check(csrf, 'Login failed')

    # Without vendor/ (composer install not run) the setup page says so; the article file does not need it.
    status, page = request('GET', '/ebay/account/view/id/1')
    check('Installation unvollständig ist' in page, 'Missing runtime libraries not reported on the setup page')
    if os.environ.get('DEWAWI_EBAY_SHOTS') and shutil.which('chromedriver'):
        # Screenshots of that page at 1280 and 390 px into DEWAWI_EBAY_SHOTS.
        spec = importlib.util.spec_from_file_location('ebay_upload_browser', root / 'tests/site/accessibility-http.py')
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        driver = module.WebDriver()
        try:
            driver.navigate(f'http://localhost:{port}/users/user/login')
            driver.execute("document.querySelector('[name=username]').value = 'ebay-admin'; document.querySelector('[name=password]').value = arguments[0]; window.dwSubmitted = true;", [PASSWORD])
            driver.click('#user button[type=submit]')
            driver.wait("return !window.dwSubmitted && document.readyState === 'complete'", 10)
            for width in [1280, 390]:
                driver.emulate_viewport(width)
                driver.navigate(f'http://localhost:{port}/ebay/account/view/id/1')
                check(driver.execute('return document.documentElement.scrollWidth <= innerWidth + 1'), f'Setup page overflows at {width} px')
                Path(os.environ['DEWAWI_EBAY_SHOTS']).mkdir(parents=True, exist_ok=True)
                Path(os.environ['DEWAWI_EBAY_SHOTS'], f'ebay-setup-incomplete-{width}.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
        finally:
            driver.close()
    status, page = request('POST', '/ebay/index/sync/accountid/1', {})
    export = site / 'files/ebay/1/0/1'
    csv = (export / 'product-shop-seller.csv').read_text() if (export / 'product-shop-seller.csv').exists() else ''
    check('UPLOAD-901' in csv and 'Upload colour' in csv and (export / 'product-shop-seller.zip').is_file(), 'Article file not created: ' + messages(page) + (site / 'logs/ebay-1.log').read_text()[-1000:])
    with zipfile.ZipFile(export / 'product-shop-seller.zip') as archive:
        check(archive.namelist() == ['product-shop-seller.csv'] and archive.read('product-shop-seller.csv').decode() == csv, 'Archive does not contain the article file')
    check(sftp.take() == [], 'Connected to the upload server without vendor/')
    (site / 'vendor').symlink_to(root / 'vendor', target_is_directory=True)
    check('Installation unvollständig ist' not in request('GET', '/ebay/account/view/id/1')[1], 'Runtime libraries of vendor/ not found')

    # Saving the password encrypts it and fetches the server key without logging in.
    status, page = request('POST', '/ebay/account/server/id/1', {'ftphost': sftp.host, 'ftpport': str(sftp.port), 'ftpusername': 'seller', 'password': SFTP_PASSWORD})
    found, connections = events()
    check(account('ftpcredential').startswith('v2:') and account('ftptoken') == 'NULL', 'Password not stored encrypted')
    check(len(connections) == 1 and [e['event'] for e in found][:2] == ['connection', 'kex'] and not any(e['event'] in ('auth', 'upload') for e in found), 'Key retrieval logged in: ' + json.dumps(found))
    fingerprint = keys['a'].keygen_fingerprint()
    check(fingerprint in page and 'Diesem Schlüssel vertrauen' in page, 'Fetched key not shown as ssh-keygen shows it: ' + messages(page))
    status, page = request('POST', '/ebay/account/hostkey/id/1', {'step': 'trust', 'fingerprint': fingerprint})
    check(account('ftphostkey') == f'{sftp.host} {sftp.port} ssh-ed25519 {fingerprint}' and 'Serverschlüssel bestätigt' in messages(page), 'Server key not confirmed')

    # Upload: key check, then the login on that connection, then exactly this archive.
    status, page = request('POST', '/ebay/index/upload/accountid/1', {})
    found, connections = events()
    uploaded = work / 'sftp-root/store/product/product-shop-seller.zip'
    check(re.search('hochgeladen', messages(page)) and account('uploaded') != 'NULL', 'Upload not reported: ' + messages(page) + json.dumps(found))
    logins = [e['matched'] for e in found if e['event'] == 'auth' and e['method'] == 'password']
    check(len(connections) == 1 and [e['event'] for e in found][:4] == ['connection', 'kex', 'service', 'auth'] and logins == [True]
          and [e['fingerprint'] for e in found if e['event'] == 'kex'] == [keys['a'].fingerprint], 'Login not after the key check on the same connection: ' + json.dumps(found))
    check(uploaded.is_file() and uploaded.read_bytes() == (export / 'product-shop-seller.zip').read_bytes(), 'Uploaded archive differs from the article file')

    # A changed server key stops the upload before the login; nothing is uploaded or recorded.
    sftp.keys = [keys['b']]
    uploaded.unlink()
    sql('UPDATE ebayaccount SET uploaded = NULL WHERE id = 1')
    status, page = request('POST', '/ebay/index/upload/accountid/1', {})
    found, connections = events()
    check('anderen als dem bestätigten Schlüssel' in messages(page) and account('uploaded') == 'NULL' and not uploaded.exists(), 'Changed key not refused: ' + messages(page))
    check(len(connections) == 1 and 'kex' in [e['event'] for e in found] and not any(e['event'] in ('service', 'auth', 'upload') for e in found), 'Changed key received the password: ' + json.dumps(found))

    # No secret in pages, logs, sessions or server events.
    logs = ''.join(path.read_text(errors='replace') for path in [php_log, work / 'error.log', site / 'logs/ebay-1.log'] if path.exists())
    logs += ''.join(path.read_text(errors='replace') for path in (site / 'session').glob('*'))
    key_file = (site / 'configs/mail-credentials.key').read_text().split()[1]
    for value in [SFTP_PASSWORD, key_file, account('ftpcredential')]:
        check(value not in '\n'.join(pages) and value not in logs, 'Secret in a page, log or session file')
    check('Upload for account 1 successful' in (site / 'logs/ebay-1.log').read_text(), 'Upload result not logged')
    print(f'PASS: {checks} eBay article file and SFTP upload checks end to end with the real phpseclib of vendor/ (missing vendor/ reported, '
          'article file without it, key confirmation, upload after the key check on the same connection, changed key refused, no secrets)')
finally:
    if server is not None:
        os.killpg(server.pid, 15)
        server.wait(timeout=20)
    if database is not None:
        database.terminate()
        database.wait(timeout=20)
    if sftp is not None:
        sftp.stop()
    shutil.rmtree(work)
