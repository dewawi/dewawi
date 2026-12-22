#!/usr/bin/env python3
"""Attachments of a contact (contacts/attachment/upload) through the regular application: isolated Apache, PHP and
MariaDB with the real index.php, Bootstrap and plugin chain (ACL, CSRF, tenant). One, six and ten files at once are all
taken, eleven are refused with nothing stored, as are a file whose content does not match its type and an empty one;
a user of another tenant cannot upload to the contact. Synthetic data only; nothing leaves the loopback."""
import grp
import http.client
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import signal
import socket
import subprocess
import tempfile
import time
from urllib.parse import urlencode

# A timeout or kill sends SIGTERM: run the cleanup below as on an interrupt.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which('apache2')
if not apache:
    raise SystemExit('Apache is required for this test')
PASSWORD = 'isolated-attachment-upload-test-only'
DATABASE = 'dewawi_attachment_upload_test'

checks = 0


def check(condition, message):
    global checks
    if not condition:
        log = work / 'php.log'
        raise AssertionError(message + ('\n' + log.read_text()[-3000:] if log.exists() else ''))
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-attachment-upload-'))
database = server = None
try:
    init = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'],
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if init.returncode:
        raise SystemExit(init.stdout)
    sock = str(work / 'mysql.sock')
    (work / 'dbtmp').mkdir()
    database = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(work / 'data'), '--socket=' + sock, '--skip-networking', '--tmpdir=' + str(work / 'dbtmp'),
                                 '--pid-file=' + str(work / 'server.pid'), '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=64M', '--innodb-log-file-size=16M'],
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(100):
        if database.poll() is not None:
            raise SystemExit((work / 'server.log').read_text())
        if Path(sock).exists() and subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + sock, '--user=root', 'ping'], capture_output=True).returncode == 0:
            break
        time.sleep(0.1)
    client = ['mariadb', '--no-defaults', '--socket=' + sock, '--user=root', '--batch', '--skip-column-names', '--default-character-set=utf8mb4']
    subprocess.run(client + ['-e', f'CREATE DATABASE {DATABASE} CHARACTER SET utf8mb4'], check=True)
    for name in ['structure.sql', 'data.sql']:
        with open(root / 'install/config' / name, 'rb') as sql_file:
            subprocess.run(client + [DATABASE], stdin=sql_file, check=True)

    def sql(statement):
        return subprocess.run(client + [DATABASE, '-e', statement], check=True, capture_output=True, text=True).stdout.rstrip('\n')

    def php(code):
        script = ('<?php error_reporting(E_ALL & ~E_DEPRECATED); set_include_path(' + json.dumps(str(root / 'library')) + ');'
                  ' spl_autoload_register(static function ($class) { if ($path = stream_resolve_include_path(str_replace("_", "/", $class) . ".php")) require_once $path; });'
                  f" $db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => {json.dumps(sock)}, 'username' => 'root', 'password' => '', 'dbname' => '{DATABASE}', 'charset' => 'utf8mb4']);"
                  ' $row = static function (string $table, array $values) use ($db): int {'
                  "  foreach ($db->fetchAll(\"SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'\", [$table]) as $column) {"
                  "   $values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,"
                  "    in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }]; }"
                  '  $db->insert($table, $values); return (int)$db->lastInsertId(); };' + code)
        result = subprocess.run(['php'], input=script, capture_output=True, text=True, timeout=300)
        if result.returncode:
            raise RuntimeError(result.stdout + result.stderr)
        return json.loads(result.stdout or 'null')

    # Tenant 1 with a contact; Anna (3101, tenant 1) and Fritz (3201, tenant 2) may view, add and edit contacts.
    hashed = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    seed = php(r'''
$db->query("SET SESSION sql_mode = ''");
foreach (['permission', 'user'] as $table) $db->query('DELETE FROM ' . $table);
$db->query("INSERT INTO client (id, parentid, company, deleted) VALUES (2, 0, 'Fremder Mandant', 0)");
$db->query("INSERT INTO config (id, timezone, language, clientid) VALUES (2, 'Europe/Berlin', 'de_DE', 2)");
foreach ([3101 => ['anna', 1], 3201 => ['fritz', 2]] as $id => [$name, $client]) {
	$row('user', ['id' => $id, 'username' => 'au-' . $name, 'password' => HASH, 'name' => ucfirst($name) . ' Test', 'email' => $name . '@firma.test', 'admin' => 0, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'default' => json_encode(['index' => ['view']]), 'contacts' => json_encode(['contact' => ['view', 'add', 'edit']])]);
}
echo json_encode(['contact' => $row('contact', ['id' => 3111, 'contactid' => 3111, 'name1' => 'Anhang Kunde GmbH', 'clientid' => 1, 'deleted' => 0])]);
'''.replace('HASH', "'" + hashed + "'"))


    site = work / 'site'
    for folder in ['cache', 'session', 'logs', 'files', 'media', 'configs']:
        (site / folder).mkdir(parents=True)
    for name in ['application', 'library', 'languages', 'templates', 'js', 'css', 'images']:
        (site / name).symlink_to(root / name, target_is_directory=True)
    for name in ['application.ini', 'version.php']:
        (site / 'configs' / name).symlink_to(root / 'configs' / name)
    shutil.copy(root / 'index.php', site / 'index.php')
    shutil.copy(root / '.htaccess', site / '.htaccess')
    (site / 'configs/database.ini').write_text('[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.username = root\n'
                                               f'resources.db.params.password = ""\nresources.db.params.dbname = {DATABASE}\nresources.db.params.charset = utf8mb4\n')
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
LoadModule mime_module "{modules}/mod_mime.so"
LoadModule php_module "{modules}/libphp8.3.so"
TypesConfig /etc/mime.types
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

    class Session:
        def __init__(self):
            self.cookies = {}

        def request(self, method, path, fields=None, headers=None):
            sent = {'Host': 'localhost', **(headers or {})}
            if self.cookies:
                sent['Cookie'] = '; '.join(f'{name}={value}' for name, value in self.cookies.items())
            body = None
            if fields is not None:
                body = urlencode(fields, doseq=True)
                sent['Content-Type'] = 'application/x-www-form-urlencoded'
            connection = http.client.HTTPConnection('127.0.0.1', port, timeout=120)
            connection.request(method, path, body, sent)
            response = connection.getresponse()
            payload = response.read().decode('utf-8', 'replace')
            connection.close()
            for name, value in response.getheaders():
                if name.lower() == 'set-cookie':
                    key, _, content = value.partition(';')[0].partition('=')
                    if content in ('', 'deleted'):
                        self.cookies.pop(key, None)
                    else:
                        self.cookies[key] = content
            return response.status, response.getheader('Location') or '', payload

    def login(username):
        session = Session()
        _, _, page = session.request('GET', '/users/user/login')
        token = re.search(r'name="_csrf" value="([a-f0-9]{64})"', page)
        status, location, _ = session.request('POST', '/users/user/login', {'username': username, 'password': PASSWORD, 'stayLoggedIn': '0', '_csrf': token.group(1) if token else ''})
        check(status == 302 and '/users/user/login' not in location, f'Login failed for {username}: {status} {location}')
        return session

    def text(body):
        return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', re.sub(r'<(script|style)\b.*?</\1>', ' ', body, flags=re.S)))

    PDF = b'%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n'
    path = f"/contacts/attachment/upload/cmodule/contacts/ccontroller/contact/id/{seed['contact']}"

    def upload(session, files):
        # The upload form of the contact, then its files in one request, as the form sends them.
        status, location, page = session.request('GET', path)
        token = re.search(r'name="_csrf" value="([a-f0-9]{64})"', page)
        boundary = 'dewawi-attachment-upload'
        parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="_csrf"\r\n\r\n{token.group(1) if token else ""}\r\n'.encode()]
        for filename, content in files:
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="file[]"; filename="{filename}"\r\nContent-Type: application/pdf\r\n\r\n'.encode() + content + b'\r\n')
        body = b''.join(parts) + f'--{boundary}--\r\n'.encode()
        headers = {'Host': 'localhost', 'Content-Type': f'multipart/form-data; boundary={boundary}', 'Cookie': '; '.join(f'{k}={v}' for k, v in session.cookies.items())}
        connection = http.client.HTTPConnection('127.0.0.1', port, timeout=120)
        connection.request('POST', path, body, headers)
        response = connection.getresponse()
        payload = response.read().decode('utf-8', 'replace')
        connection.close()
        return response.status, payload

    def stored():
        return sql(f"SELECT filename FROM emailattachment WHERE module = 'contacts' AND controller = 'contact' AND documentid = {seed['contact']} AND deleted = 0 ORDER BY id").split('\n')

    def files():
        return sorted(p.name for p in (site / 'files/attachments').rglob('*') if p.is_file()) if (site / 'files/attachments').exists() else []

    anna, fritz = login('au-anna'), login('au-fritz')
    status, location, page = anna.request('GET', path)
    check(status == 200 and 'data-attachment-upload' in page and 'type="file"' in page, f'upload form: {status} {location} {page[:300]}')

    # (a) One, six and ten files at once are all taken (six or more were refused while the files were counted twice).
    expected = ['']
    for prefix, count in [('one', 1), ('six', 6), ('ten', 10)]:
        names = [f'{prefix}-{n}.pdf' for n in range(1, count + 1)]
        status, body = upload(anna, [(name, PDF) for name in names])
        expected = [name for name in expected if name] + names
        check(status == 200 and 'data-upload-result="confirmed"' in body and 'Datensätze wurden erfolgreich hochgeladen.' in text(body), f'{count} files at once: {status} {text(body)[:400]}')
        check(stored() == expected and files() == sorted(expected), f'{count} files at once are not all stored: {stored()} {files()}')
        for name in names:
            file = next((site / 'files/attachments').rglob(name))
            check(file.read_bytes() == PDF, f'{name} changed its bytes')

    # (b) Refused, with nothing stored: eleven files, a content that is not its type, an empty file.
    for files_sent, message in [([(f'eleven-{n}.pdf', PDF) for n in range(1, 12)], 'Bitte wählen Sie höchstens zehn Dateien aus.'),
                                ([('script.pdf', b'<?php echo 1;')], 'Dieser Dateityp oder Dateiinhalt wird nicht unterstützt.'),
                                ([('empty.pdf', b'')], 'Dieser Dateityp oder Dateiinhalt wird nicht unterstützt.')]:
        status, body = upload(anna, files_sent)
        check(status == 400 and message in text(body) and 'data-upload-result="error"' in body, f'{files_sent[0][0]} is not refused: {status} {text(body)[:400]}')
        check(stored() == expected and files() == sorted(expected), f'{files_sent[0][0]} left something behind: {stored()} {files()}')

    # (c) A user of the other tenant cannot upload to the contact.
    status, body = upload(fritz, [('foreign.pdf', PDF)])
    check(status == 404 and 'data-upload-result="confirmed"' not in body, f'tenant 2 uploads to the contact of tenant 1: {status} {text(body)[:300]}')
    check(stored() == expected and files() == sorted(expected), f'The upload of tenant 2 left something behind: {stored()} {files()}')

    log = php_log.read_text() if php_log.exists() else ''
    check('Fatal error' not in log and 'Uncaught' not in log, 'PHP errors: ' + log[-2000:])
    print(f'PASS: {checks} checks of uploading attachments to a contact through the real application (1, 6, 10 and 11 files, own and foreign tenant)')
finally:
    if server and server.poll() is None:
        os.killpg(server.pid, 15)
        server.wait(timeout=10)
    if database and database.poll() is None:
        database.terminate()
        database.wait(timeout=30)
    shutil.rmtree(work, ignore_errors=True)
