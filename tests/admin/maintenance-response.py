"""Maintenance response (DEEC_UpdateMaintenance::refuse): one generic localized 503 page for page requests, the plain
text for scripts and other clients, a fixed reason per code in the terminal, never an exception text; once also
through the real front controller (index.php, cron.php). Needs no database: the configured one is unreachable."""
import os, re, socket, subprocess, sys, tempfile, time, urllib.error, urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
CODES = ['maintenance', 'busy', 'operator_required', 'configuration', 'storage_conflict', 'storage_incomplete', 'storage_unavailable', 'state_io']
SECRET = 'db-secret.internal'
ROUTER = r'''<?php
require getenv('DEWAWI_ROOT') . '/library/DEEC/UpdateMaintenance.php';
$code = PHP_SAPI === 'cli' ? $argv[1] : ($_GET['code'] ?? '');
if ($code === 'pdo') $error = new PDOException('SQLSTATE[HY000] [2002] ' . getenv('DEWAWI_SECRET'));
elseif ($code === 'lock') { $cause = new PDOException('Lock wait ' . getenv('DEWAWI_SECRET')); $cause->errorInfo = ['HY000', 1205, 'Lock wait']; $error = new RuntimeException('SQLSTATE ' . getenv('DEWAWI_SECRET'), 0, $cause); }
elseif ($code === 'prefix') $error = new RuntimeException('busy: ' . getenv('DEWAWI_SECRET'));
else $error = new RuntimeException($code);
ob_start(); echo 'partial output';
DEEC_UpdateMaintenance::refuse($error);
'''
checks = 0


def check(value, message):
    global checks
    checks += 1
    if not value: raise AssertionError(message)


def port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0)); return s.getsockname()[1]


def serve(root, router, env, log):
    number = port()
    process = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(number), '-t', str(root), str(router)], env=env, stdout=log, stderr=log)
    for _ in range(100):
        try:
            with socket.create_connection(('127.0.0.1', number), timeout=.2): return process, 'http://127.0.0.1:' + str(number)
        except OSError: time.sleep(.05)
    process.kill(); raise AssertionError('PHP server did not start')


def fetch(url, headers):
    try:
        with urllib.request.urlopen(urllib.request.Request(url, headers=headers), timeout=10) as r: return r.status, r.read().decode(), r.headers
    except urllib.error.HTTPError as e: return e.code, e.read().decode(), e.headers


PAGE = {'de-DE,de;q=0.9,en;q=0.5': ('lang="de"', 'Wartungsarbeiten'), 'en-US,en;q=0.9,de;q=0.5': ('lang="en"', 'Maintenance'), '': ('lang="en"', 'Maintenance')}
HTML = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'


def http_contract(base, path, leaks):
    pages = {}
    for language, (lang, title) in PAGE.items():
        status, body, headers = fetch(base + path, {'Accept': HTML, 'Accept-Language': language})
        check(status == 503 and headers['Retry-After'] == '60' and headers['Cache-Control'] == 'no-store' and 'Accept-Language' in headers['Vary']
              and headers['Content-Type'] == 'text/html; charset=UTF-8' and headers['X-Content-Type-Options'] == 'nosniff', 'Page headers: ' + path + ' ' + str(dict(headers)))
        check(body.startswith('<!DOCTYPE html>') and lang in body and '<h1>' + title + '</h1>' in body and 'partial output' not in body and '<a' not in body and '<script' not in body,
              'Page body: ' + path + ' ' + body)
        check(not any(leak in body for leak in leaks) and not re.search(r'\b\d+\.\d+\.\d+\b', body), 'Page names internals: ' + path + ' ' + body)
        pages[language] = body
    for headers in [{'Accept': HTML, 'X-Requested-With': 'XMLHttpRequest'}, {'Accept': '*/*'}, {'Accept': 'application/json'}, {}]:
        status, body, response = fetch(base + path, headers)
        check(status == 503 and body == 'Maintenance unavailable' and response['Content-Type'] == 'text/plain; charset=UTF-8' and response['Retry-After'] == '60', 'Plain answer: ' + path + ' ' + str(headers) + ' ' + body)
    return pages


with tempfile.TemporaryDirectory(prefix='dewawi-maintenance-response-') as directory:
    work = Path(directory); env = dict(os.environ, DEWAWI_ROOT=str(ROOT), DEWAWI_SECRET=SECRET)
    (work/'router.php').write_text(ROUTER)
    with open(work/'http.log', 'w') as log:
        server, base = serve(work, work/'router.php', env, log)
        try:
            # Every reason and every unknown failure look the same over HTTP: no code, path, version or exception text.
            seen = set()
            for code in CODES + ['pdo', 'lock', 'prefix', 'unknown']:
                pages = http_contract(base, '/?code=' + code, [SECRET, 'docs/', 'tools/', 'configs/', code if code in CODES else SECRET, 'operator'])
                seen.add(tuple(sorted(pages.items())))
            check(len(seen) == 1, 'The page differs by reason')
        finally:
            server.kill(); server.wait(timeout=10)
    # The terminal names a fixed reason per exact code; other failures get the generic sentence, never their text.
    expected = {'maintenance': 'A system update is running', 'busy': 'A system update is running', 'lock': 'A system update is running',
                'operator_required': 'see docs/operators.md', 'configuration': 'check configs/database.ini', 'state_io': 'see tools/updates/HOSTING.md',
                'storage_conflict': 'see tools/updates/HOSTING.md', 'storage_incomplete': 'see tools/updates/HOSTING.md', 'storage_unavailable': 'see tools/updates/HOSTING.md',
                'pdo': 'could not be verified', 'prefix': 'could not be verified', 'unknown': 'could not be verified'}
    for code, text in expected.items():
        result = subprocess.run(['php', str(work/'router.php'), code], env=env, capture_output=True, text=True, timeout=20)
        lines = result.stderr.splitlines()
        check(result.returncode == 1 and result.stdout == '' and len(lines) == 2 and lines[0] == 'Maintenance unavailable' and text in lines[1] and SECRET not in result.stderr,
              'Terminal reason for ' + code + ': ' + result.stderr)

    # Real front controller with an unreachable database: the page, the script answer and cron.php.
    tree = work/'tree'
    subprocess.run(['cp', '-al', str(ROOT), str(tree)], check=True)
    ini = tree/'configs/database.ini'
    if ini.exists() or ini.is_symlink(): ini.unlink()  # a hard link of the checkout's file: never write through it
    ini.write_text('[production]\nsystemUpdates.mode=database\nresources.db.adapter=Pdo_Mysql\nresources.db.params.host=localhost\n'
                   'resources.db.params.unix_socket="' + str(work/'missing.sock') + '"\nresources.db.params.username=' + SECRET + '\n'
                   'resources.db.params.password=secret\nresources.db.params.dbname=dewawi\nresources.db.params.charset=utf8mb4\n')
    with open(work/'front.log', 'w') as log:
        server, base = serve(tree, tree/'index.php', dict(os.environ, APPLICATION_ENV='production'), log)
        try:
            for path in ['/', '/contacts/contact/index', '/shops/index/index']:
                http_contract(base, path, [SECRET, 'missing.sock', 'docs/', 'configs/', 'SQLSTATE'])
        finally:
            server.kill(); server.wait(timeout=10)
    result = subprocess.run(['php', 'cron.php'], cwd=tree, env=dict(os.environ, APPLICATION_ENV='production'), capture_output=True, text=True, timeout=30)
    check(result.returncode == 1
          and result.stderr.splitlines()[:2] == ['Maintenance unavailable', 'The update configuration or the database connection is not usable; check configs/database.ini.']
          and SECRET not in result.stderr + result.stdout, 'cron.php: ' + result.stdout + result.stderr)

print('PASS: ' + str(checks) + ' maintenance response checks (HTTP pages DE/EN, plain clients, terminal reasons, front controller)')
