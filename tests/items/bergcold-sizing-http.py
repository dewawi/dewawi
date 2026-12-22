#!/usr/bin/env python3
"""Internal BERGCOLD sizing on the article through the regular application: isolated Apache, PHP and MariaDB with the real
index.php, Bootstrap and plugin chain (ACL, CSRF, tenant, language), then Chromium (chromedriver) in German and English at
390 and 1280 px. Checks the readable review notes of calculated machines (stated once when shared), the main limit of
rejected machines with their check reasons closed and opened, the operating limits, no method assumptions or untranslated
keys, no horizontal overflow, and that a user without technical data rights gets no sizing. Synthetic data only; nothing
leaves the loopback. Screenshots are kept with DEWAWI_BERGCOLD_SCREENSHOTS=<directory>."""
import base64
import grp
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
import tempfile
import time

# A timeout or kill sends SIGTERM: run the cleanup below as on an interrupt.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
apache = shutil.which('apache2')
if not apache or not shutil.which('chromedriver'):
    raise SystemExit('Apache and chromedriver are required for this test')
PASSWORD = 'isolated-bergcold-sizing-test-only'
DATABASE = 'dewawi_bergcold_sizing_test'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


work = Path(tempfile.mkdtemp(prefix='dewawi-bergcold-sizing-'))
database = server = driver = None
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
    client = ['mariadb', '--no-defaults', '--socket=' + sock, '--user=root', '--default-character-set=utf8mb4']
    subprocess.run(client + ['-e', f'CREATE DATABASE {DATABASE} CHARACTER SET utf8mb4'], check=True)
    for name in ['structure.sql', 'data.sql']:
        with open(root / 'install/config' / name, 'rb') as sql_file:
            subprocess.run(client + [DATABASE], stdin=sql_file, check=True)

    site = work / 'site'
    for folder in ['cache', 'session', 'logs', 'files', 'media', 'configs']:
        (site / folder).mkdir(parents=True)
    for name in ['application', 'library', 'languages', 'templates', 'js', 'css', 'images', 'vendor']:
        if (root / name).exists():
            (site / name).symlink_to(root / name, target_is_directory=True)
    for name in ['application.ini', 'version.php']:
        (site / 'configs' / name).symlink_to(root / 'configs' / name)
    shutil.copy(root / 'index.php', site / 'index.php')
    shutil.copy(root / '.htaccess', site / '.htaccess')
    (site / 'configs/database.ini').write_text('[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.username = root\n'
                                               f'resources.db.params.password = ""\nresources.db.params.dbname = {DATABASE}\nresources.db.params.charset = utf8mb4\n')

    # Tenant 1: Tina (900) may view and edit articles and view and import technical data; Vera (901) only views and edits articles.
    # One compressor archive and five machines (three with one, two with four compressors), revisions not yet approved.
    hashed = subprocess.run(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);', '--', PASSWORD], check=True, capture_output=True, text=True).stdout
    seed = r'''<?php
[, $config] = $argv; $config = json_decode($config, true); $root = $config['root'];
define('BASE_PATH', $config['site']); error_reporting(E_ALL & ~E_DEPRECATED);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if($file = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) { require_once $file; return; }
	$parts = explode('_', $class); if(count($parts) < 3) return;
	$module = array_shift($parts); $section = strtolower(array_shift($parts)).'s';
	$file = $root.($module === 'Application' ? '/application/' : '/application/modules/'.strtolower($module).'/').$section.'/'.implode('/', $parts).'.php';
	if(is_file($file)) require_once $file;
});
$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $config['socket'], 'username' => 'root', 'password' => '', 'dbname' => $config['database'], 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db); $db->query("SET SESSION sql_mode = ''");
$row = static function (string $table, array $values) use ($db): int {
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column)
		$values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,
			in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }];
	$db->insert($table, $values); return (int)$db->lastInsertId(); };
foreach (['permission', 'user'] as $table) $db->query('DELETE FROM '.$table);
foreach ([900 => ['tina', ['item' => ['view', 'edit'], 'technicaldataset' => ['view', 'import']]], 901 => ['vera', ['item' => ['view', 'edit']]]] as $id => [$name, $items]) {
	$row('user', ['id' => $id, 'username' => 'bc-'.$name, 'password' => $config['hash'], 'name' => ucfirst($name).' Test', 'email' => $name.'@firma.test', 'admin' => 0, 'clientid' => 1, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => 1, 'deleted' => 0, 'default' => json_encode(['index' => ['view']]), 'items' => json_encode($items)]);
}
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent()); Zend_Auth::getInstance()->getStorage()->write((object)['id' => 900]);
Zend_Registry::set('User', $db->fetchRow('SELECT * FROM user WHERE id = 900')); Zend_Registry::set('Client', $db->fetchRow('SELECT * FROM client WHERE id = 1'));
require $root.'/tests/items/fixtures/technical.php'; require $root.'/tests/items/fixtures/bergcold.php'; require $root.'/tests/items/fixtures/bergcold-attributes.php';
$article = fn($sku, $model) => $row('item', ['clientid' => 1, 'catid' => 0, 'shopid' => 0, 'sku' => $sku, 'manufacturersku' => $model, 'title' => 'Synthetic '.$sku, 'deleted' => 0]);
$curve = bergcoldPolynomial('fixture:sizing:a', '10', '2'); $curve->data->model = 'SIZING-OEM-A'; bergcoldAttributeArchive($article('SIZING-COMP-A', 'SIZING-OEM-A'), $curve);
$assignments = []; $first = null;
foreach ([['ARN', 1, 1, 3], ['TGS', 4, 2, 2]] as [$series, $count, $circuits, $quantity]) foreach (range(1, $quantity) as $i) {
	$sku = $series.'-SIZING-'.$count.'-'.$i; $id = $article($sku, 'OEM-'.$sku); $first ??= $id; $assignments[$sku] = ['SIZING-COMP-A', $count, $circuits, 'fixture-fluid'];
}
bergcoldImportAttributes($assignments);
echo json_encode(['item' => $first]);
'''
    (work / 'seed.php').write_text(seed)
    seeded = subprocess.run(['php', str(work / 'seed.php'), json.dumps({'root': str(root), 'site': str(site), 'socket': sock, 'database': DATABASE, 'hash': hashed})],
                            capture_output=True, text=True, timeout=300)
    if seeded.returncode or not seeded.stdout.strip().startswith('{'):
        raise SystemExit('Seed failed: ' + seeded.stdout + seeded.stderr)
    item = json.loads(seeded.stdout)['item']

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
    base = f'http://localhost:{port}'

    spec = importlib.util.spec_from_file_location('sizing_browser', root / 'tests/site/accessibility-http.py')
    browser_module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(browser_module)
    driver = browser_module.WebDriver()
    shots = work / 'shots'
    shots.mkdir()

    def js(script, *args):
        return driver.execute(script, list(args))

    def shot(name, selector):
        js('var e = document.querySelector(arguments[0]); if (e) e.scrollIntoView({block: "center"});', selector)
        image = driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.captureScreenshot', 'params': {'format': 'png'}})
        (shots / f'{name}.png').write_bytes(base64.b64decode(image['data']))

    def sign_in(username, locale):
        # Leave the page first: an open request of the old session would answer 401 and reload it against the next navigation.
        driver.navigate('about:blank')
        driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.clearBrowserCookies', 'params': {}})
        driver.navigate(base + '/users/user/login')
        js("document.querySelector('[name=username]').value = arguments[0]; document.querySelector('[name=password]').value = arguments[1]; document.querySelector('#user button[type=submit]').click();", username, PASSWORD)
        driver.wait("return document.readyState === 'complete' && !document.querySelector('[name=password]')", 15)
        status = js("var token = document.querySelector('meta[name=dewawi-csrf-token]').content;"
                    "return fetch('/users/user/language', {method: 'POST', headers: {'X-DEWAWI-CSRF': token, 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded'}, body: 'language=' + arguments[0]}).then(function (r) { return r.status; });", locale)
        check(status == 200, f'Language change for {username} refused: {status}')

    def size(water, ambient, text):
        # The answer replaces the section: wait for a new one, not the old one marked stale.
        js("var s = document.querySelector('[data-bergcold-sizing]'), f = s.querySelector('form'); s.setAttribute('data-stale', '1'); f.querySelector('[name=required_cooling_kW]').value = '35';"
           "f.querySelector('[name=water_outlet_degC]').value = arguments[0]; f.querySelector('[name=ambient_degC]').value = arguments[1]; f.requestSubmit();", water, ambient)
        driver.wait('var s = document.querySelector("[data-bergcold-sizing]"); return !!s && !s.hasAttribute("data-stale") && s.textContent.indexOf(' + json.dumps(text) + ') >= 0', 30)

    state = ("var s = document.querySelector('[data-bergcold-sizing]');"
             "return {text: s.innerText, cards: s.querySelectorAll('article').length, alerts: [].map.call(s.querySelectorAll('.dw-alert'), function (e) { return e.textContent.trim(); }),"
             " limits: [].map.call(s.querySelectorAll('li details'), function (d) { return d.open; }), overflow: document.documentElement.scrollWidth > window.innerWidth};")
    words = {
        'de_DE': {'unapproved': 'Technische Daten noch nicht geprüft und freigegeben.', 'incomplete': 'Kennlinienbedingungen oder einzelne Kenngrößen', 'frost': 'Frostgefahr',
                  'details': 'Prüfgründe', 'limits': 'Einsatzgrenzen des Verdichters', 'point': 'Te / Tc: 5,0 / 50,0 °C'},
        'en_US': {'unapproved': 'Technical data not yet reviewed and approved.', 'incomplete': 'Curve conditions or single quantities', 'frost': 'Frost risk',
                  'details': 'Check reasons', 'limits': 'compressor operating limits', 'point': 'Te / Tc: 5.0 / 50.0 °C'},
    }
    raw = re.compile(r'SELECTION_(NOTE|LIMIT)_|(?<![a-z_])(fixed_temperature_approaches_are_assumptions|machine_performance_not_released|auxiliary_power_unknown|mathematical_reference_only)(?![a-z_])')

    for locale in ['de_DE', 'en_US']:
        w = words[locale]
        for width in [390, 1280]:
            label = f'{locale} {width}'
            sign_in('bc-tina', locale)
            driver.emulate_viewport(width)
            driver.navigate(f'{base}/items/item/edit/id/{item}')
            js("document.querySelector('[data-technical-open]').click();")
            driver.wait("return !!document.querySelector('[data-bergcold-sizing] form')", 30)

            # Calculated machines: the notes all five share stand once above them, the evidence without the method's assumptions.
            size('10', '35', w['unapproved'])
            s = js(state)
            check(s['cards'] == 5 and s['alerts'] == [w['unapproved'], s['alerts'][-1]] and s['alerts'][-1].startswith(w['incomplete']), f'{label}: shared review notes not stated once: {s["alerts"]}')
            check(s['text'].count(w['unapproved']) == 1 and not raw.search(s['text']) and not s['overflow'], f'{label}: candidate notes repeated, raw or overflowing')
            check(s['text'].count(w['point']) == 5 and s['text'].count('Te / Tc: ') == 5, f'{label}: Te / Tc not as a locale number')
            evidence = js("var d = document.querySelector('[data-bergcold-sizing] article details'); d.open = true; return [].map.call(d.querySelectorAll('li'), function (l) { return l.textContent.trim(); });")
            check(evidence and not any(raw.search(reason) for reason in evidence) and not js('return document.documentElement.scrollWidth > window.innerWidth'), f'{label}: evidence lists assumptions: {evidence}')
            shot(f'{locale}-{width}-candidates', '[data-bergcold-sizing] article')

            # Rejected machines: one main limit each, the check reasons closed until opened.
            size('2', '35', w['frost'])
            s = js(state)
            check(s['cards'] == 0 and len(s['limits']) == 5 and not any(s['limits']) and s['text'].count(w['frost']) == 5 and s['text'].count(w['details']) == 5, f'{label}: rejected machines without main limit: {s["text"][-600:]}')
            check(not raw.search(s['text']) and not s['overflow'], f'{label}: rejected machines raw or overflowing')
            shot(f'{locale}-{width}-closed', '[data-bergcold-sizing] li details')
            reasons = js("var d = document.querySelector('[data-bergcold-sizing] li details'); d.open = true; return [].map.call(d.querySelectorAll('li'), function (l) { return l.textContent.trim(); });")
            check(reasons and any(reason.startswith('frost_') for reason in reasons) and not any(raw.search(reason) for reason in reasons)
                  and not js('return document.documentElement.scrollWidth > window.innerWidth'), f'{label}: check reasons missing or with assumptions: {reasons}')
            shot(f'{locale}-{width}-open', '[data-bergcold-sizing] li details')
            if width == 390:
                size('25', '45', w['limits'])
                check(not js('return document.documentElement.scrollWidth > window.innerWidth'), f'{label}: operating limits overflowing')
                shot(f'{locale}-{width}-limits', '[data-bergcold-sizing] li')

    # Without technical data rights there is no sizing: the article stays editable, its technical data are refused.
    sign_in('bc-vera', 'de_DE')
    driver.navigate(f'{base}/items/item/edit/id/{item}')
    answer = js("return fetch('/items/item/technical/id/' + arguments[0], {headers: {'X-Requested-With': 'XMLHttpRequest'}}).then(function (r) { return r.text().then(function (t) { return [r.status, t]; }); });", item)
    check(answer[0] in (403, 200) and 'data-bergcold-sizing' not in answer[1] and 'SIZING-COMP-A' not in answer[1], f'Sizing without technical data rights: {answer[0]}')

    log = php_log.read_text() if php_log.exists() else ''
    check(not re.search('PHP (Fatal|Warning|Parse)|Uncaught', log), 'PHP errors: ' + log[-2000:])
    if os.environ.get('DEWAWI_BERGCOLD_SCREENSHOTS'):
        shutil.copytree(shots, os.environ['DEWAWI_BERGCOLD_SCREENSHOTS'], dirs_exist_ok=True)
    print(f'PASS: {checks} checks of the internal BERGCOLD sizing through index.php (review notes once, Te/Tc in the locale, main limits, check reasons, operating limits, de/en, 390/1280 px, rights)')
finally:
    if driver is not None:
        driver.close()
    if server is not None and server.poll() is None:
        os.killpg(server.pid, signal.SIGTERM)
        server.wait(timeout=20)
    if database is not None and database.poll() is None:
        database.terminate()
        database.wait(timeout=30)
    shutil.rmtree(work, ignore_errors=True)
